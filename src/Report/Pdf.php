<?php declare(strict_types=1);

namespace Shopproof\Compliance\Report;

/**
 * A small PDF writer for text reports: A4 pages, Noto Sans (regular and bold) and Courier, filled
 * boxes, tables and links. Used by the free withdrawal report (decision 0059). A copy of Shopproof
 * Pro's writer (Shopproof\Pro\Proof\Pdf) without images, so the free plugin needs no PDF library
 * and Pro keeps working next to older free versions; the layout is the proof pack layout in
 * decision 0013, the same as the WooCommerce (Shopproof_Pdf) and Shopify writers. Text is drawn in
 * Noto Sans, shipped in Resources/fonts (cut down to Latin, Greek and Cyrillic, packages/pdf-fonts),
 * so names in Polish, Romanian, Greek or Bulgarian print as written; without those files it falls
 * back to Helvetica in Windows-1252 (Windows-1250 for Polish). Hashes and links stay in Courier.
 *
 * @phpstan-type Image array{width: int, height: int, dict: string, data: string, smask: string}
 * @phpstan-type Cells array{lines: array<int, list<string>>, mono: array<int, bool>, size: float, height: float}
 */
final class Pdf
{
    public const WIDTH = 595.28;
    public const HEIGHT = 841.89;
    public const MARGIN = 50.0;

    /** Lowest baseline for content; the footer sits below it. */
    public const BOTTOM = 72.0;

    /** Colours from the shopproof.app palette (the rule alert email uses the same). */
    public const INK = '0e1530';
    public const MUTED = '4a5372';
    public const LINE = 'd9deea';
    public const SOFT = 'f5f7fb';
    public const HEAD = 'eef1f8';
    public const ACCENT = '2340c8';
    public const OK_INK = '0b7350';
    public const OK_FILL = 'e3f4ec';
    public const BAD_INK = 'b42318';
    public const BAD_FILL = 'fdeceb';

    /** Font sizes and padding of tables. */
    private const CELL_PAD = 4.0;
    private const CELL_SIZE = 8.0;
    private const MONO_SIZE = 7.2;
    private const HEAD_SIZE = 7.2;

    /** Helvetica and Helvetica-Bold glyph widths (1/1000 em) for Windows-1252 bytes 32 to 255, from Adobe's font metrics. */
    private const HELVETICA = [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584, 0, 556, 278, 222, 556, 333, 1000, 556, 556, 333, 1000, 667, 333, 1000, 278, 611, 278, 278, 222, 222, 333, 333, 350, 556, 1000, 333, 1000, 500, 333, 944, 278, 500, 500, 278, 333, 556, 556, 556, 556, 260, 556, 333, 737, 370, 556, 584, 333, 737, 333, 400, 584, 333, 333, 333, 556, 537, 278, 333, 333, 365, 556, 834, 834, 834, 611, 667, 667, 667, 667, 667, 667, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278, 722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611, 556, 556, 556, 556, 556, 556, 889, 500, 556, 556, 556, 556, 278, 278, 278, 278, 556, 556, 556, 556, 556, 556, 556, 584, 611, 556, 556, 556, 556, 500, 556, 500];
    private const HELVETICA_BOLD = [278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611, 975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556, 333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584, 0, 556, 278, 278, 556, 500, 1000, 556, 556, 333, 1000, 667, 333, 1000, 278, 611, 278, 278, 278, 278, 500, 500, 350, 556, 1000, 333, 1000, 556, 333, 944, 278, 500, 556, 278, 333, 556, 556, 556, 556, 280, 556, 333, 737, 370, 556, 584, 333, 737, 333, 400, 584, 333, 333, 333, 611, 556, 278, 333, 333, 365, 556, 834, 834, 834, 611, 722, 722, 722, 722, 722, 722, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278, 722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611, 556, 556, 556, 556, 556, 556, 889, 556, 556, 556, 556, 556, 278, 278, 278, 278, 611, 611, 611, 611, 611, 611, 611, 584, 611, 611, 611, 611, 611, 556, 611, 556];

    /**
     * Windows-1250 (Central European, for Polish) bytes 128 to 255 as Unicode code points (0 where
     * the byte is unused), and the glyph names a PDF reader needs to draw them with the standard
     * fonts. Used instead of Windows-1252 when a document holds letters only Windows-1250 has.
     */
    private const CP1250 = [8364, 0, 8218, 0, 8222, 8230, 8224, 8225, 0, 8240, 352, 8249, 346, 356, 381, 377, 0, 8216, 8217, 8220, 8221, 8226, 8211, 8212, 0, 8482, 353, 8250, 347, 357, 382, 378, 160, 711, 728, 321, 164, 260, 166, 167, 168, 169, 350, 171, 172, 173, 174, 379, 176, 177, 731, 322, 180, 181, 182, 183, 184, 261, 351, 187, 317, 733, 318, 380, 340, 193, 194, 258, 196, 313, 262, 199, 268, 201, 280, 203, 282, 205, 206, 270, 272, 323, 327, 211, 212, 336, 214, 215, 344, 366, 218, 368, 220, 221, 354, 223, 341, 225, 226, 259, 228, 314, 263, 231, 269, 233, 281, 235, 283, 237, 238, 271, 273, 324, 328, 243, 244, 337, 246, 247, 345, 367, 250, 369, 252, 253, 355, 729];
    private const CP1250_GLYPHS = ['Euro', '.notdef', 'quotesinglbase', '.notdef', 'quotedblbase', 'ellipsis', 'dagger', 'daggerdbl', '.notdef', 'perthousand', 'Scaron', 'guilsinglleft', 'Sacute', 'Tcaron', 'Zcaron', 'Zacute', '.notdef', 'quoteleft', 'quoteright', 'quotedblleft', 'quotedblright', 'bullet', 'endash', 'emdash', '.notdef', 'trademark', 'scaron', 'guilsinglright', 'sacute', 'tcaron', 'zcaron', 'zacute', 'space', 'caron', 'breve', 'Lslash', 'currency', 'Aogonek', 'brokenbar', 'section', 'dieresis', 'copyright', 'Scedilla', 'guillemotleft', 'logicalnot', 'hyphen', 'registered', 'Zdotaccent', 'degree', 'plusminus', 'ogonek', 'lslash', 'acute', 'mu', 'paragraph', 'periodcentered', 'cedilla', 'aogonek', 'scedilla', 'guillemotright', 'Lcaron', 'hungarumlaut', 'lcaron', 'zdotaccent', 'Racute', 'Aacute', 'Acircumflex', 'Abreve', 'Adieresis', 'Lacute', 'Cacute', 'Ccedilla', 'Ccaron', 'Eacute', 'Eogonek', 'Edieresis', 'Ecaron', 'Iacute', 'Icircumflex', 'Dcaron', 'Dcroat', 'Nacute', 'Ncaron', 'Oacute', 'Ocircumflex', 'Ohungarumlaut', 'Odieresis', 'multiply', 'Rcaron', 'Uring', 'Uacute', 'Uhungarumlaut', 'Udieresis', 'Yacute', 'Tcommaaccent', 'germandbls', 'racute', 'aacute', 'acircumflex', 'abreve', 'adieresis', 'lacute', 'cacute', 'ccedilla', 'ccaron', 'eacute', 'eogonek', 'edieresis', 'ecaron', 'iacute', 'icircumflex', 'dcaron', 'dcroat', 'nacute', 'ncaron', 'oacute', 'ocircumflex', 'ohungarumlaut', 'odieresis', 'divide', 'rcaron', 'uring', 'uacute', 'uhungarumlaut', 'udieresis', 'yacute', 'tcommaaccent', 'dotaccent'];

    /** Helvetica and Helvetica-Bold widths of the letters Windows-1250 adds, by code point. */
    private const CP1250_WIDTHS = [
        258 => [667, 722],
        259 => [556, 556],
        260 => [667, 722],
        261 => [556, 556],
        262 => [722, 722],
        263 => [500, 556],
        268 => [722, 722],
        269 => [500, 556],
        270 => [722, 722],
        271 => [643, 743],
        272 => [722, 722],
        273 => [556, 611],
        280 => [667, 667],
        281 => [556, 556],
        282 => [667, 667],
        283 => [556, 556],
        313 => [556, 611],
        314 => [222, 278],
        317 => [556, 611],
        318 => [299, 400],
        321 => [556, 611],
        322 => [222, 278],
        323 => [722, 722],
        324 => [556, 611],
        327 => [722, 722],
        328 => [556, 611],
        336 => [778, 778],
        337 => [556, 611],
        340 => [722, 722],
        341 => [333, 389],
        344 => [722, 722],
        345 => [333, 389],
        346 => [667, 667],
        347 => [500, 556],
        350 => [667, 667],
        351 => [500, 556],
        354 => [611, 611],
        355 => [278, 333],
        356 => [611, 611],
        357 => [317, 389],
        366 => [722, 722],
        367 => [556, 611],
        368 => [722, 722],
        369 => [556, 611],
        377 => [611, 611],
        378 => [500, 500],
        379 => [611, 611],
        380 => [500, 500],
        711 => [333, 333],
        728 => [333, 333],
        729 => [333, 333],
        731 => [333, 333],
        733 => [333, 333],
    ];

    /** @var list<string> */
    private array $pages = [];

    /** @var array<int, list<array{0: float, 1: float, 2: float, 3: float, 4: string}>> links per page: x1, y1, x2, y2 and the address */
    private array $links = [];

    private float $y = 0.0;

    /** @var list<string> every text drawn, by number; page streams hold the number until output() picks the character set */
    private array $texts = [];

    /** @var list<string> the font resource of each text, by number (F1 regular, F2 bold, F3 Courier) */
    private array $textFonts = [];

    /** @var array<string, array<int, int>> glyphs drawn in Noto Sans, by font resource: glyph number to the code point it shows */
    private array $glyphs = ['F1' => [], 'F2' => []];

    /** @var array<string, int> widths already looked up, by face and character */
    private static array $widths = [];

    private string $accent;

    /**
     * Always empty in the free writer; kept so output() matches Pro.
     *
     * @var list<Image>
     */
    private array $images = [];

    /**
     * @param string $accent accent colour as six hex digits (agency packs use the ink colour)
     */
    public function __construct(private readonly string $title, private readonly string $footer = '', string $accent = self::ACCENT)
    {
        $this->accent = preg_match('/^[0-9a-f]{6}$/', $accent) === 1 ? $accent : self::ACCENT;
        $this->addPage();
    }

    public function addPage(): void
    {
        $this->pages[] = '';
        $this->links[] = [];
        $this->y = self::HEIGHT - self::MARGIN;
    }

    public function pageCount(): int
    {
        return \count($this->pages);
    }

    private function need(float $height): void
    {
        if ($this->y - $height < self::BOTTOM) {
            $this->addPage();
        }
    }

    private function write(string $content): void
    {
        $last = array_pop($this->pages) ?? '';
        $this->pages[] = $last . $content;
    }

    /**
     * Start a new page unless the given space is left, to keep a heading with the box under it.
     */
    public function keep(float $height): void
    {
        $this->need($height);
    }

    public function space(float $height): void
    {
        $this->y -= $height;
        if ($this->y < self::BOTTOM) {
            $this->addPage();
        }
    }

    public function paragraph(string $text, float $size = 10.0, bool $bold = false, float $indent = 0.0, string $color = self::INK): void
    {
        $width = self::WIDTH - 2 * self::MARGIN - $indent;
        foreach (self::wrap($text, $size, $width, $bold) as $line) {
            $this->need($size * 1.4);
            $this->y -= $size * 1.4;
            $this->putText(self::MARGIN + $indent, $this->y + $size * 0.3, $size, $line, $bold ? 'F2' : 'F1', $color);
        }
    }

    /** The document title, large and bold. */
    public function title(string $text): void
    {
        $this->paragraph($text, 22.0, true);
        $this->space(4);
    }

    /** A section heading: a short bar in the accent colour, then the text. */
    public function heading(string $text): void
    {
        $size = 13.0;
        $lines = self::wrap($text, $size, self::WIDTH - 2 * self::MARGIN - 12, true);
        // Keep a heading with at least a few lines of what follows.
        $this->need(18 + \count($lines) * $size * 1.3 + 100);
        $this->y -= 18;
        $top = $this->y;
        foreach ($lines as $line) {
            $this->y -= $size * 1.3;
            $this->putText(self::MARGIN + 12, $this->y + $size * 0.25, $size, $line, 'F2', self::INK);
        }
        $this->fill(self::MARGIN, $this->y + 1, 4, $top - $this->y - 2, $this->accent);
        $this->y -= 8;
    }

    /**
     * Labels and values in a shaded box, one pair per line.
     *
     * @param list<array{0: string, 1: string}> $pairs label and value
     */
    public function facts(array $pairs): void
    {
        $pad = 12.0;
        $label = 96.0;
        $width = self::WIDTH - 2 * self::MARGIN - 2 * $pad - $label;
        $size = 10.0;
        $rows = [];
        $tall = 2 * $pad - 6;
        foreach ($pairs as [$name, $value]) {
            $lines = self::wrap($value, $size, $width, true);
            $rows[] = [$name, $lines];
            $tall += \count($lines) * $size * 1.35 + 6;
        }
        $this->need($tall);
        $top = $this->y;
        $this->box(self::MARGIN, $top - $tall, self::WIDTH - 2 * self::MARGIN, $tall, self::SOFT, self::LINE);
        $y = $top - $pad;
        foreach ($rows as [$name, $lines]) {
            $this->putText(self::MARGIN + $pad, $y - $size + 0.5, 8.0, self::fit($name, 8.0, $label - 8), 'F1', self::MUTED);
            foreach ($lines as $line) {
                $this->putText(self::MARGIN + $pad + $label, $y - $size, $size, $line, 'F2', self::INK);
                $y -= $size * 1.35;
            }
            $y -= 6;
        }
        $this->y = $top - $tall;
    }

    /** A coloured banner for a result: green when it is good, red when it is not. */
    public function status(string $text, bool $ok): void
    {
        $size = 10.0;
        $pad = 10.0;
        $lines = self::wrap($text, $size, self::WIDTH - 2 * self::MARGIN - 2 * $pad - 6, true);
        $tall = \count($lines) * $size * 1.4 + 2 * $pad - 4;
        $this->need($tall);
        $top = $this->y;
        $ink = $ok ? self::OK_INK : self::BAD_INK;
        $this->fill(self::MARGIN, $top - $tall, self::WIDTH - 2 * self::MARGIN, $tall, $ok ? self::OK_FILL : self::BAD_FILL);
        $this->fill(self::MARGIN, $top - $tall, 4, $tall, $ink);
        $y = $top - $pad;
        foreach ($lines as $line) {
            $this->putText(self::MARGIN + $pad + 6, $y - $size + 0.5, $size, $line, 'F2', $ink);
            $y -= $size * 1.4;
        }
        $this->y = $top - $tall;
    }

    /**
     * Numbers in a row of boxes, each with a label under it.
     *
     * @param list<array{0: string, 1: string}> $tiles number and label
     */
    public function tiles(array $tiles): void
    {
        if ($tiles === []) {
            return;
        }
        $gap = 10.0;
        $pad = 10.0;
        $count = \count($tiles);
        $width = (self::WIDTH - 2 * self::MARGIN - $gap * ($count - 1)) / $count;
        $labels = [];
        $most = 1;
        foreach ($tiles as $i => $tile) {
            $labels[$i] = self::wrap($tile[1], 8.0, $width - 2 * $pad);
            $most = max($most, \count($labels[$i]));
        }
        $tall = $pad + 22 + 4 + $most * 8.0 * 1.3 + $pad - 2;
        $this->need($tall);
        $top = $this->y;
        foreach ($tiles as $i => $tile) {
            $x = self::MARGIN + $i * ($width + $gap);
            $this->box($x, $top - $tall, $width, $tall, 'ffffff', self::LINE);
            $this->putText($x + $pad, $top - $pad - 18, 20.0, $tile[0], 'F2', $this->accent);
            $y = $top - $pad - 22 - 4;
            foreach ($labels[$i] as $line) {
                $this->putText($x + $pad, $y - 8.0, 8.0, $line, 'F1', self::MUTED);
                $y -= 8.0 * 1.3;
            }
        }
        $this->y = $top - $tall;
    }

    /**
     * A table with a shaded header row that repeats on each new page. Every cell wraps, so no
     * value is ever cut. Mono columns use Courier (hashes line up and are easy to compare).
     *
     * @param list<string> $headers column names
     * @param list<list<string>> $rows cell texts
     * @param list<float> $widths column widths in points; the last column takes what is left
     * @param list<int> $mono columns in Courier
     * @param list<string> $links per row, an address shown under the row
     * @param string $empty text when there are no rows
     */
    public function table(array $headers, array $rows, array $widths, array $mono = [], array $links = [], string $empty = ''): void
    {
        $full = self::WIDTH - 2 * self::MARGIN;
        $count = \count($headers);
        $cols = [];
        $used = 0.0;
        for ($i = 0; $i < $count - 1; ++$i) {
            $cols[$i] = $widths[$i] ?? 60.0;
            $used += $cols[$i];
        }
        $cols[$count - 1] = $full - $used;

        $head = $this->cells($headers, $cols, [], self::HEAD_SIZE, true);
        // The header and at least one row stay together.
        $this->need($head['height'] + 24);
        $this->drawCells($head, $cols, self::HEAD, self::MUTED, true);
        if ($rows === []) {
            $this->drawCells($this->cells([$empty], [$full], [], self::CELL_SIZE), [$full], 'ffffff', self::MUTED, false);

            return;
        }
        foreach ($rows as $n => $row) {
            $cells = $this->cells($row, $cols, $mono, self::CELL_SIZE);
            $link = $links[$n] ?? '';
            $under = $link !== '' ? self::wrap($link, 6.8, $full - 2 * self::CELL_PAD, false, true) : [];
            $tall = $cells['height'] + \count($under) * 6.8 * 1.3;
            if ($this->y - $tall < self::BOTTOM) {
                $this->addPage();
                $this->drawCells($head, $cols, self::HEAD, self::MUTED, true);
            }
            $fill = $n % 2 === 1 ? 'f8f9fc' : 'ffffff';
            $top = $this->y;
            if ($under !== []) {
                $this->fill(self::MARGIN, $top - $tall, $full, $tall - 0.5, $fill);
            }
            $this->drawCells($cells, $cols, $fill, self::INK, false, $under !== []);
            if ($under !== []) {
                $y = $this->y + 2;
                foreach ($under as $line) {
                    $this->putText(self::MARGIN + self::CELL_PAD, $y - 6.8, 6.8, $line, 'F3', self::ACCENT);
                    $y -= 6.8 * 1.3;
                }
                if (preg_match('#^https://#', $link) === 1) {
                    $this->links[\count($this->links) - 1][] = [self::MARGIN, $y + 2, self::MARGIN + $full, $this->y + 2, $link];
                }
                $this->y = $top - $tall;
                $this->strokeLine(self::MARGIN, $this->y, self::MARGIN + $full, $this->y, self::LINE);
            }
        }
    }

    /**
     * Wrap the cells of one table row.
     *
     * @param list<string> $cells
     * @param array<int, float> $widths
     * @param list<int> $mono
     *
     * @return Cells
     */
    private function cells(array $cells, array $widths, array $mono, float $size, bool $bold = false): array
    {
        $lines = [];
        $fonts = [];
        $most = 1;
        foreach ($cells as $i => $cell) {
            $isMono = \in_array($i, $mono, true);
            $fonts[$i] = $isMono;
            $lines[$i] = self::wrap($cell, $isMono ? self::MONO_SIZE : $size, ($widths[$i] ?? 60.0) - 2 * self::CELL_PAD, $bold && !$isMono, $isMono);
            $most = max($most, \count($lines[$i]));
        }

        return ['lines' => $lines, 'mono' => $fonts, 'size' => $size, 'height' => $most * $size * 1.35 + 2 * self::CELL_PAD - 2];
    }

    /**
     * Draw a wrapped row at the current position and move below it.
     *
     * @param Cells $row
     * @param array<int, float> $widths
     * @param bool $noLine leave out the line under the row (the caller draws it)
     */
    private function drawCells(array $row, array $widths, string $fill, string $color, bool $bold, bool $noLine = false): void
    {
        $full = self::WIDTH - 2 * self::MARGIN;
        $top = $this->y;
        // Stop just under the line above, so a shaded row never covers it.
        $this->fill(self::MARGIN, $top - $row['height'], $full, $row['height'] - 0.5, $fill);
        $x = self::MARGIN;
        foreach ($row['lines'] as $i => $lines) {
            $isMono = $row['mono'][$i] ?? false;
            $size = $isMono ? self::MONO_SIZE : $row['size'];
            $font = $isMono ? 'F3' : ($bold ? 'F2' : 'F1');
            $y = $top - self::CELL_PAD + 1;
            foreach ($lines as $line) {
                $this->putText($x + self::CELL_PAD, $y - $row['size'], $size, $line, $font, $color);
                $y -= $row['size'] * 1.35;
            }
            $x += $widths[$i] ?? 0.0;
        }
        $this->y = $top - $row['height'];
        if (!$noLine) {
            $this->strokeLine(self::MARGIN, $this->y, self::MARGIN + $full, $this->y, self::LINE);
        }
    }

    /**
     * Numbered steps in a shaded box. A leading "1. " becomes the step number.
     *
     * @param list<string> $steps
     */
    public function steps(array $steps): void
    {
        $size = 9.0;
        $pad = 12.0;
        $hang = 18.0;
        $width = self::WIDTH - 2 * self::MARGIN - 2 * $pad - $hang;
        $items = [];
        $tall = 2 * $pad - 6;
        foreach ($steps as $i => $step) {
            $number = (string) ($i + 1);
            if (preg_match('/^(\d+)\.\s+(.*)$/s', $step, $m) === 1) {
                $number = $m[1];
                $step = $m[2];
            }
            $lines = self::wrap($step, $size, $width);
            $items[] = [$number, $lines];
            $tall += \count($lines) * $size * 1.4 + 6;
        }
        $this->need($tall);
        $top = $this->y;
        $this->box(self::MARGIN, $top - $tall, self::WIDTH - 2 * self::MARGIN, $tall, self::SOFT, self::LINE);
        $y = $top - $pad;
        foreach ($items as [$number, $lines]) {
            $this->putText(self::MARGIN + $pad, $y - $size + 0.5, $size, $number . '.', 'F2', $this->accent);
            foreach ($lines as $line) {
                $this->putText(self::MARGIN + $pad + $hang, $y - $size + 0.5, $size, $line, 'F1', self::INK);
                $y -= $size * 1.4;
            }
            $y -= 6;
        }
        $this->y = $top - $tall;
    }

    /** A boxed note with a bar on the left, for the not-legal-advice statement. */
    public function note(string $text): void
    {
        $size = 9.0;
        $pad = 10.0;
        $lines = self::wrap($text, $size, self::WIDTH - 2 * self::MARGIN - 2 * $pad - 6, true);
        $tall = \count($lines) * $size * 1.4 + 2 * $pad - 4;
        $this->need($tall);
        $top = $this->y;
        $this->box(self::MARGIN, $top - $tall, self::WIDTH - 2 * self::MARGIN, $tall, 'ffffff', self::LINE);
        $this->fill(self::MARGIN, $top - $tall, 4, $tall, self::MUTED);
        $y = $top - $pad;
        foreach ($lines as $line) {
            $this->putText(self::MARGIN + $pad + 6, $y - $size + 0.5, $size, $line, 'F2', self::INK);
            $y -= $size * 1.4;
        }
        $this->y = $top - $tall;
    }

    private function fill(float $x, float $y, float $w, float $h, string $color): void
    {
        $this->write(\sprintf("%s rg %.2F %.2F %.2F %.2F re f\n", self::rgb($color), $x, $y, $w, $h));
    }

    private function box(float $x, float $y, float $w, float $h, string $color, string $border): void
    {
        $this->write(\sprintf("%s rg %s RG 0.75 w %.2F %.2F %.2F %.2F re B\n", self::rgb($color), self::rgb($border), $x, $y, $w, $h));
    }

    private function strokeLine(float $x1, float $y1, float $x2, float $y2, string $color): void
    {
        $this->write(\sprintf("%s RG 0.5 w %.2F %.2F m %.2F %.2F l S\n", self::rgb($color), $x1, $y1, $x2, $y2));
    }

    /**
     * @param string $font F1 Helvetica, F2 Helvetica-Bold, F3 Courier
     */
    private function putText(float $x, float $y, float $size, string $text, string $font, string $color): void
    {
        $this->write($this->textOp($x, $y, $size, $text, $font, $color));
    }

    private function textOp(float $x, float $y, float $size, string $text, string $font, string $color): string
    {
        $this->texts[] = $text;
        $this->textFonts[] = $font;

        return \sprintf("%s rg BT /%s %.2F Tf %.2F %.2F Td \x01%d\x02 Tj ET\n", self::rgb($color), $font, $size, $x, $y, \count($this->texts) - 1);
    }

    /** Six hex digits as PDF colour numbers. */
    private static function rgb(string $hex): string
    {
        $parts = [];
        foreach (str_split($hex, 2) as $pair) {
            $part = rtrim(rtrim(\sprintf('%.3F', hexdec($pair) / 255), '0'), '.');
            $parts[] = $part === '' ? '0' : $part;
        }

        return implode(' ', $parts);
    }

    /**
     * Text as Windows-1252 (or Windows-1250) bytes, escaped for a PDF string.
     *
     * @param string $charset cp1252 or cp1250
     */
    public static function escape(string $text, string $charset = 'cp1252'): string
    {
        $bytes = $charset === 'cp1250' ? self::toCp1250($text) : self::toCp1252($text);

        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $bytes);
    }

    /**
     * Latin letters with marks (U+0100 to U+024F) and the base letters they fold to, so a name such
     * as "Ștefan" or "Łukasz" stays readable where the character set lacks the letter.
     */
    private const FOLD_FROM = 'ĀāĂăĄąĆćĈĉĊċČčĎďĒēĔĕĖėĘęĚěĜĝĞğĠġĢģĤĥĨĩĪīĬĭĮįİĴĵĶķĹĺĻļĽľŃńŅņŇňŌōŎŏŐőŔŕŖŗŘřŚśŜŝŞşŠšŢţŤťŨũŪūŬŭŮůŰűŲųŴŵŶŷŸŹźŻżŽžƠơƯưǍǎǏǐǑǒǓǔǕǖǗǘǙǚǛǜǞǟǠǡǦǧǨǩǪǫǬǭǰǴǵǸǹǺǻȀȁȂȃȄȅȆȇȈȉȊȋȌȍȎȏȐȑȒȓȔȕȖȗȘșȚțȞȟȦȧȨȩȪȫȬȭȮȯȰȱȲȳŁłĐđĦħıĿŀŦŧŊŋĲĳĸſŒœ';

    /** The base letters for FOLD_FROM, in the same order, separated by "|". */
    private const FOLD_TO = 'A|a|A|a|A|a|C|c|C|c|C|c|C|c|D|d|E|e|E|e|E|e|E|e|E|e|G|g|G|g|G|g|G|g|H|h|I|i|I|i|I|i|I|i|I|J|j|K|k|L|l|L|l|L|l|N|n|N|n|N|n|O|o|O|o|O|o|R|r|R|r|R|r|S|s|S|s|S|s|S|s|T|t|T|t|U|u|U|u|U|u|U|u|U|u|U|u|W|w|Y|y|Y|Z|z|Z|z|Z|z|O|o|U|u|A|a|I|i|O|o|U|u|U|u|U|u|U|u|U|u|A|a|A|a|G|g|K|k|O|o|O|o|j|G|g|N|n|A|a|A|a|A|a|E|e|E|e|I|i|I|i|O|o|O|o|R|r|R|r|U|u|U|u|S|s|T|t|H|h|A|a|E|e|O|o|O|o|O|o|O|o|Y|y|L|l|D|d|H|h|i|L|l|T|t|N|n|IJ|ij|k|s|OE|oe';

    /**
     * One character as plain letters when it is a Latin letter with a mark, else "?".
     */
    public static function fold(string $c): string
    {
        /** @var array<string, string>|null $map */
        static $map = null;
        $map ??= array_combine(mb_str_split(self::FOLD_FROM), explode('|', self::FOLD_TO));

        return $map[$c] ?? '?';
    }

    /**
     * UTF-8 to Windows-1252; Latin letters it lacks lose their marks, other characters become "?".
     */
    public static function toCp1252(string $text, bool $fold = true): string
    {
        $text = !$fold ? $text : (string) preg_replace_callback(
            '/[\x{0100}-\x{024F}]/u',
            static fn (array $m): string => \in_array($m[0], ['Œ', 'œ', 'Š', 'š', 'Ž', 'ž', 'Ÿ', 'ƒ'], true) ? $m[0] : self::fold($m[0]),
            $text
        );
        $prev = mb_substitute_character();
        mb_substitute_character(0x3F);
        $out = mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
        mb_substitute_character($prev);

        return $out;
    }

    /**
     * UTF-8 to Windows-1250; Latin letters it lacks lose their marks, other characters become "?".
     */
    public static function toCp1250(string $text, bool $fold = true): string
    {
        $bytes = array_flip(array_filter(self::CP1250));
        $out = '';
        foreach (mb_str_split($text) as $c) {
            $code = mb_ord($c);
            if ($code < 128) {
                $out .= $c;
            } else {
                $out .= isset($bytes[$code]) ? \chr(128 + $bytes[$code]) : ($fold ? self::fold($c) : '?');
            }
        }

        return $out;
    }

    /**
     * The character set that loses the fewest characters: Windows-1252 (Western European) unless
     * Windows-1250 (Central European, Polish) holds more of the text.
     *
     * @param list<string> $texts
     *
     * @return 'cp1252'|'cp1250'
     */
    public static function charset(array $texts): string
    {
        $all = implode(' ', $texts);
        $asked = substr_count($all, '?');
        $western = substr_count(self::toCp1252($all, false), '?') - $asked;
        if ($western === 0) {
            return 'cp1252';
        }

        return substr_count(self::toCp1250($all, false), '?') - $asked < $western ? 'cp1250' : 'cp1252';
    }

    /** Width of one character in 1/1000 em. */
    private static function charWidth(string $c, bool $bold): int
    {
        $key = ($bold ? 'b' : 'r') . $c;
        if (!isset(self::$widths[$key])) {
            $noto = self::noto();
            if ($noto !== null) {
                return self::$widths[$key] = (int) $noto['widths'][$bold ? 'bold' : 'regular'][self::glyph($c, $noto)];
            }
            $code = mb_ord($c);
            if (isset(self::CP1250_WIDTHS[$code])) {
                $width = self::CP1250_WIDTHS[$code][$bold ? 1 : 0];
            } else {
                $table = $bold ? self::HELVETICA_BOLD : self::HELVETICA;
                $byte = \ord(self::toCp1252($c) . '?');
                $width = $byte >= 32 ? $table[$byte - 32] : 0;
            }
            self::$widths[$key] = $width;
        }

        return self::$widths[$key];
    }

    /**
     * Width of text in points, from Noto Sans's metrics (Helvetica's without the font files; Courier
     * is 600 units for every glyph).
     */
    public static function textWidth(string $text, float $size, bool $bold = false, bool $mono = false): float
    {
        $chars = mb_str_split($text);
        if ($mono) {
            return \count($chars) * 600 * $size / 1000;
        }
        $units = 0;
        foreach ($chars as $c) {
            $units += self::charWidth($c, $bold);
        }

        return $units * $size / 1000;
    }

    /** Text cut to a width, for labels that must stay on one line. */
    private static function fit(string $text, float $size, float $width): string
    {
        $lines = self::wrap($text, $size, $width);

        return \count($lines) > 1 ? rtrim($lines[0]) . '...' : $lines[0];
    }

    /**
     * Break text into lines that fit a width. Words longer than a line are cut; a hash in Courier
     * is cut into equal parts, so it splits in the middle.
     *
     * @return list<string>
     */
    public static function wrap(string $text, float $size, float $width, bool $bold = false, bool $mono = false): array
    {
        $lines = [];
        $line = '';
        $words = preg_split('/\s+/u', trim($text));
        foreach (\is_array($words) ? $words : [] as $word) {
            if (self::textWidth($word, $size, $bold, $mono) > $width && mb_strlen($word) > 1) {
                if ($line !== '') {
                    $lines[] = $line;
                    $line = '';
                }
                $parts = self::cutWord($word, $size, $width, $bold, $mono);
                $word = (string) array_pop($parts);
                array_push($lines, ...$parts);
            }
            $try = $line === '' ? $word : $line . ' ' . $word;
            if ($line !== '' && self::textWidth($try, $size, $bold, $mono) > $width) {
                $lines[] = $line;
                $line = $word;
            } else {
                $line = $try;
            }
        }
        if ($line !== '' || $lines === []) {
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * Cut one long word into pieces that fit.
     *
     * @return list<string>
     */
    private static function cutWord(string $word, float $size, float $width, bool $bold, bool $mono): array
    {
        $len = mb_strlen($word);
        $out = [];
        if ($mono && preg_match('/^[0-9a-f]+$/i', $word) === 1) {
            $per = max(1, (int) floor($width / (0.6 * $size)));
            $chunk = (int) ceil($len / (int) ceil($len / $per));
            for ($i = 0; $i < $len; $i += $chunk) {
                $out[] = mb_substr($word, $i, $chunk);
            }

            return $out;
        }
        while ($word !== '') {
            $cut = 1;
            while ($cut < mb_strlen($word) && self::textWidth(mb_substr($word, 0, $cut + 1), $size, $bold, $mono) <= $width) {
                ++$cut;
            }
            // Prefer to break after a hyphen, as in "Bestell-E-Mail" (not in addresses).
            $hyphen = $mono ? false : mb_strrpos(mb_substr($word, 0, $cut), '-');
            if ($cut < mb_strlen($word) && $hyphen !== false && $hyphen > 0) {
                $cut = $hyphen + 1;
            }
            $out[] = mb_substr($word, 0, $cut);
            $word = mb_substr($word, $cut);
        }

        return $out;
    }

    /** The band, running header and footer of one page. */
    private function decoration(int $i, int $count): string
    {
        $ops = \sprintf("%s rg 0 %.2F %.2F 6 re f\n", self::rgb($this->accent), self::HEIGHT - 6, self::WIDTH);
        $size = 7.5;
        if ($i > 0) {
            $ops .= $this->textOp(self::MARGIN, self::HEIGHT - 30, $size, self::fit($this->title, $size, self::WIDTH - 2 * self::MARGIN), 'F1', self::MUTED);
        }
        $ops .= \sprintf("%s RG 0.5 w %.2F 48 m %.2F 48 l S\n", self::rgb(self::LINE), self::MARGIN, self::WIDTH - self::MARGIN);
        $number = \sprintf('%d / %d', $i + 1, $count);
        $right = self::WIDTH - self::MARGIN - self::textWidth($number, $size);
        $ops .= $this->textOp($right, 36, $size, $number, 'F1', self::MUTED);
        $y = 36.0;
        foreach (self::wrap($this->footer, $size, $right - self::MARGIN - 12) as $line) {
            if ($line !== '') {
                $ops .= $this->textOp(self::MARGIN, $y, $size, $line, 'F1', self::MUTED);
            }
            $y -= $size * 1.3;
        }

        return $ops;
    }

    /**
     * The Noto Sans metrics shipped in Resources/fonts (glyph numbers by code point, widths by
     * glyph), or null when the font files are missing, so the writer falls back to Helvetica.
     *
     * @return array{ascent: int, descent: int, capHeight: int, bbox: array<string, list<int>>, cmap: array<int|string, int>, widths: array<string, list<int>>, dir: string}|null
     */
    public static function noto(): ?array
    {
        /** @var array<string, mixed>|false|null $metrics loaded once: false before the first look */
        static $metrics = false;
        if ($metrics === false) {
            $metrics = null;
            $dir = \dirname(__DIR__) . '/Resources/fonts/';
            $file = $dir . 'noto-sans-metrics.json';
            if (is_readable($file) && is_readable($dir . 'NotoSans-Regular.ttf') && is_readable($dir . 'NotoSans-Bold.ttf')) {
                $data = json_decode((string) file_get_contents($file), true);
                $cmap = \is_array($data) ? ($data['cmap'] ?? null) : null;
                $widths = \is_array($data) ? ($data['widths'] ?? null) : null;
                if (\is_array($data) && \is_array($cmap) && isset($cmap[63]) && \is_array($widths) && isset($widths['regular'], $widths['bold'])) {
                    $data['dir'] = $dir;
                    $metrics = $data;
                }
            }
        }

        /** @var array{ascent: int, descent: int, capHeight: int, bbox: array<string, list<int>>, cmap: array<int|string, int>, widths: array<string, list<int>>, dir: string}|null $metrics */
        return $metrics;
    }

    /**
     * The Noto Sans glyph number of one character: spaces and line breaks draw as a space, a letter
     * the font lacks (Chinese, Arabic, emoji) as "?".
     *
     * @param array{cmap: array<int|string, int>} $noto
     */
    private static function glyph(string $c, array $noto): int
    {
        $code = preg_match('/^\s$/u', $c) === 1 ? 32 : mb_ord($c);

        return (int) ($noto['cmap'][$code] ?? $noto['cmap'][63]);
    }

    /**
     * One text as Noto Sans glyph numbers in hex, two bytes each, noting each glyph for the font's
     * width list and its text map (so the PDF can be searched and copied).
     *
     * @param array{cmap: array<int|string, int>} $noto
     */
    private function glyphHex(string $text, string $font, array $noto): string
    {
        if (class_exists(\Normalizer::class)) {
            $text = \Normalizer::normalize($text, \Normalizer::FORM_C) ?: $text;
        }
        $hex = '';
        foreach (mb_str_split($text) as $c) {
            $gid = self::glyph($c, $noto);
            if (!isset($this->glyphs[$font][$gid])) {
                $code = (int) mb_ord($c);
                $this->glyphs[$font][$gid] = isset($noto['cmap'][$code]) ? $code : (preg_match('/^\s$/u', $c) === 1 ? 32 : 63);
            }
            $hex .= \sprintf('%04X', $gid);
        }

        return $hex;
    }

    /**
     * The PDF objects of one embedded Noto Sans face: the Type0 font (key 0) and, from $next on,
     * its CID font, descriptor, font file and text map.
     *
     * @param array{ascent: int, descent: int, capHeight: int, bbox: array<string, list<int>>, widths: array<string, list<int>>, dir: string} $noto
     *
     * @return array<int, string>
     */
    private function notoObjects(int $next, string $font, array $noto): array
    {
        $bold = $font === 'F2';
        $face = $bold ? 'bold' : 'regular';
        $name = $bold ? 'NotoSans-Bold' : 'NotoSans-Regular';
        $glyphs = $this->glyphs[$font];
        ksort($glyphs);
        $widths = '';
        $map = [];
        foreach ($glyphs as $gid => $code) {
            $widths .= \sprintf('%d [%d] ', $gid, $noto['widths'][$face][$gid]);
            $map[] = \sprintf('<%04X> <%s>', $gid, strtoupper(bin2hex((string) mb_convert_encoding(mb_chr($code, 'UTF-8'), 'UTF-16BE', 'UTF-8'))));
        }
        $cmap = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n";
        foreach (array_chunk($map, 100) as $chunk) {
            $cmap .= \count($chunk) . " beginbfchar\n" . implode("\n", $chunk) . "\nendbfchar\n";
        }
        $cmap .= "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend";
        $file = (string) file_get_contents($noto['dir'] . $name . '.ttf');
        $data = \function_exists('gzcompress') ? gzcompress($file) : false;
        $flate = \is_string($data) ? ' /Filter /FlateDecode' : '';
        $data = \is_string($data) ? $data : $file;
        $box = $noto['bbox'][$face];

        return [
            0 => \sprintf('<< /Type /Font /Subtype /Type0 /BaseFont /%s /Encoding /Identity-H /DescendantFonts [%d 0 R] /ToUnicode %d 0 R >>', $name, $next, $next + 3),
            $next => \sprintf('<< /Type /Font /Subtype /CIDFontType2 /BaseFont /%s /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /FontDescriptor %d 0 R /DW 600 /W [%s] /CIDToGIDMap /Identity >>', $name, $next + 1, trim($widths)),
            $next + 1 => \sprintf('<< /Type /FontDescriptor /FontName /%s /Flags 32 /FontBBox [%d %d %d %d] /ItalicAngle 0 /Ascent %d /Descent %d /CapHeight %d /StemV %d /FontFile2 %d 0 R >>', $name, $box[0], $box[1], $box[2], $box[3], $noto['ascent'], $noto['descent'], $noto['capHeight'], $bold ? 140 : 80, $next + 2),
            $next + 2 => '<< /Length ' . \strlen($data) . ' /Length1 ' . \strlen($file) . $flate . " >>\nstream\n" . $data . "\nendstream",
            $next + 3 => '<< /Length ' . \strlen($cmap) . " >>\nstream\n" . $cmap . "\nendstream",
        ];
    }

    /** A text for the document properties: Windows-1252 when it holds every character, else UTF-16. */
    private static function infoString(string $text): string
    {
        if (self::charset([$text]) === 'cp1252') {
            return '(' . self::escape($text) . ')';
        }

        return '<FEFF' . strtoupper(bin2hex((string) mb_convert_encoding($text, 'UTF-16BE', 'UTF-8'))) . '>';
    }

    /**
     * The finished PDF.
     */
    public function output(?int $now = null): string
    {
        $now ??= time();
        $count = \count($this->pages);
        // 1 catalog, 2 pages, 3 to 5 fonts, 6 info, then a page and its content per page, then images, then links.
        $kids = [];
        for ($i = 0; $i < $count; ++$i) {
            $kids[] = (7 + 2 * $i) . ' 0 R';
        }
        // Decorations first: they add texts too, and the character set covers every text.
        $streams = [];
        foreach ($this->pages as $i => $content) {
            $streams[$i] = $content . $this->decoration($i, $count);
        }
        $charset = self::charset([...$this->texts, $this->title]);
        $noto = self::noto();
        $encoding = $charset === 'cp1250' && $noto === null
            ? '<< /Type /Encoding /BaseEncoding /WinAnsiEncoding /Differences [128 /' . implode(' /', self::CP1250_GLYPHS) . '] >>'
            : '/WinAnsiEncoding';
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $count . ' >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding ' . $encoding . ' >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding ' . $encoding . ' >>',
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding ' . $encoding . ' >>',
            6 => '<< /Title ' . self::infoString($this->title) . ' /Producer (Shopproof) /CreationDate (D:' . gmdate('YmdHis', $now) . 'Z) >>',
        ];
        // Images follow the pages: each image object, then its soft mask when it has one.
        $next = 7 + 2 * $count;
        $xobjects = '';
        $imageObjects = [];
        foreach ($this->images as $k => $image) {
            $number = $next++;
            $smaskRef = '';
            if ($image['smask'] !== '') {
                $mask = $next++;
                $smaskRef = ' /SMask ' . $mask . ' 0 R';
                $imageObjects[$mask] = \sprintf('<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode /Length %d >>', $image['width'], $image['height'], \strlen($image['smask'])) . "\nstream\n" . $image['smask'] . "\nendstream";
            }
            $imageObjects[$number] = \sprintf('<< /Type /XObject /Subtype /Image /Width %d /Height %d %s%s /Length %d >>', $image['width'], $image['height'], $image['dict'], $smaskRef, \strlen($image['data'])) . "\nstream\n" . $image['data'] . "\nendstream";
            $xobjects .= \sprintf(' /Im%d %d 0 R', $k + 1, $number);
        }
        $resources = '/Font << /F1 3 0 R /F2 4 0 R /F3 5 0 R >>' . ($xobjects === '' ? '' : ' /XObject <<' . $xobjects . ' >>');
        foreach ($streams as $i => $raw) {
            $annots = [];
            foreach ($this->links[$i] ?? [] as $link) {
                $number = $next++;
                $annots[] = $number . ' 0 R';
                $objects[$number] = \sprintf('<< /Type /Annot /Subtype /Link /Rect [%.2F %.2F %.2F %.2F] /Border [0 0 0] /A << /S /URI /URI (%s) >> >>', $link[0], $link[1], $link[2], $link[3], self::escape($link[4]));
            }
            $stream = (string) preg_replace_callback('/\x01(\d+)\x02/', function (array $m) use ($charset, $noto): string {
                $n = (int) $m[1];
                $text = $this->texts[$n] ?? '';
                $font = $this->textFonts[$n] ?? 'F1';
                if ($noto === null || $font === 'F3') {
                    return '(' . self::escape($text, $noto === null ? $charset : 'cp1252') . ')';
                }

                return '<' . $this->glyphHex($text, $font, $noto) . '>';
            }, $raw);
            $page = 7 + 2 * $i;
            $objects[$page] = \sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << %s >>%s /Contents %d 0 R >>', self::WIDTH, self::HEIGHT, $resources, $annots !== [] ? ' /Annots [' . implode(' ', $annots) . ']' : '', $page + 1);
            $objects[$page + 1] = '<< /Length ' . \strlen($stream) . " >>\nstream\n" . $stream . 'endstream';
        }
        if ($noto !== null) {
            // Objects 3 and 4 become the Noto Sans faces; their parts follow everything else.
            foreach ([3 => 'F1', 4 => 'F2'] as $number => $font) {
                $parts = $this->notoObjects($next, $font, $noto);
                $objects[$number] = $parts[0];
                unset($parts[0]);
                $objects += $parts;
                $next += 4;
            }
        }
        $objects += $imageObjects;
        ksort($objects);
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $n => $body) {
            $offsets[] = \strlen($pdf);
            $pdf .= $n . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = \strlen($pdf);
        $pdf .= "xref\n0 " . (\count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= \sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf . "trailer\n<< /Size " . (\count($objects) + 1) . " /Root 1 0 R /Info 6 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
    }
}
