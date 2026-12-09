@extends('layouts.app')

@section('content')
    @php($selectedRole = old('role', App\Models\User::ROLE_RESIDENT))
    @php($isSecretary = $selectedRole === App\Models\User::ROLE_BARANGAY)

    <section class="portal-access portal-access--register" aria-labelledby="registration-title">
        <div class="portal-access-form">
                <div class="portal-access-heading registration-card-head">
                    <h1 id="registration-title">{{ $isSecretary ? 'Secretary-RBI registration' : 'Resident registration' }}</h1>
                </div>

                @if ($errors->any())
                    <div class="errors rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-900" role="alert">
                        <strong>Please review the highlighted information.</strong>
                        <ul>
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <form method="POST" action="{{ route('register.store') }}" class="registration-form">
                    @csrf

                    <fieldset class="account-type-fieldset">
                        <legend>Account type</legend>
                        <div class="account-type-grid">
                            @foreach ($roles as $value => $label)
                                <label class="account-type-option">
                                    <input type="radio" name="role" value="{{ $value }}" @checked($selectedRole === $value) required>
                                    <span class="account-type-icon" aria-hidden="true"><x-app-icon :name="$value === App\Models\User::ROLE_RESIDENT ? 'users' : 'shield'" /></span>
                                    <span>
                                        <strong>{{ $value === App\Models\User::ROLE_BARANGAY ? 'Barangay Secretary (RBI)' : $label }}</strong>
                                        <small>{{ $value === App\Models\User::ROLE_RESIDENT ? 'For people living in a Tomas Oppus barangay' : 'For staff who prepare and submit RBI reports' }}</small>
                                    </span>
                                </label>
                            @endforeach
                        </div>
                    </fieldset>

                    <div class="registration-section">
                        <div class="registration-section-head">
                            <span>Personal information</span>
                        </div>

                        <div class="registration-fields grid grid-cols-1 gap-5 md:grid-cols-2">
                            <div class="field-group">
                                <label for="name">Full name</label>
                                <input id="name" name="name" type="text" value="{{ old('name') }}" autocomplete="name" placeholder="e.g. Maria D. Santos" @error('name') aria-invalid="true" @enderror required>
                                @error('name') <small class="field-error text-sm text-red-700">{{ $message }}</small> @enderror
                            </div>

                            <div class="field-group">
                                <label for="email">Email address</label>
                                <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="email" placeholder="name@example.com" aria-describedby="registration-email-help" @error('email') aria-invalid="true" @enderror required>
                                <small id="registration-email-help" class="block mt-2 text-sm text-slate-600">Use an email address you can access for barangay notices and documents.</small>
                                @error('email') <small class="field-error text-sm text-red-700">{{ $message }}</small> @enderror
                            </div>

                            <div class="field-group registration-field-wide md:col-span-2">
                                <label for="barangay_id">Barangay</label>
                                <select id="barangay_id" name="barangay_id" @error('barangay_id') aria-invalid="true" @enderror required>
                                    <option value="">Select your barangay</option>
                                    @foreach ($barangays as $barangay)
                                        <option value="{{ $barangay->id }}" @selected((string) old('barangay_id') === (string) $barangay->id)>
                                            {{ $barangay->name }}@if($barangay->localName()) — {{ $barangay->localName() }}@endif
                                        </option>
                                    @endforeach
                                </select>
                                @error('barangay_id') <small class="field-error text-sm text-red-700">{{ $message }}</small> @enderror
                            </div>
                        </div>
                    </div>

                    <div class="registration-section secretary-fields" data-secretary-fields @if(!$isSecretary) hidden @endif>
                        <div class="registration-section-head">
                            <span>Secretary-RBI details</span>
                        </div>

                        <div class="registration-fields grid grid-cols-1 gap-5 md:grid-cols-2">
                            <div class="field-group">
                                <label for="user_id">Secretary-RBI user ID</label>
                                <input id="user_id" name="user_id" type="text" value="{{ old('user_id') }}" autocomplete="username" aria-describedby="staff-id-help" placeholder="e.g. TO-BANDAY-001" @error('user_id') aria-invalid="true" @enderror @disabled(!$isSecretary) @required($isSecretary)>
                                <small id="staff-id-help" class="field-help">You can reuse the staff ID assigned to your barangay, even with a new email. DILG will review your request for access to the existing account.</small>
                                @error('user_id') <small class="field-error text-sm text-red-700">{{ $message }}</small> @enderror
                            </div>

                            <div class="field-group">
                                <label for="previous_login">Previous email or staff ID (optional)</label>
                                <input id="previous_login" name="previous_login" type="text" value="{{ old('previous_login') }}" @disabled(!$isSecretary)>
                                <small class="field-help">If both your email and staff ID have changed, enter one from your original account so DILG can restore access to your records.</small>
                            </div>
                        </div>
                    </div>

                    <div class="registration-section">
                        <div class="registration-section-head">
                            <span>Account security</span>
                            <small id="registration-password-help">Use at least 8 characters.</small>
                        </div>

                        <div class="registration-fields grid grid-cols-1 gap-5 md:grid-cols-2">
                            <div class="field-group">
                                <label for="password">Password</label>
                                <x-password-control field-id="password">
                                    <input id="password" name="password" type="password" autocomplete="new-password" aria-describedby="registration-password-help" @error('password') aria-invalid="true" @enderror required>
                                </x-password-control>
                                @error('password') <small class="field-error text-sm text-red-700">{{ $message }}</small> @enderror
                            </div>

                            <div class="field-group">
                                <label for="password_confirmation">Confirm password</label>
                                <x-password-control field-id="password_confirmation" label="password confirmation">
                                    <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required>
                                </x-password-control>
                            </div>
                        </div>
                    </div>

                    <button class="primary-block registration-submit" id="registration-submit" type="submit">{{ $isSecretary ? 'Create Secretary-RBI Account' : 'Create Resident Account' }}</button>
                </form>

                <p class="form-footer">Already registered? <a href="{{ route('login') }}">Sign in to your account</a></p>
        </div>
        <aside class="portal-registration-guide" aria-labelledby="registration-guide-title">
            <span class="portal-guide-icon" aria-hidden="true"><x-app-icon name="shield" /></span>
            <h2 id="registration-guide-title">Account approval</h2>
            <p id="approval-note" aria-live="polite">{{ $isSecretary ? 'The Municipal LGU reviews secretary accounts before granting access.' : 'Your barangay secretary reviews your resident account before granting access.' }}</p>
            <a href="{{ route('home') }}#about">View registration guide <x-app-icon name="arrow-right" /></a>
        </aside>
    </section>
@endsection

@push('scripts')
    <script>
        (() => {
            const roleInputs = document.querySelectorAll('input[name="role"]');
            const secretaryFields = document.querySelector('[data-secretary-fields]');
            const secretaryInputs = secretaryFields.querySelectorAll('input');
            const title = document.getElementById('registration-title');
            const approvalNote = document.getElementById('approval-note');
            const submit = document.getElementById('registration-submit');

            function selectedRole() {
                return document.querySelector('input[name="role"]:checked')?.value;
            }

            function updateRegistrationForm() {
                const isSecretary = selectedRole() === @json(App\Models\User::ROLE_BARANGAY);

                secretaryFields.hidden = !isSecretary;
                secretaryInputs.forEach((input) => {
                    input.disabled = !isSecretary;
                    input.required = isSecretary && input.name === 'user_id';
                });

                title.textContent = isSecretary ? 'Secretary-RBI registration' : 'Resident registration';
                approvalNote.textContent = isSecretary
                    ? 'The Municipal LGU reviews secretary accounts before granting access.'
                    : 'Your barangay secretary reviews your resident account before granting access.';
                submit.textContent = isSecretary ? 'Create Secretary-RBI Account' : 'Create Resident Account';
            }

            roleInputs.forEach((input) => input.addEventListener('change', updateRegistrationForm));
            updateRegistrationForm();
        })();
    </script>
@endpush
