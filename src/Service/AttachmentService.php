<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Attachment;
use App\Entity\User;
use App\I18n\Localizer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Attachment storage compatible with Redmine's files/ layout (YYYY/MM/<timestamp>_<filename>, SHA256 digest).
 *
 * Forms post files as attachments[N][file] + attachments[N][description] (direct upload)
 * or attachments[N][token] (pre-uploaded via POST /uploads(.json), token = "<id>.<digest>").
 */
final class AttachmentService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Settings $settings,
        #[Autowire('%symine.files_path%')] private readonly string $filesPath,
        private readonly Localizer $i18n,
        private readonly ?\App\Doctrine\QueryMemo $memo = null,
    ) {
    }

    public function storagePath(): string
    {
        return rtrim($this->filesPath, '/');
    }

    public function fullPath(Attachment $a): string
    {
        return $this->storagePath().'/'.$a->relativePath();
    }

    public function maxSize(): int
    {
        return $this->settings->int('attachment_max_size') * 1024;
    }

    /**
     * Attachment#thumbnail_path: thumbnails/<digest>_<filesize>_<size>.thumb under the files directory ("*" matches
     * all sizes). An attachment without digest (legacy data) is keyed by its id, so it never gets another's thumbnail.
     */
    public function thumbnailPath(Attachment $a, int|string $size): string
    {
        $key = null !== $a->digest && '' !== $a->digest ? $a->digest : 'id'.(int) $a->id;

        return $this->storagePath().'/thumbnails/'.$key.'_'.$a->getFilesize().'_'.$size.'.thumb';
    }

    /**
     * Attachment#validate_max_file_size and #validate_file_extension: why a file of that name and size
     * cannot be attached, null when it can.
     */
    public function refusal(string $filename, ?int $size = null): ?string
    {
        if (null !== $size && $size > $this->maxSize()) {
            return $this->i18n->l('error_attachment_too_big', ['max_size' => $this->maxSize()]);
        }
        if (!$this->isExtensionAllowed($filename)) {
            $ext = pathinfo($filename, \PATHINFO_EXTENSION);

            return $this->i18n->l('error_attachment_extension_not_allowed', ['extension' => '' === $ext ? '' : '.'.$ext]);
        }

        return null;
    }

    public function isExtensionAllowed(string $filename): bool
    {
        $ext = strtolower(pathinfo($filename, \PATHINFO_EXTENSION));
        $allowed = array_filter(array_map(static fn ($e) => strtolower(trim($e, " .\t")), preg_split('/[\s,]+/', $this->settings->string('attachment_extensions_allowed')) ?: []));
        $denied = array_filter(array_map(static fn ($e) => strtolower(trim($e, " .\t")), preg_split('/[\s,]+/', $this->settings->string('attachment_extensions_denied')) ?: []));
        if ([] !== $allowed && !\in_array($ext, $allowed, true)) {
            return false;
        }

        return !\in_array($ext, $denied, true);
    }

    /** Stores raw content as a new (container-less) attachment */
    public function createFromContent(string $content, string $filename, User $author, ?string $contentType = null, ?string $description = null): Attachment
    {
        $filename = self::sanitizeFilename($filename);
        $a = new Attachment();
        $a->filename = $filename;
        $a->author = $author;
        $a->description = $description;
        $a->createdOn = new \DateTimeImmutable();
        $a->diskDirectory = $a->createdOn->format('Y/m');
        $a->diskFilename = $this->diskFilename($filename, $a->diskDirectory);
        $dir = $this->storagePath().'/'.$a->diskDirectory;
        if (!is_dir($dir)) {
            mkdir($dir, 0o775, true);
        }
        file_put_contents($dir.'/'.$a->diskFilename, $content);
        $a->filesize = \strlen($content);
        $a->digest = hash('sha256', $content);
        $a->contentType = $contentType ?: self::detectContentType($content, $filename);
        $this->em->persist($a);

        return $a;
    }

    public function createFromUpload(UploadedFile $file, User $author, ?string $description = null): Attachment
    {
        return $this->createFromContent((string) file_get_contents($file->getPathname()), $file->getClientOriginalName(), $author, $file->getClientMimeType(), $description);
    }

    /** Finds an attachment uploaded beforehand by its token "<id>.<digest>" */
    public function findByToken(string $token): ?Attachment
    {
        if (!preg_match('/^(\d+)\.([0-9a-f]+)$/', $token, $m)) {
            return null;
        }
        $a = $this->em->find(Attachment::class, (int) $m[1]);

        return $a && $a->digest === $m[2] && null === $a->containerId ? $a : null;
    }

    public function token(Attachment $a): string
    {
        return $a->id.'.'.$a->digest;
    }

    /**
     * Handles attachments submitted with a form or an API payload ("uploads": [{token, filename, description}]):
     * acts_as_attachable#save_attachments. Every file goes through refusal() before it can be attached, a
     * pre-uploaded one again under the name it is given (validate_file_extension, :if => :filename_changed?).
     * A client content type is ignored: it is detected again from the file when the name changes
     * (Attachment#reset_content_type).
     *
     * @return array{0: list<Attachment>, 1: list<string>} attachments (persisted, without container) and errors
     */
    public function fromRequest(Request $request, User $author, ?array $apiUploads = null): array
    {
        $attachments = [];
        $errors = [];
        $entries = $apiUploads ?? (array) $request->request->all('attachments');
        $files = $request->files->all('attachments');
        foreach ($entries as $key => $entry) {
            $entry = (array) $entry;
            if (!empty($entry['token'])) {
                $a = $this->findByToken((string) $entry['token']);
                if ($a) {
                    $filename = !empty($entry['filename']) ? self::sanitizeFilename((string) $entry['filename']) : $a->filename;
                    // checked before anything changes: the refused name must not be saved on the pending upload
                    if (null !== ($refusal = $this->refusal($filename))) {
                        $errors[] = $refusal;
                        continue;
                    }
                    if ($filename !== $a->filename) {
                        $a->filename = $filename;
                        $this->resetContentType($a);
                    }
                    if (\array_key_exists('description', $entry)) {
                        $a->description = (string) $entry['description'];
                    }
                    $attachments[] = $a;
                } else {
                    $errors[] = 'Invalid attachment token';
                }
            }
        }
        foreach ($files as $key => $f) {
            $file = \is_array($f) ? ($f['file'] ?? null) : $f;
            if (!$file instanceof UploadedFile) {
                continue;
            }
            if (!$file->isValid()) {
                $errors[] = $file->getErrorMessage();
                continue;
            }
            if (null !== ($refusal = $this->refusal($file->getClientOriginalName(), (int) $file->getSize()))) {
                $errors[] = $refusal;
                continue;
            }
            $desc = $entries[$key]['description'] ?? null;
            $attachments[] = $this->createFromUpload($file, $author, $desc);
        }

        return [$attachments, $errors];
    }

    /** Attachment#reset_content_type: detected again from the file on disk, with the new filename as a hint */
    private function resetContentType(Attachment $a): void
    {
        $path = $this->fullPath($a);
        if (is_file($path) && is_readable($path)) {
            $a->contentType = self::detectContentType((string) file_get_contents($path), $a->filename);
        }
    }

    /** @param list<Attachment> $attachments */
    public function attachTo(array $attachments, string $containerType, int $containerId): void
    {
        foreach ($attachments as $a) {
            $a->containerType = $containerType;
            $a->containerId = $containerId;
        }
    }

    /** @return list<Attachment> */
    public function forContainer(string $containerType, ?int $containerId): array
    {
        if (null === $containerId) {
            return [];
        }

        $load = fn (): array => $this->em->getRepository(Attachment::class)->findBy(['containerType' => $containerType, 'containerId' => $containerId], ['createdOn' => 'ASC', 'id' => 'ASC']);

        return null === $this->memo ? $load() : $this->memo->get('attachments:'.$containerType.':'.$containerId, ['attachments'], $load);
    }

    /** Attachment#delete_from_disk: the file and its thumbnails go when no other attachment uses the file */
    public function delete(Attachment $a): void
    {
        $path = $this->fullPath($a);
        $others = (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM attachments WHERE disk_filename = ? AND disk_directory = ? AND id <> ?', [$a->diskFilename, $a->diskDirectory, (int) $a->id]);
        if (0 === $others) {
            if (is_file($path)) {
                @unlink($path);
            }
            $this->deleteThumbnails($a);
        }
        $this->em->remove($a);
    }

    /** Attachment#delete_from_disk!: Dir[thumbnail_path("*")] */
    public function deleteThumbnails(Attachment $a): void
    {
        foreach (glob($this->thumbnailPath($a, '*'), \GLOB_NOSORT) ?: [] as $thumb) {
            @unlink($thumb);
        }
    }

    public function deleteForContainer(string $containerType, int $containerId): void
    {
        foreach ($this->forContainer($containerType, $containerId) as $a) {
            $this->delete($a);
        }
    }

    public function download(Attachment $a, bool $inline = false): BinaryFileResponse
    {
        $response = new BinaryFileResponse($this->fullPath($a));
        $response->headers->set('Content-Type', $inline && ($a->isImage() || $a->isPdf()) ? (string) $a->contentType : ($inline && $a->isText() ? 'text/plain; charset=utf-8' : (string) ($a->contentType ?: 'application/octet-stream')));
        $response->setContentDisposition($inline ? ResponseHeaderBag::DISPOSITION_INLINE : ResponseHeaderBag::DISPOSITION_ATTACHMENT, $a->filename, preg_replace('/[^\x20-\x7e]/', '_', $a->filename) ?: 'file');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    /**
     * Attachment#set_content_type (Marcel::MimeType.for(io, name: filename)): binary signatures win,
     * otherwise the filename extension is used as a hint, otherwise application/octet-stream
     * (plain text cannot be identified from its contents alone).
     */
    public static function detectContentType(string $content, string $filename): string
    {
        $magic = '' === $content ? '' : (string) (new \finfo(\FILEINFO_MIME_TYPE))->buffer($content);
        if ('' !== $magic && !str_starts_with($magic, 'text/') && !\in_array($magic, ['application/octet-stream', 'inode/x-empty', 'application/x-empty'], true)) {
            return $magic;
        }
        $ext = strtolower(pathinfo($filename, \PATHINFO_EXTENSION));
        $byName = '' === $ext ? [] : \Symfony\Component\Mime\MimeTypes::getDefault()->getMimeTypes($ext);

        return $byName[0] ?? 'application/octet-stream';
    }

    public static function sanitizeFilename(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\/\?\%\*\:\|\"\'<>\n\r\x00]+/', '_', $name) ?? $name;

        return '' === $name ? 'file' : mb_substr($name, 0, 255);
    }

    private function diskFilename(string $filename, string $dir): string
    {
        $ts = (new \DateTimeImmutable())->format('ymdHis');
        $ascii = preg_replace('/[^\w\.\-]/', '_', $filename) ?? 'file';
        if (\strlen($ascii) > 50 || $ascii !== $filename) {
            $ascii = md5($filename).(pathinfo($ascii, \PATHINFO_EXTENSION) ? '.'.pathinfo($ascii, \PATHINFO_EXTENSION) : '');
        }
        $name = $ts.'_'.$ascii;
        while (is_file($this->storagePath().'/'.$dir.'/'.$name)) {
            $ts = (string) ((int) $ts + 1);
            $name = $ts.'_'.$ascii;
        }

        return $name;
    }
}
