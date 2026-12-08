<a class="rbi-history-edit" href="{{ route('barangay.rbi-updates.residents', ['edit' => $report->id]) }}" aria-label="Edit {{ $period }} form">Edit form</a>
<form method="POST" action="{{ route('barangay.rbi-updates.destroy', $report) }}" onsubmit="return confirm('Delete the {{ $period }} monthly RBI form? This permanently removes the report and its report entries.')">
    @csrf
    @method('DELETE')
    <button type="submit" class="secondary-button danger-button" aria-label="Delete {{ $period }} form">Delete form</button>
</form>
