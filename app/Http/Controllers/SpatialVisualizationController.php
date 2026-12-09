<?php

namespace App\Http\Controllers;

use App\Models\Barangay;
use App\Models\Household;
use App\Models\Inhabitant;
use App\Models\User;
use App\Services\GisLayers;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SpatialVisualizationController extends Controller
{
    public function __invoke(Request $request, GisLayers $layers): View
    {
        $isBarangaySecretary = $request->user()->hasRole(User::ROLE_BARANGAY);
        $scope = $layers->scope($request);
        $request->validate(['edit_household' => ['nullable', 'integer'], 'resident' => ['nullable', 'string', 'max:160']]);
        $editingHousehold = $request->filled('edit_household') ? Household::findOrFail($request->integer('edit_household')) : null;
        if ($editingHousehold && $isBarangaySecretary) {
            abort_unless($editingHousehold->barangay_id === $request->user()->barangay_id, 403);
        }

        $registryQuery = Household::query()
            ->when($scope, fn ($query) => $query->where('barangay_id', $scope->id));
        $registeredHouseholdCount = (clone $registryQuery)->count();
        $households = (clone $registryQuery)->withRegistryName()->with(['barangay', 'inhabitants'])
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->whereBetween('latitude', [-90, 90])
            ->whereBetween('longitude', [-180, 180])
            ->orderBy('household_number')
            ->get();

        $seniorCutoff = today()->subYearsNoOverflow(60)->toDateString();
        $markers = $households->map(fn (Household $household): array => [
            'id' => $household->id,
            'edit_url' => ! $isBarangaySecretary || $household->barangay_id === $request->user()->barangay_id
                ? route('spatial.index', ['edit_household' => $household->id]) : null,
            'barangay' => $household->barangay->name,
            'household_number' => $household->household_number,
            'household_name' => $household->registryMapName(),
            'address' => $household->address ?: 'No address recorded',
            'latitude' => (float) $household->latitude,
            'longitude' => (float) $household->longitude,
            'population' => $household->inhabitants->count(),
            'pin_category' => ! $isBarangaySecretary || $household->barangay_id === $request->user()->barangay_id
                ? $household->pinCategory($seniorCutoff) : 'household',
            'residents' => $household->inhabitants
                ->take(6)
                ->map(fn ($inhabitant): string => $inhabitant->fullName())
                ->values()
                ->all(),
        ])->values();
        $sourcePoints = $layers->read('building-points', $scope)['features'];
        $unmappedHouseholds = (clone $registryQuery)->with('barangay:id,name')
            ->where(fn ($query) => $query->whereNull('latitude')->orWhereNull('longitude')
                ->orWhereNotBetween('latitude', [-90, 90])->orWhereNotBetween('longitude', [-180, 180]))
            ->when($isBarangaySecretary, fn ($query) => $query->where('barangay_id', $request->user()->barangay_id))
            ->orderBy('barangay_id')->orderBy('household_number')
            ->get(['id', 'barangay_id', 'household_name', 'household_number']);

        $residentSearch = trim((string) $request->query('resident'), " ,\t\n\r");
        $mappedHouseholdIds = $households->keyBy('id');
        $searchResults = null;
        $searchHouseholdId = null;
        $searchReviewIds = [];
        if ($residentSearch !== '') {
            $barangayId = $isBarangaySecretary ? $request->user()->barangay_id : $scope?->id;
            $words = preg_split('/[\s,]+/u', $residentSearch, -1, PREG_SPLIT_NO_EMPTY);
            $patterns = array_map(fn ($word) => '%'.strtr($word, ['!' => '!!', '%' => '!%', '_' => '!_']).'%', $words);
            $matchingResidents = function ($query) use ($patterns, $barangayId) {
                $query->where('status', Inhabitant::STATUS_ACTIVE)
                    ->where(fn ($q) => $q->whereNull('residence_status')->orWhere('residence_status', '!=', Inhabitant::RESIDENCE_ELSEWHERE))
                    ->when($barangayId, fn ($q) => $q->where('barangay_id', $barangayId));
                foreach ($patterns as $pattern) {
                    $query->whereRaw("(first_name LIKE ? ESCAPE '!' OR last_name LIKE ? ESCAPE '!' OR middle_name LIKE ? ESCAPE '!')", [$pattern, $pattern, $pattern]);
                }
            };
            $searchResults = (clone $registryQuery)
                ->when($isBarangaySecretary, fn ($q) => $q->where('barangay_id', $barangayId))
                ->where(function ($query) use ($patterns, $matchingResidents) {
                    $query->where(function ($household) use ($patterns) {
                        foreach ($patterns as $pattern) {
                            $household->whereRaw("(household_number LIKE ? ESCAPE '!' OR household_name LIKE ? ESCAPE '!')", [$pattern, $pattern]);
                        }
                    })->orWhereHas('inhabitants', $matchingResidents);
                })
                ->with(['barangay:id,name', 'inhabitants' => $matchingResidents])
                ->select('households.*')
                ->selectRaw('CASE WHEN LOWER(household_number) = LOWER(?) OR LOWER(household_name) = LOWER(?) THEN 0 ELSE 1 END AS search_rank', [$residentSearch, $residentSearch])
                ->orderBy('search_rank')
                ->orderByRaw('CASE WHEN latitude BETWEEN -90 AND 90 AND longitude BETWEEN -180 AND 180 THEN 0 ELSE 1 END')
                ->orderBy('household_number')->orderBy('id')
                ->simplePaginate(10)->withQueryString()->fragment('gis-resident-search');
            $firstMatch = $searchResults->getCollection()->first();
            if ($firstMatch && $mappedHouseholdIds->has($firstMatch->id)) {
                $searchHouseholdId = $firstMatch->id;
            } elseif ($firstMatch) {
                $searchReviewIds = $searchResults->getCollection()->where('search_rank', $firstMatch->search_rank)
                    ->pluck('id')->values()->all();
            }
        }

        return view('spatial.index', [
            'residentSearch' => $residentSearch,
            'searchResults' => $searchResults,
            'mappedHouseholdIds' => $mappedHouseholdIds,
            'searchHouseholdId' => $searchHouseholdId,
            'searchReviewIds' => $searchReviewIds,
            'editingHousehold' => $editingHousehold,
            'defaultFormBarangayId' => $editingHousehold?->barangay_id ?? ($isBarangaySecretary ? $request->user()->barangay_id : $scope?->id),
            'writableBarangayName' => $isBarangaySecretary ? $request->user()->barangay->name : null,
            'selectedBarangayId' => $scope?->id,
            'scopeName' => $scope?->name ?? 'Tomas Oppus',
            'layerUrls' => collect(array_keys(GisLayers::FILES))->push('possible-rbi-matches')->mapWithKeys(fn ($layer) => [
                $layer => route('spatial.layers', array_filter(['layer' => $layer, 'barangay_id' => $scope?->id]), false),
            ]),
            'barangays' => $isBarangaySecretary
                ? Barangay::whereKey($request->user()->barangay_id)->get()
                : Barangay::orderBy('name')->get(),
            'markers' => $markers,
            'householdCount' => $households->count(),
            'populationCount' => $households->sum(fn (Household $household): int => $household->inhabitants->count()),
            'barangayCount' => count($layers->read('barangay-boundaries', $scope)['features']),
            'sourceBuildingCount' => count($sourcePoints),
            'sourceBoundaryReviewCount' => count(array_filter($sourcePoints, fn ($feature) => ! $feature['properties']['within_barangay_boundary'])),
            'unmappedHouseholdCount' => $registeredHouseholdCount - $households->count(),
            'unmappedHouseholds' => $unmappedHouseholds,
        ]);
    }

}
