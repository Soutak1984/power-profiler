<?php
declare(strict_types=1);

final class ExportTooLargeException extends RuntimeException
{
}

/**
 * Builds an Excel workbook from the CSV log.
 * Prefers a real .xlsx file. Falls back to Excel 2003 XML when ZipArchive is missing.
 */
final class ExcelExport
{
    public const MAX_ROWS = 1000000;

    private const LETTERS = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K'];

    public static function stream(?string $device, ?int $from, ?int $to, string $downloadName): void
    {
        $count = LogStore::countRows($device, $from, $to);
        if ($count > self::MAX_ROWS) {
            throw new ExportTooLargeException(
                'This range has ' . $count . ' rows. Excel export stops at '
                . self::MAX_ROWS . '. Narrow the range or download CSV.'
            );
        }

        if (class_exists(ZipArchive::class)) {
            self::streamXlsx($device, $from, $to, $downloadName, $count);
            return;
        }
        self::streamXml($device, $from, $to, $downloadName);
    }

    private static function streamXlsx(?string $device, ?int $from, ?int $to, string $downloadName, int $count): void
    {
        $sheet = tempnam(sys_get_temp_dir(), 'pps');
        $xlsx = tempnam(sys_get_temp_dir(), 'ppx');
        if ($sheet === false || $xlsx === false) {
            throw new RuntimeException('Could not create a temporary Excel file');
        }
        @unlink($xlsx);
        $xlsx .= '.xlsx';

        $out = fopen($sheet, 'wb');
        if ($out === false) {
            @unlink($sheet);
            throw new RuntimeException('Could not create a temporary Excel file');
        }

        try {
            $lastRow = $count + 1;
            fwrite($out, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>');
            fwrite($out, '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">');
            fwrite($out, '<dimension ref="A1:K' . $lastRow . '"/>');
            fwrite($out, '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>');
            fwrite($out, '<sheetFormatPr defaultRowHeight="15"/>');
            fwrite($out, '<cols><col min="1" max="1" width="22" customWidth="1"/><col min="2" max="2" width="16" customWidth="1"/><col min="3" max="11" width="18" customWidth="1"/></cols>');
            fwrite($out, '<sheetData>');
            fwrite($out, self::headerRow());

            $rowNumber = 1;
            LogStore::iterate($device, $from, $to, static function (array $row) use ($out, &$rowNumber): void {
                $rowNumber++;
                $fields = LogStore::rowToFields($row);
                $cells = '';
                foreach ($fields as $index => $value) {
                    $ref = self::LETTERS[$index] . $rowNumber;
                    if ($index === 0 || $index === 1) {
                        $cells .= '<c r="' . $ref . '" t="inlineStr"><is><t>'
                            . self::xml($value) . '</t></is></c>';
                    } else {
                        $cells .= '<c r="' . $ref . '"><v>' . $value . '</v></c>';
                    }
                }
                fwrite($out, '<row r="' . $rowNumber . '">' . $cells . '</row>');
            });

            fwrite($out, '</sheetData>');
            fwrite($out, '<autoFilter ref="A1:K' . $lastRow . '"/>');
            fwrite($out, '</worksheet>');
            fclose($out);
            $out = null;

            $zip = new ZipArchive();
            if ($zip->open($xlsx, ZipArchive::CREATE) !== true) {
                throw new RuntimeException('Could not create the Excel file');
            }
            $zip->addFromString('[Content_Types].xml', self::contentTypes());
            $zip->addFromString('_rels/.rels', self::rootRels());
            $zip->addFromString('xl/workbook.xml', self::workbook());
            $zip->addFromString('xl/_rels/workbook.xml.rels', self::workbookRels());
            $zip->addFromString('xl/styles.xml', self::styles());
            if (!$zip->addFile($sheet, 'xl/worksheets/sheet1.xml')) {
                $zip->close();
                throw new RuntimeException('Could not create the Excel file');
            }
            if (!$zip->close()) {
                throw new RuntimeException('Could not create the Excel file');
            }

            clearstatcache(true, $xlsx);
            LogStore::prepareDownload(
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                $downloadName . '.xlsx'
            );
            header('Content-Length: ' . (string) filesize($xlsx));
            readfile($xlsx);
        } finally {
            if (is_resource($out)) {
                fclose($out);
            }
            @unlink($sheet);
            @unlink($xlsx);
        }
    }

    private static function streamXml(?string $device, ?int $from, ?int $to, string $downloadName): void
    {
        LogStore::prepareDownload('application/vnd.ms-excel; charset=utf-8', $downloadName . '.xls');
        echo '<?xml version="1.0" encoding="UTF-8"?>';
        echo '<?mso-application progid="Excel.Sheet"?>';
        echo '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">';
        echo '<Worksheet ss:Name="Power logs"><Table>';
        echo '<Row>';
        foreach (LogStore::COLUMNS as $column) {
            echo '<Cell><Data ss:Type="String">' . self::xml($column) . '</Data></Cell>';
        }
        echo '</Row>';

        $n = 0;
        LogStore::iterate($device, $from, $to, static function (array $row) use (&$n): void {
            $fields = LogStore::rowToFields($row);
            echo '<Row>';
            foreach ($fields as $index => $value) {
                $type = ($index === 0 || $index === 1) ? 'String' : 'Number';
                echo '<Cell><Data ss:Type="' . $type . '">' . self::xml($value) . '</Data></Cell>';
            }
            echo '</Row>';
            $n++;
            if (($n % 500) === 0) {
                flush();
            }
        });

        echo '</Table></Worksheet></Workbook>';
    }

    private static function headerRow(): string
    {
        $cells = '';
        foreach (LogStore::COLUMNS as $index => $column) {
            $ref = self::LETTERS[$index] . '1';
            $cells .= '<c r="' . $ref . '" t="inlineStr" s="1"><is><t>'
                . self::xml($column) . '</t></is></c>';
        }
        return '<row r="1">' . $cells . '</row>';
    }

    private static function xml(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function contentTypes(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>';
    }

    private static function rootRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    private static function workbook(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="Power logs" sheetId="1" r:id="rId1"/></sheets>'
            . '</workbook>';
    }

    private static function workbookRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';
    }

    private static function styles(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts>'
            . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF1F3A2E"/></patternFill></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="2">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
            . '</cellXfs></styleSheet>';
    }
}
