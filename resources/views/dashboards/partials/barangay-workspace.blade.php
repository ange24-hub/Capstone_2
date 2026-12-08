<div class="overview-desk">
    <section class="overview-panel" aria-labelledby="brgy-pending-title">
        <h2 id="brgy-pending-title">For review</h2>
        <ul class="overview-queue">
            <li><a href="{{ route('barangay.resident-approvals.index') }}"><span>Resident registrations</span><strong>{{ number_format($residentApprovalRequests->count()) }}</strong><x-app-icon name="arrow-right" /></a></li>
            <li><a href="{{ route('barangay.document-requests.index') }}"><span>Document requests</span><strong>{{ number_format($pendingDocuments) }}</strong><x-app-icon name="arrow-right" /></a></li>
            <li><a href="{{ route('barangay.document-requests.index') }}#document-requests"><span>Verify payments</span><x-app-icon name="arrow-right" /></a></li>
        </ul>
    </section>
    <section class="overview-panel" aria-labelledby="brgy-reporting-title">
        <header class="overview-panel-head">
            <h2 id="brgy-reporting-title">Monthly RBI reports</h2>
            <a href="{{ route('barangay.rbi-updates.index') }}">Open forms</a>
        </header>
        <dl class="overview-report-totals">
            <div><dt>Drafts</dt><dd>{{ number_format($draftRbi) }}</dd></div>
            <div><dt>Submitted</dt><dd>{{ number_format($submittedRbi) }}</dd></div>
        </dl>
        @if ($latestRbi = $rbiUpdates->first())
            <div class="overview-report-line">
                <span>Latest report</span>
                <a href="{{ route('rbi-updates.show', $latestRbi) }}">{{ optional($latestRbi->reporting_month)->format('F Y') ?: 'View report' }}</a>
                <x-status-badge :status="$latestRbi->status">{{ $latestRbi->statusLabel() }}</x-status-badge>
            </div>
        @else
            <div class="overview-report-line"><span>No monthly report yet</span><a href="{{ route('barangay.rbi-updates.residents', ['new' => 1]) }}">Create RBI form</a></div>
        @endif
    </section>
</div>
