<?php

declare(strict_types=1);

namespace App\Tests\Pdf;

use App\Entity\Issue;
use App\Pdf\ITCPDF;
use App\Service\Settings;
use Symfony\Component\Filesystem\Path;

/**
 * TCPDF reads the stylesheets and pictures the HTML names (curl for URLs, the disk for paths): the formatted text
 * of a PDF export must not make the server request another host (169.254.169.254...) or read one of its files.
 */
final class PdfExternalResourcesTest extends PdfWebTestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        $this->files = [];
        parent::tearDown();
    }

    /**
     * A file of the server: a stylesheet putting paragraphs in upper case, or a picture. Its path is relative to the
     * working directory (TCPDF reads relative paths too, and formatted text does not make them absolute URLs).
     */
    private function serverFile(string $extension, string $content): string
    {
        $file = \dirname(__DIR__, 2).'/var/symine-pdf-'.bin2hex(random_bytes(6)).'.'.$extension;
        file_put_contents($file, $content);
        $this->files[] = $file;

        return Path::makeRelative($file, (string) getcwd());
    }

    private static function png(bool $alpha = false): string
    {
        $img = imagecreatetruecolor(20, 10);
        if ($alpha) {
            imagesavealpha($img, true);
            imagefill($img, 0, 0, (int) imagecolorallocatealpha($img, 0, 0, 255, 64));
        } else {
            imagefilledrectangle($img, 0, 0, 19, 9, (int) imagecolorallocate($img, 255, 0, 0));
        }
        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }

    private static function images(string $pdf): int
    {
        return preg_match_all('#/Subtype\s*/Image#', $pdf);
    }

    private static function newPdf(): ITCPDF
    {
        $pdf = new ITCPDF(['fontname' => 'DejaVuSans', 'monospaced' => 'DejaVuSansMono', 'rtl' => false, 'language' => 'en'], 'P', null, false);
        $pdf->AddPage();

        return $pdf;
    }

    public function testFormattedCellsReadNoFileNorUrl(): void
    {
        $css = $this->serverFile('css', 'p { text-transform: uppercase; }');
        $png = $this->serverFile('png', self::png());
        $svg = $this->serverFile('svg', '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="10"><text x="0" y="8">svg file text</text></svg>');
        $pdf = self::newPdf();
        $pdf->rdmWriteFormattedCell(190, 5, '', '', '<link type="text/css" rel="stylesheet" href="'.$css.'"><p>marker text</p>'
            .'<ul type="img|png|4|4|'.$png.'"><li>png bullet</li></ul><ul type="img|svg|4|4|'.$svg.'"><li>svg bullet</li></ul>'
            .'<ul type="img|png|4|4|http://169.254.169.254/latest/meta-data/"><li>remote bullet</li></ul>');
        // an embedded SVG picture naming a file of the server
        $picture = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="40" height="20">'
            .'<image x="0" y="0" width="20" height="10" xlink:href="'.$png.'"/><image x="20" y="0" width="20" height="10" xlink:href="'.$svg.'"/></svg>';
        $pdf->writeHTMLCell(190, 5, '', '', '<p>picture <img src="@'.base64_encode($picture).'" width="40" height="20"></p>', 0, 1);
        $out = $pdf->render();

        self::assertPdfContains($out, 'marker text', 'png bullet', 'svg bullet', 'remote bullet', 'picture');
        self::assertPdfNotContains($out, 'MARKER TEXT', 'svg file text');
        self::assertSame(0, self::images($out));
    }

    public function testEmbeddedImagesAreStillDrawn(): void
    {
        // PdfImageResolver gives TCPDF "@data" sources; a PNG with an alpha channel goes through temporary files
        $pdf = self::newPdf();
        $pdf->writeHTMLCell(190, 5, '', '', '<p>plain <img src="@'.base64_encode(self::png()).'"> alpha <img src="@'.base64_encode(self::png(true)).'"></p>', 0, 1);
        $out = $pdf->render();

        self::assertPdfContains($out, 'plain', 'alpha');
        // the plain image, the alpha image and its soft mask
        self::assertSame(3, self::images($out));
    }

    public function testIssueDescriptionCannotNameAStylesheet(): void
    {
        static::getContainer()->get(Settings::class)->set('text_formatting', 'common_mark');
        $css = $this->serverFile('css', 'p { text-transform: uppercase; }');
        $png = $this->serverFile('png', self::png());
        $issue = $this->em->find(Issue::class, 13);
        self::assertNotNull($issue);
        // the "<link" of the title used to be written as it is in the attribute, and TCPDF looks for "<link" anywhere
        $issue->description = '<a title="<link" type="text/css" href="'.$css.'">x</a> marker text'
            ."\n\n".'<ul type="img|png|4|4|'.$png.'"><li>bullet</li></ul>';
        $this->em->flush();

        $this->login('admin');
        $pdf = $this->pdf('/issues/13.pdf');
        self::assertPdfContains($pdf, 'marker text', 'bullet');
        self::assertPdfNotContains($pdf, 'MARKER TEXT');
        self::assertSame(0, self::images($pdf));
    }
}
