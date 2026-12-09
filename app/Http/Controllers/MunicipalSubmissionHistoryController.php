<?php

namespace App\Http\Controllers;

use App\Models\Barangay;
use App\Models\BarangayRbiUpdate;
use App\Models\PopulationReportSubmission;
use App\Models\RegistryReportSubmission;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class MunicipalSubmissionHistoryController extends Controller
{
    private const REPORT_TYPES = [
        'rbi' => ['label' => 'Monthly RBI', 'route' => 'rbi-updates.show'],
        'population' => ['label' => 'Population report', 'route' => 'reports.population.submissions.show'],
        'registry' => ['label' => 'Registry snapshot', 'route' => 'municipal.registry-submissions.show'],
    ];

    public function __invoke(Request $request): View
    {
        abort_unless($request->user()->isApproved(), 403);
        $filters = $request->validate([
            'barangay' => ['nullable', 'string', 'max:255'],
            'report_type' => ['nullable', 'string', Rule::in(array_keys(self::REPORT_TYPES))],
            'year' => ['nullable', 'integer', 'between:1900,9998'],
            'month' => ['nullable', 'integer', 'between:1,12'],
        ]);

        $rbi = BarangayRbiUpdate::where('status', BarangayRbiUpdate::STATUS_SUBMITTED)
            ->select('id', 'barangay_name', 'submitted_at')
            ->selectRaw("'rbi' as kind, reporting_month as period_date, null as report_year, null as semester");
        $population = PopulationReportSubmission::receivedByMunicipal()
            ->select('id', 'barangay_name', 'submitted_at')
            ->selectRaw("'population' as kind, null as period_date, report_year, semester");
        $registry = RegistryReportSubmission::query()
            ->select('id', 'barangay_name', 'submitted_at')
            ->selectRaw("'registry' as kind, as_of as period_date, null as report_year, null as semester");

        $received = $rbi->toBase()->unionAll($population->toBase())->unionAll($registry->toBase());
        $history = DB::query()->fromSub($received, 'received_reports');
        if ($request->filled('report_type')) {
            $history->where('kind', $filters['report_type']);
        }
        if ($request->filled('barangay')) {
            $history->where('barangay_name', $filters['barangay']);
        }
        if ($request->filled('year') || $request->filled('month')) {
            $filters['year'] ??= now('Asia/Manila')->year;
            $start = CarbonImmutable::create($filters['year'], $filters['month'] ?? 1, 1, 0, 0, 0, 'Asia/Manila');
            $end = $request->filled('month') ? $start->addMonth() : $start->addYear();
            $history->where('submitted_at', '>=', $start->utc())->where('submitted_at', '<', $end->utc());
        }

        $submissions = $history->orderByDesc('submitted_at')->orderBy('kind')->orderByDesc('id')
            ->paginate(20)->appends($filters);
        $barangays = Barangay::orderBy('name')->pluck('name');

        return view('municipal.submission-history', compact('submissions', 'barangays', 'filters') + [
            'reportTypes' => self::REPORT_TYPES,
        ]);
    }
}
