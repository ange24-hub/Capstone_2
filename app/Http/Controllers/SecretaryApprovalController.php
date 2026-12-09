<?php

namespace App\Http\Controllers;

use App\Models\SecretaryAccessRequest;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

class SecretaryApprovalController extends Controller
{
    public function approve(Request $request, User $secretary): RedirectResponse
    {
        $this->reviewPendingRegistration($secretary, [
            'approval_status' => User::APPROVAL_APPROVED,
            'approved_at' => now(),
            'approved_by' => $request->user()->id,
        ]);
        return back()->with('status', $secretary->name.' has been approved as secretary of Barangay '.$secretary->barangay->name.'.');
    }

    public function reject(Request $request, User $secretary): RedirectResponse
    {
        $this->reviewPendingRegistration($secretary, [
            'approval_status' => User::APPROVAL_REJECTED,
            'approved_at' => null,
            'approved_by' => $request->user()->id,
        ]);
        return back()->with('status', $secretary->name.'\'s secretary registration has been rejected.');
    }

    private function reviewPendingRegistration(User $secretary, array $decision): void
    {
        $updated = User::whereKey($secretary->id)
            ->where('role', User::ROLE_BARANGAY)
            ->where('approval_status', User::APPROVAL_PENDING)
            ->update($decision);
        abort_unless($updated, 404);
    }

    public function approveAccess(Request $request, SecretaryAccessRequest $accessRequest): RedirectResponse
    {
        try {
            $status = DB::transaction(function () use ($request, $accessRequest) {
                $secretary = User::lockForUpdate()->findOrFail($accessRequest->user_id);
                $pending = SecretaryAccessRequest::lockForUpdate()->findOrFail($accessRequest->id);

                if (! $secretary->hasRole(User::ROLE_BARANGAY) || (int) $secretary->barangay_id !== (int) $pending->barangay_id) {
                    return 'The account assignment has changed. Reject this request and verify the secretary’s current assignment.';
                }

                if ($secretary->email !== $pending->email) {
                    Password::deleteToken($secretary);
                    $secretary->email_verified_at = null;
                }
                $secretary->remember_token = Str::random(60);
                $secretary->fill($pending->only('email', 'staff_id', 'password'));
                $secretary->fill([
                    'approval_status' => User::APPROVAL_APPROVED,
                    'approved_at' => now(),
                    'approved_by' => $request->user()->id,
                ])->save();
                Password::deleteToken($secretary);
                $secretary->tokens()->delete();
                $pending->delete();

                return $secretary->name.' can now sign in to the original account with the approved login details.';
            }, 3);
        } catch (UniqueConstraintViolationException) {
            $status = 'The requested email or staff ID now belongs to another account. Reject the request and ask the secretary to register again with corrected details.';
        }

        return back()->with('status', $status);
    }

    public function rejectAccess(SecretaryAccessRequest $accessRequest): RedirectResponse
    {
        abort_unless(SecretaryAccessRequest::whereKey($accessRequest->id)->delete(), 404);

        return back()->with('status', 'The existing-account request has been rejected.');
    }
}
