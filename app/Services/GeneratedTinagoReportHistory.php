<?php

namespace App\Services;

use App\Models\Barangay;
use App\Models\BarangayRbiUpdate;
use App\Support\HouseholdRbi;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Private example store, deliberately separate from official reports and forecast actuals. */
class GeneratedTinagoReportHistory
{
    private const PATH = 'generated-report-history/tinago-seasonal-mean-v1.json';

    public function reports(Barangay $barangay): array
    {
        if (strcasecmp($barangay->name, 'Tinago') !== 0 || ! Storage::disk('local')->exists(self::PATH)) {
            return [];
        }
        $saved = json_decode(Storage::disk('local')->get(self::PATH), true, 512, JSON_THROW_ON_ERROR);
        if ((int) $saved['barangay_id'] !== (int) $barangay->id) {
            return [];
        }
        // Older snapshots already have a generation timestamp; never substitute today's date.
        $generatedDate = \Illuminate\Support\Carbon::parse($saved['saved_at'])->timezone('Asia/Manila')->toDateString();

        return array_map(function ($report) use ($generatedDate) {
            $report['report']['as_of_date'] ??= $generatedDate;

            return $report;
        }, $saved['reports']);
    }

    /** Explicit save only: displaying analytics and history does not insert records. */
    public function save(Barangay $barangay): array
    {
        if (strcasecmp($barangay->name, 'Tinago') !== 0) {
            throw new RuntimeException('Generated history is only available for Tinago.');
        }
        if (Storage::disk('local')->exists(self::PATH)) {
            $reports = $this->reports($barangay);
            if ($reports === []) {
                throw new RuntimeException('Existing generated history has a different barangay ID.');
            }

            return $reports;
        }
        $savedAt = now();
        $reports = [];
        foreach (app(TinagoForecastSimulation::class)->build()['rows'] as $month) {
            $rows = [];
            for ($index = 1; $index <= $month['count']; $index++) {
                $rows[] = array_merge(array_fill_keys(array_keys(HouseholdRbi::fields()), ''), [
                    'household_head' => 'Generated history — no actual household',
                    'first_name' => 'Generated entry '.$index,
                    'inhabitant_name' => 'Generated entry '.$index,
                    'remarks' => 'Generated history; not an actual resident',
                ]);
            }
            $reports[] = ['month' => $month['month'], 'count' => $month['count'],
                'partition' => $month['partition'], 'source' => 'generated',
                'verified' => false, 'affects_real_accuracy' => false,
                'report' => ['barangay_name' => $barangay->name,
                    'reporting_month' => $month['month'].'-01',
                    'as_of_date' => $savedAt->copy()->timezone('Asia/Manila')->toDateString(),
                    'rows' => $rows, 'deceased_rows' => [], 'families' => [],
                    'prepared_by' => '', 'certified_by' => '', 'attested_by' => '']];
        }
        $saved = ['protocol' => 'tinago_generated_report_history_v1',
            'barangay_id' => $barangay->id, 'source' => 'generated',
            'seed' => TinagoForecastSimulation::SEED, 'saved_at' => $savedAt->toIso8601String(),
            'reports' => $reports];
        if (! Storage::disk('local')->put(self::PATH, json_encode($saved, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR))) {
            throw new RuntimeException('Could not save generated report history.');
        }

        return $reports;
    }

    public function form(array $saved): BarangayRbiUpdate
    {
        // Presentation model only: no official ID, submission status or database save.
        return new BarangayRbiUpdate($saved['report']);
    }

    public function pages(array $saved): array
    {
        $chunks = array_chunk($saved['report']['rows'], 7);

        return array_map(fn ($members, $index) => [
            'household_head' => 'Generated history — no actual household',
            'household_number' => '', 'members' => $members, 'deceased' => [],
            'continued' => $index > 0, 'show_signatures' => false,
        ], $chunks, array_keys($chunks));
    }
}
