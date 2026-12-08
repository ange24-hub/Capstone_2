<?php

namespace App\Services;

use App\Models\RbiFormVersion;
use DOMDocument;

/** Recognize label/answer pairs and lists with one blank worksheet row per person. */
class RbiTemplateHeadings
{
    private const ALIASES = [
        'barangay name' => 'barangay', 'name of barangay' => 'barangay', 'month' => 'month',
        'for the month of' => 'month', 'household no' => 'household_number', 'name of household head' => 'household_head',
        'family name' => 'member_last_name', 'surname' => 'member_last_name', 'given name' => 'member_first_name',
        'resident name' => 'member_inhabitant_name', 'birth date' => 'member_birth_date', 'birthday' => 'member_birth_date',
        'sex' => 'member_sex', 'address' => 'member_complete_address', 'remarks' => 'member_remarks',
        'date of death' => 'death_death_date', 'deceased name' => 'death_deceased_name',
    ];

    public function detect(DOMDocument $sheet, array $strings, RbiFormVersion $version): array
    {
        $dictionary = self::ALIASES;
        foreach (RbiTemplateWorkbook::fields($version) as $key => $label) {
            $dictionary[$this->normalize($label)] = $key;
            if (str_starts_with($key, 'member_')) {
                $dictionary[$this->normalize(str_replace('Resident · ', '', $label))] = $key;
            }
        }
        $labels = $blanks = [];
        foreach ($sheet->getElementsByTagName('c') as $cell) {
            $ref = $cell->getAttribute('r');
            if (! preg_match('/^([A-Z]+)([1-9][0-9]*)$/D', $ref, $addr)) {
                continue;
            }
            $text = trim($cell->textContent);
            if ($cell->getAttribute('t') === 's') {
                $text = $strings[(int) $text] ?? '';
            }
            if ($text === '') {
                $blanks[$ref] = true;
            } else {
                $labels[(int) $addr[2]][$addr[1]] = $text;
            }
        }
        ksort($labels);
        $merges = [];
        foreach ($sheet->getElementsByTagName('mergeCell') as $merge) {
            [$first, $last] = array_pad(explode(':', $merge->getAttribute('ref')), 2, '');
            $merges[$first] = $last;
        }
        $result = ['members' => 1, 'deaths' => 1, 'cells' => [], 'headings' => []];
        $issues = [];
        $unmatched = [];
        $deathSection = false;
        foreach ($labels as $row => $columns) {
            $titles = array_map(fn ($v) => $this->normalize($v), $columns);
            if (count($titles) === 1 && preg_match('/\b(deceased|deaths)\b/', reset($titles)) && !isset($dictionary[reset($titles)])) {
                $deathSection = true;
                continue;
            }
            if (count($titles) === 1 && preg_match('/\b(residents|inhabitants|members)\b/', reset($titles))) {
                $deathSection = false;
            }
            $deathRow = $deathSection || in_array('date of death', $titles, true);
            $list = [];
            foreach ($titles as $col => $title) {
                $key = $dictionary[$title] ?? null;
                if ($deathRow && in_array($key, ['member_inhabitant_name', 'death_deceased_name'], true)) {
                    $key = 'death_deceased_name';
                }
                if ($key && (str_starts_with($key, 'member_') || str_starts_with($key, 'death_'))) {
                    $list[$col] = $key;
                }
            }
            if ($list) {
                $isDeath = str_starts_with(reset($list), 'death_');
                foreach ($columns as $col => $text) {
                    if (! isset($list[$col]) && isset($blanks[$col.($row + 1)])) {
                        $unmatched[$col.($row + 1)] = ['label' => $text, 'group' => $isDeath ? 'death' : 'member'];
                    } elseif (! isset($list[$col]) || str_starts_with($list[$col], 'death_') !== $isDeath) {
                        $issues[] = $text.' ('.$col.$row.')';
                    }
                }
                $capacity = 0;
                while ($capacity < 100) {
                    $next = $row + $capacity + 1;
                    foreach ($list as $col => $key) {
                        if (! isset($blanks[$col.$next])) {
                            break 2;
                        }
                    }
                    $capacity++;
                }
                if (! $capacity) {
                    $issues[] = 'First answer row under '.implode(', ', $columns);
                }
                $result[$isDeath ? 'deaths' : 'members'] = max(1, $capacity);
                foreach ($list as $col => $key) {
                    $ref = $col.($row + 1);
                    $this->assign($result, $issues, $key, $ref);
                    $result['headings'][$ref] = $columns[$col];
                }
                continue;
            }
            foreach ($titles as $col => $title) {
                $key = $dictionary[$title] ?? null;
                $ref = $col.$row;
                $end = $merges[$ref] ?? $ref;
                $nextColumn = rtrim($end, '0123456789');
                $nextColumn++; // Excel letters progress from Z to AA.
                $answer = $nextColumn.$row;
                if ($key && isset($blanks[$answer])) {
                    $this->assign($result, $issues, $key, $answer);
                } elseif (! $key && ! isset($merges[$ref]) && isset($blanks[$answer])) {
                    $unmatched[$answer] = ['label' => $columns[$col], 'group' => 'report'];
                } elseif ($key || (! isset($merges[$ref]) && (count($titles) > 1 || isset($blanks[$col.($row + 1)])))) {
                    $issues[] = $columns[$col].' ('.$ref.')';
                }
            }
        }
        if (! collect(array_keys($result['cells']))->contains(fn ($k) => str_starts_with($k, 'member_'))) {
            $issues[] = 'Resident list';
        }
        return ['mapping' => $result, 'issues' => array_unique($issues), 'unmatched' => $unmatched];
    }

    private function assign(array &$mapping, array &$issues, string $key, string $ref): void
    {
        if (isset($mapping['cells'][$key])) {
            $issues[] = 'Repeated heading at '.$ref;
            return;
        }
        $mapping['cells'][$key] = $ref;
    }

    private function normalize(string $label): string
    {
        return trim(preg_replace('/[^\pL\pN]+/u', ' ', mb_strtolower($label)));
    }
}
