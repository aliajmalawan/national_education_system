<?php
/**
 * Reading and writing spreadsheet files without any outside library or PHP zip extension:
 *   - .xlsx (Excel) : xlsxWrite() builds a workbook, xlsxRead() returns the first sheet as rows of text
 *   - .csv          : csvReadFile() / csvOutput()
 * Used by AdminCP/data_management.php (bulk import and export).
 */

const XLSX_MAX_UNCOMPRESSED = 40 * 1048576;   // refuse "zip bombs"
const XLSX_MAX_ROWS = 20000;

// ---------------------------------------------------------------- ZIP (store the few parts an .xlsx needs)

/** @param array<string,string> $files path => content */
function zipBuild(array $files) {
    $out = '';
    $central = '';
    $count = 0;
    $dosTime = 0;
    $dosDate = ((2024 - 1980) << 9) | (1 << 5) | 1;
    foreach ($files as $name => $content) {
        $crc = crc32($content);
        $comp = gzdeflate($content, 6);
        $offset = strlen($out);
        $out .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 8, $dosTime, $dosDate, $crc, strlen($comp), strlen($content), strlen($name), 0) . $name . $comp;
        $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 8, $dosTime, $dosDate, $crc, strlen($comp), strlen($content), strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
        $count++;
    }
    return $out . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen($central), strlen($out), 0);
}

/** Returns [name => content] for every file in the archive, or null when it is not a readable zip. */
function zipReadAll($data) {
    $len = strlen($data);
    if ($len < 22 || substr($data, 0, 2) !== 'PK') {
        return null;
    }
    $eocd = strrpos($data, "PK\x05\x06");
    if ($eocd === false || $eocd + 22 > $len) {
        return null;
    }
    $e = unpack('vdisk/vcdisk/ventries/vtotal/Vcdsize/Vcdoffset', substr($data, $eocd + 4, 18));
    if ($e['total'] > 2000) {
        return null;
    }
    $files = [];
    $pos = $e['cdoffset'];
    $budget = XLSX_MAX_UNCOMPRESSED;
    for ($i = 0; $i < $e['total']; $i++) {
        if (substr($data, $pos, 4) !== "PK\x01\x02") {
            return null;
        }
        $h = unpack('vvmade/vvneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnlen/velen/vclen', substr($data, $pos + 4, 42));
        $name = substr($data, $pos + 46, $h['nlen']);
        $localOffset = unpack('V', substr($data, $pos + 42, 4))[1];
        $pos += 46 + $h['nlen'] + $h['elen'] + $h['clen'];
        if (substr($name, -1) === '/') {
            continue;
        }
        if ($h['usize'] > $budget) {
            return null;
        }
        $budget -= $h['usize'];
        if (substr($data, $localOffset, 4) !== "PK\x03\x04") {
            return null;
        }
        $l = unpack('vnlen/velen', substr($data, $localOffset + 26, 4));
        $raw = substr($data, $localOffset + 30 + $l['nlen'] + $l['elen'], $h['csize']);
        if ($h['method'] === 0) {
            $files[$name] = $raw;
        } elseif ($h['method'] === 8) {
            $x = @gzinflate($raw, $h['usize'] + 1024);
            if ($x === false) {
                return null;
            }
            $files[$name] = $x;
        } else {
            return null;
        }
    }
    return $files;
}

// ---------------------------------------------------------------- XLSX

function xlsxColumnName($index) {
    $s = '';
    for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
        $s = chr(65 + ($n - 1) % 26) . $s;
    }
    return $s;
}

function xlsxColumnIndex($ref) {
    preg_match('/^[A-Z]+/', strtoupper($ref), $m);
    $n = 0;
    foreach (str_split($m[0] ?? 'A') as $ch) {
        $n = $n * 26 + (ord($ch) - 64);
    }
    return $n - 1;
}

function xlsxEscape($v) {
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $v);
    return htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

/**
 * Builds an .xlsx file.
 * @param array<string,array> $sheets sheet name => rows (first row is the heading row); every value is written as text
 * @param array<string,array> $widths optional sheet name => [column index => width]
 */
function xlsxWrite(array $sheets, array $widths = []) {
    $names = array_keys($sheets);
    $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
    $wb = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
    $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
    $files = [];
    foreach ($names as $i => $name) {
        $n = $i + 1;
        $ct .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $safe = xlsxEscape(mb_substr(preg_replace('/[\\\\\/?*\[\]:]/', ' ', $name), 0, 31));
        $wb .= '<sheet name="' . $safe . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
        $rels .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><sheetFormatPr defaultRowHeight="15"/>';
        if (!empty($widths[$name])) {
            $xml .= '<cols>';
            foreach ($widths[$name] as $ci => $w) {
                $xml .= '<col min="' . ($ci + 1) . '" max="' . ($ci + 1) . '" width="' . (float) $w . '" customWidth="1"/>';
            }
            $xml .= '</cols>';
        }
        $xml .= '<sheetData>';
        foreach (array_values($sheets[$name]) as $ri => $row) {
            $xml .= '<row r="' . ($ri + 1) . '">';
            foreach (array_values($row) as $ci => $val) {
                if ($val === null || $val === '') {
                    continue;
                }
                $xml .= '<c r="' . xlsxColumnName($ci) . ($ri + 1) . '" t="inlineStr" s="' . ($ri === 0 ? 1 : 2) . '"><is><t xml:space="preserve">' . xlsxEscape($val) . '</t></is></c>';
            }
            $xml .= '</row>';
        }
        $xml .= '</sheetData></worksheet>';
        $files['xl/worksheets/sheet' . $n . '.xml'] = $xml;
    }
    $ct .= '</Types>';
    $wb .= '</sheets></workbook>';
    $rels .= '<Relationship Id="rId' . (count($names) + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
    $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts>'
        . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF001C3E"/><bgColor indexed="64"/></patternFill></fill></fills>'
        . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="49" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyNumberFormat="1"/><xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>'
        . '</styleSheet>';
    $root = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>';
    return zipBuild(['[Content_Types].xml' => $ct, '_rels/.rels' => $root, 'xl/workbook.xml' => $wb, 'xl/_rels/workbook.xml.rels' => $rels, 'xl/styles.xml' => $styles] + $files);
}

/**
 * Reads the first sheet of an .xlsx file. Returns ['rows' => [[text, ...], ...]] or ['error' => message].
 * Formulas are never calculated: only the stored value of each cell is read.
 */
function xlsxRead($path) {
    $data = @file_get_contents($path);
    $files = $data === false ? null : zipReadAll($data);
    if (!$files || !isset($files['xl/workbook.xml'])) {
        return ['error' => 'This file is not a valid Excel (.xlsx) workbook. Please save it as .xlsx or .csv and try again.'];
    }
    $load = function ($xml) {
        $prev = libxml_use_internal_errors(true);
        $x = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        return $x ?: null;
    };
    // find the first sheet
    $sheetPath = 'xl/worksheets/sheet1.xml';
    $wb = $load($files['xl/workbook.xml']);
    $rels = isset($files['xl/_rels/workbook.xml.rels']) ? $load($files['xl/_rels/workbook.xml.rels']) : null;
    if ($wb && $rels) {
        $sheetEls = $wb->xpath("//*[local-name()='sheet']");
        if ($sheetEls) {
            $rid = (string) ($sheetEls[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'] ?? '');
            foreach ($rels->xpath("//*[local-name()='Relationship']") ?: [] as $rel) {
                if ((string) $rel['Id'] === $rid) {
                    $t = (string) $rel['Target'];
                    $sheetPath = ltrim(strpos($t, '/') === 0 ? $t : 'xl/' . $t, '/');
                    break;
                }
            }
        }
    }
    if (!isset($files[$sheetPath])) {
        return ['error' => 'The first sheet of this workbook could not be read.'];
    }
    $shared = [];
    if (isset($files['xl/sharedStrings.xml']) && ($ss = $load($files['xl/sharedStrings.xml']))) {
        foreach ($ss->xpath("//*[local-name()='si']") ?: [] as $si) {
            $txt = '';
            foreach ($si->xpath(".//*[local-name()='t']") ?: [] as $t) {
                $txt .= (string) $t;
            }
            $shared[] = $txt;
        }
    }
    $sheet = $load($files[$sheetPath]);
    if (!$sheet) {
        return ['error' => 'The first sheet of this workbook could not be read.'];
    }
    $rows = [];
    foreach ($sheet->xpath("//*[local-name()='sheetData']/*[local-name()='row']") ?: [] as $row) {
        $cells = [];
        $next = 0;
        foreach ($row->xpath("*[local-name()='c']") ?: [] as $c) {
            $idx = isset($c['r']) ? xlsxColumnIndex((string) $c['r']) : $next;
            $next = $idx + 1;
            $type = (string) ($c['t'] ?? '');
            $val = '';
            if ($type === 'inlineStr') {
                foreach ($c->xpath(".//*[local-name()='t']") ?: [] as $t) {
                    $val .= (string) $t;
                }
            } else {
                $vEl = $c->xpath("*[local-name()='v']");
                $v = $vEl ? (string) $vEl[0] : '';
                if ($type === 's') {
                    $val = $shared[(int) $v] ?? '';
                } elseif ($type === 'b') {
                    $val = $v === '1' ? 'TRUE' : 'FALSE';
                } else {
                    $val = $v;
                    if ($type === '' || $type === 'n') {
                        // 3001234567.0 style numbers: drop a pointless ".0"
                        if (preg_match('/^-?\d+\.0+$/', $v)) {
                            $val = preg_replace('/\.0+$/', '', $v);
                        }
                    }
                }
            }
            $cells[$idx] = trim($val);
            if ($idx > 200) {
                return ['error' => 'This sheet has too many columns.'];
            }
        }
        $line = [];
        $max = $cells ? max(array_keys($cells)) : -1;
        for ($i = 0; $i <= $max; $i++) {
            $line[] = $cells[$i] ?? '';
        }
        $rows[] = $line;
        if (count($rows) > XLSX_MAX_ROWS) {
            return ['error' => 'This sheet has more than ' . XLSX_MAX_ROWS . ' rows. Please split the file.'];
        }
    }
    return ['rows' => $rows];
}

// ---------------------------------------------------------------- CSV

/** Reads a CSV file (comma, semicolon or tab separated; UTF-8 or Windows-1252). Returns ['rows' => ...] or ['error' => ...]. */
function csvReadFile($path) {
    $raw = @file_get_contents($path);
    if ($raw === false) {
        return ['error' => 'The file could not be read.'];
    }
    if (strpos($raw, "\0") !== false) {
        return ['error' => 'This does not look like a CSV text file. If it is an Excel file, please save it as .xlsx.'];
    }
    if (substr($raw, 0, 3) === "\xEF\xBB\xBF") {
        $raw = substr($raw, 3);
    }
    if (!mb_check_encoding($raw, 'UTF-8')) {
        $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
    }
    $firstLine = strtok($raw, "\n") ?: '';
    $best = ',';
    $bestCount = -1;
    foreach ([',', ';', "\t"] as $d) {
        $n = substr_count($firstLine, $d);
        if ($n > $bestCount) {
            $bestCount = $n;
            $best = $d;
        }
    }
    $fh = fopen('php://temp', 'r+');
    fwrite($fh, $raw);
    rewind($fh);
    $rows = [];
    while (($r = fgetcsv($fh, 0, $best, '"', '')) !== false) {
        if ($r === [null]) {
            continue;
        }
        $rows[] = array_map(fn($v) => trim((string) $v), $r);
        if (count($rows) > XLSX_MAX_ROWS) {
            fclose($fh);
            return ['error' => 'This file has more than ' . XLSX_MAX_ROWS . ' rows. Please split the file.'];
        }
    }
    fclose($fh);
    return ['rows' => $rows];
}

/** A cell value that is safe to open in Excel: text that could run as a formula is turned into plain text. */
function exportSafeCell($v) {
    $v = (string) $v;
    if ($v !== '' && strpos("=+-@\t\r", $v[0]) !== false && !preg_match('/^[+-]?[0-9][0-9 ().-]*$/', $v)) {
        return "'" . $v;
    }
    return $v;
}

/** CSV text (UTF-8 with a byte-order mark so Excel shows Urdu and other names correctly). */
function csvBuild(array $rows) {
    $fh = fopen('php://temp', 'r+');
    foreach ($rows as $r) {
        fputcsv($fh, array_map('exportSafeCell', $r), ',', '"', '');
    }
    rewind($fh);
    $csv = stream_get_contents($fh);
    fclose($fh);
    return "\xEF\xBB\xBF" . $csv;
}
