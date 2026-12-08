<?php

namespace App\Services;

use App\Models\PopulationReportSubmission;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PopulationReportSignatures
{
    public function savedFor(User $user, ?int $submissionId = null): array
    {
        if ($submissionId !== null) return $this->fromSubmission($user, $submissionId);
        $profiles = SignerDefaults::forUser($user);
        $saved = [];
        foreach (SignerDefaults::POPULATION as $key => $slot) {
            if (isset($profiles[$slot])) $saved[$key] = $profiles[$slot];
        }
        return $saved;
    }

    public function fromSubmission(User $user, ?int $submissionId = null): array
    {
        if (! $user->hasRole(User::ROLE_BARANGAY) || ! $user->barangay_id) return [];

        // Reuse only this staff member's successfully submitted, intact copy.
        // The report snapshot already persists across sessions and devices.
        $submission = PopulationReportSubmission::query()
            ->where('barangay_id', $user->barangay_id)->where('submitted_by', $user->id)
            ->when($submissionId, fn ($query) => $query->whereKey($submissionId))
            ->whereNotNull('snapshot->signatures')
            ->orderByDesc('submitted_at')->orderByDesc('id')->first();
        if (! $submission) return [];
        $snapshot = $submission->snapshot;
        if (! hash_equals($submission->snapshot_hash, app(PopulationReportSubmissionSnapshot::class)->hash($snapshot))) return [];

        $saved = [];
        foreach (['prepared', 'submitted'] as $key) {
            $signature = $snapshot['signatures'][$key] ?? null;
            if (is_array($signature) && is_string($signature['name'] ?? null)
                && is_string($signature['image'] ?? null)
                && str_starts_with($signature['image'], 'data:image/png;base64,')) {
                $saved[$key] = $signature + ['source_id' => $submission->id];
            }
        }
        return $saved;
    }

    public function capture(Request $request): array
    {
        $rules = ['signature_source_id' => ['nullable', 'integer', 'min:1']];
        foreach (['prepared', 'submitted'] as $key) {
            $rules[$key.'_name'] = ['required', 'string', 'max:255'];
            $rules[$key.'_signature_upload'] = ['nullable', 'file', 'mimes:png,jpg,jpeg', 'max:2048'];
            $rules[$key.'_signature_data'] = ['nullable', 'string', 'max:2800000'];
            $rules[$key.'_default_token'] = ['nullable', 'string', 'size:64'];
            $rules[$key.'_signature_reuse'] = ['nullable', 'boolean'];
        }
        $request->validate($rules);
        $result = [];
        $saved = ($request->boolean('prepared_signature_reuse') || $request->boolean('submitted_signature_reuse'))
            ? $this->fromSubmission($request->user(), $request->integer('signature_source_id') ?: null) : [];
        foreach (['prepared'=>'Barangay Secretary', 'submitted'=>'Punong Barangay'] as $key=>$role) {
            $field = $key.'_signature_data';
            $upload = $request->file($key.'_signature_upload');
            $data = (string) $request->input($field, '');
            $fail = fn ($message) => throw ValidationException::withMessages([$field=>$message]);
            if ($request->boolean($key.'_signature_reuse')) {
                if ($upload || $data !== '') $fail('Choose the saved signature or a replacement, not both.');
                if ($token = $request->input($key.'_default_token')) {
                    $default = SignerDefaults::forUser($request->user())[SignerDefaults::POPULATION[$key]] ?? null;
                    if (!$default || !hash_equals($default['token'], $token)) $fail('The saved signature changed. Reload to review it.');
                    $saved[$key] = $default;
                } elseif (!$request->filled('signature_source_id')) {
                    $fail('Review the saved signature before submitting.');
                }
                if (! isset($saved[$key])) $fail('No saved '.$role.' signature is available. Please upload or draw one.');
                if (strcasecmp(trim($request->input($key.'_name')), trim($saved[$key]['name'])) !== 0) $fail('Draw or upload a signature for the new printed name.');
                $result[$key] = ['name' => trim($request->input($key.'_name')),
                    'image' => $saved[$key]['image'], 'method' => $saved[$key]['method']];
                continue;
            }
            if ($upload && $data !== '') $fail('Choose an image or draw a signature, not both.');
            if ($upload) {
                $bytes = file_get_contents($upload->getRealPath());
            } elseif (preg_match('#^data:image/png;base64,([A-Za-z0-9+/=]+)$#', $data, $match)) {
                $bytes = base64_decode($match[1], true);
            } else {
                $fail('Upload or draw the '.$role.' signature before submitting.');
            }
            $info = is_string($bytes) ? @getimagesizefromstring($bytes) : false;
            if (! $info || strlen($bytes)>2097152 || ! in_array($info['mime'], ['image/png','image/jpeg'], true)
                || $info[0]>3000 || $info[1]>2000 || $info[0]<10 || $info[1]<10) {
                $fail('Use a valid PNG/JPG signature up to 2 MB and 3000 × 2000 pixels.');
            }
            $png = SignatureImage::frame($bytes, true);
            if ($png === null) $fail('The '.$role.' signature appears blank or incomplete. Please sign again.');
            $result[$key] = ['name'=>trim($request->input($key.'_name')), 'image'=>'data:image/png;base64,'.base64_encode($png),
                'method'=>$upload ? 'uploaded_image' : 'drawn_signature'];
        }
        return $result;
    }
}
