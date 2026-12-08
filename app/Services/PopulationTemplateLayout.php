<?php

namespace App\Services;

use App\Models\PopulationReportTemplate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PopulationTemplateLayout
{
    public function __construct(private BlankExcelTemplate $excel, private PopulationSpreadsheet $spreadsheet) {}

    private const META = [
        'barangay' => 'Barangay', 'region' => 'Region', 'province' => 'Province', 'municipality' => 'City/Municipality',
        'year' => 'Reporting year', 'semester' => 'Semester',
        'date' => 'Date accomplished', 'prepared' => 'Prepared by', 'submitted' => 'Submitted by',
        'population' => 'Total population', 'households' => 'Total households', 'families' => 'Total families',
        'seniors' => 'Senior citizens', 'pwd' => 'Persons with disability',
        'male' => 'Male population', 'female' => 'Female population', 'unspecified' => 'Sex unspecified',
    ];
    private const COLUMNS = ['male' => 'Male', 'female' => 'Female', 'total' => 'Total', 'remarks' => 'Remarks'];

    private function emptyReport(): array
    {
        return ['generatedAt' => now(), 'totalRecords' => 0, 'totalFamilies' => 0, 'totalHouseholds' => 0,
            'totalSeniors' => 0, 'totalPwd' => 0, 'totalBarangays' => 1, 'coverage' => collect(), 'detailGroups' => collect(),
            'sex' => ['Male' => 0, 'Female' => 0, 'Not specified / other' => 0],
            'ages' => ['0–4' => 0, '5–17' => 0, '18–59' => 0, '60+' => 0, 'Unknown / invalid birth date' => 0]];
    }

    private function indicators(): array
    {
        $form = (new PopulationMonitoringReport)->build(collect(), $this->emptyReport(), collect());
        return [...array_column($form['ages'], 'label'), 'Age not recorded / invalid', 'Total registered residents', ...array_column($form['sectors'], 'label')];
    }

    public function fields(string $section): array
    {
        $fields = self::META;
        if ($section === 'summary') {
            foreach ($this->indicators() as $label) {
                foreach (self::COLUMNS as $column => $title) {
                    $fields['indicator.'.Str::slug($label).'.'.$column] = $label.' · '.$title;
                }
            }
        } else {
            foreach ($this->spreadsheet->templateTable($this->emptyReport(), $section)['headings'] as $i => $heading) {
                $fields['row.'.$i] = $heading.' (report row)';
            }
        }
        return $fields;
    }

    public function sample(string $section): string
    {
        $rows = [['Population report – defense sample'], ['Barangay', '', 'Reporting year', ''], ['Semester', '']];
        if ($section === 'summary') {
            $rows[] = ['Total population', ''];
            $rows[] = ['Total households', ''];
            $rows[] = ['Total families', ''];
            $rows[] = ['Indicator', 'Male', 'Female', 'Total', 'Remarks'];
            foreach ($this->indicators() as $label) {
                $rows[] = [$label, '', '', '', ''];
            }
            $rows[] = ['Prepared by', '', 'Submitted by', ''];
        } else {
            $headings = $this->spreadsheet->templateTable($this->emptyReport(), $section)['headings'];
            $rows[] = $headings;
            $rows = array_merge($rows, array_fill(0, 15, array_fill(0, count($headings), '')));
        }
        return $this->spreadsheet->blankTemplate($rows);
    }

    public function detect(string $path, string $section): array
    {
        return $this->excel->inspect($path, function ($sheet, $strings) use ($section) {
            $rows = $blanks = [];
            foreach ($sheet->getElementsByTagName('c') as $cell) {
                if (! preg_match('/^([A-Z]+)(\d+)$/D', $cell->getAttribute('r'), $m)) continue;
                $text = trim($cell->textContent);
                if ($cell->getAttribute('t') === 's') $text = trim($strings[(int) $text] ?? '');
                if ($text === '') $blanks[$m[1].$m[2]] = true;
                else $rows[(int) $m[2]][$m[1]] = $text;
            }
            ksort($rows);
            $merged = [];
            foreach ($sheet->getElementsByTagName('mergeCell') as $merge) {
                if (preg_match('/^([A-Z]+\d+):([A-Z]+)\d+$/D', $merge->getAttribute('ref'), $bounds)) {
                    $merged[$bounds[1]] = $bounds[2];
                }
            }
            $cells = $unknown = $matrix = $unmatchedColumns = [];
            $capacity = 1;
            $meta = array_flip(array_map([Str::class, 'slug'], self::META)) + [
                'year' => 'year', 'total-no-of-barangay-inhabitants' => 'population', 'total-inhabitants' => 'population',
                'total-no-of-families' => 'families', 'total-no-of-households' => 'households', 'barangay-name' => 'barangay'];
            $indicators = array_flip(array_map([Str::class, 'slug'], $this->indicators()));
            $detail = $section === 'summary' ? [] : array_flip(array_map([Str::class, 'slug'],
                $this->spreadsheet->templateTable($this->emptyReport(), $section)['headings']));
            foreach ($rows as $r => $labels) {
                $keys = array_map([Str::class, 'slug'], $labels);
                if ($section === 'summary' && array_intersect($keys, ['indicator','indicators','age-group','age-bracket','sector'])
                    && array_intersect($keys, array_keys(self::COLUMNS))) {
                    $matrix = array_intersect($keys, array_keys(self::COLUMNS));
                    $unmatchedColumns = array_diff($keys, ['indicator','indicators','age-group','age-bracket','sector'], array_keys(self::COLUMNS));
                    continue;
                }
                if ($detail && count(array_intersect($keys, array_keys($detail))) >= 2) {
                    $capacity = 0;
                    foreach ($keys as $col => $key) {
                        $ref = $col.($r + 1);
                        if (isset($detail[$key])) $cells[$ref] = 'row.'.$detail[$key];
                        else $unknown[$ref] = $labels[$col];
                    }
                    while ($capacity < 1000) {
                        foreach ($keys as $col => $_) {
                            if (! isset($blanks[$col.($r + $capacity + 1)])) break 2;
                        }
                        $capacity++;
                    }
                    $capacity = max(1, $capacity);
                    continue;
                }
                foreach ($keys as $col => $key) {
                    if ($matrix && isset($indicators[$key])) {
                        foreach ($matrix as $target => $metric) $cells[$target.$r] = 'indicator.'.$key.'.'.$metric;
                        foreach ($unmatchedColumns as $target => $heading) $unknown[$target.$r] = $labels[$col].' · '.$heading;
                        continue;
                    }
                    $next = $merged[$col.$r] ?? $col;
                    $next++;
                    $ref = $next.$r;
                    if (isset($meta[$key]) && ! isset($labels[$next])) {
                        $cells[$ref] = $meta[$key];
                    } elseif (isset($blanks[$ref]) && ! isset($labels[$next])) {
                        if ($matrix && count($labels) === 1 && count(array_filter(array_keys($matrix), fn ($target) => isset($blanks[$target.$r]))) >= 2) {
                            foreach ($matrix as $target => $metric) $unknown[$target.$r] = $labels[$col].' · '.self::COLUMNS[$metric];
                        } else {
                            $unknown[$ref] = $labels[$col];
                        }
                    }
                }
            }
            return ['cells' => $cells, 'capacity' => $capacity, 'unknown' => $unknown];
        });
    }

    public function validateMapping(string $section, string $bytes, array $mapping): void
    {
        $counts = array_diff(array_values($mapping['cells']), ['barangay','region','province','municipality','year','semester','date','prepared','submitted']);
        if (! $counts || ($section !== 'summary' && ! collect($counts)->contains(fn ($k) => str_starts_with($k, 'row.')))) {
            throw ValidationException::withMessages(['mapping' => 'Match at least one report value or list column before using this template.']);
        }
        $this->excel->fill($bytes, $this->entries($mapping, [], []));
    }

    private function entries(array $mapping, array $values, array $rows): array
    {
        $entries = [];
        foreach ($mapping['cells'] as $ref => $key) {
            if (! preg_match('/^([A-Z]{1,3})([1-9][0-9]{0,6})$/D', $ref, $m)
                || (strlen($m[1]) === 3 && strcmp($m[1], 'XFD') > 0)) {
                throw ValidationException::withMessages(['mapping' => 'Use cell addresses such as B4.']);
            }
            $list = str_starts_with($key, 'row.');
            for ($i = 0; $i < ($list ? $mapping['capacity'] : 1); $i++) {
                $number = (int) $m[2] + $i;
                $target = $m[1].$number;
                if ($number > 1048576 || isset($entries[$target])) {
                    throw ValidationException::withMessages(['mapping' => 'Overlapping or out-of-range answer at '.$target.'.']);
                }
                $entries[$target] = $list ? ($rows[$i][substr($key, 4)] ?? '') : ($values[$key] ?? '');
            }
        }
        return $entries;
    }

    public function download(PopulationReportTemplate $template, array $report, string $section, string $filename)
    {
        $form = $report['monitoring'] ?? [];
        $values = ['barangay' => $form['barangay'] ?? preg_replace('/^Barangay /', '', $report['scopeLabel']),
            'region' => 'VIII', 'province' => 'Southern Leyte', 'municipality' => 'Tomas Oppus',
            'year' => $form['year'] ?? $report['report_year'], 'semester' => $form['semester'] ?? $report['semester'],
            'date' => $report['generatedAt']->format('Y-m-d'), 'prepared' => $form['preparedBy'] ?? '',
            'submitted' => $form['submittedBy'] ?? '', 'population' => $report['totalRecords'],
            'households' => $report['totalHouseholds'], 'families' => $report['totalFamilies'] ?: ($report['totalRecords'] ? 'Not yet identified' : 'Not yet encoded'),
            'seniors' => $report['totalSeniors'], 'pwd' => $report['totalPwd'], 'male' => $report['sex']['Male'],
            'female' => $report['sex']['Female'], 'unspecified' => $report['sex']['Not specified / other']];
        $rows = [];
        if ($section === 'summary') {
            $total = ['label' => 'Total registered residents', 'male' => $values['male'], 'female' => $values['female'],
                'total' => $values['population'], 'unspecified' => $values['unspecified']];
            $unknown = ['label' => 'Age not recorded / invalid', 'male' => 0, 'female' => 0, 'total' => 0];
            foreach ([$unknown, ...$form['ages'], $total, ...$form['sectors']] as $row) {
                foreach (self::COLUMNS as $column => $_) {
                    $value = $column === 'remarks' ? PopulationMonitoringReport::sectorRemarks($row)
                        : (($row['available'] ?? true) ? ($row[$column] ?? '') : '—');
                    $values['indicator.'.Str::slug($row['label']).'.'.$column] = $value;
                }
            }
        } else {
            $rows = $this->spreadsheet->templateTable($report, $section)['rows'];
        }
        $bytes = base64_decode($template->workbook);
        $mapping = $template->mapping;
        $size = $mapping['capacity'];
        $pictures = [];
        foreach ($mapping['cells'] as $cell => $field) {
            if (isset($report['signatures'][$field]['image'])) {
                $uri = SignatureImage::forReport($report['signatures'][$field]['image']);
                $pictures[$cell] = base64_decode(substr($uri, 22));
            }
        }
        return $this->excel->downloadPages(max(1, (int) ceil(count($rows) / $size)), $filename,
            fn ($page) => $this->excel->fill($bytes, $this->entries($mapping, $values, array_slice($rows, $page * $size, $size)), $pictures));
    }
}
