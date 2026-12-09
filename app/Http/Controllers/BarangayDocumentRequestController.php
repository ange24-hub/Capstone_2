<?php

namespace App\Http\Controllers;

use App\Models\DocumentRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class BarangayDocumentRequestController extends Controller
{
    public function update(Request $request, DocumentRequest $documentRequest): RedirectResponse
    {
        abort_unless($request->user()->barangay_id, 403);
        abort_unless($request->user()->barangay_id === $documentRequest->barangay_id, 403);

        $validated = $request->validate([
            'status' => ['required', Rule::in(array_keys(DocumentRequest::statusLabels()))],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        return DB::transaction(function () use ($request, $documentRequest, $validated) {
            $documentRequest = DocumentRequest::lockForUpdate()->findOrFail($documentRequest->id);
            $needsVerifiedPayment = in_array($validated['status'], [
                DocumentRequest::STATUS_READY,
                DocumentRequest::STATUS_COMPLETED,
            ], true);

            if ($needsVerifiedPayment && ! $documentRequest->isPaid()) {
                return back()->withErrors([
                    'status' => 'Set the fee and verify the GCash or in-person payment before marking this document ready or completed.',
                ]);
            }

            $documentRequest->update([
                'status' => $validated['status'],
                'remarks' => $validated['remarks'] ?? null,
                'reviewed_by' => $request->user()->id,
                'processed_at' => now(),
            ]);

            $redirect = $documentRequest->status === DocumentRequest::STATUS_COMPLETED
                ? redirect()->route('barangay.document-requests.history')
                : back();
            return $redirect->with('status', 'Document request '.$documentRequest->reference_number.' was updated to '.$documentRequest->statusLabel().'.');
        });
    }
}
