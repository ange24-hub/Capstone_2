<article class="snapshot-sheet">
    <header class="snapshot-heading">
        <div class="snapshot-letterhead">
            <img src="{{ asset('images/tomas-oppus-seal.png') }}" width="48" height="48" alt="">
            <div><small>Republic of the Philippines · Region VIII</small><strong>Municipality of Tomas Oppus</strong><small>Province of Southern Leyte</small></div>
        </div>
        <div class="snapshot-title">
            <p>Registry snapshot <span>{{ $submission->reference() }}</span></p>
            <h1 id="registry-submission-title">{{ $submission->scopeLabel() }}</h1>
            <div>Barangay {{ $submission->barangay_name }}</div>
        </div>
    </header>
    <dl class="snapshot-facts">
        <div><dt>Residents</dt><dd>{{ number_format($submission->record_count) }}</dd></div>
        <div><dt>Households</dt><dd>{{ number_format($householdCount) }}</dd></div>
        <div><dt>As of</dt><dd>{{ $submission->as_of->timezone('Asia/Manila')->format('M j, Y · g:i A') }}</dd></div>
        <div><dt>Submitted by</dt><dd>{{ $submission->submitter?->name ?? 'Account unavailable' }}<small>{{ $submission->submitted_at->timezone('Asia/Manila')->format('M j, Y · g:i A') }}</small></dd></div>
    </dl>
    <div class="snapshot-table-heading"><h2>Resident records</h2><small>Scroll horizontally for all columns &rarr;</small></div>
    <div class="snapshot-scroll" tabindex="0" role="region" aria-label="Submitted resident records">
        <table>
            <thead><tr>
                @foreach (\App\Models\RegistryReportSubmission::COLUMNS as $label)
                    <th scope="col">{{ $label }}</th>
                @endforeach
            </tr></thead>
            <tbody>
                @forelse ($submission->snapshot ?? [] as $row)
                    <tr>
                        @foreach (\App\Models\RegistryReportSubmission::displayRow($row) as $value)
                            <td>{{ $value }}</td>
                        @endforeach
                    </tr>
                @empty
                    <tr><td colspan="19">No resident records in this snapshot.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</article>
