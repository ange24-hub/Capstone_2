<?php

namespace App\Services;

use App\Models\RegistryReportSubmission;
use RuntimeException;
use ZipArchive;

class RegistrySnapshotWord
{
    private const WIDTHS = [760, 760, 1100, 1200, 1050, 640, 1140, 970, 1110, 960, 560, 640, 890, 1250, 950, 1050, 1310, 870, 1270];

    public function build(RegistryReportSubmission $submission): string
    {
        $body = $this->paragraph('Republic of the Philippines · Region VIII · Province of Southern Leyte', 18);
        $body .= $this->paragraph('Municipality of Tomas Oppus', 20, true);
        $body .= $this->paragraph($submission->scopeLabel().' — Barangay '.$submission->barangay_name, 30, true);
        $body .= $this->paragraph($submission->reference().' · '.number_format($submission->record_count).' residents · As of '.$submission->as_of->timezone('Asia/Manila')->format('M j, Y g:i A'), 18);
        $body .= $this->paragraph('Submitted by '.($submission->submitter?->name ?? 'Account unavailable').' · '.$submission->submitted_at->timezone('Asia/Manila')->format('M j, Y g:i A'), 18);
        $grid = implode('', array_map(fn ($w) => '<w:gridCol w:w="'.$w.'"/>', self::WIDTHS));
        $borders = '';
        foreach (['top', 'left', 'bottom', 'right', 'insideH', 'insideV'] as $edge) {
            $borders .= '<w:'.$edge.' w:val="single" w:sz="4" w:color="999999"/>';
        }
        $body .= '<w:tbl><w:tblPr><w:tblW w:w="'.array_sum(self::WIDTHS).'" w:type="dxa"/><w:tblBorders>'.$borders.'</w:tblBorders><w:tblLayout w:type="fixed"/></w:tblPr><w:tblGrid>'.$grid.'</w:tblGrid>';
        $body .= $this->tableRow(array_values(RegistryReportSubmission::COLUMNS), true);
        foreach ($submission->snapshot ?? [] as $row) {
            $body .= $this->tableRow(RegistryReportSubmission::displayRow($row));
        }
        $body .= '</w:tbl><w:sectPr><w:pgSz w:w="20160" w:h="12240" w:orient="landscape"/><w:pgMar w:top="540" w:right="540" w:bottom="540" w:left="540" w:header="240" w:footer="240" w:gutter="0"/></w:sectPr>';

        $path = tempnam(sys_get_temp_dir(), 'registry-word-');
        if ($path === false) {
            throw new RuntimeException('Could not create the Word document.');
        }
        try {
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not open the Word document.');
            }
            $zip->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
            $zip->addFromString('_rels/.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
            $zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'.$body.'</w:body></w:document>');
            if (!$zip->close() || ($bytes = file_get_contents($path)) === false) {
                throw new RuntimeException('Could not finish the Word document.');
            }
            return $bytes;
        } finally {
            unlink($path);
        }
    }

    private function tableRow(array $cells, bool $header = false): string
    {
        $xml = $header ? '<w:tr><w:trPr><w:tblHeader/></w:trPr>' : '<w:tr>';
        foreach ($cells as $index => $cell) {
            $xml .= '<w:tc><w:tcPr><w:tcW w:w="'.self::WIDTHS[$index].'" w:type="dxa"/></w:tcPr>'
                .$this->paragraph((string) $cell, 14, $header).'</w:tc>';
        }
        return $xml.'</w:tr>';
    }

    private function paragraph(string $text, int $size, bool $bold = false): string
    {
        $text = htmlspecialchars($text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');
        return '<w:p><w:pPr><w:spacing w:after="35"/></w:pPr><w:r><w:rPr>'.($bold ? '<w:b/>' : '')
            .'<w:sz w:val="'.$size.'"/></w:rPr><w:t xml:space="preserve">'.$text.'</w:t></w:r></w:p>';
    }
}
