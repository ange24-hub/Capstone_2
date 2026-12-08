<?php

namespace App\Http\Controllers;

use App\Models\Barangay;
use App\Models\Household;
use App\Models\User;
use App\Services\GisLayers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MapHouseholdController extends Controller
{
    public function members(Request $request, Household $household): JsonResponse
    {
        if ($request->user()->hasRole(User::ROLE_BARANGAY)) {
            abort_unless($request->user()->barangay_id && $request->user()->barangay_id === $household->barangay_id, 403);
        }
        $members = [];
        foreach ($household->seniorAndPwdMembers(today()->subYearsNoOverflow(60)->toDateString()) as [$resident, $senior, $pwd]) {
            $members[] = ['name' => $resident->fullName(), 'senior' => $senior, 'pwd' => $pwd];
        }
        return response()->json($members)->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->save($request);
    }

    public function update(Request $request, Household $household): RedirectResponse
    {
        if ($request->user()->hasRole(User::ROLE_BARANGAY)) {
            abort_unless($request->user()->barangay_id && $household->barangay_id === $request->user()->barangay_id, 403);
        }

        // Editing a map location must not transfer an existing registry household.
        abort_if($request->filled('barangay_id') && $request->integer('barangay_id') !== $household->barangay_id, 403);
        $request->merge(['barangay_id' => $household->barangay_id]);

        return $this->save($request, $household);
    }

    public function confirmLocation(Request $request, Household $household, GisLayers $layers): RedirectResponse
    {
        $review = $request->validate([
            'hsn' => ['required', 'integer', 'min:1'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ]);
        DB::transaction(function () use ($request, $household, $layers, $review) {
            $current = Household::lockForUpdate()->findOrFail($household->id);
            if ($request->user()->hasRole(User::ROLE_BARANGAY)) {
                abort_unless($request->user()->barangay_id === $current->barangay_id, 403);
            }
            $match = $layers->possibleRbiMatches($current->barangay, $current)['features'][0] ?? null;
            if (! $match || $match['properties']['household_id'] !== $current->id
                || (string) $review['hsn'] !== $current->household_number) {
                throw ValidationException::withMessages(['match' => 'This RBI match has changed. Reopen the pin to review it.']);
            }
            [$longitude, $latitude] = array_map(fn ($value) => round($value, 7), $match['geometry']['coordinates']);
            if ($latitude !== round((float) $review['latitude'], 7) || $longitude !== round((float) $review['longitude'], 7)) {
                throw ValidationException::withMessages(['match' => 'The source coordinates have changed. Reopen the pin to review them.']);
            }
            if ($current->latitude !== null && $current->longitude !== null
                && abs((float) $current->latitude) <= 90 && abs((float) $current->longitude) <= 180) {
                if ((float) $current->latitude === $latitude && (float) $current->longitude === $longitude) {
                    return;
                }
                throw ValidationException::withMessages(['match' => 'This household already has a saved location. Open its household pin to review it.']);
            }
            $current->update(['latitude' => $latitude, 'longitude' => $longitude]);
        });

        return redirect()->route('spatial.index', ['barangay_id' => $household->barangay_id])
            ->with('success', 'Location confirmed for RBI household '.$household->household_number.'.')
            ->with('mapped_household_id', $household->id);
    }

    private function save(Request $request, ?Household $household = null): RedirectResponse
    {
        if ($request->user()->hasRole(User::ROLE_BARANGAY)) {
            abort_unless($request->user()->barangay_id, 403, 'Your secretary account is not assigned to a barangay.');
            abort_if($request->filled('barangay_id') && $request->integer('barangay_id') !== $request->user()->barangay_id, 403);
            $request->merge(['barangay_id' => $request->user()->barangay_id]);
        }

        $validated = $request->validate([
            'barangay_id' => ['required', 'integer', 'exists:barangays,id'],
            'household_name' => ['required', 'string', 'max:255'],
            'household_number' => ['nullable', 'string', 'max:255', Rule::unique('households')->where('barangay_id', $request->input('barangay_id'))->ignore($household?->id)],
            'address' => ['nullable', 'string', 'max:255'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ]);
        if (! app(GisLayers::class)->contains(
            Barangay::findOrFail($validated['barangay_id']), (float) $validated['latitude'], (float) $validated['longitude']
        )) {
            throw ValidationException::withMessages(['latitude' => 'Choose a location inside the selected barangay boundary.']);
        }
        $validated['household_number'] ??= $household?->household_number ?? 'GIS-'.Str::ulid();
        if ($household) {
            $household->update($validated);
        } else {
            $household = Household::create($validated);
        }

        return redirect()->route('spatial.index', ['barangay_id' => $household->barangay_id])
            ->with('success', 'Household saved. Its location is now on the map.')
            ->with('mapped_household_id', $household->id);
    }
}
