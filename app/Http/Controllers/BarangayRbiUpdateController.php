<?php

namespace App\Http\Controllers;

use App\Models\Barangay;
use App\Models\BarangayRbiFamily;
use App\Models\BarangayRbiUpdate;
use App\Models\RbiFormVersion;
use App\Models\User;
use App\Services\RbiSpreadsheet;
use App\Services\RbiTemplateWorkbook;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

class BarangayRbiUpdateController extends Controller
{
    use \App\Services\RbiSigning;

    public function storeZeroActivity(Request $request): RedirectResponse
    {
        $data = $request->validate(['reporting_month' => ['required', 'date_format:Y-m'], 'confirmed' => ['required', 'accepted']]);
        if (\Carbon\Carbon::createFromFormat('!Y-m', $data['reporting_month'])->gt(now()->startOfMonth())) {
            throw ValidationException::withMessages(['reporting_month' => 'Choose the current month or a completed month.']);
        }
        $area = $request->user()->barangay;
        abort_unless($area, 403);
        $report = DB::transaction(function () use ($area, $request, $data) {
            $area = Barangay::whereKey($area->id)->lockForUpdate()->firstOrFail();
            if (BarangayRbiUpdate::where('barangay_name', $area->name)->whereDate('reporting_month', $data['reporting_month'].'-01')->exists()) {
                throw ValidationException::withMessages(['reporting_month' => 'A form already exists for this month. Review that form instead; its contents have not been replaced.']);
            }

            return BarangayRbiUpdate::create(['barangay_user_id' => $request->user()->id, 'barangay_name' => $area->name,
                ...$area->rbiSignerDefaults(),
                'logo_path' => $area->logo_path,
                'rbi_form_version_id' => RbiFormVersion::current()->id,
                'reporting_month' => $data['reporting_month'].'-01', 'rows' => [], 'deceased_rows' => [], 'status' => BarangayRbiUpdate::STATUS_DRAFT]);
        });

        return redirect()->route('barangay.rbi-updates.certification', [$report, 'action' => 'submit'])
            ->with('status', 'Zero-activity draft created. Review, sign and submit it before it can supply an arrival count.');
    }

    public function certification(Request $request, BarangayRbiUpdate $rbiUpdate): View
    {
        $this->authorizeBarangayReportOwner($request, $rbiUpdate);
        abort_unless($rbiUpdate->barangay_name === $this->assignedBarangayName($request), 403);
        $validated = $request->validate(['action' => ['required', Rule::in(['submit', 'consolidate'])]]);
        if ($validated['action'] === 'submit' && $this->isHistoricalRbiReport($rbiUpdate)) {
            throw ValidationException::withMessages(['reporting_month' => 'Reports through 2025 are added to Consolidated RBI and are not submitted to DILG.']);
        }

        $existingResidents = $validated['action'] === 'consolidate'
            ? $this->existingResidentsForConsolidation($rbiUpdate, $request->user()->barangay_id)
            : [];
        $reportRows = collect($rbiUpdate->rows ?? [])->filter(fn (array $row): bool => filled($row['inhabitant_name'] ?? null));
        $signaturesRequired = $validated['action'] !== 'consolidate'
            || $reportRows->isEmpty()
            || count($existingResidents) !== $reportRows->count();

        return view('rbi-updates.certification', [
            'editingReport' => $rbiUpdate,
            'barangay' => $request->user()->barangay,
            'certificationAction' => $validated['action'],
            'existingResidents' => $existingResidents,
            'signaturesRequired' => $signaturesRequired,
            'savedSignatures' => \App\Services\SignerDefaults::forUser($request->user()),
        ]);
    }

    private function existingResidentsForConsolidation(BarangayRbiUpdate $report, int $barangayId): array
    {
        $residents = \App\Models\Inhabitant::with('household:id,household_number')
            ->where('barangay_id', $barangayId)
            ->get(['id', 'household_id', 'last_name', 'first_name', 'middle_name', 'suffix', 'birth_date']);

        return collect($report->rows ?? [])->map(function (array $row) use ($residents): ?array {
            $parts = array_map('trim', explode(',', (string) ($row['inhabitant_name'] ?? '')));
            if (count($parts) < 2 || count($parts) > 3) {
                return null;
            }

            [$last, $first] = $parts;
            $middle = $parts[2] ?? '';
            $normalize = static fn (?string $value): string => mb_strtolower(preg_replace('/\\s+/u', ' ', trim((string) $value)));
            $matches = $residents->filter(function ($resident) use ($last, $first, $middle, $row, $normalize): bool {
                $sameName = $normalize($resident->last_name) === $normalize($last)
                    && $normalize($resident->first_name) === $normalize($first)
                    && $normalize($resident->middle_name) === $normalize($middle)
                    && $normalize($resident->suffix) === $normalize($row['suffix'] ?? '');
                $birthDate = $row['birth_date'] ?? '';
                $sameBirthDate = blank($birthDate) || blank($resident->birth_date)
                    || $resident->birth_date->format('Y-m-d') === $birthDate;

                return $sameName && $sameBirthDate;
            });

            return $matches->isEmpty() ? null : [
                'name' => $row['inhabitant_name'],
                'households' => $matches->map(fn ($resident): string => (string) ($resident->household?->household_number ?: 'Household number unavailable'))
                    ->unique()->values()->all(),
            ];
        })->filter()->values()->all();
    }

    public function addToRegistry(Request $request, BarangayRbiUpdate $rbiUpdate): RedirectResponse
    {
        $this->authorizeBarangayReportOwner($request, $rbiUpdate);
        $name = $this->assignedBarangayName($request);
        abort_unless($rbiUpdate->barangay_name === $name, 403);
        $result = DB::transaction(function () use ($request, $rbiUpdate): array {
            $barangay = \App\Models\Barangay::whereKey($request->user()->barangay_id)->lockForUpdate()->firstOrFail();
            $report = BarangayRbiUpdate::whereKey($rbiUpdate->id)->lockForUpdate()->firstOrFail();
            $result = \App\Support\RbiReportRegistry::add($barangay, $report);
            if ($result['created'] > 0 || $request->hasAny(['prepared_by', 'attested_by'])) {
                $report->update($this->reportSignatureAttributes($request, $report));
                $this->rememberRbiSignatures($request, $report);
            }
            $this->syncRelationalRecords($report, $this->cleanRows($result['rows'], $report->formVersion), $this->cleanDeceasedRows($report->deceased_rows ?? []));
            $report->forceFill([
                'status' => $this->isHistoricalRbiReport($report)
                    ? BarangayRbiUpdate::STATUS_ADDED
                    : BarangayRbiUpdate::STATUS_SUBMITTED,
                'submitted_at' => $this->isHistoricalRbiReport($report) ? null : ($report->submitted_at ?? now()),
                'consolidated_at' => $report->consolidated_at ?? now(),
            ])->save();

            return $result;
        });

        return redirect()->route('barangay.rbi-updates.history')
            ->with('status', $result['created'].' resident(s) added to Consolidated RBI; '.$result['linked'].' already registered. Household links saved.');
    }

    public function store(Request $request): RedirectResponse
    {
        $barangayName = $this->assignedBarangayName($request);

        $version = RbiFormVersion::current();
        if ($request->has('form_version') && (string) $request->input('form_version') !== (string) (int) $version->id) {
            throw ValidationException::withMessages(['form_version' => 'The RBI form has changed. Review the updated columns before saving.']);
        }
        $validated = $request->validate($this->formRules() + $version->rowRules());
        if ($request->boolean('submit_to_municipal') && (int) substr($validated['reporting_month'], 0, 4) <= 2025) {
            throw ValidationException::withMessages(['reporting_month' => 'Reports through 2025 are added to Consolidated RBI and are not submitted to DILG.']);
        }
        [$rows, $deceasedRows] = $this->sectionRows($request, $validated, $version);
        $preparedBy = trim((string) ($validated['prepared_by'] ?? ''));
        $signers = $request->user()->barangay->rbiSignerDefaults();
        $attestedBy = (string) ($validated['attested_by'] ?? $signers['attested_by']);

        $existingReport = BarangayRbiUpdate::where('barangay_user_id', $request->user()->id)
            ->whereDate('reporting_month', date('Y-m-01', strtotime($validated['reporting_month'])))
            ->first();

        if ($existingReport) {
            return redirect()
                ->route($this->formRoute($request), ['edit' => $existingReport->id])
                ->withErrors(['reporting_month' => 'A monthly form already exists for this month. It has been reopened so you can add the new family rows without replacing the existing entries.']);
        }

        app(\App\Services\RbiDuplicateEntries::class)->validate($rows, $deceasedRows, $barangayName, $validated['reporting_month']);

        if ($request->boolean('submit_to_municipal') && empty($rows) && empty($deceasedRows)) {
            return back()
                ->withErrors(['rows' => 'Enter at least one newly registered or deceased inhabitant before submitting this monthly report.'])
                ->withInput();
        }

        $submitted = $request->boolean('submit_to_municipal');
        [$preparedSignaturePath, $attestedSignaturePath] = $this->storeReportSignatures(
            $request,
            null,
            null,
            $submitted,
            $attestedBy
        );

        $rbiUpdate = new BarangayRbiUpdate;
        $this->saveMonthlyReport($request, $rbiUpdate, [
            'rbi_form_version_id' => $version->id,
            ...$this->uploadedLogoAttributes($request),
            'barangay_user_id' => $request->user()->id,
            'barangay_name' => $barangayName,
            'household_head' => $rows[0]['household_head'] ?? null,
            'reporting_month' => date('Y-m-01', strtotime($validated['reporting_month'])),
            'as_of_date' => $validated['as_of_date'] ?? null,
            'prepared_by' => $preparedBy,
            'prepared_role' => $validated['prepared_role'] ?? null,
            'prepared_signature_path' => $preparedSignaturePath,
            'certified_by' => $validated['certified_by'] ?? $signers['certified_by'],
            'certified_signature_path' => $submitted ? $this->storeSignature($request, 'certified') : null,
            'attested_by' => $attestedBy,
            'attested_signature_path' => $attestedSignaturePath,
            'status' => $submitted ? BarangayRbiUpdate::STATUS_SUBMITTED : BarangayRbiUpdate::STATUS_DRAFT,
            'families' => null,
            'rows' => $rows,
            'deceased_rows' => $deceasedRows,
            'submitted_at' => $submitted ? now() : null,
        ]);

        if ($submitted) {
            return redirect()
                ->route($this->formRoute($request), ['new' => 1])
                ->with('status', 'Monthly RBI form submitted successfully. The form below is now ready for a new report.')
                ->with('submitted_rbi_update_id', $rbiUpdate->id);
        }

        if ($request->input('form_section') === 'residents') {
            return redirect()->route('barangay.rbi-updates.residents', ['new' => 1])
                ->with('status', 'Resident entries saved successfully. The form is now blank. You can review or update the saved report in Monthly RBI Form History.');
        }

        if ($request->filled('form_section')) {
            return redirect()->route($this->formRoute($request), ['edit' => $rbiUpdate->id])
                ->with('status', 'Monthly RBI draft saved. Continue this report in either subpage.');
        }

        return back()->with('status', 'Monthly RBI report saved. You can continue adding family rows before submitting.');
    }

    public function update(Request $request, BarangayRbiUpdate $rbiUpdate): RedirectResponse
    {
        $this->authorizeBarangayReportOwner($request, $rbiUpdate);
        $barangayName = $this->assignedBarangayName($request);

        $validated = $request->validate($this->formRules() + $rbiUpdate->formVersion->rowRules());
        if ($request->boolean('submit_to_municipal') && (int) substr($validated['reporting_month'], 0, 4) <= 2025) {
            throw ValidationException::withMessages(['reporting_month' => 'Reports through 2025 are added to Consolidated RBI and are not submitted to DILG.']);
        }

        $conflictingReport = BarangayRbiUpdate::where('barangay_user_id', $request->user()->id)
            ->whereKeyNot($rbiUpdate->id)
            ->whereDate('reporting_month', date('Y-m-01', strtotime($validated['reporting_month'])))
            ->exists();

        if ($conflictingReport) {
            return back()
                ->withErrors(['reporting_month' => 'Another RBI report already exists for this month. Continue that monthly report instead.'])
                ->withInput();
        }

        [$rows, $deceasedRows] = $this->sectionRows($request, $validated, $rbiUpdate->formVersion, $rbiUpdate);
        app(\App\Services\RbiDuplicateEntries::class)->validate(
            ($validated['form_section'] ?? null) === 'deceased' ? [] : $rows,
            ($validated['form_section'] ?? null) === 'residents' ? [] : $deceasedRows,
            $barangayName, $validated['reporting_month'], $rbiUpdate->id
        );
        $preparedBy = $request->input('prepared_by', $rbiUpdate->prepared_by);
        $attestedBy = (string) ($validated['attested_by'] ?? $rbiUpdate->attested_by);

        $submitted = $request->boolean('submit_to_municipal')
            || $rbiUpdate->status === BarangayRbiUpdate::STATUS_SUBMITTED;

        if ($submitted && empty($rows) && empty($deceasedRows)) {
            return back()
                ->withErrors(['rows' => 'Enter at least one newly registered or deceased inhabitant before submitting this monthly report.'])
                ->withInput();
        }

        [$preparedSignaturePath, $attestedSignaturePath] = $this->storeReportSignatures(
            $request,
            $rbiUpdate->prepared_signature_path,
            $rbiUpdate->attested_signature_path,
            $request->boolean('submit_to_municipal'),
            $attestedBy
        );

        $this->saveMonthlyReport($request, $rbiUpdate, [
            ...$this->uploadedLogoAttributes($request),
            'prepared_role' => $request->input('prepared_role', $rbiUpdate->prepared_role),
            'barangay_name' => $barangayName,
            'household_head' => $rows[0]['household_head'] ?? null,
            'reporting_month' => date('Y-m-01', strtotime($validated['reporting_month'])),
            'as_of_date' => $validated['as_of_date'] ?? null,
            'prepared_by' => $preparedBy,
            'prepared_signature_path' => $preparedSignaturePath,
            'certified_by' => $validated['certified_by'] ?? $rbiUpdate->certified_by,
            'certified_signature_path' => $request->boolean('submit_to_municipal')
                ? $this->storeSignature($request, 'certified', $rbiUpdate->certified_signature_path)
                : $rbiUpdate->certified_signature_path,
            'attested_by' => $attestedBy,
            'attested_signature_path' => $attestedSignaturePath,
            'families' => null,
            'rows' => $rows,
            'deceased_rows' => $deceasedRows,
            'status' => $submitted ? BarangayRbiUpdate::STATUS_SUBMITTED : $rbiUpdate->status,
            'submitted_at' => $submitted ? ($rbiUpdate->submitted_at ?? now()) : null,
        ]);

        if ($request->boolean('submit_to_municipal')) {
            return redirect()
                ->route($this->formRoute($request), ['new' => 1])
                ->with('status', 'Monthly RBI form submitted successfully. The form below is now ready for a new report.')
                ->with('submitted_rbi_update_id', $rbiUpdate->id);
        }

        if ($request->input('form_section') === 'residents') {
            return redirect()->route('barangay.rbi-updates.residents', ['new' => 1])
                ->with('status', 'Resident entries saved successfully. The form is now blank. You can review or update the saved report in Monthly RBI Form History.');
        }

        if ($rbiUpdate->consolidated_at) {
            return redirect()->route('barangay.rbi-updates.history')->with('status', 'Monthly RBI form updated.');
        }

        return back()->with('status', $submitted
            ? 'The submitted monthly RBI form was updated and remains visible to Municipal LGU.'
            : 'Monthly RBI draft saved. You can continue adding family rows.');
    }

    public function destroy(Request $request, BarangayRbiUpdate $rbiUpdate): RedirectResponse
    {
        $this->authorizeBarangayReportOwner($request, $rbiUpdate);
        abort_unless($rbiUpdate->barangay_name === $this->assignedBarangayName($request), 403);
        $rbiUpdate->delete();

        return redirect()->route('barangay.rbi-updates.history')->with('status', 'Monthly RBI form deleted.');
    }

    public function submit(Request $request, BarangayRbiUpdate $rbiUpdate): RedirectResponse
    {
        $this->authorizeBarangayReportOwner($request, $rbiUpdate);
        if ($this->isHistoricalRbiReport($rbiUpdate)) {
            throw ValidationException::withMessages(['reporting_month' => 'Reports through 2025 are added to Consolidated RBI and are not submitted to DILG.']);
        }
        \App\Support\RbiEntryClassification::validateRows($rbiUpdate->rows ?? [], $rbiUpdate->reporting_month->format('Y-m'));
        app(\App\Services\RbiDuplicateEntries::class)->validate(
            $rbiUpdate->rows ?? [], $rbiUpdate->deceased_rows ?? [], $this->assignedBarangayName($request),
            $rbiUpdate->reporting_month->format('Y-m'), $rbiUpdate->id
        );

        if (empty($this->cleanRows($rbiUpdate->rows ?? [], $rbiUpdate->formVersion)) && empty($this->cleanDeceasedRows($rbiUpdate->deceased_rows ?? [])) && ! $request->boolean('confirm_no_activity')) {
            return back()->withErrors(['rows' => 'Add at least one family member or deceased inhabitant, or explicitly confirm this is a zero-activity monthly report.']);
        }

        DB::transaction(function () use ($request, $rbiUpdate) {
            $rbiUpdate->update($this->reportSignatureAttributes($request, $rbiUpdate) + [
                'status' => BarangayRbiUpdate::STATUS_SUBMITTED,
                'submitted_at' => $rbiUpdate->submitted_at ?? now(),
            ]);
            $this->rememberRbiSignatures($request, $rbiUpdate);
        });

        return redirect()
            ->route($this->formRoute($request), ['new' => 1])
            ->with('status', 'Monthly RBI form submitted successfully. The form below is now ready for a new report.')
            ->with('submitted_rbi_update_id', $rbiUpdate->id);
    }

    private function isHistoricalRbiReport(BarangayRbiUpdate $report): bool
    {
        return (int) $report->reporting_month->format('Y') <= 2025;
    }

    public function download(Request $request, BarangayRbiUpdate $rbiUpdate): StreamedResponse
    {
        $this->authorizeView($request, $rbiUpdate);
        abort_unless($rbiUpdate->source_file_path && Storage::exists($rbiUpdate->source_file_path), 404);

        return Storage::download($rbiUpdate->source_file_path, $rbiUpdate->source_file_name);
    }

    public function show(Request $request, BarangayRbiUpdate $rbiUpdate): View
    {
        $this->authorizeView($request, $rbiUpdate);

        $pages = $this->pdfPages($rbiUpdate);

        return view('rbi-updates.show', [
            'rbiUpdate' => $rbiUpdate->load('barangayUser'),
            'wordPages' => $pages,
            'spreadsheet' => app(RbiSpreadsheet::class)->layout($rbiUpdate, $pages),
            'reportLogo' => $rbiUpdate->logoDataUri(),
            'rbiRowFields' => BarangayRbiUpdate::rowFields(),
            'rbiDeceasedRowFields' => BarangayRbiUpdate::deceasedRowFields(),
        ]);
    }

    public function previewSignature(Request $request): Response
    {
        $request->validate(['image' => ['required', 'image', 'mimes:png,jpg,jpeg', 'max:2048']]);
        $png = \App\Services\SignatureImage::frame($request->file('image')->get());
        if (!$png) throw ValidationException::withMessages(['image' => 'Use a clear signature on plain paper.']);
        return response($png, 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'private, no-store']);
    }

    public function signature(Request $request, BarangayRbiUpdate $rbiUpdate, string $type, ?int $family = null): StreamedResponse
    {
        $this->authorizeView($request, $rbiUpdate);

        $path = match ($type) {
            'secretary' => $rbiUpdate->prepared_signature_path,
            'captain' => $rbiUpdate->attested_signature_path,
            'certified' => $rbiUpdate->certified_signature_path,
            default => null,
        };

        abort_unless($path && Storage::exists($path), 404);

        $bytes = Storage::get($path);
        $png = \App\Services\SignatureImage::frame($bytes);
        return response()->stream(fn () => print($png ?? $bytes), 200, [
            'Content-Type' => $png ? 'image/png' : Storage::mimeType($path), 'Cache-Control' => 'private, no-store',
        ]);
    }

    public function exportWord(Request $request, BarangayRbiUpdate $rbiUpdate): StreamedResponse
    {
        $this->authorizeView($request, $rbiUpdate);

        $barangay = str($rbiUpdate->barangay_name ?: 'barangay')->slug('-');
        $month = optional($rbiUpdate->reporting_month)->format('Y-m') ?: 'undated';
        $filename = 'rbi-monthly-'.$barangay.'-'.$month.'.docx';

        return response()->streamDownload(function () use ($rbiUpdate) {
            echo $this->buildWordDocument($rbiUpdate);
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ]);
    }

    public function exportExcel(Request $request, BarangayRbiUpdate $rbiUpdate, RbiSpreadsheet $spreadsheet, RbiTemplateWorkbook $workbook): Response
    {
        $this->authorizeView($request, $rbiUpdate);

        $barangay = str($rbiUpdate->barangay_name ?: 'barangay')->slug('-');
        $month = optional($rbiUpdate->reporting_month)->format('Y-m') ?: 'undated';

        if ($template = $rbiUpdate->formVersion->workbookTemplate) {
            $pages = $this->pdfPages($rbiUpdate, $template->mapping['members'], $template->mapping['deaths']);
            return $workbook->download($template, $rbiUpdate, $pages, 'rbi-monthly-'.$barangay.'-'.$month);
        }

        return response($spreadsheet->build($rbiUpdate, $this->pdfPages($rbiUpdate)), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="rbi-monthly-'.$barangay.'-'.$month.'.xlsx"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function exportPdf(Request $request, BarangayRbiUpdate $rbiUpdate): Response
    {
        $this->authorizeView($request, $rbiUpdate);
        $rbiUpdate->load([
            'barangayUser.barangay',
            'rbiFamilies.members',
            'rbiFamilies.deceasedRecords',
        ]);

        $barangay = $rbiUpdate->barangayUser?->barangay;
        $barangayName = $barangay?->name ?: $rbiUpdate->barangay_name ?: 'Barangay';
        $secretaryName = $rbiUpdate->certified_by;
        $punongBarangayName = $rbiUpdate->attested_by ?: $barangay?->punong_barangay_name;
        $pages = $this->pdfPages($rbiUpdate);
        $month = optional($rbiUpdate->reporting_month)->format('F_Y') ?: 'Undated';
        $filenameBarangay = trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', Str::ascii($barangayName)), '_') ?: 'Barangay';
        $filename = 'RBI_'.$filenameBarangay.'_'.$month.'.pdf';

        $pdf = Pdf::loadView('rbi-updates.pdf', [
            'rbiUpdate' => $rbiUpdate,
            'pages' => $pages,
            'barangayName' => $barangayName,
            'secretaryName' => $secretaryName,
            'punongBarangayName' => $punongBarangayName,
            'reportLogo' => $rbiUpdate->logoDataUri(),
            'certifiedSignatureDataUri' => $this->storageImageDataUri($rbiUpdate->certified_signature_path),
            'preparedSignatureDataUri' => $this->storageImageDataUri($rbiUpdate->prepared_signature_path),
            'attestedSignatureDataUri' => $this->storageImageDataUri($rbiUpdate->attested_signature_path),
        ])->setPaper('a4', 'landscape');

        return $request->boolean('inline') ? $pdf->stream($filename) : $pdf->download($filename);
    }

    private function formRoute(Request $request): string
    {
        return match ($request->input('form_section')) {
            'monthly' => 'barangay.rbi-updates.residents',
            'residents' => 'barangay.rbi-updates.residents',
            'deceased' => 'barangay.rbi-updates.deceased',
            default => 'barangay.rbi-updates.index',
        };
    }

    private function sectionRows(Request $request, array $validated, RbiFormVersion $version, ?BarangayRbiUpdate $report = null): array
    {
        $section = $validated['form_section'] ?? null;
        if ($section === 'monthly' && $request->boolean('no_new_residents') && !empty($report?->rows)) {
            throw ValidationException::withMessages(['rows' => 'This saved report already contains residents. Keep and review those entries before saving.']);
        }
        $rows = $this->cleanRows($section === 'deceased' ? ($report?->rows ?? []) : ($validated['rows'] ?? []), $version);
        if ($section === 'monthly' && $request->boolean('no_new_residents') && $rows !== []) {
            throw ValidationException::withMessages(['rows' => 'Uncheck "No new residents" before including resident entries.']);
        }
        $rows = app(\App\Support\RbiFirstSave::class)->stamp($rows, $report, now());
        \App\Support\RbiEntryClassification::validateRows($rows, $validated['reporting_month']);
        // A subpage owns only its own rows; omitted entries on the other page must survive.
        $deceasedRows = $section === 'residents'
            ? $this->cleanDeceasedRows($report?->deceased_rows ?? [])
            : $this->resolveDeceasedFamilies($this->cleanDeceasedRows($validated['deceased_rows'] ?? []), $rows);

        return [$rows, $deceasedRows];
    }

    private function saveMonthlyReport(Request $request, BarangayRbiUpdate $report, array $attributes): void
    {
        DB::transaction(function () use ($request, $report, $attributes) {
            $area = Barangay::whereKey($request->user()->barangay_id)->lockForUpdate()->firstOrFail();
            if ($report->exists) {
                abort_unless($report->barangay_name === $area->name, 403);
            }
            if (array_key_exists('logo_path', $attributes)) {
                $area->update(['logo_path' => $attributes['logo_path']]);
            } elseif (! $report->exists) {
                $attributes['logo_path'] = $area->logo_path;
            }
            $report->fill($attributes)->save();
            $this->rememberRbiSignatures($request, $report);
            $this->syncRelationalRecords($report, $attributes['rows'], $attributes['deceased_rows']);
        });
        $request->user()->unsetRelation('barangay');
    }

    private function uploadedLogoAttributes(Request $request): array
    {
        if ($request->boolean('remove_report_logo')) {
            return ['logo_path' => null];
        }

        $logo = $request->file('report_logo');
        if (! $logo) {
            return [];
        }

        $name = hash_file('sha256', $logo->getRealPath()).'.'.$logo->extension();
        $path = $logo->storeAs('rbi-logos', $name);
        abort_unless($path, 500, 'The RBI logo could not be saved.');

        return ['logo_path' => $path];
    }

    private function formRules(): array
    {
        return [
            'form_section' => ['nullable', Rule::in(['monthly', 'residents', 'deceased'])],
            'no_new_residents' => ['nullable', 'boolean'],
            'reporting_month' => ['required', 'date_format:Y-m'],
            'report_logo' => ['exclude_if:remove_report_logo,1', 'nullable', 'image', 'mimes:png,jpg,jpeg', 'max:1024', 'dimensions:max_width=2000,max_height=2000'],
            'remove_report_logo' => ['sometimes', 'boolean'],
            'as_of_date' => ['nullable', 'date'],
            'prepared_by' => ['nullable', 'string', 'max:255'],
            'prepared_role' => ['nullable', 'string', 'max:100'],
            'attested_by' => ['nullable', 'string', 'max:255'],
            'rows.*.history_record_id' => ['nullable', 'integer', Rule::exists('new_inhabitants', 'id')->where('barangay_id', request()->user()?->barangay_id)],
            'rows.*.source_row_id' => ['nullable', 'uuid'],
            'rows.*.family_key' => ['nullable', 'uuid'],
            'rows.*.household_number' => ['nullable', 'string', 'max:100'],
            'rows.*.last_name' => ['nullable', 'string', 'max:255'],
            'rows.*.first_name' => ['nullable', 'string', 'max:255'],
            'rows.*.middle_name' => ['nullable', 'string', 'max:255'],
            'rows.*.suffix' => ['nullable', 'string', 'max:30'],
            'rows.*.complete_address' => ['nullable', 'string', 'max:255'],
            'rows.*.recorded_age' => ['nullable', new \App\Rules\RecordedAge],
            'rows.*.education_level' => ['nullable', 'string', 'max:255'],
            'rows.*.religion' => ['nullable', 'string', 'max:255'],
            'rows.*.remarks' => ['nullable', 'string', 'max:2000'],
            'rows.*.entry_type' => ['nullable', Rule::in(array_keys(\App\Support\RbiEntryClassification::labels()))],
            'rows.*.previous_residence' => ['nullable', 'string', 'max:255'],
            'rows.*.previous_residence_unknown' => ['nullable', 'boolean'],
            'rows.*.arrival_date' => ['nullable', 'date_format:Y-m-d'],
            'rows.*.arrival_month' => ['nullable', 'date_format:Y-m'],
            'certified_by' => ['nullable', 'string', 'max:255'],
            'rows' => ['nullable', 'array'],
            'rows.*.household_head' => ['nullable', 'string', 'max:255'],
            'rows.*.household_id' => ['nullable', 'integer', Rule::exists('households', 'id')->where('barangay_id', request()->user()?->barangay_id)],
            'rows.*.inhabitant_id' => ['nullable', 'integer', Rule::exists('inhabitants', 'id')->where('barangay_id', request()->user()?->barangay_id)],
            'rows.*.inhabitant_name' => ['nullable', 'string', 'max:255'],
            'rows.*.sex' => ['nullable', Rule::in(['', 'Male', 'Female'])],
            'rows.*.birth_date' => ['nullable', 'date'],
            'rows.*.birth_place' => ['nullable', 'string', 'max:255'],
            'rows.*.civil_status' => ['nullable', 'string', 'max:100'],
            'rows.*.occupation' => ['nullable', 'string', 'max:255'],
            'rows.*.relationship' => ['nullable', 'string', 'max:255'],
            'deceased_rows' => ['nullable', 'array'],
            'deceased_rows.*.family_key' => ['nullable', 'uuid'],
            'deceased_rows.*.deceased_name' => ['nullable', 'string', 'max:255'],
            'deceased_rows.*.death_date' => ['nullable', 'date'],
            'deceased_rows.*.household_head' => ['nullable', 'string', 'max:255'],
            'deceased_rows.*.household_id' => ['nullable', 'integer', Rule::exists('households', 'id')->where('barangay_id', request()->user()?->barangay_id)],
            'deceased_rows.*.inhabitant_id' => ['nullable', 'integer', Rule::exists('inhabitants', 'id')->where('barangay_id', request()->user()?->barangay_id)],
        ];
    }

    private function authorizeBarangayReportOwner(Request $request, BarangayRbiUpdate $rbiUpdate): void
    {
        abort_unless($rbiUpdate->barangay_user_id === $request->user()->id, 403);
    }

    private function assignedBarangayName(Request $request): string
    {
        $barangay = $request->user()->barangay;
        abort_unless($barangay, 403, 'Your secretary account is not assigned to a barangay.');

        return $barangay->name;
    }

    private function authorizeView(Request $request, BarangayRbiUpdate $rbiUpdate): void
    {
        $canViewAsMunicipal = $request->user()->hasRole(User::ROLE_MUNICIPAL_LGU)
            && $rbiUpdate->status === BarangayRbiUpdate::STATUS_SUBMITTED;

        abort_unless($canViewAsMunicipal || $rbiUpdate->barangay_user_id === $request->user()->id, 403);
    }

    private function blankRows(): array
    {
        return array_fill(0, 5, array_fill_keys(array_keys(BarangayRbiUpdate::rowFields()), ''));
    }

    private function blankDeceasedRows(): array
    {
        return array_fill(0, 3, array_fill_keys(array_keys(BarangayRbiUpdate::deceasedRowFields()), ''));
    }

    private function initialRows($file): array
    {
        $rows = match (strtolower($file->getClientOriginalExtension())) {
            'csv' => $this->readCsvRows($file->getRealPath()),
            'xlsx' => $this->readXlsxRows($file->getRealPath()),
            default => [],
        };

        $rows = $this->cleanRows($rows);

        return count($rows) > 0 ? $rows : $this->blankRows();
    }

    private function readCsvRows(string $path): array
    {
        $handle = fopen($path, 'r');

        if (! $handle) {
            return [];
        }

        $rows = [];
        $fields = array_keys(BarangayRbiUpdate::rowFields());

        while (($data = fgetcsv($handle)) !== false) {
            if (count(array_filter($data)) === 0 || str_contains((string) ($data[0] ?? ''), 'HIH')) {
                continue;
            }

            $rows[] = array_combine($fields, array_pad(array_slice($data, 0, count($fields)), count($fields), ''));
        }

        fclose($handle);

        return $rows;
    }

    private function readXlsxRows(string $path): array
    {
        $zip = new ZipArchive;

        if ($zip->open($path) !== true) {
            return [];
        }

        $sharedStrings = $this->readSharedStrings($zip);
        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();

        if (! $sheetXml) {
            return [];
        }

        $sheet = simplexml_load_string($sheetXml);
        $namespace = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $fields = array_keys(BarangayRbiUpdate::rowFields());
        $columns = range('A', 'H');
        $rows = [];

        foreach ($sheet->children($namespace)->sheetData->row as $sheetRow) {
            $rowNumber = (int) $sheetRow['r'];

            if ($rowNumber <= 5) {
                continue;
            }

            $values = array_fill_keys($columns, '');

            foreach ($sheetRow->children($namespace)->c as $cell) {
                $reference = (string) $cell['r'];
                $column = preg_replace('/\d+/', '', $reference);

                if (! in_array($column, $columns, true)) {
                    continue;
                }

                $rawValue = (string) ($cell->children($namespace)->v ?? '');
                $values[$column] = ((string) $cell['t'] === 's' && is_numeric($rawValue))
                    ? ($sharedStrings[(int) $rawValue] ?? '')
                    : $this->formatSpreadsheetValue($rawValue, $column);
            }

            $rows[] = array_combine($fields, array_values($values));
        }

        return $rows;
    }

    private function readSharedStrings(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');

        if (! $xml) {
            return [];
        }

        $shared = simplexml_load_string($xml);
        $namespace = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $strings = [];

        foreach ($shared->children($namespace)->si as $item) {
            $text = '';

            if (isset($item->children($namespace)->t)) {
                $text .= (string) $item->children($namespace)->t;
            }

            foreach ($item->children($namespace)->r as $run) {
                $text .= (string) ($run->children($namespace)->t ?? '');
            }

            $strings[] = $text;
        }

        return $strings;
    }

    private function formatSpreadsheetValue(string $value, string $column): string
    {
        if ($column === 'D' && is_numeric($value)) {
            return gmdate('Y-m-d', (((int) $value) - 25569) * 86400);
        }

        return $value;
    }

    private function buildEditedWorkbook(BarangayRbiUpdate $rbiUpdate): string
    {
        $columnCount = count(BarangayRbiUpdate::rowFields());
        $deceasedNameColumns = max($columnCount - 2, 1);
        $headers = collect(BarangayRbiUpdate::rowFields())
            ->map(fn (string $label): string => '<th>'.$this->excelEscape($label).'</th>')
            ->implode('');

        $bodyRows = collect($rbiUpdate->rows ?? [])
            ->map(function (array $row): string {
                $cells = collect(array_keys(BarangayRbiUpdate::rowFields()))
                    ->map(fn (string $field): string => '<td>'.$this->excelEscape(
                        $field === 'birth_date'
                            ? $this->formatFormDate((string) ($row[$field] ?? ''))
                            : (string) ($row[$field] ?? '')
                    ).'</td>')
                    ->implode('');

                return '<tr>'.$cells.'</tr>';
            })
            ->implode('');

        if ($bodyRows === '') {
            $bodyRows = '<tr><td colspan="'.$columnCount.'" class="empty">No family members entered.</td></tr>';
        }

        $deceasedRows = collect($rbiUpdate->deceased_rows ?? [])
            ->map(function (array $row) use ($deceasedNameColumns): string {
                return '<tr><td colspan="'.$deceasedNameColumns.'">'.$this->excelEscape((string) ($row['deceased_name'] ?? '')).'</td>'
                    .'<td colspan="2">'.$this->excelEscape($this->formatFormDate((string) ($row['death_date'] ?? ''))).'</td></tr>';
            })
            ->implode('');

        if ($deceasedRows === '') {
            $deceasedRows = '<tr><td colspan="2" class="empty">No deceased inhabitants reported.</td></tr>';
        }

        return '<!doctype html>
<html>
<head>
    <meta charset="UTF-8">
    <style>
        body { font-family: Arial, sans-serif; color: #000000; }
        table { border-collapse: collapse; width: 100%; }
        .title { font-size: 16px; font-weight: 700; text-align: center; }
        th { font-size: 11px; font-weight: 700; text-align: center; vertical-align: middle; }
        td, th { border: 1px solid #000000; padding: 8px; vertical-align: top; white-space: normal; }
        td { font-size: 12px; }
        .section { font-size: 12px; font-weight: 700; }
        .empty { text-align: center; }
        .signature-label { border: 0; font-size: 12px; padding-top: 28px; }
        .signature-line { border: 0; font-size: 12px; font-weight: 700; text-align: center; }
        .signature-title { border: 0; font-size: 11px; text-align: center; }
        .no-border { border: 0; }
    </style>
</head>
<body>
    <table>
        <tr><td colspan="'.$columnCount.'" class="title">Updates of Barangay Registry of Barangay Inhabitants</td></tr>
        <tr><td colspan="'.$columnCount.'" class="title">For the month of '.$this->excelEscape(strtoupper(optional($rbiUpdate->reporting_month)->format('F Y') ?: 'NOT SET')).'</td></tr>
        <tr><td colspan="'.$columnCount.'" class="title">Barangay '.$this->excelEscape($rbiUpdate->barangay_name ?: '____________').'</td></tr>
        <tr>'.$headers.'</tr>
        '.$bodyRows.'
        <tr><td colspan="'.$columnCount.'" class="no-border">&nbsp;</td></tr>
        <tr><th colspan="'.$deceasedNameColumns.'">B. Name of Deceased Registered Barangay Inhabitant</th><th colspan="2">Date of Death</th></tr>
        '.$deceasedRows.'
        <tr><td colspan="'.$columnCount.'" class="no-border">&nbsp;</td></tr>
        <tr>
            <td colspan="3" class="signature-label">Prepared by:</td>
            <td colspan="1" class="no-border"></td>
            <td colspan="4" class="signature-label">Noted by:</td>
        </tr>
        <tr>
            <td colspan="3" class="signature-line">'.$this->excelEscape($rbiUpdate->prepared_by ?? '').'</td>
            <td colspan="1" class="no-border"></td>
            <td colspan="4" class="signature-line">'.$this->excelEscape($rbiUpdate->attested_by ?: '').'</td>
        </tr>
        <tr>
            <td colspan="3" class="signature-title">Barangay Secretary</td>
            <td colspan="1" class="no-border"></td>
            <td colspan="4" class="signature-title">Punong Barangay</td>
        </tr>
    </table>
</body>
</html>';
    }

    private function excelEscape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function formatFormDate(string $value): string
    {
        $timestamp = strtotime($value);

        return $timestamp === false ? $value : date('m/d/y', $timestamp);
    }

    private function buildWordDocument(BarangayRbiUpdate $rbiUpdate): string
    {
        $directory = storage_path('framework/cache');
        if (! is_dir($directory) || ! is_writable($directory)) {
            throw new \RuntimeException('The application cache directory is not writable.');
        }
        $temporaryPath = $directory.DIRECTORY_SEPARATOR.'rbi-word-'.bin2hex(random_bytes(16)).'.tmp';

        $zip = new ZipArchive;

        if ($zip->open($temporaryPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($temporaryPath);
            throw new \RuntimeException('Unable to create the Word document package.');
        }

        $signatureMedia = $this->wordSignatureMedia($rbiUpdate);

        $zip->addFromString('[Content_Types].xml', $this->wordContentTypes());
        $zip->addFromString('_rels/.rels', $this->wordRootRelationships());
        $zip->addFromString('word/document.xml', $this->wordDocumentXml($rbiUpdate, $signatureMedia));
        $zip->addFromString('word/_rels/document.xml.rels', $this->wordDocumentRelationships($signatureMedia));

        foreach ($signatureMedia as $media) {
            $content = isset($media['absolute_path'])
                ? file_get_contents($media['absolute_path'])
                : ($media['bytes'] ?? Storage::get($media['path']));

            if ($content !== false) {
                $zip->addFromString('word/media/'.$media['filename'], $content);
            }
        }

        $zip->close();

        $document = file_get_contents($temporaryPath);
        @unlink($temporaryPath);

        if ($document === false) {
            throw new \RuntimeException('Unable to read the generated Word document.');
        }

        return $document;
    }

    private function wordContentTypes(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
    <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
    <Default Extension="xml" ContentType="application/xml"/>
    <Default Extension="png" ContentType="image/png"/>
    <Default Extension="jpg" ContentType="image/jpeg"/>
    <Default Extension="jpeg" ContentType="image/jpeg"/>
    <Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>
</Types>';
    }

    private function wordRootRelationships(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
    <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>
</Relationships>';
    }

    private function wordSignatureMedia(BarangayRbiUpdate $rbiUpdate): array
    {
        $signatures = [
            'secretary' => [$rbiUpdate->prepared_signature_path, 'rId2', 'secretary-signature'],
            'certified' => [$rbiUpdate->certified_signature_path, 'rId5', 'certified-signature'],
            'captain' => [$rbiUpdate->attested_signature_path, 'rId3', 'captain-signature'],
        ];

        $media = collect($signatures)
            ->filter(fn (array $signature): bool => (bool) $signature[0] && Storage::exists($signature[0]))
            ->map(function (array $signature): array {
                $bytes = Storage::get($signature[0]);
                $framed = \App\Services\SignatureImage::frame($bytes);
                $extension = !$framed && Storage::mimeType($signature[0]) === 'image/jpeg' ? 'jpg' : 'png';
                return [
                    'bytes' => $framed ?? $bytes,
                    'relationship' => $signature[1],
                    'filename' => $signature[2].'.'.$extension,
                ];
            })
            ->all();

        $sealPath = public_path('images/tomas-oppus-seal.png');

        if ($rbiUpdate->logo_path && Storage::exists($rbiUpdate->logo_path)) {
            $size = getimagesizefromstring(Storage::get($rbiUpdate->logo_path));
            $scale = min(112 / $size[0], 80 / $size[1]) * 9525;
            $media['report_logo'] = [
                'path' => $rbiUpdate->logo_path, 'relationship' => 'rId4',
                'filename' => 'rbi-logo.'.pathinfo($rbiUpdate->logo_path, PATHINFO_EXTENSION),
                'width' => max(1, (int) round($size[0] * $scale)),
                'height' => max(1, (int) round($size[1] * $scale)),
            ];
        } elseif (is_file($sealPath)) {
            $media['seal'] = [
                'absolute_path' => $sealPath,
                'relationship' => 'rId4',
                'filename' => 'tomas-oppus-seal.png',
            ];
        }

        return $media;
    }

    private function wordDocumentRelationships(array $signatureMedia): string
    {
        $relationships = collect($signatureMedia)
            ->map(fn (array $media): string => '<Relationship Id="'.$media['relationship'].'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/'.$media['filename'].'"/>')
            ->implode('');

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$relationships.'</Relationships>';
    }

    private function wordDocumentXml(BarangayRbiUpdate $rbiUpdate, array $signatureMedia): string
    {
        $widths = $rbiUpdate->formVersion->columnWidths();
        $tableWidth = array_sum(\App\Support\HouseholdRbi::widths()) * 135;
        $mainWidths = array_map(fn ($width) => (int) round($tableWidth * $width / array_sum($widths)), $widths);
        $month = strtoupper(optional($rbiUpdate->reporting_month)->format('F Y') ?: 'NOT SET');
        $barangay = $rbiUpdate->barangay_name ?: '____________';
        $pages = collect($this->pdfPages($rbiUpdate));

        $familyPages = $pages
            ->map(function (array $page, int $pageIndex) use ($barangay, $pages, $mainWidths, $month, $rbiUpdate, $signatureMedia): string {
                $familyRows = collect($page['members'])->pad(1, []);
                $mainTableRows = [[
                    'cells' => array_values($rbiUpdate->formVersion->memberFields()),
                    'center' => true,
                    'size' => 22,
                    'height' => 850,
                ]];

                foreach ($familyRows->values() as $memberIndex => $row) {
                    $mainTableRows[] = [
                        'cells' => collect(array_keys($rbiUpdate->formVersion->memberFields()))
                            ->map(fn (string $field): string => match ($field) {
                                'household_head' => $memberIndex === 0 ? $page['household_head'] : '',
                                'birth_date' => $this->formatFormDate((string) ($row[$field] ?? '')),
                                'sex' => ['Male' => 'M', 'Female' => 'F'][$row[$field] ?? ''] ?? (string) ($row[$field] ?? ''),
                                default => (string) ($row[$field] ?? ''),
                            })
                            ->all(),
                        'size' => 22,
                        'height' => 420,
                    ];
                }

                $deceasedRows = $page['deceased'];

                if ($deceasedRows === []) {
                    $deceasedRows[] = [];
                }

                $deceasedTableRows = [[
                    'cells' => array_values(BarangayRbiUpdate::deceasedRowFields()),
                    'center' => true,
                    'size' => 22,
                    'height' => 400,
                ]];

                foreach ($deceasedRows as $row) {
                    $deceasedTableRows[] = [
                        'cells' => [
                            (string) ($row['deceased_name'] ?? ''),
                            $this->formatFormDate((string) ($row['death_date'] ?? '')),
                        ],
                        'size' => 22,
                        'height' => 360,
                    ];
                }

                $documentIdOffset = $pageIndex * 4;
                $pageBreak = $pageIndex < $pages->count() - 1
                    ? '<w:p><w:r><w:br w:type="page"/></w:r></w:p>'
                    : '';

                $logo = $signatureMedia['report_logo'] ?? null;
                $letterhead = $logo
                    ? $this->wordImageDrawing($logo['relationship'], 'RBI form logo', $documentIdOffset + 3, $logo['width'], $logo['height'], '  '.BarangayRbiUpdate::DOCUMENT_TITLE)
                    : $this->wordParagraph(BarangayRbiUpdate::DOCUMENT_TITLE, true, true, 22);

                return $letterhead
                    .$this->wordDocumentHeader($barangay, $page['household_number'] ?? '', $rbiUpdate->accomplishedDate()->format('m/d/Y'))
                    .$this->wordParagraph('Household head: '.$page['household_head'].'    For the month of '.$month.($page['continued'] ? ' — CONTINUED' : ''), false, false, 22)
                    .$this->wordTable($mainTableRows, $mainWidths)
                    .$this->wordParagraph('', false, false, 4)
                    .$this->wordTable($deceasedTableRows, [5679, 4900])
                    .$this->wordParagraph('', false, false, 4)
                    .($page['show_signatures'] ? $this->wordSignatureTable(
                        $rbiUpdate->prepared_by ?? '',
                        $rbiUpdate->attested_by ?: '',
                        $signatureMedia,
                        $documentIdOffset,
                        $rbiUpdate->certified_by ?? '',
                        $rbiUpdate->preparedRoleLabel()
                    ) : '')
                    .$pageBreak;
            })
            ->implode('');

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">
    <w:body>'
        .$familyPages
        .'<w:sectPr>
            <w:pgSz w:w="15840" w:h="12240" w:orient="landscape"/>
            <w:pgMar w:top="504" w:right="893" w:bottom="504" w:left="893" w:header="360" w:footer="360" w:gutter="0"/>
        </w:sectPr>
    </w:body>
</w:document>';
    }

    private function wordSignatureTable(string $preparedBy, string $notedBy, array $signatureMedia, int $documentIdOffset, string $certifiedBy, string $preparedRole): string
    {
        $signatureRows = ['', '', '', ''];
        foreach ([['Prepared by:', $preparedBy, $preparedRole, 'secretary', 1], ['Certified Correct:', $certifiedBy, 'Barangay Secretary', 'certified', 4], ['Verified by:', $notedBy, 'Barangay Captain / Punong Barangay', 'captain', 2]] as [$label, $name, $title, $media, $offset]) {
            $image = isset($signatureMedia[$media]) ? $this->wordImageDrawing($signatureMedia[$media]['relationship'], $label, $documentIdOffset + $offset) : $this->wordParagraph('', false, true, 22);
            foreach ([$this->wordParagraph($label, false, true, 22), $image, $this->wordParagraph($name, true, true, 22), $this->wordParagraph($title, false, true, 22)] as $row => $content) {
                $border = $row === 2 ? '<w:tcBorders><w:bottom w:val="single" w:sz="4" w:color="000000"/></w:tcBorders>' : '';
                $signatureRows[$row] .= '<w:tc><w:tcPr><w:tcW w:w="4500" w:type="dxa"/><w:vAlign w:val="center"/>'.$border.'</w:tcPr>'.$content.'</w:tc>';
            }
        }
        $rows = '';
        foreach ($signatureRows as $index => $cells) {
            $rows .= '<w:tr><w:trPr><w:cantSplit/>'.($index === 1 ? '<w:trHeight w:val="1000" w:hRule="atLeast"/>' : '').'</w:trPr>'.$cells.'</w:tr>';
        }

        return '<w:tbl><w:tblPr><w:tblW w:w="13500" w:type="dxa"/><w:tblLayout w:type="fixed"/></w:tblPr><w:tblGrid><w:gridCol w:w="4500"/><w:gridCol w:w="4500"/><w:gridCol w:w="4500"/></w:tblGrid>'.$rows.'</w:tbl>';
    }

    private function wordDocumentHeader(string $barangay, string $household, string $date): string
    {
        $header = $this->wordParagraph('', false, false, 12);
        foreach ([['A. REGION:', 'VIII'], ['B. PROVINCE:', 'SOUTHERN LEYTE'], ['C. CITY/MUNICIPALITY:', 'TOMAS OPPUS'], ['D. BARANGAY:', $barangay], ['E. HOUSEHOLD NO.:', $household]] as $index => [$label, $value]) {
            $paragraph = $this->wordParagraph(trim($label.' '.$value), false, false, 22);
            if ($index === 4) {
                $paragraph = str_replace('<w:pPr>', '<w:pPr><w:tabs><w:tab w:val="right" w:pos="13500"/></w:tabs>', $paragraph);
                $paragraph = str_replace('</w:t>', '</w:t><w:tab/><w:t xml:space="preserve">'.$this->xlsxEscape(trim('DATE ACCOMPLISHED: '.$date)).'</w:t>', $paragraph);
            }
            $header .= $paragraph;
        }

        return $header;
    }

    private function wordImageDrawing(
        string $relationshipId,
        string $name,
        int $documentPropertyId,
        int $width = 1800000,
        int $height = 360000,
        string $caption = ''
    ): string {
        $safeName = $this->xlsxEscape($name);

        $captionRun = $caption === '' ? '' : '<w:r><w:rPr><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/><w:b/><w:position w:val="'.max(0, (int) round($height / 12700 - 8)).'"/><w:sz w:val="22"/></w:rPr><w:t xml:space="preserve">'.$this->xlsxEscape($caption).'</w:t></w:r>';
        return '<w:p><w:pPr><w:spacing w:before="0" w:after="0"/><w:jc w:val="center"/></w:pPr><w:r><w:drawing><wp:inline distT="0" distB="0" distL="0" distR="0">
            <wp:extent cx="'.$width.'" cy="'.$height.'"/><wp:docPr id="'.$documentPropertyId.'" name="'.$safeName.'"/>
            <a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:pic>
                <pic:nvPicPr><pic:cNvPr id="0" name="'.$safeName.'"/><pic:cNvPicPr/></pic:nvPicPr>
                <pic:blipFill><a:blip r:embed="'.$relationshipId.'"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>
                <pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="'.$width.'" cy="'.$height.'"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>
            </pic:pic></a:graphicData></a:graphic>
        </wp:inline></w:drawing></w:r>'.$captionRun.'</w:p>';
    }

    private function wordTable(array $rows, array $widths, bool $borders = true): string
    {
        $borderStyle = $borders
            ? '<w:tblBorders><w:top w:val="single" w:sz="4" w:color="000000"/><w:left w:val="single" w:sz="4" w:color="000000"/><w:bottom w:val="single" w:sz="4" w:color="000000"/><w:right w:val="single" w:sz="4" w:color="000000"/><w:insideH w:val="single" w:sz="4" w:color="000000"/><w:insideV w:val="single" w:sz="4" w:color="000000"/></w:tblBorders>'
            : '<w:tblBorders><w:top w:val="nil"/><w:left w:val="nil"/><w:bottom w:val="nil"/><w:right w:val="nil"/><w:insideH w:val="nil"/><w:insideV w:val="nil"/></w:tblBorders>';

        $grid = collect($widths)
            ->map(fn (int $width): string => '<w:gridCol w:w="'.$width.'"/>')
            ->implode('');

        $tableRows = collect($rows)
            ->map(function (array $row) use ($widths): string {
                $cells = collect($row['cells'])
                    ->map(fn (string $value, int $index): string => $this->wordCell(
                        $value,
                        $widths[$index] ?? 1800,
                        (bool) ($row['bold'] ?? false),
                        (bool) ($row['center'] ?? false),
                        (int) ($row['size'] ?? 22)
                    ))
                    ->implode('');

                $height = isset($row['height'])
                    ? '<w:trPr><w:cantSplit/><w:trHeight w:val="'.(int) $row['height'].'" w:hRule="atLeast"/></w:trPr>'
                    : '';

                return '<w:tr>'.$height.$cells.'</w:tr>';
            })
            ->implode('');

        $tableWidth = array_sum($widths);

        return '<w:tbl><w:tblPr><w:tblW w:w="'.$tableWidth.'" w:type="dxa"/><w:jc w:val="center"/><w:tblLayout w:type="fixed"/>'.$borderStyle.'</w:tblPr><w:tblGrid>'.$grid.'</w:tblGrid>'.$tableRows.'</w:tbl>';
    }

    private function wordCell(string $value, int $width, bool $bold = false, bool $center = false, int $size = 22): string
    {
        return '<w:tc><w:tcPr><w:tcW w:w="'.$width.'" w:type="dxa"/><w:vAlign w:val="center"/><w:tcMar><w:top w:w="55" w:type="dxa"/><w:left w:w="45" w:type="dxa"/><w:bottom w:w="45" w:type="dxa"/><w:right w:w="45" w:type="dxa"/></w:tcMar></w:tcPr>'
            .$this->wordParagraph($value, $bold, $center, $size)
            .'</w:tc>';
    }

    private function wordParagraph(string $value, bool $bold = false, bool $center = false, int $size = 22): string
    {
        $paragraphProperties = '<w:pPr><w:spacing w:before="0" w:after="0"/>'.($center ? '<w:jc w:val="center"/>' : '').'</w:pPr>';
        $runProperties = '<w:rPr><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman" w:eastAsia="Times New Roman"/>'.($bold ? '<w:b/>' : '').'<w:color w:val="000000"/><w:sz w:val="'.$size.'"/><w:szCs w:val="'.$size.'"/></w:rPr>';

        return '<w:p>'.$paragraphProperties.'<w:r>'.$runProperties.'<w:t xml:space="preserve">'.$this->xlsxEscape($value).'</w:t></w:r></w:p>';
    }

    private function xlsxEscape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_COMPAT, 'UTF-8');
    }

    private function cleanRows(array $rows, ?RbiFormVersion $version = null): array
    {
        $fields = array_merge(['family_key', 'household_id', 'household_number', 'inhabitant_id', 'inhabitant_name', 'history_record_id', 'source_row_id', 'first_saved_at'], array_keys(BarangayRbiUpdate::rowFields()), \App\Support\RbiEntryClassification::fields());
        $fields = array_merge($fields, array_column($version?->extra_columns ?? [], 'key'));

        return collect($rows)
            ->map(fn (array $row): array => \App\Support\HouseholdRbi::normalize($row))
            ->map(function (array $row): array {
                if (filter_var($row['previous_residence_unknown'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    $row['previous_residence'] = '';
                }
                if (! empty($row['household_id'])) {
                    $row['household_number'] = \App\Models\Household::whereKey($row['household_id'])->value('household_number') ?? '';
                }

                return $row;
            })
            ->map(fn (array $row): array => collect($fields)
                ->mapWithKeys(fn (string $field): array => [$field => trim((string) ($row[$field] ?? ''))])
                ->all())
            ->filter(fn (array $row): bool => collect($row)
                ->except(array_merge(['family_key', 'household_id', 'household_number', 'inhabitant_id', 'household_head', 'history_record_id', 'source_row_id', 'first_saved_at'], \App\Support\RbiEntryClassification::fields()))
                ->contains(fn (string $value): bool => $value !== ''))
            ->values()
            ->all();
    }

    private function storeReportSignatures(
        Request $request,
        ?string $currentPreparedPath,
        ?string $currentAttestedPath,
        bool $required,
        string $attestedBy
    ): array {
        if (! $required) {
            return [$currentPreparedPath, $currentAttestedPath];
        }
        $report = new BarangayRbiUpdate([
            'prepared_signature_path' => $currentPreparedPath,
            'attested_signature_path' => $currentAttestedPath,
        ]);
        $this->validateReportSignatures($request, $report, $attestedBy);

        return [
            $this->storeSignature($request, 'prepared', $currentPreparedPath),
            $this->storeSignature($request, 'attested', $currentAttestedPath),
        ];
    }

    private function cleanDeceasedRows(array $rows): array
    {
        $fields = array_merge(['family_key', 'household_id', 'household_head', 'inhabitant_id'], array_keys(BarangayRbiUpdate::deceasedRowFields()));

        return collect($rows)
            ->map(fn (array $row): array => collect($fields)
                ->mapWithKeys(fn (string $field): array => [$field => trim((string) ($row[$field] ?? ''))])
                ->all())
            ->filter(fn (array $row): bool => collect($row)
                ->only(array_keys(BarangayRbiUpdate::deceasedRowFields()))
                ->contains(fn (string $value): bool => $value !== ''))
            ->values()
            ->all();
    }

    private function resolveDeceasedFamilies(array $deceasedRows, array $rows): array
    {
        $families = collect($rows)
            ->map(fn (array $row): array => [
                'household_id' => (string) ($row['household_id'] ?? ''),
                'household_head' => trim((string) ($row['household_head'] ?? '')),
                'household_number' => $row['household_number'] ?? '',
                'family_key' => $row['family_key'] ?? '',
            ])
            ->unique(fn (array $family, int $index): string => \App\Support\RbiFamilyIdentity::key($family, $index))
            ->values();

        $deceasedRows = collect($deceasedRows)->map(function (array $row) use ($families): array {
            if ($row['family_key'] !== '') {
                $family = $families->firstWhere('family_key', $row['family_key']);
                if (!$family) throw ValidationException::withMessages(['deceased_rows'=>'Choose a family from this monthly form.']);
                $row['household_id'] = $family['household_id'];
                $row['household_head'] = $family['household_head'];
            }
            return $row;
        })->all();

        if ($families->count() === 1) {
            return collect($deceasedRows)->map(function (array $row) use ($families): array {
                $family = $families->first();
                if ($row['household_id'] === '' && $row['household_head'] === '') {
                    $row['household_id'] = $family['household_id'];
                    $row['household_head'] = $family['household_head'];
                    $row['family_key'] = $family['family_key'];
                } elseif ($row['household_id'] === '' && $row['household_head'] === $family['household_head']) {
                    $row['household_id'] = $family['household_id'];
                }

                return $row;
            })->all();
        }

        if ($families->count() > 1 && collect($deceasedRows)->contains(
            fn (array $row): bool => ($row['household_id'] ?? '') === '' && ($row['household_head'] ?? '') === '' && ($row['family_key'] ?? '') === ''
        )) {
            throw ValidationException::withMessages([
                'deceased_rows' => 'Select the household for every deceased inhabitant when the report contains more than one family.',
            ]);
        }

        return $deceasedRows;
    }

    private function syncRelationalRecords(BarangayRbiUpdate $report, array $rows, array $deceasedRows): void
    {
        DB::transaction(function () use ($report, $rows, $deceasedRows): void {
            $report->deceasedRecords()->delete();
            $report->rbiFamilies()->delete();

            $groupedRows = collect($rows)
                ->groupBy(fn (array $row, int $index): string => \App\Support\RbiFamilyIdentity::key($row, $index));
            $familyMap = [];

            foreach ($groupedRows->values() as $familyPosition => $members) {
                $first = $members->first();
                $family = $report->rbiFamilies()->create([
                    'household_id' => $first['household_id'] ?: null,
                    'household_head' => $first['household_head'],
                    'household_number' => $first['household_number'] ?: null,
                    'position' => $familyPosition,
                ]);
                $familyMap[$this->familyKey($first)] = $family;

                foreach ($members->values() as $memberPosition => $member) {
                    $family->members()->create([
                        'inhabitant_id' => $member['inhabitant_id'] ?: null,
                        'inhabitant_name' => $member['inhabitant_name'],
                        'details' => collect($member)->only(array_merge(array_keys($report->formVersion->memberFields()), \App\Support\RbiEntryClassification::fields()))->all(),
                        'sex' => $member['sex'] ?: null,
                        'birth_date' => $member['birth_date'] ?: null,
                        'birth_place' => $member['birth_place'] ?: null,
                        'civil_status' => $member['civil_status'] ?: null,
                        'occupation' => $member['occupation'] ?: null,
                        'relationship' => $member['relationship'] ?: null,
                        'position' => $memberPosition,
                    ]);
                }
            }

            foreach ($deceasedRows as $position => $deceased) {
                $key = $this->familyKey($deceased);
                $family = $familyMap[$key] ?? null;

                if (! $family && trim((string) ($deceased['household_head'] ?? '')) !== '') {
                    $family = $report->rbiFamilies()->create([
                        'household_id' => $deceased['household_id'] ?: null,
                        'household_head' => $deceased['household_head'],
                        'position' => count($familyMap),
                    ]);
                    $familyMap[$key] = $family;
                }

                $report->deceasedRecords()->create([
                    'barangay_rbi_family_id' => $family?->id,
                    'inhabitant_id' => $deceased['inhabitant_id'] ?: null,
                    'deceased_name' => $deceased['deceased_name'],
                    'death_date' => $deceased['death_date'] ?: null,
                    'position' => $position,
                ]);
            }
        });
    }

    private function familyKey(array $row): string
    {
        return \App\Support\RbiFamilyIdentity::key($row);
    }

    private function pdfPages(BarangayRbiUpdate $report, int $memberCapacity = 7, int $deathCapacity = 3): array
    {
        $families = $report->rbiFamilies->map(function (BarangayRbiFamily $family): array {
            return [
                'household_head' => $family->household_head,
                'household_number' => $family->household?->household_number ?: $family->household_number,
                'members' => $family->members->map(fn ($member): array => \App\Support\HouseholdRbi::normalize(($member->details ?? []) + [
                    'inhabitant_name' => $member->inhabitant_name,
                    'sex' => $member->sex,
                    'birth_date' => optional($member->birth_date)->format('Y-m-d'),
                    'birth_place' => $member->birth_place,
                    'civil_status' => $member->civil_status,
                    'occupation' => $member->occupation,
                    'relationship' => $member->relationship,
                ]))->all(),
                'deceased' => $family->deceasedRecords->map(fn ($record): array => [
                    'deceased_name' => $record->deceased_name,
                    'death_date' => optional($record->death_date)->format('Y-m-d'),
                ])->all(),
            ];
        })->all();

        if ($families === []) {
            $families = collect($report->rows ?? [])
                ->groupBy(fn (array $row, int $index): string => trim((string) ($row['household_head'] ?? '')) ?: '__unnamed_'.$index)
                ->map(fn ($members): array => [
                    'household_head' => (string) ($members->first()['household_head'] ?? ''),
                    'household_number' => $members->first()['household_number'] ?? (\App\Models\Household::find($members->first()['household_id'] ?? null)?->household_number ?? ''),
                    'members' => $members->map(fn ($row) => \App\Support\HouseholdRbi::normalize($row))->values()->all(),
                    'deceased' => [],
                ])->values()->all();
        }

        if ($families === []) {
            $families[] = ['household_head' => '', 'members' => [], 'deceased' => []];
        }

        $unassignedDeaths = $report->deceasedRecords
            ->whereNull('barangay_rbi_family_id')
            ->map(fn ($record): array => [
                'deceased_name' => $record->deceased_name,
                'death_date' => optional($record->death_date)->format('Y-m-d'),
            ])->all();

        if ($unassignedDeaths === [] && $report->deceasedRecords->isEmpty()) {
            $unassignedDeaths = $report->deceased_rows ?? [];
        }

        if ($unassignedDeaths !== []) {
            $families[array_key_last($families)]['deceased'] = array_merge(
                $families[array_key_last($families)]['deceased'],
                $unassignedDeaths
            );
        }

        $pages = [];
        foreach ($families as $familyIndex => $family) {
            $memberChunks = array_chunk($family['members'], $memberCapacity);
            $memberChunks = $memberChunks ?: [[]];
            $deathChunks = array_chunk($family['deceased'], $deathCapacity);
            $deathChunks = $deathChunks ?: [[]];
            $deathStart = count($memberChunks) - 1;
            $pageCount = max(count($memberChunks), $deathStart + count($deathChunks));

            for ($pageIndex = 0; $pageIndex < $pageCount; $pageIndex++) {
                $pages[] = [
                    'household_head' => $family['household_head'],
                    'household_number' => $family['household_number'] ?? '',
                    'members' => $memberChunks[$pageIndex] ?? [],
                    'deceased' => $pageIndex >= $deathStart ? ($deathChunks[$pageIndex - $deathStart] ?? []) : [],
                    'continued' => $pageIndex > 0,
                    'show_signatures' => $pageIndex === $pageCount - 1,
                ];
            }
        }

        return $pages;
    }

    private function storageImageDataUri(?string $path): ?string
    {
        if (! $path || ! Storage::exists($path)) {
            return null;
        }

        $mimeType = Storage::mimeType($path) ?: 'image/png';

        return $this->canRenderImageType($mimeType)
            ? \App\Services\SignatureImage::forReport('data:'.$mimeType.';base64,'.base64_encode(Storage::get($path)))
            : null;
    }

    private function canRenderImageType(string $mimeType): bool
    {
        return ! str_contains($mimeType, 'png') || extension_loaded('gd');
    }
}
