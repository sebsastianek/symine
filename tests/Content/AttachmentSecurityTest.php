<?php

declare(strict_types=1);

namespace App\Tests\Content;

use App\Entity\Attachment;
use App\Entity\User;
use App\Pdf\PdfImageResolver;
use App\Service\AttachmentService;
use App\Service\Content\Attachments\AttachmentThumbnailer;
use App\Service\Settings;

/**
 * Thumbnails (Attachment#thumbnail, Redmine::Thumbnail) and pre-uploaded files renamed when attached
 * (Attachment validate_file_extension, :if => :filename_changed?, and reset_content_type).
 */
final class AttachmentSecurityTest extends ContentWebTestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $pattern) {
            foreach (glob($pattern) ?: [] as $file) {
                @unlink($file);
            }
        }
        $this->files = [];
        parent::tearDown();
    }

    private function service(): AttachmentService
    {
        return static::getContainer()->get(AttachmentService::class);
    }

    private function attach(string $filename, string $content, string $mime = 'image/png'): Attachment
    {
        $author = $this->em->getRepository(User::class)->findOneBy(['login' => 'admin']);
        $a = $this->service()->createFromContent($content, $filename, $author, $mime);
        $this->service()->attachTo([$a], 'Issue', 13);
        $this->em->flush();
        $this->files[] = $this->service()->fullPath($a);
        $this->files[] = $this->service()->thumbnailPath($a, '*');

        return $a;
    }

    /** A PNG of that size, compressed to almost nothing (one colour) */
    private static function png(int $width, int $height): string
    {
        $img = imagecreatetruecolor($width, $height);
        imagefill($img, 0, 0, (int) imagecolorallocate($img, 200, 30, 30));
        ob_start();
        imagepng($img, null, 9);

        return (string) ob_get_clean();
    }

    /**
     * The PNG header of an image of that size, without decodable pixel data: getimagesize() reads it,
     * any decoder would have to allocate width x height pixels first.
     */
    private static function hugePngHeader(int $width, int $height): string
    {
        $chunk = static function (string $type, string $data): string {
            return pack('N', \strlen($data)).$type.$data.pack('N', crc32($type.$data));
        };

        return "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0)).$chunk('IDAT', (string) gzcompress(str_repeat("\0", 64))).$chunk('IEND', '');
    }

    public function testThumbnailsAreGeneratedOnceAndKeptOnDisk(): void
    {
        $a = $this->attach('red.png', self::png(1000, 500));
        $this->login('jsmith');

        $this->client->request('GET', '/attachments/thumbnail/'.$a->id.'/180');
        self::assertSame(200, $this->httpStatus());
        self::assertSame('image/png', $this->client->getResponse()->headers->get('Content-Type'));
        // Attachment#thumbnail: sizes are rounded up to a multiple of 50
        $cached = $this->service()->thumbnailPath($a, 200);
        self::assertFileExists($cached);
        self::assertSame([200, 100], \array_slice((array) getimagesize($cached), 0, 2));
        self::assertSame($this->service()->storagePath().'/thumbnails/'.$a->digest.'_'.$a->filesize.'_200.thumb', $cached);

        // later requests send the stored thumbnail: it is not generated again
        file_put_contents($cached, self::png(20, 10));
        $this->client->request('GET', '/attachments/thumbnail/'.$a->id.'/151');
        self::assertSame(200, $this->httpStatus());
        self::assertSame(self::png(20, 10), $this->client->getInternalResponse()->getContent());

        // 800 at most
        $this->client->request('GET', '/attachments/thumbnail/'.$a->id.'/5000');
        self::assertSame(200, $this->httpStatus());
        self::assertFileExists($this->service()->thumbnailPath($a, 800));

        // the thumbnails are deleted with the attachment (Attachment#delete_from_disk!)
        $this->login('admin');
        self::assertSame(302, $this->submit('/attachments/'.$a->id, ['_method' => 'delete']));
        self::assertFileDoesNotExist($cached);
        self::assertFileDoesNotExist($this->service()->thumbnailPath($a, 800));
    }

    public function testImagesTooLargeToDecodeHaveNoThumbnail(): void
    {
        // 30000 x 30000 pixels (900 megapixels, several GB once decoded) in a few hundred bytes
        $a = $this->attach('bomb.png', self::hugePngHeader(30000, 30000));
        self::assertFalse(AttachmentThumbnailer::isDecodable($this->service()->fullPath($a)));
        self::assertTrue(AttachmentThumbnailer::isDecodable($this->service()->fullPath($this->attach('ok.png', self::png(50, 50)))));
        $this->login('jsmith');

        // attachments#thumbnail: head :not_found when the thumbnail cannot be generated
        $this->client->request('GET', '/attachments/thumbnail/'.$a->id.'/800');
        self::assertSame(404, $this->httpStatus());
        self::assertSame([], glob($this->service()->thumbnailPath($a, '*')) ?: []);

        // an image that cannot be decoded is not sent instead of its thumbnail either
        $broken = $this->attach('broken.png', 'not an image at all');
        $this->client->request('GET', '/attachments/thumbnail/'.$broken->id);
        self::assertSame(404, $this->httpStatus());

        // nor embedded in PDF exports (TCPDF decodes the images with GD)
        $resolver = new PdfImageResolver($this->service());
        self::assertNull($resolver->imageFile('bomb.png', [$a]));
        self::assertNull($resolver->imageFile('/attachments/download/'.$a->id.'/bomb.png', [$a]));
        $small = $this->attach('small.png', self::png(10, 10));
        self::assertSame($this->service()->fullPath($small), $resolver->imageFile('small.png', [$small]));
    }

    public function testAPreUploadedFileCannotBeRenamedToADeniedExtension(): void
    {
        static::getContainer()->get(Settings::class)->set('attachment_extensions_denied', 'exe, html');
        $this->em->flush();
        $this->login('jsmith');

        // POST /uploads.json of an allowed file, then attached under another name
        $this->client->request('POST', '/uploads.json?filename=a.txt', [], [], ['HTTP_X_REDMINE_API_KEY' => self::JSMITH_KEY, 'CONTENT_TYPE' => 'application/octet-stream'], 'MZ payload');
        self::assertSame(201, $this->httpStatus());
        $token = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['upload']['token'];
        $id = (int) explode('.', $token)[0];

        // web form: attachments[1][token] + attachments[1][filename]
        self::assertSame(302, $this->submit('/issues/13', ['_method' => 'patch', 'issue' => ['notes' => 'renamed upload'], 'attachments' => ['1' => ['token' => $token, 'filename' => 'evil.exe']]]));
        $row = $this->em->getConnection()->fetchAssociative('SELECT filename, container_id FROM attachments WHERE id = ?', [$id]);
        self::assertSame(['filename' => 'a.txt', 'container_id' => null], $row);

        // API: "uploads": [{token, filename, content_type}]
        $data = $this->api('POST', '/issues.json', ['issue' => ['project_id' => 1, 'subject' => 'Renamed upload', 'uploads' => [['token' => $token, 'filename' => 'evil.html', 'content_type' => 'text/html']]]]);
        self::assertSame(201, $this->httpStatus());
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM attachments WHERE container_type = 'Issue' AND container_id = ?", [$data['issue']['id']]));
        $row = $this->em->getConnection()->fetchAssociative('SELECT filename, content_type, container_id FROM attachments WHERE id = ?', [$id]);
        self::assertSame(['filename' => 'a.txt', 'content_type' => 'text/plain', 'container_id' => null], $row);

        // the refusal is Redmine's message, for pre-uploaded and directly uploaded files alike
        [$attachments, $errors] = $this->service()->fromRequest(new \Symfony\Component\HttpFoundation\Request(), $this->em->getRepository(User::class)->findOneBy(['login' => 'jsmith']), [['token' => $token, 'filename' => 'x.EXE']]);
        self::assertSame([[], ['Attachment extension .EXE is not allowed']], [$attachments, $errors]);

        // Files module (attachments[N][token] too), with an extension not in attachment_extensions_allowed
        static::getContainer()->get(Settings::class)->set('attachment_extensions_allowed', 'txt');
        $this->em->flush();
        $this->submit('/projects/ecommerce/files', ['attachments' => ['1' => ['token' => $token, 'filename' => 'page.pdf']]]);
        self::assertNull($this->em->getConnection()->fetchOne('SELECT container_id FROM attachments WHERE id = ?', [$id]));
    }

    public function testARenamedUploadGetsTheContentTypeOfItsFileNotTheOneTheClientSends(): void
    {
        $this->login('jsmith');
        $this->client->request('POST', '/uploads.json?filename=data.bin', [], [], ['HTTP_X_REDMINE_API_KEY' => self::JSMITH_KEY, 'CONTENT_TYPE' => 'application/octet-stream'], "plain text\n");
        $token = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['upload']['token'];
        $id = (int) explode('.', $token)[0];

        // save_attachments ignores content_type; Attachment#reset_content_type uses the new name as a hint
        $data = $this->api('POST', '/issues.json', ['issue' => ['project_id' => 1, 'subject' => 'Typed upload', 'uploads' => [['token' => $token, 'filename' => 'notes.txt', 'content_type' => 'text/html']]]]);
        self::assertSame(201, $this->httpStatus());
        $row = $this->em->getConnection()->fetchAssociative('SELECT filename, content_type, container_id FROM attachments WHERE id = ?', [$id]);
        self::assertSame(['filename' => 'notes.txt', 'content_type' => 'text/plain', 'container_id' => $data['issue']['id']], $row);
    }
}
