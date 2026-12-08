<?php

namespace App\Services;

use App\Models\BarangayRbiUpdate;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class SignerDefaults
{
    public const POPULATION = ['prepared' => 'certified', 'submitted' => 'attested'];

    public static function remember(User $user, string $slot, string $name, ?string $path, ?int $populationId = null): void
    {
        DB::table('signer_defaults')->upsert([['user_id' => $user->id, 'barangay_id' => $user->barangay_id,
            'slot' => $slot, 'name' => $name, 'path' => $path, 'population_id' => $populationId]],
            ['user_id', 'barangay_id', 'slot'], ['name', 'path', 'population_id']);
    }

    public static function forUser(User $user): array
    {
        if (!$user->hasRole(User::ROLE_BARANGAY) || !$user->barangay_id) return [];
        $profiles = DB::table('signer_defaults')->where('user_id', $user->id)
            ->where('barangay_id', $user->barangay_id)->get()->keyBy('slot');
        $population = app(PopulationReportSignatures::class)->fromSubmission($user);
        $saved = [];
        foreach (['prepared', 'certified', 'attested'] as $slot) {
            $profile = $profiles->get($slot);
            $key = array_search($slot, self::POPULATION, true);
            $pop = $key === false ? null : ($population[$key] ?? null);
            if ($profile?->population_id || (!$profile && $pop)) {
                if ($pop && (!$profile || $pop['source_id'] == $profile->population_id)) $saved[$slot] = $pop;
                continue;
            }
            $path = $profile?->path;
            $name = $profile?->name;
            if (!$profile) {
                $report = BarangayRbiUpdate::where('barangay_user_id', $user->id)
                    ->where('barangay_name', $user->barangay->name)->whereNotNull($slot.'_signature_path')
                    ->latest('updated_at')->latest('id')->first([$slot.'_signature_path', $slot.'_by']);
                $path = $report?->{$slot.'_signature_path'};
                $name = $report?->{$slot.'_by'};
            }
            if (!$path || !Storage::exists($path)) continue;
            $uri = 'data:'.Storage::mimeType($path).';base64,'.base64_encode(Storage::get($path));
            $saved[$slot] = ['name' => (string) $name, 'image' => SignatureImage::forReport($uri),
                'method' => 'uploaded_image', 'path' => $path];
        }
        foreach ($saved as $slot => &$record) {
            $record['token'] = hash('sha256', $slot."\0".$record['name']."\0".$record['image']);
        }
        return $saved;
    }
}
