<?php

namespace App\Services;

use App\Models\RegistryReportSubmission;
use Dompdf\Adapter\CPDF;
use Dompdf\Dompdf;

class RegistrySnapshotPdf
{
    // Character widths for the 19 registry fields, in their published order.
    private const WIDTHS = [8, 7, 12, 13, 11, 6, 12, 11, 13, 9, 5, 5, 8, 12, 9, 11, 15, 9, 13];

    public function build(RegistryReportSubmission $submission): string
    {
        $engine = new Dompdf();
        $pdf = new CPDF('legal', 'landscape', $engine);
        $font = $engine->getFontMetrics()->getFont('DejaVu Sans Mono');
        $heading = $engine->getFontMetrics()->getFont('DejaVu Sans', 'bold');
        $left = 20;
        $width = $pdf->get_width() - 2 * $left;
        $cellWidths = array_map(fn ($n) => 4 + $n * ($width - 4 * count(self::WIDTHS)) / array_sum(self::WIDTHS), self::WIDTHS);
        $fontSize = ($cellWidths[0] - 4) / (self::WIDTHS[0] * $pdf->get_text_width('M', $font, 1));
        $lineHeight = $fontSize * 1.35;
        $teal = [.08, .28, .24];
        $bottom = $pdf->get_height() - 28;
        $meta = $submission->reference().'  |  As of '.$submission->as_of->timezone('Asia/Manila')->format('M j, Y g:i A').'  |  '.number_format($submission->record_count).' residents';
        $byline = 'Submitted by '.($submission->submitter?->name ?? 'Account unavailable').'  |  '.$submission->submitted_at->timezone('Asia/Manila')->format('M j, Y g:i A');

        $drawLines = function (array $cells, int $offset, int $length, float $y, array $color) use ($pdf, $font, $fontSize, $left, $cellWidths, $lineHeight) {
            $x = $left;
            foreach ($cells as $index => $lines) {
                foreach (array_slice($lines, $offset, $length) as $i => $line) {
                    $pdf->text($x + 2, $y + 2 + $i * $lineHeight, $line, $font, $fontSize, $color);
                }
                $x += $cellWidths[$index];
            }
        };
        $headers = $this->wrapCells(array_values(RegistryReportSubmission::COLUMNS));
        $pageHeader = function () use ($pdf, $heading, $teal, $submission, $meta, $byline, $left, $width, $headers, $lineHeight, $drawLines) {
            $pdf->text($left, 12, 'Municipality of Tomas Oppus   /   Southern Leyte   /   Region VIII', $heading, 8, $teal);
            $pdf->text($left, 27, $submission->scopeLabel().' — Barangay '.$submission->barangay_name, $heading, 14, $teal);
            $pdf->text($left, 49, $meta, $heading, 8);
            $pdf->text($left, 62, $byline, $heading, 8);
            $lines = max(array_map('count', $headers));
            $height = 5 + $lines * $lineHeight;
            $pdf->filled_rectangle($left, 79, $width, $height, $teal);
            $drawLines($headers, 0, $lines, 79, [1, 1, 1]);
            return 79 + $height;
        };
        $firstRowY = $pageHeader();
        $y = $firstRowY;
        foreach ($submission->snapshot ?? [] as $index => $row) {
            $cells = $this->wrapCells(RegistryReportSubmission::displayRow($row));
            $lines = max(array_map('count', $cells));
            $offset = 0;
            while ($offset < $lines) {
                $available = (int) floor(($bottom - $y - 5) / $lineHeight);
                if ($available < 1 || ($offset === 0 && $lines > $available && $y > $firstRowY)) {
                    $pdf->new_page();
                    $y = $pageHeader();
                    $available = (int) floor(($bottom - $y - 5) / $lineHeight);
                }
                $length = min($available, $lines - $offset);
                $height = 5 + $length * $lineHeight;
                if ($index % 2 === 0) {
                    $pdf->filled_rectangle($left, $y, $width, $height, [.95, .97, .96]);
                }
                $drawLines($cells, $offset, $length, $y, [.08, .14, .12]);
                $y += $height;
                $offset += $length;
            }
        }
        $pdf->page_text($left, $bottom + 8, $submission->reference().'    |    Page {PAGE_NUM} of {PAGE_COUNT}', $heading, 8, $teal);
        return $pdf->output();
    }

    private function wrapCells(array $values): array
    {
        $cells = [];
        foreach ($values as $index => $value) {
            $width = self::WIDTHS[$index];
            $lines = [];
            foreach (preg_split('/\R/u', (string) $value) as $paragraph) {
                preg_match_all('/.{1,'.$width.'}(?=\s|$)|.{1,'.$width.'}/u', trim($paragraph), $matches);
                array_push($lines, ...array_map('trim', $matches[0] ?: ['']));
            }
            $cells[] = $lines;
        }
        return $cells;
    }
}
