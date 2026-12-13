<?php
/**
 * Native PHP ZipArchive OOXML (.xlsx) Generator for Client Account Control & Itemized Ledgers.
 * Zero external dependencies — produces standard Excel OpenXML workbooks with live formulas,
 * custom color fills, merged banners, AutoFilter, RTL sheets, and clickable QR receipt links.
 */

if (!defined('APP_PATH')) {
    define('APP_PATH', dirname(__DIR__));
}

class SimpleXlsxBuilder
{
    private array $sheets = [];
    private array $numFmts = [];
    private array $fonts = [];
    private array $fills = [];
    private array $borders = [];
    private array $cellXfs = [];
    private array $styleMap = [];

    public function __construct()
    {
        // Reserved OpenXML fill 0 (none) & fill 1 (gray125)
        $this->fills[] = ['pattern' => 'none', 'rgb' => null];
        $this->fills[] = ['pattern' => 'gray125', 'rgb' => null];

        // Default font 0 & border 0
        $this->fonts[] = ['name' => 'Calibri', 'size' => 11, 'bold' => false, 'color' => 'FF0F172A', 'underline' => false];
        $this->borders[] = ['style' => null, 'color' => null];

        // Style 0: default
        $this->cellXfs[] = [
            'numFmtId' => 0,
            'fontId' => 0,
            'fillId' => 0,
            'borderId' => 0,
            'hAlign' => null,
            'vAlign' => 'center',
            'wrap' => false,
        ];
    }

    /**
     * Register or fetch a reusable style ID.
     */
    public function style(array $opts): int
    {
        $key = json_encode($opts);
        if (isset($this->styleMap[$key])) {
            return $this->styleMap[$key];
        }

        $fontSpec = [
            'name'      => $opts['fontName'] ?? 'Calibri',
            'size'      => (int)($opts['fontSize'] ?? 11),
            'bold'      => !empty($opts['bold']),
            'color'     => $this->normalizeArgb($opts['fontColor'] ?? 'FF0F172A'),
            'underline' => !empty($opts['underline']),
        ];
        $fontId = $this->findOrAdd($this->fonts, $fontSpec);

        $fillRgb = !empty($opts['fill']) ? $this->normalizeArgb($opts['fill']) : null;
        if ($fillRgb !== null) {
            $fillId = $this->findOrAdd($this->fills, ['pattern' => 'solid', 'rgb' => $fillRgb]);
        } else {
            $fillId = 0;
        }

        $borderStyle = $opts['border'] ?? 'thin';
        if ($borderStyle === 'none') {
            $borderId = 0;
        } else {
            $borderColor = $this->normalizeArgb($opts['borderColor'] ?? 'FFCBD5E1');
            $borderId = $this->findOrAdd($this->borders, ['style' => $borderStyle, 'color' => $borderColor]);
        }

        $numFmtId = 0;
        if (!empty($opts['numFmt'])) {
            $code = (string)$opts['numFmt'];
            $idx = array_search($code, $this->numFmts, true);
            if ($idx === false) {
                $numFmtId = 164 + count($this->numFmts);
                $this->numFmts[$numFmtId] = $code;
            } else {
                $numFmtId = $idx;
            }
        }

        $xf = [
            'numFmtId' => $numFmtId,
            'fontId'   => $fontId,
            'fillId'   => $fillId,
            'borderId' => $borderId,
            'hAlign'   => $opts['align'] ?? null,
            'vAlign'   => $opts['valign'] ?? 'center',
            'wrap'     => !empty($opts['wrap']),
        ];
        $xfId = count($this->cellXfs);
        $this->cellXfs[] = $xf;
        $this->styleMap[$key] = $xfId;
        return $xfId;
    }

    public function addSheet(string $name, array $options = []): int
    {
        // Excel tab limits: <= 31 chars, no \ / ? * [ ] :
        $clean = preg_replace('/[\\\\\/\?\*\[\]\:]/u', ' ', trim($name));
        $clean = mb_substr($clean ?: 'Sheet', 0, 31, 'UTF-8');

        $idx = count($this->sheets);
        $this->sheets[] = [
            'name'        => $clean,
            'rtl'         => !empty($options['rtl']),
            'freezeRow'   => (int)($options['freezeRow'] ?? 0),
            'zoomScale'   => (int)($options['zoomScale'] ?? 100),
            'colWidths'   => [],
            'rowHeights'  => [],
            'rows'        => [],
            'merges'      => [],
            'autoFilter'  => null,
            'hyperlinks'  => [],
        ];
        return $idx;
    }

    public function setColWidths(int $sheetIdx, array $widths): void
    {
        foreach ($widths as $col => $w) {
            $colIdx = is_int($col) ? $col : self::colLetterToIndex((string)$col);
            $this->sheets[$sheetIdx]['colWidths'][$colIdx] = (float)$w;
        }
    }

    public function setRowHeight(int $sheetIdx, int $row, float $height): void
    {
        $this->sheets[$sheetIdx]['rowHeights'][$row] = $height;
    }

    public function mergeCells(int $sheetIdx, string $range): void
    {
        $this->sheets[$sheetIdx]['merges'][] = $range;
    }

    public function setAutoFilter(int $sheetIdx, string $range): void
    {
        $this->sheets[$sheetIdx]['autoFilter'] = $range;
    }

    /**
     * Write a cell (value can be string, int/float, null, or ['formula' => 'SUM(...)', 'value' => 123]).
     */
    public function setCell(int $sheetIdx, int $row, int $col, $val, int $styleId = 0, ?string $hyperlink = null): void
    {
        $ref = self::colIndexToLetter($col) . $row;
        $this->sheets[$sheetIdx]['rows'][$row][$col] = [
            'ref'   => $ref,
            'val'   => $val,
            'style' => $styleId,
        ];
        if ($hyperlink !== null && trim($hyperlink) !== '') {
            $this->sheets[$sheetIdx]['hyperlinks'][] = [
                'ref' => $ref,
                'url' => trim($hyperlink),
            ];
        }
    }

    /**
     * Apply fill/border/style across all empty cells of a range (so merged cells look styled end-to-end).
     */
    public function fillRangeStyle(int $sheetIdx, int $startRow, int $startCol, int $endRow, int $endCol, int $styleId): void
    {
        for ($r = $startRow; $r <= $endRow; $r++) {
            for ($c = $startCol; $c <= $endCol; $c++) {
                if (!isset($this->sheets[$sheetIdx]['rows'][$r][$c])) {
                    $this->setCell($sheetIdx, $r, $c, null, $styleId);
                }
            }
        }
    }

    public function saveToFile(string $filepath): void
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('ZipArchive extension is required to export XLSX files.');
        }

        $zip = new ZipArchive();
        if ($zip->open($filepath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to create temporary XLSX archive.');
        }

        $zip->addFromString('[Content_Types].xml', $this->renderContentTypes());
        $zip->addFromString('_rels/.rels', $this->renderRootRels());
        $zip->addFromString('docProps/core.xml', $this->renderCoreProps());
        $zip->addFromString('docProps/app.xml', $this->renderAppProps());
        $zip->addFromString('xl/workbook.xml', $this->renderWorkbook());
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->renderWorkbookRels());
        $zip->addFromString('xl/styles.xml', $this->renderStyles());

        foreach ($this->sheets as $i => $sheet) {
            $num = $i + 1;
            $sheetXml = $this->renderSheet($sheet, $relsXml);
            $zip->addFromString("xl/worksheets/sheet{$num}.xml", $sheetXml);
            if ($relsXml !== null) {
                $zip->addFromString("xl/worksheets/_rels/sheet{$num}.xml.rels", $relsXml);
            }
        }

        $zip->close();
    }

    public static function colIndexToLetter(int $col): string
    {
        $letter = '';
        $c = $col;
        while ($c > 0) {
            $mod = ($c - 1) % 26;
            $letter = chr(65 + $mod) . $letter;
            $c = intdiv($c - 1, 26);
        }
        return $letter ?: 'A';
    }

    public static function colLetterToIndex(string $letters): int
    {
        $letters = strtoupper(trim($letters));
        $idx = 0;
        for ($i = 0; $i < strlen($letters); $i++) {
            $idx = $idx * 26 + (ord($letters[$i]) - 64);
        }
        return $idx;
    }

    private function findOrAdd(array &$list, array $item): int
    {
        foreach ($list as $idx => $existing) {
            if ($existing === $item) {
                return $idx;
            }
        }
        $list[] = $item;
        return count($list) - 1;
    }

    private function normalizeArgb(string $hex): string
    {
        $clean = strtoupper(ltrim(trim($hex), '#'));
        if (strlen($clean) === 6) {
            return 'FF' . $clean;
        }
        return strlen($clean) === 8 ? $clean : 'FF000000';
    }

    private static function esc(string $str): string
    {
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $str) ?? $str;
        return htmlspecialchars($clean, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function renderContentTypes(): string
    {
        $overrides = [
            '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>',
            '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>',
            '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>',
            '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>',
        ];
        foreach ($this->sheets as $i => $_) {
            $num = $i + 1;
            $overrides[] = '<Override PartName="/xl/worksheets/sheet' . $num . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . implode('', $overrides)
            . '</Types>';
    }

    private function renderRootRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            . '</Relationships>';
    }

    private function renderCoreProps(): string
    {
        $iso = gmdate('Y-m-d\TH:i:s\Z');
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:creator>Finances SaaS Accounting</dc:creator>'
            . '<dcterms:created xsi:type="dcterms:W3CDTF">' . $iso . '</dcterms:created>'
            . '<dcterms:modified xsi:type="dcterms:W3CDTF">' . $iso . '</dcterms:modified>'
            . '</cp:coreProperties>';
    }

    private function renderAppProps(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties">'
            . '<Application>Finances SaaS Exporter</Application>'
            . '</Properties>';
    }

    private function renderWorkbook(): string
    {
        $sheetsXml = '';
        foreach ($this->sheets as $i => $s) {
            $id = $i + 1;
            $sheetsXml .= '<sheet name="' . self::esc($s['name']) . '" sheetId="' . $id . '" r:id="rId' . $id . '"/>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<bookViews><workbookView xWindow="0" yWindow="0" windowWidth="28800" windowHeight="16800"/></bookViews>'
            . '<sheets>' . $sheetsXml . '</sheets>'
            . '<calcPr calcId="191029" fullCalcOnLoad="1" forceFullCalc="1"/>'
            . '</workbook>';
    }

    private function renderWorkbookRels(): string
    {
        $rels = '';
        foreach ($this->sheets as $i => $_) {
            $id = $i + 1;
            $rels .= '<Relationship Id="rId' . $id . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $id . '.xml"/>';
        }
        $stylesRid = count($this->sheets) + 1;
        $rels .= '<Relationship Id="rId' . $stylesRid . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $rels
            . '</Relationships>';
    }

    private function renderStyles(): string
    {
        $nfXml = '';
        if (!empty($this->numFmts)) {
            $nfXml = '<numFmts count="' . count($this->numFmts) . '">';
            foreach ($this->numFmts as $id => $code) {
                $nfXml .= '<numFmt numFmtId="' . $id . '" formatCode="' . self::esc($code) . '"/>';
            }
            $nfXml .= '</numFmts>';
        }

        $fontsXml = '<fonts count="' . count($this->fonts) . '">';
        foreach ($this->fonts as $f) {
            $fontsXml .= '<font>'
                . ($f['bold'] ? '<b/>' : '')
                . ($f['underline'] ? '<u/>' : '')
                . '<sz val="' . $f['size'] . '"/>'
                . '<color rgb="' . $f['color'] . '"/>'
                . '<name val="' . self::esc($f['name']) . '"/>'
                . '</font>';
        }
        $fontsXml .= '</fonts>';

        $fillsXml = '<fills count="' . count($this->fills) . '">';
        foreach ($this->fills as $fill) {
            if ($fill['rgb'] !== null) {
                $fillsXml .= '<fill><patternFill patternType="solid"><fgColor rgb="' . $fill['rgb'] . '"/><bgColor indexed="64"/></patternFill></fill>';
            } else {
                $fillsXml .= '<fill><patternFill patternType="' . $fill['pattern'] . '"/></fill>';
            }
        }
        $fillsXml .= '</fills>';

        $bordersXml = '<borders count="' . count($this->borders) . '">';
        foreach ($this->borders as $b) {
            if ($b['style'] === null) {
                $bordersXml .= '<border><left/><right/><top/><bottom/><diagonal/></border>';
            } else {
                $c = '<color rgb="' . $b['color'] . '"/>';
                $st = $b['style'];
                $bordersXml .= '<border>'
                    . '<left style="' . $st . '">' . $c . '</left>'
                    . '<right style="' . $st . '">' . $c . '</right>'
                    . '<top style="' . $st . '">' . $c . '</top>'
                    . '<bottom style="' . $st . '">' . $c . '</bottom>'
                    . '<diagonal/>'
                    . '</border>';
            }
        }
        $bordersXml .= '</borders>';

        $xfsXml = '<cellXfs count="' . count($this->cellXfs) . '">';
        foreach ($this->cellXfs as $xf) {
            $applyFmt = $xf['numFmtId'] > 0 ? ' applyNumberFormat="1"' : '';
            $applyFont = $xf['fontId'] > 0 ? ' applyFont="1"' : '';
            $applyFill = $xf['fillId'] > 0 ? ' applyFill="1"' : '';
            $applyBorder = $xf['borderId'] > 0 ? ' applyBorder="1"' : '';
            $alignAttrs = '';
            if ($xf['hAlign'] !== null) {
                $alignAttrs .= ' horizontal="' . $xf['hAlign'] . '"';
            }
            if ($xf['vAlign'] !== null) {
                $alignAttrs .= ' vertical="' . $xf['vAlign'] . '"';
            }
            if ($xf['wrap']) {
                $alignAttrs .= ' wrapText="1"';
            }
            $alignNode = $alignAttrs !== '' ? '<alignment' . $alignAttrs . '/>' : '';
            $applyAlign = $alignNode !== '' ? ' applyAlignment="1"' : '';
            $xfsXml .= '<xf numFmtId="' . $xf['numFmtId'] . '" fontId="' . $xf['fontId'] . '" fillId="' . $xf['fillId'] . '" borderId="' . $xf['borderId'] . '" xfId="0"'
                . $applyFmt . $applyFont . $applyFill . $applyBorder . $applyAlign . '>'
                . $alignNode
                . '</xf>';
        }
        $xfsXml .= '</cellXfs>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . $nfXml
            . $fontsXml
            . $fillsXml
            . $bordersXml
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . $xfsXml
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }

    private function renderSheet(array $sheet, ?string &$relsXml): string
    {
        $relsXml = null;
        $maxRow = 1;
        $maxCol = 1;
        foreach ($sheet['rows'] as $r => $cols) {
            if ($r > $maxRow) $maxRow = $r;
            foreach ($cols as $c => $_) {
                if ($c > $maxCol) $maxCol = $c;
            }
        }
        $dim = 'A1:' . self::colIndexToLetter($maxCol) . $maxRow;

        $rtlAttr = $sheet['rtl'] ? ' rightToLeft="1"' : '';
        $zoomAttr = $sheet['zoomScale'] !== 100 ? ' zoomScale="' . $sheet['zoomScale'] . '"' : '';
        $paneXml = $sheet['freezeRow'] > 0
            ? '<pane ySplit="' . $sheet['freezeRow'] . '" topLeftCell="A' . ($sheet['freezeRow'] + 1) . '" activePane="bottomLeft" state="frozen"/>'
            : '';

        $colsXml = '';
        if (!empty($sheet['colWidths'])) {
            ksort($sheet['colWidths']);
            $colsXml = '<cols>';
            foreach ($sheet['colWidths'] as $cIdx => $w) {
                $colsXml .= '<col min="' . $cIdx . '" max="' . $cIdx . '" width="' . $w . '" customWidth="1"/>';
            }
            $colsXml .= '</cols>';
        }

        $rows = $sheet['rows'];
        ksort($rows);
        $dataXml = '<sheetData>';
        foreach ($rows as $r => $cols) {
            ksort($cols);
            $htAttr = isset($sheet['rowHeights'][$r])
                ? ' ht="' . $sheet['rowHeights'][$r] . '" customHeight="1"'
                : '';
            $dataXml .= '<row r="' . $r . '"' . $htAttr . '>';
            foreach ($cols as $cell) {
                $ref = $cell['ref'];
                $s = $cell['style'];
                $v = $cell['val'];
                if (is_array($v) && isset($v['formula'])) {
                    $cached = isset($v['value']) && $v['value'] !== null ? '<v>' . (float)$v['value'] . '</v>' : '';
                    $dataXml .= '<c r="' . $ref . '" s="' . $s . '"><f>' . self::esc((string)$v['formula']) . '</f>' . $cached . '</c>';
                } elseif (is_int($v) || is_float($v)) {
                    $dataXml .= '<c r="' . $ref . '" s="' . $s . '"><v>' . $v . '</v></c>';
                } elseif ($v === null || $v === '') {
                    $dataXml .= '<c r="' . $ref . '" s="' . $s . '"/>';
                } else {
                    $dataXml .= '<c r="' . $ref . '" s="' . $s . '" t="inlineStr"><is><t>' . self::esc((string)$v) . '</t></is></c>';
                }
            }
            $dataXml .= '</row>';
        }
        $dataXml .= '</sheetData>';

        $afXml = $sheet['autoFilter'] !== null
            ? '<autoFilter ref="' . self::esc($sheet['autoFilter']) . '"/>'
            : '';

        $mergesXml = '';
        if (!empty($sheet['merges'])) {
            $mergesXml = '<mergeCells count="' . count($sheet['merges']) . '">';
            foreach ($sheet['merges'] as $m) {
                $mergesXml .= '<mergeCell ref="' . $m . '"/>';
            }
            $mergesXml .= '</mergeCells>';
        }

        $hyperXml = '';
        if (!empty($sheet['hyperlinks'])) {
            $hyperXml = '<hyperlinks>';
            $relsBody = '';
            foreach ($sheet['hyperlinks'] as $idx => $hl) {
                $rid = 'rIdH' . ($idx + 1);
                $hyperXml .= '<hyperlink ref="' . $hl['ref'] . '" r:id="' . $rid . '"/>';
                $relsBody .= '<Relationship Id="' . $rid . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="' . self::esc($hl['url']) . '" TargetMode="External"/>';
            }
            $hyperXml .= '</hyperlinks>';
            $relsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . $relsBody
                . '</Relationships>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<dimension ref="' . $dim . '"/>'
            . '<sheetViews><sheetView tabSelected="1"' . $rtlAttr . $zoomAttr . ' workbookViewId="0">' . $paneXml . '</sheetView></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="18"/>'
            . $colsXml
            . $dataXml
            . $afXml
            . $mergesXml
            . $hyperXml
            . '<pageMargins left="0.5" right="0.5" top="0.6" bottom="0.6" header="0.3" footer="0.3"/>'
            . '</worksheet>';
    }
}

/**
 * Determine Excel currency number format string cleanly for $, ج.م, ريال, د.ك, etc.
 */
function xlsxCurrencyFormat(string $currency): string
{
    $curr = trim($currency ?: '$');
    if ($curr === '$') {
        return '"$"#,##0.00;[Red]\\("$"#,##0.00\\);"—"';
    }
    if ($curr === '€') {
        return '"€"#,##0.00;[Red]\\("€"#,##0.00\\);"—"';
    }
    if ($curr === '¥') {
        return '"¥"#,##0.00;[Red]\\("¥"#,##0.00\\);"—"';
    }
    $safe = str_replace('"', '', $curr);
    return '#,##0.00" ' . $safe . '";[Red]\\(#,##0.00" ' . $safe . '"\\);"—"';
}

/**
 * Map project status string into Account Control English badge (Open / Done / Pending / Cancelled).
 */
function xlsxMapOrderStatus(string $status): string
{
    return match (strtolower(trim($status))) {
        'completed', 'done' => 'Done',
        'pending'           => 'Pending',
        'cancelled'         => 'Cancelled',
        default             => 'Open',
    };
}

/**
 * Resolve public scheme + host + base path for clickable receipt QR verification links inside XLSX.
 */
function xlsxBuildReceiptUrl(?string $receiptNumber): ?string
{
    if (empty($receiptNumber)) {
        return null;
    }
    if (function_exists('getReceiptPublicUrl')) {
        $url = getReceiptPublicUrl($receiptNumber);
        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            return $url;
        }
    }
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $baseDir = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/\\');
    return "{$scheme}://{$host}{$baseDir}/view_receipt.php?r=" . urlencode($receiptNumber);
}

/**
 * Builds the complete multi-sheet XLSX workbook for a client and saves to $outputPath.
 */
function generateClientAccountControlXlsx(
    array $client,
    array $projects,
    array $projStats,
    array $balances,
    array $advances,
    array $deposits,
    array $expenses,
    string $scope,
    string $outputPath
): void {
    $xlsx = new SimpleXlsxBuilder();

    // Primary currency detection (default $, or most-used currency across projects/transactions)
    $primaryCurr = '$';
    if (!empty($projects)) {
        $primaryCurr = $projects[0]['currency'] ?: '$';
    } elseif (!empty($deposits)) {
        $primaryCurr = $deposits[0]['currency'] ?: '$';
    } elseif (!empty($expenses)) {
        $primaryCurr = $expenses[0]['currency'] ?: '$';
    }
    $currFmt = xlsxCurrencyFormat($primaryCurr);
    $cashFmt = $primaryCurr === '$'
        ? '\\$#,##0.00;[Red]\\(\\$#,##0.00\\)'
        : '#,##0.00" ' . str_replace('"', '', $primaryCurr) . '";[Red]\\(#,##0.00" ' . str_replace('"', '', $primaryCurr) . '"\\)';

    // Precompute reusable styles matching the exact ACCOUNT CONTROL design
    $stTitle = $xlsx->style(['fontSize' => 14, 'bold' => true, 'fontColor' => 'FFFFFFFF', 'fill' => 'FF17324D', 'align' => 'center', 'border' => 'none']);
    $stSubtitle = $xlsx->style(['fontSize' => 10, 'bold' => true, 'fontColor' => 'FF17324D', 'fill' => 'FFDCE9F1', 'align' => 'center', 'border' => 'none']);
    $stSumTitle = $xlsx->style(['fontSize' => 11, 'bold' => true, 'fontColor' => 'FFFFFFFF', 'fill' => 'FF19364D', 'align' => 'center', 'borderColor' => 'FF17324D']);
    $stSumHeader = $xlsx->style(['fontSize' => 10, 'bold' => true, 'fontColor' => 'FFFFFFFF', 'fill' => 'FF24678C', 'align' => 'center', 'borderColor' => 'FF17324D']);

    $stSumTextOdd = $xlsx->style(['fontSize' => 11, 'bold' => true, 'fill' => 'FFEAF2F8', 'align' => 'center', 'borderColor' => 'FF94A3B8']);
    $stSumTextEven = $xlsx->style(['fontSize' => 11, 'bold' => true, 'fill' => 'FFFFFFFF', 'align' => 'center', 'borderColor' => 'FF94A3B8']);
    $stSumNumOdd = $xlsx->style(['fontSize' => 11, 'bold' => true, 'fill' => 'FFEAF2F8', 'align' => 'right', 'numFmt' => $currFmt, 'borderColor' => 'FF94A3B8']);
    $stSumNumEven = $xlsx->style(['fontSize' => 11, 'bold' => true, 'fill' => 'FFFFFFFF', 'align' => 'right', 'numFmt' => $currFmt, 'borderColor' => 'FF94A3B8']);

    $stRoseLabel = $xlsx->style(['fontSize' => 11, 'bold' => true, 'fill' => 'FFFBD9D7', 'align' => 'center', 'borderColor' => 'FF94A3B8']);
    $stTotalBlueNum = $xlsx->style(['fontSize' => 11, 'bold' => true, 'fill' => 'FFB3CEFB', 'align' => 'right', 'numFmt' => $currFmt, 'borderColor' => 'FF64748B']);
    $stCashNum = $xlsx->style(['fontSize' => 12, 'bold' => true, 'fill' => 'FFFFFFFF', 'align' => 'right', 'numFmt' => $cashFmt, 'borderColor' => 'FF64748B']);
    $stNoteRed = $xlsx->style(['fontSize' => 10, 'bold' => true, 'fontColor' => 'FF991B1B', 'fill' => 'FFFEE2E2', 'align' => 'center', 'border' => 'none']);
    $stNoteGreen = $xlsx->style(['fontSize' => 10, 'bold' => true, 'fontColor' => 'FF065F46', 'fill' => 'FFDCFCE7', 'align' => 'center', 'border' => 'none']);

    // Section Banner styles (Row 11)
    $stSecLightBlue = $xlsx->style(['fontSize' => 10, 'bold' => true, 'fontColor' => 'FF17324D', 'fill' => 'FFDCE9F1', 'align' => 'center', 'borderColor' => 'FF94A3B8']);
    $stSecRose = $xlsx->style(['fontSize' => 10, 'bold' => true, 'fontColor' => 'FF17324D', 'fill' => 'FFF7B4AE', 'align' => 'center', 'borderColor' => 'FF94A3B8']);
    $stSecMedBlue = $xlsx->style(['fontSize' => 10, 'bold' => true, 'fontColor' => 'FFFFFFFF', 'fill' => 'FF246B9C', 'align' => 'center', 'borderColor' => 'FF17324D']);

    // Main Table Header (Row 12)
    $stTblHdr = $xlsx->style(['fontSize' => 10, 'bold' => true, 'fontColor' => 'FFFFFFFF', 'fill' => 'FF17324D', 'align' => 'center', 'wrap' => true, 'borderColor' => 'FF334155']);

    // Data Row styles (Odd white / Even #F8FAFC / #EAF2F8 light tint)
    $stDataCenter = [
        $xlsx->style(['fontSize' => 10, 'fill' => 'FFFFFFFF', 'align' => 'center', 'borderColor' => 'FFCBD5E1']),
        $xlsx->style(['fontSize' => 10, 'fill' => 'FFEAF2F8', 'align' => 'center', 'borderColor' => 'FFCBD5E1']),
    ];
    $stDataText = [
        $xlsx->style(['fontSize' => 10, 'fill' => 'FFFFFFFF', 'align' => 'right', 'wrap' => true, 'borderColor' => 'FFCBD5E1']),
        $xlsx->style(['fontSize' => 10, 'fill' => 'FFEAF2F8', 'align' => 'right', 'wrap' => true, 'borderColor' => 'FFCBD5E1']),
    ];
    $stDataBold = [
        $xlsx->style(['fontSize' => 10, 'bold' => true, 'fill' => 'FFFFFFFF', 'align' => 'right', 'wrap' => true, 'borderColor' => 'FFCBD5E1']),
        $xlsx->style(['fontSize' => 10, 'bold' => true, 'fill' => 'FFEAF2F8', 'align' => 'right', 'wrap' => true, 'borderColor' => 'FFCBD5E1']),
    ];
    $stDataMoney = [
        $xlsx->style(['fontSize' => 10, 'fill' => 'FFFFFFFF', 'align' => 'right', 'numFmt' => $currFmt, 'borderColor' => 'FFCBD5E1']),
        $xlsx->style(['fontSize' => 10, 'fill' => 'FFEAF2F8', 'align' => 'right', 'numFmt' => $currFmt, 'borderColor' => 'FFCBD5E1']),
    ];
    $stDataMoneyBold = [
        $xlsx->style(['fontSize' => 10, 'bold' => true, 'fill' => 'FFFFFFFF', 'align' => 'right', 'numFmt' => $currFmt, 'borderColor' => 'FFCBD5E1']),
        $xlsx->style(['fontSize' => 10, 'bold' => true, 'fill' => 'FFEAF2F8', 'align' => 'right', 'numFmt' => $currFmt, 'borderColor' => 'FFCBD5E1']),
    ];
    $stDataMoneyRed = [
        $xlsx->style(['fontSize' => 10, 'bold' => true, 'fontColor' => 'FF991B1B', 'fill' => 'FFFFFFFF', 'align' => 'right', 'numFmt' => $currFmt, 'borderColor' => 'FFCBD5E1']),
        $xlsx->style(['fontSize' => 10, 'bold' => true, 'fontColor' => 'FF991B1B', 'fill' => 'FFEAF2F8', 'align' => 'right', 'numFmt' => $currFmt, 'borderColor' => 'FFCBD5E1']),
    ];
    $stDataMoneyGreen = [
        $xlsx->style(['fontSize' => 10, 'bold' => true, 'fontColor' => 'FF065F46', 'fill' => 'FFFFFFFF', 'align' => 'right', 'numFmt' => $currFmt, 'borderColor' => 'FFCBD5E1']),
        $xlsx->style(['fontSize' => 10, 'bold' => true, 'fontColor' => 'FF065F46', 'fill' => 'FFEAF2F8', 'align' => 'right', 'numFmt' => $currFmt, 'borderColor' => 'FFCBD5E1']),
    ];

    $stBadgeDone = $xlsx->style(['fontSize' => 10, 'bold' => true, 'fontColor' => 'FF065F46', 'fill' => 'FFDCFCE7', 'align' => 'center', 'borderColor' => 'FFCBD5E1']);
    $stBadgePartial = $xlsx->style(['fontSize' => 10, 'bold' => true, 'fontColor' => 'FF92400E', 'fill' => 'FFFEF3C7', 'align' => 'center', 'borderColor' => 'FFCBD5E1']);
    $stBadgePending = $xlsx->style(['fontSize' => 10, 'bold' => true, 'fontColor' => 'FF991B1B', 'fill' => 'FFFEE2E2', 'align' => 'center', 'borderColor' => 'FFCBD5E1']);
    $stLink = $xlsx->style(['fontSize' => 10, 'fontColor' => 'FF1D4ED8', 'underline' => true, 'fill' => 'FFFFFFFF', 'align' => 'center', 'borderColor' => 'FFCBD5E1']);

    $badgeStyle = function (string $val) use ($stBadgeDone, $stBadgePartial, $stBadgePending, $stDataCenter): int {
        $v = strtolower(trim($val));
        if ($v === 'done' || $v === 'completed') return $stBadgeDone;
        if ($v === 'partial' || $v === 'open' || $v === 'active') return $stBadgePartial;
        if ($v === 'pending' || $v === 'cancelled') return $stBadgePending;
        return $stDataCenter[0];
    };

    // Helper closures for building each sheet cleanly
    $buildAccountControlSheet = function () use (
        $xlsx, $client, $projects, $projStats, $deposits, $primaryCurr,
        $stTitle, $stSubtitle, $stSumTitle, $stSumHeader,
        $stSumTextOdd, $stSumTextEven, $stSumNumOdd, $stSumNumEven,
        $stRoseLabel, $stTotalBlueNum, $stCashNum, $stNoteRed, $stNoteGreen,
        $stSecLightBlue, $stSecRose, $stSecMedBlue, $stTblHdr,
        $stDataCenter, $stDataText, $stDataBold, $stDataMoney, $stDataMoneyBold,
        $stDataMoneyRed, $stDataMoneyGreen, $badgeStyle
    ) {
        $s1 = $xlsx->addSheet('Account Control', ['rtl' => false, 'zoomScale' => 100]);

        $hasCommission = false;
        foreach ($projects as $p) {
            if ((float)($p['commission_cost'] ?? 0) > 0.001) {
                $hasCommission = true;
                break;
            }
        }
        $off = $hasCommission ? 1 : 0;
        $lastCol = 21 + $off;
        $lastColLtr = SimpleXlsxBuilder::colIndexToLetter($lastCol);
        $colLastBreakLtr = SimpleXlsxBuilder::colIndexToLetter(11 + $off);
        $colTotalOrd = 12 + $off;
        $colPaid = 13 + $off;
        $colRem = 14 + $off;
        $colTotalOrdLtr = SimpleXlsxBuilder::colIndexToLetter($colTotalOrd);
        $colPaidLtr = SimpleXlsxBuilder::colIndexToLetter($colPaid);

        // Column widths matching reference template (Cols A..U or A..V when Commission present)
        $widths = [
            1 => 5.5,  2 => 18,   3 => 19,   4 => 15,   5 => 20,
            6 => 20,   7 => 15,   8 => 14.5,
        ];
        if ($hasCommission) {
            $widths[9] = 13;
        }
        $widths[9 + $off] = 13;
        $widths[10 + $off] = 12;
        $widths[11 + $off] = 13;
        $widths[12 + $off] = 15;
        $widths[13 + $off] = 16;
        $widths[14 + $off] = 16;
        $widths[15 + $off] = 13;
        $widths[16 + $off] = 15;
        $widths[17 + $off] = 15;
        $widths[18 + $off] = 14;
        $widths[19 + $off] = 14;
        $widths[20 + $off] = 19;
        $widths[21 + $off] = 15;
        $xlsx->setColWidths($s1, $widths);

        $clientTitle = strtoupper(trim($client['name'])) . ' — ACCOUNT CONTROL';
        $subtitleText = trim(($client['company_name'] ?? '') . '   |   كشف الحساب الشامل ومراقبة الطلبيات   |   تاريخ التصدير: ' . date('Y-m-d'));

        // Row 1 & Row 2 Banners
        $xlsx->setRowHeight($s1, 1, 28);
        $xlsx->setCell($s1, 1, 1, $clientTitle, $stTitle);
        $xlsx->fillRangeStyle($s1, 1, 1, 1, $lastCol, $stTitle);
        $xlsx->mergeCells($s1, "A1:{$lastColLtr}1");

        $xlsx->setRowHeight($s1, 2, 18);
        $xlsx->setCell($s1, 2, 1, $subtitleText, $stSubtitle);
        $xlsx->fillRangeStyle($s1, 2, 1, 2, $lastCol, $stSubtitle);
        $xlsx->mergeCells($s1, "A2:{$lastColLtr}2");

        // Determine distinct companies / sub-clients for top summary table
        $subClients = [];
        foreach ($projects as $p) {
            $sc = trim((string)($p['sub_client'] ?? ''));
            if ($sc !== '' && !in_array($sc, $subClients, true)) {
                $subClients[] = $sc;
            }
        }
        foreach ($deposits as $d) {
            $sc = trim((string)($d['sub_client'] ?? ($d['project_sub_client'] ?? '')));
            if ($sc !== '' && !in_array($sc, $subClients, true)) {
                $subClients[] = $sc;
            }
        }
        if (empty($subClients)) {
            // Fallback to project titles or primary client name so summary table always renders dynamically
            foreach ($projects as $p) {
                $t = trim((string)$p['title']);
                if ($t !== '' && !in_array($t, $subClients, true)) {
                    $subClients[] = $t;
                }
            }
            if (empty($subClients)) {
                $subClients[] = trim($client['name']);
            }
        }

        // Compute table start positions dynamically (exactly Rows 11-13 when <= 3 sub-clients!)
        $sumStartRow = 5;
        $sumEndRow = $sumStartRow + count($subClients) - 1;
        $totalRow = $sumEndRow + 1;
        $paidTotalRow = $totalRow + 1;
        $cashAvailRow = $totalRow + 2;
        $bannerRow = max(11, $cashAvailRow + 1);
        $headerRow = $bannerRow + 1;
        $dataStartRow = $headerRow + 1;

        $rowCount = max(count($deposits), count($projects), 1);
        $dataEndRow = $dataStartRow + $rowCount - 1;

        // Pre-normalize deposit rows & project rows so summary cached values match formulas identically
        $normDeposits = [];
        $fallbackSub = $subClients[0];
        foreach ($deposits as $idx => $d) {
            $sc = trim((string)($d['sub_client'] ?? ($d['project_sub_client'] ?? '')));
            if ($sc === '') {
                $sc = !empty($d['project_title']) && in_array($d['project_title'], $subClients, true)
                    ? $d['project_title']
                    : $fallbackSub;
            }
            $ref = trim((string)($d['reference_no'] ?? ''));
            if ($ref === '') {
                $ref = trim((string)($d['description'] ?: $d['category']));
            }
            $dateDisplay = (str_contains($ref, 'ترحيل اخر رصيد')) ? 'balance' : $d['transaction_date'];
            $normDeposits[] = [
                'num'   => $idx + 1,
                'date'  => $dateDisplay,
                'amt'   => (float)$d['amount'],
                'sub'   => $sc,
                'ref'   => $ref,
            ];
        }

        $normProjects = [];
        foreach ($projects as $p) {
            $pid = (int)$p['id'];
            $pCurr = $p['currency'] ?: $primaryCurr;
            $sc = trim((string)($p['sub_client'] ?? ''));
            if ($sc === '') {
                $sc = in_array($p['title'], $subClients, true) ? $p['title'] : $fallbackSub;
            }
            $oCost = (float)($p['order_cost'] ?? 0);
            $cCost = (float)($p['commission_cost'] ?? 0);
            $sCost = (float)($p['shipping_cost'] ?? 0);
            $dCost = (float)($p['docs_cost'] ?? 0);
            $sbCost = (float)($p['saber_cost'] ?? 0);
            $agreed = (float)($p['agreed_amount'] ?? 0);
            $totalOrder = $oCost + $cCost + $sCost + $dCost + $sbCost;
            if ($totalOrder <= 0.001 && $agreed > 0.001) {
                $oCost = $agreed;
                $totalOrder = $agreed;
            }
            $paid = (float)($projStats[$pid]['expenses'][$pCurr] ?? 0.0);
            $rem = $totalOrder - $paid;
            $payStatus = $totalOrder > 0.01
                ? ($paid >= $totalOrder - 0.01 ? 'Done' : ($paid > 0.01 ? 'Partial' : 'Pending'))
                : ($paid > 0 ? 'Partial' : 'Pending');

            $normProjects[] = [
                'title'          => $p['title'],
                'sub'            => $sc,
                'order_cost'     => $oCost,
                'comm_cost'      => $cCost,
                'shipping_cost'  => $sCost,
                'docs_cost'      => $dCost,
                'saber_cost'     => $sbCost,
                'total_order'    => $totalOrder,
                'paid'           => $paid,
                'rem'            => $rem,
                'pay_status'     => $payStatus,
                'ship_status'    => trim((string)($p['shipping_status'] ?? 'Pending')) ?: 'Pending',
                'docs_status'    => trim((string)($p['docs_status'] ?? 'Pending')) ?: 'Pending',
                'order_status'   => xlsxMapOrderStatus((string)($p['status'] ?? 'active')),
                'ship_date'      => $p['shipping_date'] ?: '',
                'container_bl'   => $p['container_bl'] ?: '',
                'arrival_date'   => $p['arrival_date'] ?: '',
            ];
        }

        // Top Summary Table (Rows 3..cashAvailRow, Cols B..E)
        $xlsx->setRowHeight($s1, 3, 22);
        $xlsx->setCell($s1, 3, 2, "ملخص الحسابات  ({$primaryCurr})", $stSumTitle);
        $xlsx->fillRangeStyle($s1, 3, 2, 3, 5, $stSumTitle);
        $xlsx->mergeCells($s1, 'B3:E3');

        $xlsx->setRowHeight($s1, 4, 23);
        $xlsx->setCell($s1, 4, 2, 'الشركة', $stSumHeader);
        $xlsx->setCell($s1, 4, 3, 'اجمالي المستلم', $stSumHeader);
        $xlsx->setCell($s1, 4, 4, 'اجمالي الطلبيات', $stSumHeader);
        $xlsx->setCell($s1, 4, 5, 'اجمالي المستحق', $stSumHeader);

        $grandRec = 0.0;
        $grandOrd = 0.0;
        foreach ($subClients as $i => $scName) {
            $r = $sumStartRow + $i;
            $xlsx->setRowHeight($s1, $r, 21);
            $isOdd = ($i % 2 === 0);
            $stT = $isOdd ? $stSumTextOdd : $stSumTextEven;
            $stN = $isOdd ? $stSumNumOdd : $stSumNumEven;

            $recSum = 0.0;
            foreach ($normDeposits as $nd) {
                if ($nd['sub'] === $scName) $recSum += $nd['amt'];
            }
            $ordSum = 0.0;
            foreach ($normProjects as $np) {
                if ($np['sub'] === $scName) $ordSum += $np['total_order'];
            }
            $grandRec += $recSum;
            $grandOrd += $ordSum;

            $xlsx->setCell($s1, $r, 2, $scName, $stT);
            $xlsx->setCell($s1, $r, 3, ['formula' => "SUMIF(\$D\${$dataStartRow}:\$D\${$dataEndRow},B{$r},\$C\${$dataStartRow}:\$C\${$dataEndRow})", 'value' => $recSum], $stN);
            $xlsx->setCell($s1, $r, 4, ['formula' => "SUMIF(\$G\${$dataStartRow}:\$G\${$dataEndRow},B{$r},\${$colTotalOrdLtr}\${$dataStartRow}:\${$colTotalOrdLtr}\${$dataEndRow})", 'value' => $ordSum], $stN);
            $xlsx->setCell($s1, $r, 5, ['formula' => "D{$r}-C{$r}", 'value' => $ordSum - $recSum], $stN);
        }

        // Total Row ("الإجمالي")
        $xlsx->setRowHeight($s1, $totalRow, 23);
        $xlsx->setCell($s1, $totalRow, 2, 'الإجمالي', $stRoseLabel);
        $xlsx->setCell($s1, $totalRow, 3, ['formula' => "SUM(C{$sumStartRow}:C{$sumEndRow})", 'value' => $grandRec], $stTotalBlueNum);
        $xlsx->setCell($s1, $totalRow, 4, ['formula' => "SUM(D{$sumStartRow}:D{$sumEndRow})", 'value' => $grandOrd], $stTotalBlueNum);
        $xlsx->setCell($s1, $totalRow, 5, ['formula' => "SUM(E{$sumStartRow}:E{$sumEndRow})", 'value' => $grandOrd - $grandRec], $stTotalBlueNum);

        // Total Payments Row ("اجمالي المدفوعات")
        $grandPaid = array_sum(array_column($normProjects, 'paid'));
        $xlsx->setRowHeight($s1, $paidTotalRow, 23);
        $xlsx->setCell($s1, $paidTotalRow, 2, 'اجمالي المدفوعات', $stRoseLabel);
        $xlsx->setCell($s1, $paidTotalRow, 3, ['formula' => "SUM({$colPaidLtr}{$dataStartRow}:{$colPaidLtr}{$dataEndRow})", 'value' => $grandPaid], $stCashNum);

        // Available Cash / Client Advances Row ("الكاش المتاح")
        $cashAvailable = $grandRec - $grandPaid;
        $xlsx->setRowHeight($s1, $cashAvailRow, 23);
        $xlsx->setCell($s1, $cashAvailRow, 2, 'الكاش المتاح', $stRoseLabel);
        $xlsx->setCell($s1, $cashAvailRow, 3, ['formula' => "SUM(C{$dataStartRow}:C{$dataEndRow})-SUM({$colPaidLtr}{$dataStartRow}:{$colPaidLtr}{$dataEndRow})", 'value' => $cashAvailable], $stCashNum);
        if ($cashAvailable < -0.001) {
            $xlsx->setCell($s1, $cashAvailRow, 4, 'بند سلفيات العميل (مستحق للشركة)', $stNoteRed);
            $xlsx->fillRangeStyle($s1, $cashAvailRow, 4, $cashAvailRow, 5, $stNoteRed);
            $xlsx->mergeCells($s1, "D{$cashAvailRow}:E{$cashAvailRow}");
        } else {
            $xlsx->setCell($s1, $cashAvailRow, 4, 'رصيد متاح بخزنة العميل', $stNoteGreen);
            $xlsx->fillRangeStyle($s1, $cashAvailRow, 4, $cashAvailRow, 5, $stNoteGreen);
            $xlsx->mergeCells($s1, "D{$cashAvailRow}:E{$cashAvailRow}");
        }

        // Section Banners Row (Row 11)
        $xlsx->setRowHeight($s1, $bannerRow, 20);
        $banners = [
            [1, 5, 'CUSTOMER TRANSACTIONS', $stSecLightBlue],
            [6, 7, 'ORDER INFO', $stSecRose],
            [8, 11 + $off, 'COST BREAKDOWN', $stSecLightBlue],
            [12 + $off, 14 + $off, 'PAYMENT', $stSecRose],
            [15 + $off, 17 + $off, 'STATUS', $stSecMedBlue],
            [18 + $off, 21 + $off, 'DATES & LOGISTICS', $stSecMedBlue],
        ];
        foreach ($banners as [$c1, $c2, $label, $st]) {
            $xlsx->setCell($s1, $bannerRow, $c1, $label, $st);
            $xlsx->fillRangeStyle($s1, $bannerRow, $c1, $bannerRow, $c2, $st);
            $xlsx->mergeCells($s1, SimpleXlsxBuilder::colIndexToLetter($c1) . $bannerRow . ':' . SimpleXlsxBuilder::colIndexToLetter($c2) . $bannerRow);
        }

        // Table Header Row (Row 12)
        $xlsx->setRowHeight($s1, $headerRow, 28);
        $headers = [
            1 => '#',
            2 => 'تاريخ التحويل',
            3 => 'القيمة',
            4 => 'اسم العميل',
            5 => 'المرجع',
            6 => 'اسم الطلبية',
            7 => 'اسم العميل.',
            8 => 'قيمة الطلبية',
        ];
        if ($hasCommission) {
            $headers[9] = 'العمولة';
        }
        $headers[9 + $off]  = 'الشحن';
        $headers[10 + $off] = $hasCommission ? 'المستندات و DHL' : 'المستندات';
        $headers[11 + $off] = $hasCommission ? 'CargoX / سابر' : 'سابر';
        $headers[12 + $off] = 'اجمالي الطلبية';
        $headers[13 + $off] = 'مدفوع من الطلبية';
        $headers[14 + $off] = 'متبقي';
        $headers[15 + $off] = 'حالة الدفع';
        $headers[16 + $off] = 'هل تم الشحن؟';
        $headers[17 + $off] = 'حالة المستندات';
        $headers[18 + $off] = 'حالة الطلبية';
        $headers[19 + $off] = 'تاريخ الشحن';
        $headers[20 + $off] = 'رقم الحاوية / البوليصة';
        $headers[21 + $off] = 'تاريخ الوصول';
        foreach ($headers as $cIdx => $hdrText) {
            $xlsx->setCell($s1, $headerRow, $cIdx, $hdrText, $stTblHdr);
        }

        // Data Rows (Row 13+)
        for ($i = 0; $i < $rowCount; $i++) {
            $r = $dataStartRow + $i;
            $z = $i % 2; // 0 = white, 1 = #EAF2F8
            $xlsx->setRowHeight($s1, $r, 20);

            $dep = $normDeposits[$i] ?? null;
            if ($dep) {
                $xlsx->setCell($s1, $r, 1, $dep['num'], $stDataCenter[$z]);
                $xlsx->setCell($s1, $r, 2, $dep['date'], $stDataCenter[$z]);
                $xlsx->setCell($s1, $r, 3, $dep['amt'], $stDataMoney[$z]);
                $xlsx->setCell($s1, $r, 4, $dep['sub'], $stDataCenter[$z]);
                $xlsx->setCell($s1, $r, 5, $dep['ref'], $stDataText[$z]);
            } else {
                for ($c = 1; $c <= 5; $c++) {
                    $xlsx->setCell($s1, $r, $c, null, $stDataCenter[$z]);
                }
            }

            $proj = $normProjects[$i] ?? null;
            if ($proj) {
                $xlsx->setCell($s1, $r, 6, $proj['title'], $stDataBold[$z]);
                $xlsx->setCell($s1, $r, 7, $proj['sub'], $stDataCenter[$z]);
                $xlsx->setCell($s1, $r, 8, $proj['order_cost'], $stDataMoney[$z]);
                if ($hasCommission) {
                    $xlsx->setCell($s1, $r, 9, $proj['comm_cost'], $stDataMoney[$z]);
                }
                $xlsx->setCell($s1, $r, 9 + $off, $proj['shipping_cost'], $stDataMoney[$z]);
                $xlsx->setCell($s1, $r, 10 + $off, $proj['docs_cost'], $stDataMoney[$z]);
                $xlsx->setCell($s1, $r, 11 + $off, $proj['saber_cost'], $stDataMoney[$z]);
                $xlsx->setCell($s1, $r, $colTotalOrd, ['formula' => "SUM(H{$r}:{$colLastBreakLtr}{$r})", 'value' => $proj['total_order']], $stDataMoneyBold[$z]);
                $xlsx->setCell($s1, $r, $colPaid, $proj['paid'], $stDataMoneyBold[$z]);
                $remStyle = $proj['rem'] > 0.01 ? $stDataMoneyRed[$z] : $stDataMoneyGreen[$z];
                $xlsx->setCell($s1, $r, $colRem, ['formula' => "{$colTotalOrdLtr}{$r}-{$colPaidLtr}{$r}", 'value' => $proj['rem']], $remStyle);
                $xlsx->setCell($s1, $r, 15 + $off, $proj['pay_status'], $badgeStyle($proj['pay_status']));
                $xlsx->setCell($s1, $r, 16 + $off, $proj['ship_status'], $badgeStyle($proj['ship_status']));
                $xlsx->setCell($s1, $r, 17 + $off, $proj['docs_status'], $badgeStyle($proj['docs_status']));
                $xlsx->setCell($s1, $r, 18 + $off, $proj['order_status'], $badgeStyle($proj['order_status']));
                $xlsx->setCell($s1, $r, 19 + $off, $proj['ship_date'], $stDataCenter[$z]);
                $xlsx->setCell($s1, $r, 20 + $off, $proj['container_bl'], $stDataCenter[$z]);
                $xlsx->setCell($s1, $r, 21 + $off, $proj['arrival_date'], $stDataCenter[$z]);
            } else {
                for ($c = 6; $c <= 11 + $off; $c++) {
                    $xlsx->setCell($s1, $r, $c, null, $c >= 8 ? $stDataMoney[$z] : $stDataCenter[$z]);
                }
                $xlsx->setCell($s1, $r, $colTotalOrd, ['formula' => "SUM(H{$r}:{$colLastBreakLtr}{$r})", 'value' => 0], $stDataMoney[$z]);
                $xlsx->setCell($s1, $r, $colPaid, null, $stDataMoney[$z]);
                $xlsx->setCell($s1, $r, $colRem, ['formula' => "{$colTotalOrdLtr}{$r}-{$colPaidLtr}{$r}", 'value' => 0], $stDataMoney[$z]);
                for ($c = 15 + $off; $c <= $lastCol; $c++) {
                    $xlsx->setCell($s1, $r, $c, null, $stDataCenter[$z]);
                }
            }
        }

        $xlsx->setAutoFilter($s1, "A{$headerRow}:{$lastColLtr}{$dataEndRow}");
    };

    $buildExpensesSheet = function () use (
        $xlsx, $client, $expenses, $balances, $advances, $primaryCurr,
        $stTitle, $stSubtitle, $stTblHdr, $stDataCenter, $stDataText, $stDataBold,
        $stDataMoney, $stDataMoneyBold, $stDataMoneyRed, $stTotalBlueNum, $stRoseLabel,
        $stBadgeDone, $stBadgePending
    ) {
        $s2 = $xlsx->addSheet('المصروفات والسلفيات', ['rtl' => true, 'freezeRow' => 5]);
        $xlsx->setColWidths($s2, [
            1 => 6, 2 => 14, 3 => 22, 4 => 22, 5 => 16,
            6 => 16, 7 => 16, 8 => 18, 9 => 32, 10 => 14,
        ]);

        $xlsx->setRowHeight($s2, 1, 26);
        $xlsx->setCell($s2, 1, 1, ($client['company_name'] ?? '') . ' — سجل مصروفات العميل والسلفيات (' . $client['name'] . ')', $stTitle);
        $xlsx->fillRangeStyle($s2, 1, 1, 1, 10, $stTitle);
        $xlsx->mergeCells($s2, 'A1:J1');

        $balStr = [];
        foreach ($balances as $c => $b) $balStr[] = formatMoney($b, $c);
        $advStr = [];
        foreach ($advances as $c => $a) if ($a > 0.001) $advStr[] = formatMoney($a, $c);

        $xlsx->setRowHeight($s2, 2, 20);
        $xlsx->setCell($s2, 2, 1, 'الرصيد المتاح بخزنة العميل: ' . ($balStr ? implode(' | ', $balStr) : '0.00') . '    •    بند سلفيات العميل المستحقة: ' . ($advStr ? implode(' | ', $advStr) : '0.00'), $stSubtitle);
        $xlsx->fillRangeStyle($s2, 2, 1, 2, 10, $stSubtitle);
        $xlsx->mergeCells($s2, 'A2:J2');

        $xlsx->setRowHeight($s2, 4, 26);
        $headers = [
            1 => '#',
            2 => 'التاريخ',
            3 => 'الشغل / الطلبية',
            4 => 'بند الصرف / الجهة',
            5 => 'إجمالي المصروف',
            6 => 'خصم من الخزنة',
            7 => 'من بند السلفيات',
            8 => 'مصدر التمويل',
            9 => 'البيان والملاحظات',
            10 => 'العملة',
        ];
        foreach ($headers as $c => $h) {
            $xlsx->setCell($s2, 4, $c, $h, $stTblHdr);
        }

        $startRow = 5;
        if (empty($expenses)) {
            $xlsx->setCell($s2, $startRow, 1, 'لا توجد مصروفات مسجلة حتى الآن.', $stDataCenter[0]);
            $xlsx->fillRangeStyle($s2, $startRow, 1, $startRow, 10, $stDataCenter[0]);
            $xlsx->mergeCells($s2, "A{$startRow}:J{$startRow}");
            return;
        }

        $sumExp = 0.0;
        $sumSafe = 0.0;
        $sumAdv = 0.0;
        foreach ($expenses as $idx => $e) {
            $r = $startRow + $idx;
            $z = $idx % 2;
            $xlsx->setRowHeight($s2, $r, 20);

            $amt = (float)$e['amount'];
            $pfs = (float)($e['paid_from_safe'] ?? 0);
            $adv = (float)($e['advance_amount'] ?? 0);
            if ($pfs <= 0 && $adv <= 0) {
                $pfs = $amt;
            }
            $sumExp += $amt;
            $sumSafe += $pfs;
            $sumAdv += $adv;

            $isAdv = $adv > 0.01;
            $xlsx->setCell($s2, $r, 1, $idx + 1, $stDataCenter[$z]);
            $xlsx->setCell($s2, $r, 2, $e['transaction_date'], $stDataCenter[$z]);
            $xlsx->setCell($s2, $r, 3, $e['project_title'] ?: 'حساب العميل العام', $stDataBold[$z]);
            $xlsx->setCell($s2, $r, 4, $e['category'], $stDataText[$z]);
            $xlsx->setCell($s2, $r, 5, $amt, $stDataMoneyBold[$z]);
            $xlsx->setCell($s2, $r, 6, $pfs, $stDataMoney[$z]);
            $xlsx->setCell($s2, $r, 7, $adv, $isAdv ? $stDataMoneyRed[$z] : $stDataMoney[$z]);
            $xlsx->setCell($s2, $r, 8, $isAdv ? 'بند سلفيات العميل' : 'خزنة العميل', $isAdv ? $stBadgePending : $stBadgeDone);
            $xlsx->setCell($s2, $r, 9, $e['description'] ?: '-', $stDataText[$z]);
            $xlsx->setCell($s2, $r, 10, $e['currency'] ?: $primaryCurr, $stDataCenter[$z]);
        }

        $endRow = $startRow + count($expenses) - 1;
        $totRow = $endRow + 1;
        $xlsx->setRowHeight($s2, $totRow, 23);
        $xlsx->setCell($s2, $totRow, 1, 'الإجمالي الكلي للمصروفات والسلفيات', $stRoseLabel);
        $xlsx->fillRangeStyle($s2, $totRow, 1, $totRow, 4, $stRoseLabel);
        $xlsx->mergeCells($s2, "A{$totRow}:D{$totRow}");
        $xlsx->setCell($s2, $totRow, 5, ['formula' => "SUM(E{$startRow}:E{$endRow})", 'value' => $sumExp], $stTotalBlueNum);
        $xlsx->setCell($s2, $totRow, 6, ['formula' => "SUM(F{$startRow}:F{$endRow})", 'value' => $sumSafe], $stTotalBlueNum);
        $xlsx->setCell($s2, $totRow, 7, ['formula' => "SUM(G{$startRow}:G{$endRow})", 'value' => $sumAdv], $stTotalBlueNum);
        $xlsx->fillRangeStyle($s2, $totRow, 8, $totRow, 10, $stTotalBlueNum);
        $xlsx->setAutoFilter($s2, "A4:J{$endRow}");
    };

    $buildDepositsSheet = function () use (
        $xlsx, $client, $deposits, $primaryCurr,
        $stTitle, $stSubtitle, $stTblHdr, $stDataCenter, $stDataText, $stDataBold,
        $stDataMoneyBold, $stDataMoneyGreen, $stTotalBlueNum, $stRoseLabel, $stLink
    ) {
        $s3 = $xlsx->addSheet('التحويلات والإيصالات', ['rtl' => true, 'freezeRow' => 5]);
        $xlsx->setColWidths($s3, [
            1 => 6, 2 => 14, 3 => 16, 4 => 10, 5 => 18,
            6 => 22, 7 => 20, 8 => 28, 9 => 24,
        ]);

        $xlsx->setRowHeight($s3, 1, 26);
        $xlsx->setCell($s3, 1, 1, ($client['company_name'] ?? '') . ' — سجل التحويلات المستلمة وإيصالات القبض (' . $client['name'] . ')', $stTitle);
        $xlsx->fillRangeStyle($s3, 1, 1, 1, 9, $stTitle);
        $xlsx->mergeCells($s3, 'A1:I1');

        $xlsx->setRowHeight($s3, 2, 18);
        $xlsx->setCell($s3, 2, 1, 'جميع التحويلات البنكية والدفعات المستلمة من العميل مع أرقام الإيصالات وروابط التحقق الإلكترونية QR', $stSubtitle);
        $xlsx->fillRangeStyle($s3, 2, 1, 2, 9, $stSubtitle);
        $xlsx->mergeCells($s3, 'A2:I2');

        $xlsx->setRowHeight($s3, 4, 26);
        $headers = [
            1 => '#',
            2 => 'تاريخ التحويل',
            3 => 'المبلغ المستلم',
            4 => 'العملة',
            5 => 'اسم العميل / الشركة',
            6 => 'الشغل / الطلبية المرتبطة',
            7 => 'المرجع / رقم الحوالة',
            8 => 'البيان والملاحظات',
            9 => 'رقم الإيصال ورابط QR',
        ];
        foreach ($headers as $c => $h) {
            $xlsx->setCell($s3, 4, $c, $h, $stTblHdr);
        }

        $startRow = 5;
        if (empty($deposits)) {
            $xlsx->setCell($s3, $startRow, 1, 'لا توجد تحويلات مسجلة حتى الآن.', $stDataCenter[0]);
            $xlsx->fillRangeStyle($s3, $startRow, 1, $startRow, 9, $stDataCenter[0]);
            $xlsx->mergeCells($s3, "A{$startRow}:I{$startRow}");
            return;
        }

        $sumDep = 0.0;
        foreach ($deposits as $idx => $d) {
            $r = $startRow + $idx;
            $z = $idx % 2;
            $xlsx->setRowHeight($s3, $r, 20);

            $amt = (float)$d['amount'];
            $sumDep += $amt;
            $sc = trim((string)($d['sub_client'] ?? ($d['project_sub_client'] ?? $client['name'])));
            $ref = trim((string)($d['reference_no'] ?? '')) ?: '-';
            $recUrl = xlsxBuildReceiptUrl($d['receipt_number'] ?? null);
            $recLabel = !empty($d['receipt_number'])
                ? ($recUrl ? 'إيصال ' . $d['receipt_number'] . ' (فتح QR)' : 'إيصال ' . $d['receipt_number'])
                : '-';

            $xlsx->setCell($s3, $r, 1, $idx + 1, $stDataCenter[$z]);
            $xlsx->setCell($s3, $r, 2, $d['transaction_date'], $stDataCenter[$z]);
            $xlsx->setCell($s3, $r, 3, $amt, $stDataMoneyGreen[$z]);
            $xlsx->setCell($s3, $r, 4, $d['currency'] ?: $primaryCurr, $stDataCenter[$z]);
            $xlsx->setCell($s3, $r, 5, $sc, $stDataCenter[$z]);
            $xlsx->setCell($s3, $r, 6, $d['project_title'] ?: 'حساب العميل العام', $stDataBold[$z]);
            $xlsx->setCell($s3, $r, 7, $ref, $stDataCenter[$z]);
            $xlsx->setCell($s3, $r, 8, $d['description'] ?: $d['category'], $stDataText[$z]);
            $xlsx->setCell($s3, $r, 9, $recLabel, $recUrl ? $stLink : $stDataCenter[$z], $recUrl);
        }

        $endRow = $startRow + count($deposits) - 1;
        $totRow = $endRow + 1;
        $xlsx->setRowHeight($s3, $totRow, 23);
        $xlsx->setCell($s3, $totRow, 1, 'الإجمالي الكلي للتحويلات المستلمة', $stRoseLabel);
        $xlsx->fillRangeStyle($s3, $totRow, 1, $totRow, 2, $stRoseLabel);
        $xlsx->mergeCells($s3, "A{$totRow}:B{$totRow}");
        $xlsx->setCell($s3, $totRow, 3, ['formula' => "SUM(C{$startRow}:C{$endRow})", 'value' => $sumDep], $stTotalBlueNum);
        $xlsx->fillRangeStyle($s3, $totRow, 4, $totRow, 9, $stTotalBlueNum);
        $xlsx->setAutoFilter($s3, "A4:I{$endRow}");
    };

    if ($scope === 'expenses') {
        $buildExpensesSheet();
        $buildAccountControlSheet();
    } else {
        $buildAccountControlSheet();
        $buildExpensesSheet();
        $buildDepositsSheet();
    }

    $xlsx->saveToFile($outputPath);
}
