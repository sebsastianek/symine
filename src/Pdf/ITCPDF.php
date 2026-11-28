<?php

declare(strict_types=1);

namespace App\Pdf;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

if (!\defined('TCPDF_SILENCE_DEPRECATION')) {
    \define('TCPDF_SILENCE_DEPRECATION', true);
}

/**
 * Port of Redmine::Export::PDF::ITCPDF (lib/redmine/export/pdf/itcpdf.rb) on top of classic TCPDF:
 * A4 document without header, fonts taken from the locale (general_pdf_fontname /
 * general_pdf_monospaced_fontname), footer with the date and "page/pages".
 *
 * Images of formatted cells are resolved through PdfImageResolver (attachments only, embedded as data).
 */
#[Exclude]
class ITCPDF extends \TCPDF
{
    public string $rdmFooterDate = '';

    private string $rdmFontForContent;
    private string $rdmMonospacedFont;
    private string $rdmFontForFooter;

    /** @param array{fontname: string, monospaced: string, rtl: bool, language: string} $locale */
    public function __construct(
        private readonly array $rdmLocale,
        string $orientation = 'P',
        private readonly ?PdfImageResolver $rdmImages = null,
        bool $compress = true,
    ) {
        parent::__construct($orientation, 'mm', 'A4', true, 'UTF-8', false);
        $this->setCompression($compress && \function_exists('gzcompress'));
        // no hidden "Powered by TCPDF" link (RBPDF does not add one)
        $this->tcpdflink = false;
        $this->setPrintHeader(false);
        $this->setRTL($rdmLocale['rtl']);
        $this->setFooterMargin(10);
        // RBPDF (TCPDF 5) pads cells on all sides with the same cell margin
        $c = $this->getCellPaddings()['L'];
        $this->setCellPaddings($c, $c, $c, $c);

        $this->rdmFontForContent = self::availableFont($rdmLocale['fontname']);
        $this->rdmMonospacedFont = self::availableFont($rdmLocale['monospaced'], 'dejavusansmono');
        $this->rdmFontForFooter = $this->rdmFontForContent;
        $this->setCreator('Redmine');
        $this->setFont($this->rdmFontForContent);

        $this->setHeaderFont([$this->rdmFontForContent, '', 10]);
        $this->setFooterFont([$this->rdmFontForContent, '', 8]);
        $this->setDefaultMonospacedFont($this->rdmMonospacedFont);
        $this->setDisplayMode('default', 'OneColumn');
    }

    /** Font name if TCPDF ships it, DejaVu otherwise (e.g. a locale font that is not installed) */
    public static function availableFont(string $name, string $fallback = 'dejavusans'): string
    {
        $file = strtolower(str_replace([' ', '-'], '', $name));
        if ('' !== $file && preg_match('/^[a-z0-9_]+$/', $file) && is_file(K_PATH_FONTS.$file.'.php')) {
            return $file;
        }

        return $fallback;
    }

    public function isRtl(): bool
    {
        return $this->rdmLocale['rtl'];
    }

    public function language(): string
    {
        return $this->rdmLocale['language'];
    }

    public function setFontStyle(string $style, float $size): void
    {
        $this->setFont($this->rdmFontForContent, $style, $size);
    }

    public function setFont($family, $style = '', $size = null, $fontfile = '', $subset = 'default', $out = true)
    {
        $style = (string) $style;
        $f = strtolower((string) $family);
        // FreeSerif Bold Thai font has problem.
        if ('freeserif' === $f) {
            $style = str_replace('B', '', $style);
        }
        // DejaVuSans Italic Arabic and Persian font has problem.
        if ('dejavusans' === $f && 'vi' !== strtolower($this->rdmLocale['language'])) {
            $style = str_replace('I', '', $style);
        }
        // DejaVuSansMono Italic Arabic font has problem
        if ('dejavusansmono' === $f) {
            $style = str_replace('I', '', $style);
        }
        parent::setFont($family, $style, $size, $fontfile, $subset, $out);
    }

    public function rdmCell(float $w, float $h = 0, string $txt = '', int|string $border = 0, int $ln = 0, string $align = '', bool|int $fill = 0, string $link = ''): void
    {
        // RBPDF minimum cell height is the font line height, without the vertical paddings
        $h = max($h, $this->FontSize * $this->cell_height_ratio);
        $this->Cell($w, $h, $txt, $border, $ln, $align, (bool) $fill, $link, 0, true);
    }

    public function rdmMultiCell(float $w, float $h = 0, string $txt = '', int|string $border = 0, string $align = '', bool|int $fill = 0, int $ln = 1): void
    {
        $this->MultiCell($w, $h, $txt, $border, $align, (bool) $fill, $ln);
        // RBPDF keeps the line height of the font (without the cell paddings) for a following Ln()
        $this->lasth = $this->FontSize * $this->cell_height_ratio;
    }

    /**
     * RDMwriteFormattedCell: writes formatted HTML (output of the text formatter).
     *
     * @param list<\App\Entity\Attachment> $attachments attachments used to resolve images
     */
    public function rdmWriteFormattedCell(float $w, float $h, float|string $x, float|string $y, string $txt = '', array $attachments = [], int|string $border = 0, int $ln = 1, bool|int $fill = 0): void
    {
        $css = ' <style>
          table, td {
            border: 2px #ff0000 solid;
          }
          th {  background-color:#EEEEEE; padding: 4px; white-space:nowrap; text-align: center;  font-style: bold;}
          pre {
            background-color: #fafafa;
          }
          </style>';
        // Strip {{toc}} tags
        $txt = preg_replace('#<p>\{\{((<|&lt;)|(>|&gt;))?toc\}\}</p>#i', '', $txt) ?? $txt;
        $txt = $this->rdmImages?->embed($txt, $attachments) ?? PdfImageResolver::stripImages($txt);
        $this->writeHTMLCell($w, $h, $x, $y, $css.$txt, $border, $ln, (bool) $fill);
        $this->lasth = $this->FontSize * $this->cell_height_ratio;
    }

    /**
     * TCPDF reads the files and URLs the HTML names, with file_get_contents or curl (following redirects):
     * <link type="text/css" href>, <img src>, list bullets (<ul type="img|png|w|h|file">), the images of an SVG
     * picture. Redmine's ITCPDF#get_image_filename only ever gives RBPDF attachment files; here the images of
     * formatted text are embedded as data by PdfImageResolver ("@..." sources, that TCPDF copies to temporary
     * files of its own), so nothing else is read: no request to another host, no file of the server.
     */
    protected function getCachedFileContents($file)
    {
        return $this->rdmOwnFile((string) $file) ? parent::getCachedFileContents($file) : false;
    }

    protected function fileExists($file)
    {
        return $this->rdmOwnFile((string) $file) && parent::fileExists($file);
    }

    /** As for an <img> that is not found: an SVG / EPS picture that is not embedded data is left out */
    public function ImageSVG($file, $x = null, $y = null, $w = 0, $h = 0, $link = '', $align = '', $palign = '', $border = 0, $fitonpage = false)
    {
        if (!str_starts_with((string) $file, '@') && !$this->rdmOwnFile((string) $file)) {
            return false;
        }

        return parent::ImageSVG($file, $x, $y, $w, $h, $link, $align, $palign, $border, $fitonpage);
    }

    public function ImageEps($file, $x = null, $y = null, $w = 0, $h = 0, $link = '', $useBoundingBox = true, $align = '', $palign = '', $border = 0, $fitonpage = false, $fixoutvals = false)
    {
        if (!str_starts_with((string) $file, '@') && !$this->rdmOwnFile((string) $file)) {
            return false;
        }

        return parent::ImageEps($file, $x, $y, $w, $h, $link, $useBoundingBox, $align, $palign, $border, $fitonpage, $fixoutvals);
    }

    /** A temporary file of this document ("__tcpdf_<file id>_..." in K_PATH_CACHE, see TCPDF_STATIC::getObjFilename) */
    private function rdmOwnFile(string $file): bool
    {
        if (str_contains($file, '://') || !str_starts_with(basename($file), '__tcpdf_'.$this->file_id.'_')) {
            return false;
        }
        $dir = realpath(\dirname($file));

        return false !== $dir && \in_array($dir, [realpath(K_PATH_CACHE), realpath(sys_get_temp_dir())], true);
    }

    public function Footer()
    {
        $this->setFont($this->rdmFontForFooter, 'I', 8);
        $this->setX(15);
        $this->rdmCell(0, 5, $this->rdmFooterDate, 0, 0, $this->getRTL() ? 'R' : 'L');
        $this->setX(-30);
        $this->rdmCell(0, 5, $this->getAliasNumPage().'/'.$this->getAliasNbPages(), 0, 0, 'C');
    }

    /** Returns the document as a string */
    public function render(): string
    {
        return $this->Output('', 'S');
    }
}
