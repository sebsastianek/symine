<?php

declare(strict_types=1);

namespace App\Service\Content\Attachments;

use App\Entity\Attachment;
use App\Service\AttachmentService;
use App\Service\Settings;
use Psr\Log\LoggerInterface;

/**
 * Port of Attachment#thumbnail and Redmine::Thumbnail.generate, with GD instead of ImageMagick: the image is
 * scaled down once and the PNG is kept on disk (AttachmentService::thumbnailPath), later requests send that file.
 *
 * Images are never decoded before their dimensions are read: a small compressed file can decode to gigabytes,
 * allocated by the GD library outside PHP's memory_limit. Larger images than MAX_PIXELS get no thumbnail.
 */
final class AttachmentThumbnailer
{
    /** Largest image decoded, in pixels (width x height): about 100 MB of GD memory in true color */
    public const int MAX_PIXELS = 25_000_000;

    /** Attachment#thumbnail: maximum thumbnail size */
    public const int MAX_SIZE = 800;

    /** Redmine::Thumbnail::ALLOWED_TYPES (without PDF): ImageMagick is only invoked for these types */
    private const array ALLOWED_TYPES = [\IMAGETYPE_GIF, \IMAGETYPE_JPEG, \IMAGETYPE_PNG, \IMAGETYPE_BMP, \IMAGETYPE_WEBP, \IMAGETYPE_AVIF];

    public function __construct(
        private readonly AttachmentService $attachments,
        private readonly Settings $settings,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /** Whether thumbnails can be generated at all (Redmine::Thumbnail.convert_available?) */
    public static function available(): bool
    {
        return \function_exists('imagecreatefromstring') && \function_exists('imagescale') && \function_exists('imagepng');
    }

    /**
     * Whether the file is an image of an allowed type small enough to be decoded: only its header is read.
     * Also guards the other decoders of uploaded images (TCPDF for the images of PDF exports).
     */
    public static function isDecodable(string $file): bool
    {
        $info = is_file($file) ? @getimagesize($file) : false;
        if (false === $info || !\in_array($info[2] ?? null, self::ALLOWED_TYPES, true)) {
            return false;
        }
        [$width, $height] = [(int) $info[0], (int) $info[1]];

        return $width > 0 && $height > 0 && $width * $height <= self::MAX_PIXELS;
    }

    /**
     * Attachment#thumbnail: a requested size is rounded up to a multiple of 50 to limit the number of
     * thumbnails per image (800 at most), the thumbnails_size setting otherwise (100 by default).
     */
    public function size(?int $size): int
    {
        if (null !== $size && $size > 0) {
            return min(self::MAX_SIZE, (int) ceil($size / 50) * 50);
        }
        $size = $this->settings->int('thumbnails_size');

        return $size > 0 ? $size : 100;
    }

    /** The thumbnail file of the image at that size, generated when missing; null when it cannot be generated */
    public function thumbnail(Attachment $a, int $size): ?string
    {
        $source = $this->attachments->fullPath($a);
        if (!self::available() || !$a->isImage() || !is_file($source) || !is_readable($source)) {
            return null;
        }
        $target = $this->attachments->thumbnailPath($a, $size);
        if (is_file($target)) {
            return $target;
        }
        if (!self::isDecodable($source)) {
            return null;
        }
        $png = $this->generate($source, $size);
        if (null === $png) {
            $this->logger?->error(\sprintf('An error occurred while generating thumbnail for %s to %s', $a->diskFilename, $target));

            return null;
        }
        $dir = \dirname($target);
        if (!is_dir($dir) && !@mkdir($dir, 0o775, true) && !is_dir($dir)) {
            return null;
        }
        // written to a temporary file first so that concurrent requests never send a partially written thumbnail
        $tmp = $dir.'/'.basename($target, '.thumb').'.'.bin2hex(random_bytes(4)).'.tmp';
        if (false === @file_put_contents($tmp, $png) || !@rename($tmp, $target)) {
            @unlink($tmp);

            return null;
        }

        return $target;
    }

    /** convert -thumbnail "<size>x<size>>": scaled down to fit in the square, never enlarged */
    private function generate(string $source, int $size): ?string
    {
        $img = @imagecreatefromstring((string) file_get_contents($source));
        if (false === $img) {
            return null;
        }
        $w = imagesx($img);
        $h = imagesy($img);
        $ratio = min(1, $size / max($w, $h));
        $thumb = imagescale($img, max(1, (int) round($w * $ratio)), max(1, (int) round($h * $ratio)));
        unset($img);
        if (false === $thumb) {
            return null;
        }
        ob_start();
        $ok = imagepng($thumb);
        $png = (string) ob_get_clean();

        return $ok && '' !== $png ? $png : null;
    }
}
