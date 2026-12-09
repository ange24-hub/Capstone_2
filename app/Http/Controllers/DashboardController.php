<?php

namespace App\Http\Controllers;

use App\Models\Barangay;
use App\Models\BarangayRbiUpdate;
use App\Models\DocumentRequest;
use App\Models\Household;
use App\Models\MigrationRecord;
use App\Models\SecretaryAccessRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(Request $request): RedirectResponse
    {
        if (! $request->user()->hasRole(User::ROLE_MUNICIPAL_LGU) && ! $request->user()->isApproved()) {
            return redirect()->route('approval.pending');
        }

        return match ($request->user()->role) {
            User::ROLE_MUNICIPAL_LGU => redirect()->route('dashboard.municipal'),
            User::ROLE_BARANGAY => redirect()->route('dashboard.barangay'),
            default => redirect()->route('dashboard.resident'),
        };
    }

    public function municipal(): View
    {
        $rbiUpdates = BarangayRbiUpdate::with('barangayUser')
            ->where('status', BarangayRbiUpdate::STATUS_SUBMITTED)
            ->latest('submitted_at')
            ->get();

        $updatesByBarangay = $rbiUpdates->groupBy('barangay_name');
        $currentPeriodStart = now()->subMonthsNoOverflow(6)->startOfMonth();
        $previousPeriodStart = now()->subMonthsNoOverflow(12)->startOfMonth();
        $migrationRecordsByBarangay = MigrationRecord::whereDate('movement_date', '>=', $previousPeriodStart)
            ->get()
            ->groupBy('barangay_id');
        $secretaryApprovalRequests = User::with('barangay')
            ->where('role', User::ROLE_BARANGAY)
            ->where('approval_status', User::APPROVAL_PENDING)
            ->oldest()
            ->get();
        $barangayOrder = array_flip(Barangay::TOMAS_OPPUS_BARANGAYS);
        $barangays = Barangay::where('municipality', Barangay::MUNICIPALITY)
            ->withCount(['inhabitants' => fn ($query) => $query->where(fn ($q) => $q->where('status', \App\Models\Inhabitant::STATUS_ACTIVE)->orWhereHas('barangay', fn ($b) => $b->where('name', 'Biasong'))), 'households' => fn ($query) => $query->where('household_number', '!=', 'Not recorded'), 'migrationRecords', 'secretaries'])
            ->get()
            ->sortBy(fn (Barangay $barangay): int => $barangayOrder[$barangay->name] ?? PHP_INT_MAX)
            ->values()
            ->each(function (Barangay $barangay) use ($currentPeriodStart, $migrationRecordsByBarangay, $previousPeriodStart, $updatesByBarangay): void {
                $updates = $updatesByBarangay->get($barangay->name, collect());
                $migrationRecords = $migrationRecordsByBarangay->get($barangay->id, collect());
                $currentMovements = $migrationRecords->filter(
                    fn (MigrationRecord $record): bool => $record->movement_date->gte($currentPeriodStart)
                );
                $previousMovements = $migrationRecords->filter(
                    fn (MigrationRecord $record): bool => $record->movement_date->gte($previousPeriodStart)
                        && $record->movement_date->lt($currentPeriodStart)
                );
                $monthlyRbiUpdates = $updates
                    ->groupBy(fn (BarangayRbiUpdate $update): string => optional($update->reporting_month)->format('Y-m') ?: 'undated')
                    ->sortKeysDesc();
                $recentRbiNetChanges = $monthlyRbiUpdates->take(3)->map(
                    fn ($familyForms): int => $familyForms->sum(
                        fn (BarangayRbiUpdate $update): int => count($update->rows ?? []) - count($update->deceased_rows ?? [])
                    )
                );
                $latestMonthForms = $monthlyRbiUpdates->first() ?: collect();
                $latestUpdate = $updates->first();

                $barangay->setAttribute('submitted_updates_count', $updates->count());
                $barangay->setAttribute('registry_rows_count', $updates->sum(
                    fn ($update) => count($update->rows ?? []) + count($update->deceased_rows ?? [])
                ));
                $barangay->setAttribute('latest_submission_at', optional($latestUpdate)->submitted_at);
                $barangay->setAttribute('latest_rbi_net_change', $latestMonthForms->sum(
                    fn (BarangayRbiUpdate $update): int => count($update->rows ?? []) - count($update->deceased_rows ?? [])
                ));
                $barangay->setAttribute('predicted_monthly_change', $recentRbiNetChanges->isNotEmpty()
                    ? (int) round($recentRbiNetChanges->average())
                    : 0);
                $barangay->setAttribute('migration_in_6m', $currentMovements->where('type', MigrationRecord::TYPE_IN)->count());
                $barangay->setAttribute('migration_out_6m', $currentMovements->where('type', MigrationRecord::TYPE_OUT)->count());
                $barangay->setAttribute('movement_total_6m', $currentMovements->count());
                $barangay->setAttribute('previous_movement_total_6m', $previousMovements->count());
            });

        $highMovementThreshold = max(3, (int) ceil(($barangays->avg('movement_total_6m') ?: 0) * 1.5));

        $barangays->each(function (Barangay $barangay) use ($highMovementThreshold): void {
            $currentMovements = $barangay->movement_total_6m;
            $previousMovements = $barangay->previous_movement_total_6m;
            $movementChangePercent = $previousMovements > 0
                ? (int) round((($currentMovements - $previousMovements) / $previousMovements) * 100)
                : ($currentMovements > 0 ? 100 : 0);
            $netMigration = $barangay->migration_in_6m - $barangay->migration_out_6m;

            if ($currentMovements >= $highMovementThreshold) {
                $level = 'high';
                $signal = 'High movement: review service demand, housing, and local capacity.';
            } elseif ($barangay->predicted_monthly_change < 0 || $netMigration < 0) {
                $level = 'watch';
                $signal = 'Decline watch: validate out-migration causes and vulnerable households.';
            } else {
                $level = 'stable';
                $signal = 'Stable indicator: maintain monitoring and routine resource allocation.';
            }

            $barangay->setAttribute('net_migration_6m', $netMigration);
            $barangay->setAttribute('movement_change_percent', $movementChangePercent);
            $barangay->setAttribute('movement_level', $level);
            $barangay->setAttribute('planning_signal', $signal);
        });

        $analyticsSummary = [
            'migration_in_6m' => $barangays->sum('migration_in_6m'),
            'migration_out_6m' => $barangays->sum('migration_out_6m'),
            'net_migration_6m' => $barangays->sum('net_migration_6m'),
            'predicted_monthly_change' => $barangays->sum('predicted_monthly_change'),
            'high_movement_count' => $barangays->where('movement_level', 'high')->count(),
            'high_movement_threshold' => $highMovementThreshold,
        ];

        return view('dashboards.municipal', [
            'rbiUpdates' => $rbiUpdates,
            'barangays' => $barangays,
            'secretaryApprovalRequests' => $secretaryApprovalRequests,
            'secretaryAccessRequests' => SecretaryAccessRequest::storageReady()
                ? SecretaryAccessRequest::with(['user', 'barangay'])->oldest()->get()
                : collect(),
            'analyticsSummary' => $analyticsSummary,
        ]);
    }

    public function municipalBarangays(): View
    {
        $dashboard = $this->municipal();

        return view('municipal.barangays.index', $dashboard->getData());
    }

    public function municipalApprovals(): View
    {
        $dashboard = $this->municipal();

        return view('municipal.approvals.index', $dashboard->getData());
    }

    public function barangay(Request $request): View
    {
        if ($request->routeIs('barangay.rbi-updates.index', 'barangay.rbi-updates.residents', 'barangay.rbi-updates.deceased') && $request->filled('edit_resident')) {
            $request->validate(['edit_resident' => ['required', 'integer']]);
            return app(RbiResidentController::class)->edit($request, \App\Models\Inhabitant::findOrFail($request->integer('edit_resident')));
        }
        $barangay = auth()->user()->barangay;

        if ($barangay) {
            $barangay->loadCount(['inhabitants' => fn ($query) => $query->withoutMigrationDemo()->when($barangay->usesResidenceRegistry(), fn ($q) => $q->where('status', \App\Models\Inhabitant::STATUS_ACTIVE)),
                'inhabitants as local_residents_count' => fn ($query) => $query->withoutMigrationDemo()->livingHere(),
                'households' => fn ($query) => $query->whereNotIn('household_number', ['Not recorded', 'DEMO-MIGRATION-V1']),
                'migrationRecords' => fn ($query) => $query->withoutDemo()]);
        }

        $residentApprovalRequests = $barangay
            ? User::with('barangay')
                ->where('role', User::ROLE_RESIDENT)
                ->where('barangay_id', $barangay->id)
                ->where('approval_status', User::APPROVAL_PENDING)
                ->oldest()
                ->get()
            : collect();

        $residentRbiChecks = collect();
        if ($barangay && $residentApprovalRequests->isNotEmpty()) {
            $verifier = app(\App\Services\ResidentRbiVerification::class);
            $records = $verifier->recordsFor($barangay->id);
            $residentRbiChecks = $residentApprovalRequests->mapWithKeys(fn (User $resident) => [
                $resident->id => $verifier->check($resident, $records),
            ]);
        }

        $documentRequestQuery = DocumentRequest::where('barangay_id', $barangay?->id);
        $pendingDocuments = $barangay
            ? (clone $documentRequestQuery)->where('status', DocumentRequest::STATUS_PENDING)->count()
            : 0;
        $showRequestHistory = $request->routeIs('barangay.document-requests.history');
        $barangayDocumentRequests = $barangay
            ? $documentRequestQuery->with(['user', 'barangay'])
                ->where('status', $showRequestHistory ? '=' : '!=', DocumentRequest::STATUS_COMPLETED)
                ->when($showRequestHistory, fn ($query) => $query->orderByDesc('processed_at'))
                ->latest()->orderByDesc('id')
                ->paginate(5, ['*'], 'document_page')
                ->withQueryString()->fragment('document-requests')
            : collect();

        $rbiUpdates = BarangayRbiUpdate::where('barangay_user_id', auth()->id())
            ->latest()
            ->get();
        $reportHistoryPage = null;
        $reportHistorySearch = '';
        if ($request->routeIs('barangay.rbi-updates.history')) {
            $search = $request->query('report_search');
            $reportHistorySearch = is_string($search) ? trim(mb_substr($search, 0, 64)) : '';
            $submittedAndAddedReports = $rbiUpdates->filter(fn (BarangayRbiUpdate $report): bool => $report->consolidated_at !== null)
                ->sortBy([['reporting_month', 'desc'], ['id', 'desc']])->values();
            $reports = $rbiUpdates->whereNull('consolidated_at')->sortBy([['reporting_month', 'desc'], ['id', 'desc']]);
            if ($reportHistorySearch !== '') {
                $term = mb_strtolower($reportHistorySearch);
                $reports = $reports->filter(function (BarangayRbiUpdate $report) use ($term): bool {
                    $month = $report->reporting_month;
                    $searchable = implode(' ', [$month?->format('F Y'), $month?->format('M Y'), $month?->format('Y-m'), $report->statusLabel()]);

                    return str_contains(mb_strtolower($searchable), $term);
                });
            }

            $perPage = 5;
            $total = $reports->count();
            $page = min(max(1, $request->integer('report_page', 1)), max(1, (int) ceil($total / $perPage)));
            $reportHistoryPage = (new LengthAwarePaginator($reports->forPage($page, $perPage)->values(), $total, $perPage, $page, [
                'path' => $request->url(),
                'pageName' => 'report_page',
            ]))->withQueryString()->fragment('report-history');
        }
        $draftRbiUpdate = $request->integer('edit')
            ? $rbiUpdates->first(fn (BarangayRbiUpdate $update): bool => $update->id === $request->integer('edit'))
            : ($request->routeIs('barangay.rbi-updates.deceased') && ! $request->boolean('new')
                ? ($rbiUpdates->firstWhere('status', BarangayRbiUpdate::STATUS_DRAFT)
                    ?: $rbiUpdates->first(fn (BarangayRbiUpdate $update): bool => optional($update->reporting_month)->format('Y-m') === now()->format('Y-m')))
                : null);

        $rbiHouseholds = $barangay
            ? Household::with(['inhabitants' => fn ($query) => $query->orderBy('last_name')->orderBy('first_name')])
                ->where('barangay_id', $barangay->id)
                ->orderBy('household_number')
                ->get()
                ->map(function (Household $household): array {
                    $head = $household->inhabitants->first(fn ($inhabitant): bool => in_array(
                        mb_strtolower(trim((string) $inhabitant->relationship_to_head)),
                        ['head', 'household head', 'self'],
                        true
                    )) ?: $household->inhabitants->first();

                    return [
                        'id' => $household->id,
                        'label' => $head?->fullName() ?: 'Household '.$household->household_number,
                        'household_number' => $household->household_number,
                    ];
                })
                ->values()
            : collect();

        $newInhabitantRecords = $barangay && $request->routeIs('barangay.rbi-updates.history')
            ? \App\Models\NewInhabitant::where('barangay_id', $barangay->id)->orderByDesc('reporting_month')->orderBy('source_position')->orderBy('id')->get()
            : collect();
        $reportMonth = fn ($record) => optional($record->reporting_month)->format('F Y') ?: ($record->month_submitted ?: 'Month not set');
        $completeReportMonths = $newInhabitantRecords->groupBy($reportMonth);
        $savedReportMonths = $newInhabitantRecords->whereNull('active_inhabitant_id')->groupBy($reportMonth);
        $consolidatedReportMonths = $newInhabitantRecords->whereNotNull('active_inhabitant_id')->groupBy($reportMonth);
        $paginateHouseholds = function ($months, string $pageName, string $fragment) use ($request) {
            $households = collect();
            foreach ($months as $month => $records) {
                foreach ($records->groupBy('household_number') as $household => $members) {
                    $households->push(['month' => $month, 'household' => $household, 'members' => $members]);
                }
            }
            $perPage = 1;
            $page = min(max(1, $request->integer($pageName, 1)), max(1, $households->count()));
            $paginator = new \Illuminate\Pagination\LengthAwarePaginator(
                $households->forPage($page, $perPage)->values(), $households->count(), $perPage, $page,
                ['path' => $request->url(), 'pageName' => $pageName]
            );

            return $paginator->appends($request->except($pageName))->fragment($fragment);
        };
        $savedHouseholdPage = $paginateHouseholds($savedReportMonths, 'household_page', 'saved-inhabitant-records');
        $consolidatedHouseholdPage = $paginateHouseholds($consolidatedReportMonths, 'consolidated_page', 'consolidated-inhabitant-history');

        return view($request->routeIs('barangay.rbi-updates.index', 'barangay.rbi-updates.residents', 'barangay.rbi-updates.deceased', 'barangay.rbi-updates.history') ? 'rbi-updates.index' : 'dashboards.barangay', [
            'populationCounts' => $barangay && $request->routeIs('dashboard.barangay')
                ? app(\App\Services\BarangayDashboardPopulation::class)->counts($barangay)
                : null,
            'newInhabitantRecords' => $newInhabitantRecords,
            'savedReportMonths' => $savedReportMonths,
            'savedHouseholdPage' => $savedHouseholdPage,
            'completeReportMonths' => $completeReportMonths,
            'consolidatedReportMonths' => $consolidatedReportMonths,
            'consolidatedHouseholdPage' => $consolidatedHouseholdPage,
            'registryActivities' => $barangay ? \App\Models\RegistryActivity::with('user')->where('barangay_id', $barangay->id)->latest('id')->paginate(15, ['*'], 'activity_page') : collect(),
            'rbiUpdates' => $rbiUpdates,
            'reportHistoryPage' => $reportHistoryPage,
            'submittedAndAddedReports' => $submittedAndAddedReports ?? collect(),
            'reportHistorySearch' => $reportHistorySearch,
            'barangay' => $barangay,
            'residentApprovalRequests' => $residentApprovalRequests,
            'residentRbiChecks' => $residentRbiChecks,
            'barangayDocumentRequests' => $barangayDocumentRequests,
            'showRequestHistory' => $showRequestHistory,
            'pendingDocuments' => $pendingDocuments,
            'documentRequestStatuses' => DocumentRequest::statusLabels(),
            'rbiSection' => $request->routeIs('barangay.rbi-updates.history') ? 'history' : ($request->routeIs('barangay.rbi-updates.deceased') ? 'deceased' : 'residents'),
            'draftRbiUpdate' => $draftRbiUpdate,
            'rbiRowFields' => BarangayRbiUpdate::rowFields(),
            'rbiDeceasedRowFields' => BarangayRbiUpdate::deceasedRowFields(),
            'rbiHouseholds' => $rbiHouseholds,
            'workspacePage' => match (true) {
                $request->routeIs('barangay.resident-approvals.index') => 'approvals',
                $request->routeIs('barangay.document-requests.*') => 'documents',
                default => 'overview',
            },
        ]);
    }

    public function resident(Request $request): View
    {
        $requestCounts = auth()->user()->documentRequests()
            ->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return view('dashboards.resident', [
            'documentTypes' => DocumentRequest::typeLabels(),
            'documentRequests' => auth()->user()->documentRequests()->with('barangay')
                ->latest()->orderByDesc('id')->paginate(5)->withQueryString()->fragment('request-history'),
            'pendingRequests' => $requestCounts->get(DocumentRequest::STATUS_PENDING, 0),
            'activeRequests' => $requestCounts->get(DocumentRequest::STATUS_PROCESSING, 0)
                + $requestCounts->get(DocumentRequest::STATUS_READY, 0),
            'completedRequests' => $requestCounts->get(DocumentRequest::STATUS_COMPLETED, 0),
            'workspacePage' => match (true) {
                $request->routeIs('resident.document-requests.create') => 'create',
                $request->routeIs('resident.document-requests.index') => 'history',
                default => 'overview',
            },
        ]);
    }
}
