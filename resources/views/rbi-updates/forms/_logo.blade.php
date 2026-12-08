<div class="mb-4">
    @php($logoSource = $editingReport ?? $barangay)
    @php($savedLogo = $logoSource->logoDataUri())
    <div class="my-3 text-center">
        @include('rbi-updates._letterhead', ['logo' => $savedLogo, 'editable' => true])
    </div>
    <details @if($errors->has('report_logo') || old('remove_report_logo')) open @endif>
    <summary>{{ $logoSource->logo_path ? 'Change or remove logo' : 'Add a logo' }}</summary>
    <label for="report-logo">Logo file</label>
    <input id="report-logo" type="file" name="report_logo" accept="image/png,image/jpeg" aria-describedby="report-logo-help">
    <small id="report-logo-help" class="field-help">PNG or JPG, up to 1 MB and 2,000 × 2,000 px. Changes apply to this and future forms.</small>
    @if($formVersion->workbook_template_id)
        <small class="field-help">Word and PDF use this logo. The custom Excel workbook uses its template’s letterhead.</small>
    @endif
    <div id="report-logo-actions" @if(!$logoSource->logo_path) hidden @endif>
        <label><input type="checkbox" id="remove-report-logo" name="remove_report_logo" value="1" @checked(old('remove_report_logo'))> Remove logo</label>
    </div>
    </details>
</div>
<script>
    (() => {
        const input = document.getElementById('report-logo');
        const preview = document.getElementById('report-logo-preview');
        const image = document.getElementById('report-logo-image');
        const actions = document.getElementById('report-logo-actions');
        const remove = document.getElementById('remove-report-logo');
        const hasSavedLogo = !actions.hidden;
        const saved = preview.getAttribute('src');
        let temporaryUrl;
        input.addEventListener('change', () => {
            if (temporaryUrl) URL.revokeObjectURL(temporaryUrl);
            temporaryUrl = input.files[0] ? URL.createObjectURL(input.files[0]) : null;
            if (temporaryUrl) remove.checked = false;
            if (temporaryUrl || saved) preview.src = temporaryUrl || saved;
            else preview.removeAttribute('src');
            actions.hidden = !temporaryUrl && !hasSavedLogo;
            image.hidden = remove.checked || !(temporaryUrl || saved);
        });
        remove.addEventListener('change', () => {
            image.hidden = remove.checked || !(temporaryUrl || saved);
        });
    })();
</script>
