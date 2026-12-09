<?php

namespace App\Http\Controllers;

use App\Models\Barangay;
use App\Models\SecretaryAccessRequest;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AuthController extends Controller
{
    public function showLogin(): View
    {
        return view('auth.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'login' => ['nullable', 'required_without:email', 'string', 'max:255'],
            'email' => ['nullable', 'required_without:login', 'string', 'max:255'],
            'password' => ['required', 'string'],
        ]);

        $login = $validated['login'] ?? $validated['email'];
        $field = filter_var($login, FILTER_VALIDATE_EMAIL) ? 'email' : 'staff_id';

        if (! Auth::attempt([$field => $login, 'password' => $validated['password']], $request->boolean('remember'))) {
            return back()
                ->withErrors(['login' => 'The provided email or user ID does not match our records.'])
                ->withInput(['login' => $login]);
        }

        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }

    public function showRegister(): View
    {
        return view('auth.register', [
            'roles' => [
                User::ROLE_RESIDENT => User::roleLabels()[User::ROLE_RESIDENT],
                User::ROLE_BARANGAY => 'Secretary-RBI',
            ],
            'barangays' => Barangay::where('municipality', Barangay::MUNICIPALITY)
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function showForgotPassword(): View
    {
        return view('auth.forgot-password');
    }

    public function sendPasswordResetLink(Request $request): RedirectResponse
    {
        $credentials = $request->validate(['email' => ['required', 'email']]);
        $credentials['email'] = Str::lower(trim($credentials['email']));

        // Keep the response identical for known and unknown emails to prevent account discovery.
        try {
            Password::sendResetLink($credentials);
        } catch (\Throwable $exception) {
            Log::warning('Password reset notification could not be delivered.', [
                'exception' => $exception::class,
                // SMTP exceptions may contain account details or server transcripts.
                'diagnostic' => 'Run php artisan sbispgm:mail-check on the application server.',
            ]);
        }

        return back()->with('status', 'Request received. If this email is registered and email delivery is available, you should receive a reset link. Check Spam/Junk. If it does not arrive, wait one minute before retrying or contact your administrator.');
    }

    public function showResetPassword(Request $request, string $token): View
    {
        return view('auth.reset-password', [
            'token' => $token,
            'email' => $request->query('email'),
        ]);
    }

    public function resetPassword(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', PasswordRule::defaults()],
        ]);
        $credentials['email'] = Str::lower(trim($credentials['email']));

        $status = Password::reset($credentials, function (User $user, string $password): void {
            $user->forceFill([
                'password' => Hash::make($password),
                'remember_token' => Str::random(60),
            ])->save();

            $user->tokens()->delete();
            event(new PasswordReset($user));
        });

        if ($status !== Password::PASSWORD_RESET) {
            return back()->withInput($request->only('email'))->withErrors(['email' => __($status)]);
        }

        return redirect()->route('login')->with('status', __($status));
    }

    public function register(Request $request): RedirectResponse
    {
        $request->merge([
            'name' => trim((string) $request->input('name')),
            'email' => Str::lower(trim((string) $request->input('email'))),
            'user_id' => Str::upper(trim((string) $request->input('user_id'))),
        ]);

        $isSecretary = $request->input('role') === User::ROLE_BARANGAY;
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::when(! $isSecretary, 'unique:users,email')],
            'user_id' => ['exclude_unless:role,'.User::ROLE_BARANGAY, 'required', 'string', 'max:100', 'alpha_dash'],
            'previous_login' => ['exclude_unless:role,'.User::ROLE_BARANGAY, 'nullable', 'string', 'max:255'],
            'role' => ['required', 'in:resident,barangay'],
            'barangay_id' => ['required', Rule::exists('barangays', 'id')->where('municipality', Barangay::MUNICIPALITY)],
            'password' => ['required', 'confirmed', PasswordRule::defaults()],
        ]);

        $attributes = [
            'name' => $validated['name'],
            'email' => $validated['email'],
            'staff_id' => $validated['user_id'] ?? null,
            'role' => $validated['role'],
            'barangay_id' => $validated['barangay_id'],
            'approval_status' => User::APPROVAL_PENDING,
            'approved_at' => null,
            'password' => Hash::make($validated['password']),
        ];

        try {
            $user = DB::transaction(function () use ($attributes, $isSecretary, $validated) {
                if ($isSecretary && $this->requestExistingAccess($attributes, $validated['previous_login'] ?? null)) {
                    return null;
                }

                return User::create($attributes);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => 'These registration details are already in use. Please try again or contact the DILG administrator.']);
        }

        if ($user === null) {
            return redirect()->route('login')->with('status', 'Your existing-account request is awaiting DILG review. Once approved, sign in with the login details from your request.');
        }

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('dashboard');
    }

    private function requestExistingAccess(array $attributes, ?string $previousLogin): bool
    {
        $matches = User::where('email', $attributes['email'])->orWhere('staff_id', $attributes['staff_id']);
        if ($previousLogin !== null) {
            $field = str_contains($previousLogin, '@') ? 'email' : 'staff_id';
            $previousLogin = $field === 'email' ? Str::lower($previousLogin) : Str::upper($previousLogin);
            $matches->orWhere($field, $previousLogin);
        }
        $accounts = $matches->orderBy('id')->lockForUpdate()->get();
        if ($accounts->isEmpty() && $previousLogin === null) {
            return false;
        }

        $account = $accounts->first();
        if ($accounts->count() !== 1 || ! $account->hasRole(User::ROLE_BARANGAY)
            || (int) $account->barangay_id !== (int) $attributes['barangay_id']
            || ($previousLogin !== null && strcasecmp((string) $account->{$field}, $previousLogin) !== 0)) {
            throw ValidationException::withMessages(['user_id' => 'Check your secretary login details and assigned barangay, or contact the DILG administrator.']);
        }

        if (! SecretaryAccessRequest::storageReady()) {
            throw ValidationException::withMessages(['user_id' => 'Existing-account requests are temporarily unavailable. Please contact the DILG administrator or try again later.']);
        }
        if (SecretaryAccessRequest::where('user_id', $account->id)->exists()) {
            throw ValidationException::withMessages(['user_id' => 'An existing-account request is already awaiting DILG review. Contact the administrator to change the request.']);
        }

        SecretaryAccessRequest::create(['user_id' => $account->id] + Arr::only(
            $attributes, ['barangay_id', 'name', 'email', 'staff_id', 'password']
        ));

        return true;
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    public function pendingApproval(Request $request): View
    {
        return view('auth.pending-approval', [
            'resident' => $request->user()->load('barangay'),
        ]);
    }
}
