<?php

namespace App\Services;

use App\Models\BarangayRbiUpdate;
use App\Models\RbiFormVersion;
use App\Models\RbiWorkbookTemplate;
use Symfony\Component\HttpFoundation\Response;

class RbiTemplateWorkbook extends BlankExcelTemplate
{
    public static function fields(RbiFormVersion $version): array
    {
        $fields = ['barangay' => 'Barangay', 'month' => 'Reporting month', 'household_head' => 'Household head',
            'household_number' => 'Household number', 'as_of_date' => 'Date accomplished',
            'prepared_by' => 'Prepared by', 'certified_by' => 'Certified by', 'attested_by' => 'Verified by'];
        foreach (['inhabitant_name' => 'Full name'] + $version->memberFields() as $key => $label) {
            $fields['member_'.$key] = 'Resident · '.$label;
        }
        return $fields + ['death_deceased_name' => 'Deceased · Full name', 'death_death_date' => 'Deceased · Date of death'];
    }

    public static function demoMapping(): array
    {
        return ['members' => 3, 'deaths' => 2, 'cells' => ['barangay' => 'B4', 'month' => 'D4',
            'household_head' => 'B5', 'household_number' => 'D5', 'member_last_name' => 'A9',
            'member_first_name' => 'B9', 'member_birth_date' => 'C9', 'member_occupation' => 'D9',
            'death_deceased_name' => 'A15', 'death_death_date' => 'B15', 'prepared_by' => 'B18']];
    }

    public static function sampleData(RbiFormVersion $version): array
    {
        $member = array_fill_keys(array_keys($version->memberFields()), 'Sample');
        return [
            'barangay' => 'Sample Barangay', 'month' => 'January 2027', 'household_head' => 'Alex Sample',
            'household_number' => 'DEMO-01', 'as_of_date' => '2027-01-15', 'prepared_by' => 'Demo Encoder',
            'certified_by' => 'Demo Secretary', 'attested_by' => 'Demo Captain',
            'members' => [array_replace($member, ['inhabitant_name' => 'Sample, Alex', 'first_name' => 'Alex',
                'last_name' => 'Sample', 'birth_date' => '1990-06-12', 'recorded_age' => '36', 'occupation' => 'Teacher'])],
            'deceased' => [['deceased_name' => 'Demo Resident', 'death_date' => '2027-01-05']],
        ];
    }

    public static function pageData(BarangayRbiUpdate $report, array $page): array
    {
        return $page + ['barangay' => $report->barangay_name, 'month' => $report->reporting_month?->format('F Y'),
            'as_of_date' => $report->accomplishedDate()->format('Y-m-d'), 'prepared_by' => $report->prepared_by,
            'certified_by' => $report->certified_by, 'attested_by' => $report->attested_by];
    }

    public function entries(array $mapping, array $data): array
    {
        $entries = [];
        foreach ($mapping['cells'] as $field => $cell) {
            if (! preg_match('/^([A-Z]{1,3})([1-9][0-9]{0,6})$/D', $cell, $parts)
                || $this->columnNumber($parts[1]) > 16384) {
                $this->invalid('Use Excel cell addresses such as B4.');
            }
            $values = [(string) ($data[$field] ?? '')];
            if (str_starts_with($field, 'member_') || str_starts_with($field, 'death_')) {
                $member = str_starts_with($field, 'member_');
                $key = substr($field, $member ? 7 : 6);
                $values = [];
                for ($i = 0; $i < $mapping[$member ? 'members' : 'deaths']; $i++) {
                    $values[] = (string) ($data[$member ? 'members' : 'deceased'][$i][$key] ?? '');
                }
            }
            foreach ($values as $i => $value) {
                $row = (int) $parts[2] + $i;
                $address = $parts[1].$row;
                if ($row > 1048576 || isset($entries[$address])) {
                    $this->invalid("Check the destination at $address. Each field needs its own cells inside the worksheet.");
                }
                $entries[$address] = $value;
            }
        }
        return $entries;
    }

    public function detectMapping(string $path, RbiFormVersion $version): array
    {
        return $this->inspect($path, fn ($sheet, $strings) => (new RbiTemplateHeadings)->detect($sheet, $strings, $version));
    }

    public function download(RbiWorkbookTemplate $template, BarangayRbiUpdate $report, array $pages, string $filename): Response
    {
        $source = base64_decode(RbiWorkbookTemplate::whereKey($template->id)->value('workbook'));
        $signatures = [];
        foreach (['prepared','certified','attested'] as $slot) {
            $cell = $template->mapping['cells'][$slot.'_by'] ?? null;
            $path = $report->{$slot.'_signature_path'};
            if ($cell && $path && \Illuminate\Support\Facades\Storage::exists($path)) {
                $png = SignatureImage::frame(\Illuminate\Support\Facades\Storage::get($path));
                if ($png) $signatures[$cell] = $png;
            }
        }
        $fill = fn ($page) => $this->fill($source, $this->entries($template->mapping, self::pageData($report, $page)), $signatures);
        return $this->downloadPages(count($pages), $filename, fn ($index) => $fill($pages[$index]));
    }
}
