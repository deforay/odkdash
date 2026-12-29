<?php

declare(strict_types=1);

namespace App\Pdf;

use Application\Service\CommonService;
use LogicException;
use Mpdf\Container\SimpleContainer;
use Mpdf\HTMLParserMode;
use Mpdf\Http\ClientInterface;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use Psr\Http\Message\RequestInterface;

/**
 * Prints a report as a PDF. The report is plain HTML and CSS, and only this
 * class names the PDF library.
 *
 * Every page carries the header text and logo from the settings. If the
 * settings name an uploaded PDF template, its first page prints behind every
 * page instead.
 *
 * The report escapes every stored value with CommonService::escapeHtml(), and
 * adds images with image() only.
 */
final class ReportPdf
{
    private const string CSS = '
        body { font-size: 8.5pt; line-height: 1.35; }
        /* DejaVu joins "fi" into one character, and a search in the PDF then misses the word. */
        body, div, p, table, tr, td, th, b, span { font-feature-settings: "liga" 0, "clig" 0; }
        table { border-collapse: collapse; width: 100%; }
        td, th { vertical-align: top; text-align: left; }
        table.grid td, table.grid th { border: 0.2mm solid #000; padding: 1.4mm 1.6mm; }
        table.grid th { text-align: center; vertical-align: middle; }
        h2 { font-size: 9.5pt; margin: 5mm 0 2mm; page-break-after: avoid; }
        p { margin: 0 0 2mm; }
        table.grid td.center { text-align: center; }
        td.section { background-color: #DDDBDB; font-weight: bold; }
    ';

    /** @param array<string, mixed> $config the global settings */
    public function __construct(private readonly array $config)
    {
    }

    /** The PDF file's bytes. $css adds to the shared style sheet. */
    public function render(string $title, string $body, string $css = ''): string
    {
        $letterhead = $this->letterhead();
        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'default_font' => 'dejavusanscondensed',
            'tempDir' => CommonService::tempFolder('mpdf'),
            'margin_left' => 15,
            'margin_right' => 15,
            'margin_top' => $letterhead === null ? 28 : $this->letterheadMargin(),
            'margin_bottom' => $letterhead === null ? 20 : 45,
            'margin_header' => 5,
            'margin_footer' => 8,
            // A header that needs more room moves the body down.
            'setAutoTopMargin' => 'stretch',
            'autoMarginPadding' => 4,
            // An <annotation> tag can attach a file of this server to the PDF.
            'allowAnnotationFiles' => false,
        ], new SimpleContainer(['httpClient' => self::noWebAccess()]));
        $mpdf->SetTitle($title);
        $mpdf->SetCreator('ODK Dashboard');
        $mpdf->WriteHTML(self::CSS . $css, HTMLParserMode::HEADER_CSS);

        if ($letterhead === null) {
            $mpdf->SetHTMLHeader(self::safe($this->header()));
        } else {
            $mpdf->setSourceFile($letterhead);
            $mpdf->SetPageTemplate($mpdf->importPage(1));
        }
        $mpdf->SetHTMLFooter('<div style="text-align: center; font-size: 7.5pt;">Page {PAGENO}/{nbpg}</div>');
        $body = self::safe($body);
        // mPDF refuses HTML that is longer than this limit, and the list of all audits can be.
        ini_set('pcre.backtrack_limit', (string) max((int) ini_get('pcre.backtrack_limit'), 2 * strlen($body)));
        $mpdf->WriteHTML($body, HTMLParserMode::HTML_BODY);

        return $mpdf->Output('', Destination::STRING_RETURN);
    }

    /**
     * An <img> of a file on this server, or '' if the file is not a JPEG, PNG
     * or GIF image. It names the file, because mPDF refuses a report with a
     * large image inside its HTML.
     */
    public static function image(string $path, string $style): string
    {
        $path = (string) realpath($path);
        $size = is_file($path) ? @getimagesize($path) : false;
        $type = $size === false ? null : $size[2];
        if (!in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF], true)) {
            return '';
        }

        return sprintf('<img src="%s" style="%s">', CommonService::escapeHtml($path), $style);
    }

    private function header(): string
    {
        $file = basename((string) ($this->config['logo'] ?? ''));
        $logo = $file === '' ? '' : self::image(
            UPLOAD_PATH . DIRECTORY_SEPARATOR . 'logo' . DIRECTORY_SEPARATOR . $file,
            'max-width: 30mm; max-height: 16mm;'
        );
        // The settings allow a line break in the header text.
        $text = preg_replace(
            '/&lt;br\s*\/?&gt;/i',
            '<br>',
            CommonService::escapeHtml(ucwords((string) ($this->config['header'] ?? '')))
        );

        return '<div style="border-bottom: 0.3mm solid #000;"><table><tr>'
            . '<td style="width: 32mm; height: 17mm; vertical-align: middle;">' . $logo . '</td>'
            . '<td style="text-align: center; vertical-align: middle; font-size: 11pt; font-weight: bold;">'
            . $text . '</td><td style="width: 32mm;"></td></tr></table></div>';
    }

    /** The path of the uploaded PDF template, or null if there is none. */
    private function letterhead(): ?string
    {
        $file = basename((string) ($this->config['template_file'] ?? ''));
        $path = CommonService::privateUploadFolder('template') . DIRECTORY_SEPARATOR . $file;

        return $file !== '' && is_file($path) ? $path : null;
    }

    private function letterheadMargin(): int
    {
        $margin = (int) ($this->config['template_top_margin'] ?? 0);

        return $margin > 0 ? $margin : 38;
    }

    /**
     * mPDF replaces {PAGENO}, {nb} and {DATE ...} anywhere on the page. An
     * invisible character after each brace keeps a stored value as it was
     * typed. mPDF also loads an image from any web address, so only a file on
     * this server gets through.
     */
    private static function safe(string $html): string
    {
        // A crafted SVG can use up the memory.
        if (preg_match('/<svg\b|<img\b(?! src="\/[^\/])/i', $html) === 1) {
            throw new LogicException('Add images to a report with ReportPdf::image().');
        }

        // A brace inside a tag stays as it is, because it can be part of a file name.
        return (string) preg_replace('/\{(?![^<>]*>)/', "{\u{2060}", $html);
    }

    /** Stands in for mPDF's web client, so that no address in the HTML or CSS makes the server send a request. */
    private static function noWebAccess(): ClientInterface
    {
        return new class () implements ClientInterface {
            #[\Override]
            public function sendRequest(RequestInterface $request): never
            {
                throw new LogicException('A report does not load anything from the web.');
            }
        };
    }
}
