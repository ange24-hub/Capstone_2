@php
    $documentFields = [
        ['A. REGION:', 'VIII'],
        ['B. PROVINCE:', 'SOUTHERN LEYTE'],
        ['C. CITY/MUNICIPALITY:', 'TOMAS OPPUS'],
        ['D. BARANGAY:', $documentBarangay ?? 'All barangays'],
        ['E. HOUSEHOLD NO.:', $documentHousehold ?? ''],
    ];
@endphp
<header class="report-document-header {{ ($documentPrintOnly ?? false) ? 'report-document-header--print' : '' }}">
    @if(!empty($pdfLetterhead) && !empty($documentLogo))
        <table role="presentation" style="width:auto;margin:0 auto 8pt;border-collapse:collapse">
            <tr>
                <td style="padding:0 6pt 0 0;vertical-align:middle"><img src="{{ $documentLogo }}" alt="RBI form logo" style="display:block;max-width:112px;max-height:80px"></td>
                <td style="padding:0;vertical-align:middle"><h1 style="margin:0;font:bold 11pt 'Times New Roman',serif">{{ $documentTitle }}</h1></td>
            </tr>
        </table>
    @else
        <h1 class="report-document-title">
            @if(!empty($documentLogo))
                @include('rbi-updates._letterhead', ['logo' => $documentLogo])
            @else
                {{ $documentTitle }}
            @endif
        </h1>
    @endif
    <div class="report-document-fields" aria-label="Report location and household">
        @foreach($documentFields as $index => [$label, $value])
            <p class="report-document-field">
                @if($index === 4)
                    <span class="report-document-date">DATE ACCOMPLISHED: {{ $documentDate ?? '' }}</span>
                @endif
                <span class="report-document-label">{{ $label }}</span>
                <span class="report-document-value">{{ $value }}</span>
            </p>
        @endforeach
    </div>
</header>
