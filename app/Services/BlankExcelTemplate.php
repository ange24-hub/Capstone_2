<?php

namespace App\Services;

use DOMDocument;
use DOMElement;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

/** Populate a private copy of a blank workbook, keeping its print layout and artwork. */
class BlankExcelTemplate
{
    private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    public function fill(string $bytes, array $entries, array $signatures = []): string
    {
        $path = tempnam(sys_get_temp_dir(), 'rbi-form-');
        $zip = new ZipArchive;
        try {
            file_put_contents($path, $bytes);
            if ($zip->open($path) !== true) {
                $this->invalid('Choose an Excel workbook with the .xlsx extension.');
            }
            try {
                $sheetPath = $this->sheetPath($zip);
                $sheet = $this->xml($zip->getFromName($sheetPath));
                $this->fillSheet($sheet, $entries);
                WorksheetSignatures::add($zip, $sheetPath, $sheet, $signatures);
                if (! $zip->addFromString($sheetPath, $sheet->saveXML())) {
                    throw new \RuntimeException('Could not write the template worksheet.');
                }
            } finally {
                $zip->close();
            }
            return file_get_contents($path);
        } finally {
            unlink($path);
        }
    }

    public function inspect(string $path, callable $reader): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            $this->invalid('Choose an Excel workbook with the .xlsx extension.');
        }
        try {
            $sheet = $this->xml($zip->getFromName($this->sheetPath($zip)));
            $this->fillSheet($sheet, []);
            $strings = [];
            $shared = $zip->getFromName('xl/sharedStrings.xml');
            if ($shared !== false) {
                foreach ($this->xml($shared)->getElementsByTagNameNS(self::NS, 'si') as $item) {
                    $strings[] = implode('', array_map(fn ($node) => $node->textContent,
                        iterator_to_array($item->getElementsByTagNameNS(self::NS, 't'))));
                }
            }
            return $reader($sheet, $strings);
        } finally {
            $zip->close();
        }
    }

    public function downloadPages(int $pageCount, string $filename, callable $fill): Response
    {
        if ($pageCount === 1) {
            return response($fill(0), 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="'.$filename.'.xlsx"', 'Cache-Control' => 'no-store']);
        }

        $path = tempnam(sys_get_temp_dir(), 'report-pages-');
        try {
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('Could not prepare the report workbooks.');
            }
            try {
                for ($index = 0; $index < $pageCount; $index++) {
                    $zip->addFromString(sprintf('Form-%04d.xlsx', $index + 1), $fill($index));
                }
            } finally {
                $zip->close();
            }
            return response()->download($path, $filename.'.zip', ['Content-Type' => 'application/zip',
                'Cache-Control' => 'no-store'])->deleteFileAfterSend(true);
        } catch (\Throwable $error) {
            if (is_file($path)) {
                unlink($path);
            }
            throw $error;
        }
    }

    private function sheetPath(ZipArchive $zip): string
    {
        $size = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->statIndex($i);
            $size += $entry['size'];
            if ($zip->numFiles > 256 || $size > 12 * 1024 * 1024) {
                $this->invalid('Use a blank workbook under 12 MB when unpacked.');
            }
            if (str_contains($entry['name'], '..') || str_contains($entry['name'], '\\')
                || preg_match('~(?:vbaProject|activeX/|embeddings/|externalLinks/|connections\.xml|queryTables/|macrosheets/|\.bin$)~i', $entry['name'])) {
                $this->invalid('Use a plain workbook with static labels and formatting.');
            }
        }
        $types = $this->xml($zip->getFromName('[Content_Types].xml'));
        $mainType = '';
        foreach ($types->getElementsByTagName('Default') as $part) {
            if ($part->getAttribute('Extension') === 'xml') {
                $mainType = $part->getAttribute('ContentType');
            }
        }
        foreach ($types->getElementsByTagName('Override') as $part) {
            $type = $part->getAttribute('ContentType');
            if (preg_match('/macroEnabled|vbaProject|activeX|oleObject/i', $type)) {
                $this->invalid('Use an ordinary .xlsx form without embedded programs.');
            }
            if ($part->getAttribute('PartName') === '/xl/workbook.xml') {
                $mainType = $type;
            }
        }
        if ($mainType !== 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml') {
            $this->invalid('Save the template as an Excel workbook (.xlsx).');
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (str_ends_with($name, '.rels')) {
                foreach ($this->xml($zip->getFromName($name))->getElementsByTagName('Relationship') as $rel) {
                    if (strcasecmp($rel->getAttribute('TargetMode'), 'External') === 0) {
                        $this->invalid('Remove external links from the blank template.');
                    }
                }
            }
        }
        $workbook = $this->xml($zip->getFromName('xl/workbook.xml'));
        foreach ($workbook->getElementsByTagNameNS(self::NS, 'definedName') as $defined) {
            if (str_contains($defined->textContent, '(') || str_contains($defined->textContent, '|') || str_contains($defined->textContent, '[')) {
                $this->invalid('Use static cell ranges for named ranges and print areas.');
            }
        }
        $sheets = $workbook->getElementsByTagNameNS(self::NS, 'sheet');
        if ($sheets->length !== 1 || ! in_array($sheets[0]->getAttribute('state'), ['', 'visible'], true)) {
            $this->invalid('Save the form worksheet by itself as a single visible sheet.');
        }
        $id = $sheets[0]->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
        $rels = $this->xml($zip->getFromName('xl/_rels/workbook.xml.rels'));
        foreach ($rels->getElementsByTagName('Relationship') as $rel) {
            $target = $rel->getAttribute('Target');
            if ($rel->getAttribute('Id') === $id && str_ends_with($rel->getAttribute('Type'), '/worksheet')
                && preg_match('~^(?:/xl/)?(worksheets/[A-Za-z0-9_.-]+\.xml)$~D', $target, $match)) {
                return 'xl/'.$match[1];
            }
        }
        $this->invalid('The workbook must contain a standard Excel worksheet.');
    }

    private function fillSheet(DOMDocument $doc, array $entries): void
    {
        $data = $doc->getElementsByTagNameNS(self::NS, 'sheetData')->item(0);
        if (! $data || $doc->getElementsByTagNameNS(self::NS, 'f')->length) {
            $this->invalid('Use a blank form with static text and no worksheet formulas.');
        }
        $rows = [];
        $cells = [];
        foreach ($data->getElementsByTagNameNS(self::NS, 'row') as $row) {
            $rows[(int) $row->getAttribute('r')] = $row;
            foreach ($row->getElementsByTagNameNS(self::NS, 'c') as $cell) {
                $cells[$cell->getAttribute('r')] = $cell;
            }
        }
        $merges = [];
        foreach ($doc->getElementsByTagNameNS(self::NS, 'mergeCell') as $merge) {
            if (preg_match('/^([A-Z]+)(\d+):([A-Z]+)(\d+)$/', $merge->getAttribute('ref'), $m)) {
                $merges[] = [$this->columnNumber($m[1]), (int) $m[2], $this->columnNumber($m[3]), (int) $m[4]];
            }
        }
        foreach ($entries as $ref => $value) {
            preg_match('/^([A-Z]+)(\d+)$/', $ref, $m);
            $col = $this->columnNumber($m[1]);
            $num = (int) $m[2];
            foreach ($merges as [$left, $top, $right, $bottom]) {
                if ($col >= $left && $col <= $right && $num >= $top && $num <= $bottom && ! ($col === $left && $num === $top)) {
                    $this->invalid("Use the top-left cell of the merged area containing $ref.");
                }
            }
            $row = $rows[$num] ?? null;
            if (! $row) {
                $row = $doc->createElementNS(self::NS, 'row');
                $row->setAttribute('r', (string) $num);
                $this->insertOrdered($data, $row, fn ($next) => (int) $next->getAttribute('r') > $num);
                $rows[$num] = $row;
            }
            $cell = $cells[$ref] ?? null;
            if ($cell && trim($cell->textContent) !== '') {
                $this->invalid("Cell $ref already contains a label or value. Choose a blank answer cell.");
            }
            if (! $cell) {
                $cell = $doc->createElementNS(self::NS, 'c');
                $cell->setAttribute('r', $ref);
                $this->insertOrdered($row, $cell, fn ($next) => $next->localName !== 'c' || $this->columnNumber(rtrim($next->getAttribute('r'), '0123456789')) > $col);
            }
            while ($cell->firstChild) {
                $cell->removeChild($cell->firstChild);
            }
            if (is_int($value) || is_float($value)) {
                $cell->removeAttribute('t');
                $cell->appendChild($doc->createElementNS(self::NS, 'v', (string) $value));
                continue;
            }
            $cell->setAttribute('t', 'inlineStr');
            $inline = $cell->appendChild($doc->createElementNS(self::NS, 'is'));
            $text = $inline->appendChild($doc->createElementNS(self::NS, 't'));
            $text->appendChild($doc->createTextNode($value));
        }
        // Excel recomputes the used range when the optional cached dimension is absent.
        $dimension = $doc->getElementsByTagNameNS(self::NS, 'dimension')->item(0);
        $dimension?->parentNode->removeChild($dimension);
    }

    private function insertOrdered(DOMElement $parent, DOMElement $child, callable $before): void
    {
        foreach ($parent->childNodes as $next) {
            if ($next instanceof DOMElement && $before($next)) {
                $parent->insertBefore($child, $next);
                return;
            }
        }
        $parent->appendChild($child);
    }

    protected function columnNumber(string $letters): int
    {
        $number = 0;
        foreach (str_split($letters) as $letter) {
            $number = $number * 26 + ord($letter) - 64;
        }
        return $number;
    }

    private function xml(string|false $xml): DOMDocument
    {
        $doc = new DOMDocument;
        if (! $xml || stripos($xml, '<!DOCTYPE') !== false || ! @$doc->loadXML($xml, LIBXML_NONET)) {
            $this->invalid('The uploaded file is not a readable Excel form.');
        }
        return $doc;
    }

    protected function invalid(string $message): never
    {
        throw ValidationException::withMessages(['workbook' => $message]);
    }
}
