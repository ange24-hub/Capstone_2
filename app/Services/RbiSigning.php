<?php

namespace App\Services;

use App\Models\BarangayRbiUpdate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

trait RbiSigning
{
    private function validateReportSignatures(Request $request, ?BarangayRbiUpdate $report = null, ?string $attestedBy = null, bool $required = true): void
    {
        $rules = [];
        foreach (['prepared', 'certified', 'attested'] as $type) {
            $rules[$type.'_default_token'] = ['nullable', 'string', 'size:64'];
            $rules[$type.'_by'] = ['nullable', 'string', 'max:255'];
            $rules[$type.'_signature_data'] = ['nullable', 'string', 'max:3000000'];
            $rules[$type.'_signature_upload'] = ['nullable', 'image', 'mimes:png,jpg,jpeg', 'max:2048'];
        }
        $rules['prepared_role'] = ['nullable', 'string', 'max:100'];
        $request->validate($rules);

        $errors = [];
        foreach (['prepared', 'certified', 'attested'] as $type) {
            $image = $this->signatureImage($request, $type);
            if ($image) {
                $png = SignatureImage::frame($image[0]);
                if (!$png) {
                    $errors[$type.'_signature_data'] = 'Use a clear signature on plain paper or draw your signature.';
                } else {
                    $request->attributes->set($type.'_normalized_signature', $png);
                }
            }
            $path = $report?->{$type.'_signature_path'};
            if (!$image && $request->filled($type.'_default_token')) {
                $profiles ??= SignerDefaults::forUser($request->user());
                $saved = $profiles[$type] ?? null;
                $name = trim((string) $request->input($type.'_by', $report?->{$type.'_by'}));
                if (!$saved || !hash_equals($saved['token'], $request->input($type.'_default_token')) || strcasecmp(trim($saved['name']), $name) !== 0) {
                    $errors[$type.'_signature_data'] = 'Review the saved signature or provide a signature for the new printed name.';
                } elseif (!empty($saved['path'])) {
                    $path = $saved['path'];
                    $request->attributes->set($type.'_saved_path', $path);
                } else {
                    $png = base64_decode(substr(SignatureImage::forReport($saved['image']), 22), true);
                    $request->attributes->set($type.'_normalized_signature', $png);
                    $image = true;
                }
            } elseif (!$image && $path && $report?->exists && $request->has($type.'_by')
                && strcasecmp(trim((string) $request->input($type.'_by')), trim((string) $report->{$type.'_by'})) !== 0) {
                $errors[$type.'_signature_data'] = 'Draw or upload the signature for the new printed name.';
            }
            if ($required && $type !== 'certified' && ! $image && ! ($path && Storage::exists($path))) {
                $errors[$type.'_signature_data'] ??= 'Draw or upload the '.($type === 'prepared' ? 'BHW / Encoder' : 'Punong Barangay').' signature.';
            }
        }
        $attestedBy ??= (string) $request->input('attested_by', $report?->attested_by ?: $request->user()->barangay?->punong_barangay_name);
        if ($required && trim($attestedBy) === '') {
            $errors['attested_by'] = 'Enter the Punong Barangay name for the monthly form.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function reportSignatureAttributes(Request $request, BarangayRbiUpdate $report): array
    {
        $this->validateReportSignatures($request, $report);
        $attributes = [];
        foreach (['prepared', 'certified', 'attested'] as $type) {
            $attributes[$type.'_by'] = trim((string) $request->input($type.'_by', $report->{$type.'_by'}));
            $attributes[$type.'_signature_path'] = $this->storeSignature($request, $type, $report->{$type.'_signature_path'});
        }
        if ($request->has('prepared_role')) {
            $role = trim((string) $request->input('prepared_role'));
            $attributes['prepared_role'] = $role === '' ? null : $role;
        }
        if (! $attributes['attested_by']) {
            $attributes['attested_by'] = $request->user()->barangay?->punong_barangay_name;
        }

        return $attributes;
    }

    private function signatureImage(Request $request, string $type): ?array
    {
        $field = $type.'_signature_data';
        $upload = $request->file($type.'_signature_upload');
        $dataUrl = trim((string) $request->input($field));
        if ($upload && $dataUrl !== '') {
            throw ValidationException::withMessages([$field => 'Choose either an uploaded image or a drawn signature.']);
        }
        if ($upload) {
            $bytes = file_get_contents($upload->getRealPath());
            $info = @getimagesizefromstring($bytes);
            if (! $info || ! in_array($info['mime'], ['image/png', 'image/jpeg'], true) || strlen($bytes) > 2 * 1024 * 1024) {
                throw ValidationException::withMessages([$type.'_signature_upload' => 'Upload a valid PNG or JPG signature image no larger than 2 MB.']);
            }

            return [$bytes, $info['mime'] === 'image/png' ? 'png' : 'jpg'];
        }
        if ($dataUrl === '') {
            return null;
        }
        if (! preg_match('#^data:image/png;base64,([A-Za-z0-9+/=\r\n]+)$#', $dataUrl, $matches)) {
            throw ValidationException::withMessages([$field => 'The drawn signature could not be read. Please clear it and sign again.']);
        }

        $signature = base64_decode(preg_replace('/\s+/', '', $matches[1]), true);

        if ($signature === false || $signature === '' || strlen($signature) > 2 * 1024 * 1024 || ! str_starts_with($signature, "\x89PNG\r\n\x1a\n") || @getimagesizefromstring($signature) === false) {
            throw ValidationException::withMessages([$field => 'The drawn signature must be a valid PNG image no larger than 2 MB.']);
        }

        return [$signature, 'png'];
    }

    private function storeSignature(Request $request, string $type, ?string $currentPath = null): ?string
    {
        $bytes = $request->attributes->get($type.'_normalized_signature');
        if (!$bytes) {
            return $request->attributes->get($type.'_saved_path', $currentPath);
        }
        $path = 'rbi-signatures/'.Str::uuid().'.png';
        if (! Storage::put($path, $bytes)) {
            throw ValidationException::withMessages([$type.'_signature_data' => 'The signature could not be saved. Please try again.']);
        }

        return $path;
    }

    private function rememberRbiSignatures(Request $request, BarangayRbiUpdate $report): void
    {
        foreach (['prepared', 'certified', 'attested'] as $slot) {
            if ($report->wasChanged($slot.'_signature_path') || ($report->wasRecentlyCreated && $report->{$slot.'_signature_path'})) {
                if ($path = $report->{$slot.'_signature_path'}) {
                    SignerDefaults::remember($request->user(), $slot, (string) $report->{$slot.'_by'}, $path);
                }
            }
        }
    }
}
