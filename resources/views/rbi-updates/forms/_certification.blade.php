                    <h3 class="section-title text-lg font-semibold text-slate-900" id="certification-section">Monthly Form Certification</h3>
                    <p>{{ ($collectSignatures ?? false) ? 'Draw or upload a signature to replace a saved one.' : 'Sign when submitting or adding this report to Consolidated RBI.' }}</p>
                    <div class="rbi-signers grid grid-cols-1 gap-5 xl:grid-cols-3">
                        @php
                            $signers = $editingReport ? $editingReport->only(['certified_by', 'attested_by']) : $barangay->rbiSignerDefaults();
                        @endphp
                        @foreach ([['prepared_by', 'prepared_signature_data', 'prepared_signature_path', 'Prepared by', $editingReport?->preparedRoleLabel() ?? 'BHW / Encoder', 'secretary', $editingReport?->prepared_by ?? ''], ['certified_by', 'certified_signature_data', 'certified_signature_path', 'Certified Correct', 'Barangay Secretary', 'certified', $signers['certified_by']], ['attested_by', 'attested_signature_data', 'attested_signature_path', 'Verified by', 'Barangay Captain / Punong Barangay', 'captain', $signers['attested_by']]] as [$nameField, $field, $pathField, $label, $role, $type, $defaultName])
                            @php
                                $slot = str_replace('_by', '', $nameField);
                                $saved = ($savedSignatures ?? [])[$slot] ?? null;
                                if ($editingReport?->{$pathField} || ($defaultName && $saved && strcasecmp(trim($defaultName), trim($saved['name'])) !== 0)) $saved = null;
                                if ($saved && !$defaultName) $defaultName = $saved['name'];
                            @endphp
                            <section class="signature-pad-field flex min-w-0 flex-col gap-3 rounded-xl border border-slate-200 bg-slate-50 p-4" aria-labelledby="{{ $nameField }}-heading">
                                <div><h4 id="{{ $nameField }}-heading" class="text-xs font-semibold uppercase tracking-wide text-blue-800">{{ $label }}</h4>
                                    @if($nameField !== 'prepared_by')<p class="text-base font-bold text-slate-900">{{ $role }}</p>@endif
                                </div>
                                @if($nameField === 'prepared_by')
                                    <div>
                                        <label for="prepared_role">Designation</label>
                                        <input id="prepared_role" name="prepared_role" type="text" value="{{ old('prepared_role', $role) }}" placeholder="BHW / Encoder" maxlength="100">
                                    </div>
                                @endif
                                <div><label for="{{ $nameField }}">Full name @if(($collectSignatures ?? false) && $nameField === 'attested_by')<x-required-mark />@endif</label><input id="{{ $nameField }}" name="{{ $nameField }}" type="text" value="{{ old($nameField, $defaultName) }}" placeholder="{{ $nameField === 'prepared_by' ? 'Full name of preparer' : 'Full name of '.$role }}" maxlength="255" @required(($collectSignatures ?? false) && $nameField === 'attested_by')></div>
                                @if($collectSignatures ?? false)
                                <div class="rbi-signature-methods" data-signature-field data-preview-url="{{ route('barangay.signature-preview') }}">
                                <label>{{ $role }} signature @if($type !== 'certified')<x-required-mark />@endif</label>
                                @if ($editingReport?->{$pathField})
                                    <img class="signature-upload-preview" src="{{ route('rbi-updates.signature', [$editingReport, $type]) }}" alt="Saved {{ $role }} signature">
                                    <small class="field-help">Saved signature. Upload or draw below only to replace it.</small>
                                @elseif($saved)
                                    <img class="signature-upload-preview" src="{{ $saved['image'] }}" alt="Saved {{ $role }} signature">
                                    <input type="hidden" name="{{ $slot }}_default_token" value="{{ $saved['token'] }}">
                                    <small class="field-help">Your saved signature will be used. Draw or upload to replace it for future forms.</small>
                                @endif
                                <label for="{{ $nameField }}-upload">Upload signature (PNG or JPG, up to 2 MB)</label>
                                <input id="{{ $nameField }}-upload" name="{{ str_replace('_data', '_upload', $field) }}" type="file" accept="image/png,image/jpeg" data-signature-upload>
                                <img class="signature-upload-preview" data-upload-preview hidden alt="Selected {{ $role }} signature">
                                <p class="field-help">Or draw your signature below.</p>
                                <div class="signature-pad mt-auto" data-signature-pad>
                                    <canvas aria-label="Draw the {{ $role }} signature"></canvas>
                                    <div class="signature-pad-actions"><span>Sign using a mouse, finger, or stylus.</span><button class="secondary-button" type="button" data-clear-signature>Clear</button></div>
                                    <input name="{{ $field }}" type="hidden" value="{{ old($field) }}">
                                </div>
                                </div>
                                @endif
                            </section>
                        @endforeach
                    </div>

