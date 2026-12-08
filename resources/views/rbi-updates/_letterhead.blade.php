<span style="display:inline-flex;max-width:100%;align-items:center;justify-content:center;vertical-align:middle">
@if(!empty($logo) || ($editable ?? false))
    <span @if($editable ?? false) id="report-logo-image" @endif @if(empty($logo) || (($editable ?? false) && old('remove_report_logo'))) hidden @endif>
    <img @if($editable ?? false) id="report-logo-preview" @endif
         @if(!empty($logo)) src="{{ $logo }}" @endif
         alt="RBI form logo" style="display:inline-block;width:auto;height:auto;max-width:112px;max-height:80px;margin:0 8px 0 0;vertical-align:middle">
    </span>
@endif
<strong>{{ \App\Models\BarangayRbiUpdate::DOCUMENT_TITLE }}</strong>
</span>
