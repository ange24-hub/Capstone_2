<?php

namespace App\Services;

use App\Models\Barangay;
use App\Models\Household;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Http\Request;

class GisLayers
{
    public const FILES = [
        'municipal-boundary' => 'Boundary_Municipal.geojson',
        'barangay-boundaries' => 'Boundary_Barangay.geojson',
        'building-points' => 'Household_Population_Bldg_Pts.geojson',
        'flood' => 'Susceptibility_Flood.geojson',
        'landslide' => 'Susceptibility_Landslide.geojson',
        'storm-surge' => 'Susceptibility_Storm_Surge.geojson',
    ];

    public function scope(Request $request): ?Barangay
    {
        $request->validate(['barangay_id' => ['nullable', 'integer', 'exists:barangays,id']]);
        if ($request->user()->hasRole(User::ROLE_BARANGAY)) {
            abort_unless($request->user()->barangay_id, 403, 'Your secretary account is not assigned to a barangay.');

            return null;
        }

        return $request->filled('barangay_id') ? Barangay::findOrFail($request->integer('barangay_id')) : null;
    }

    public function path(string $layer): string
    {
        abort_unless(isset(self::FILES[$layer]), 404);
        $path = resource_path('gis/'.self::FILES[$layer]);
        abort_unless(is_file($path), 404, 'Map layer is unavailable.');

        return $path;
    }

    public function read(string $layer, ?Barangay $scope = null): array
    {
        if ($layer === 'possible-rbi-matches') {
            return $this->possibleRbiMatches($scope);
        }

        $data = json_decode(file_get_contents($this->path($layer)), true, 512, JSON_THROW_ON_ERROR);

        if (in_array($layer, ['barangay-boundaries', 'building-points'], true)) {
            $boundaries = $layer === 'barangay-boundaries' ? $data : $this->read('barangay-boundaries');
            $names = [];
            $geometries = [];
            $codes = [];
            foreach ($boundaries['features'] as $feature) {
                $code = (string) $feature['properties']['BARANGAY_C'];
                $name = $feature['properties']['Name'];
                $names[$code] = $name;
                $geometries[$code] = $feature['geometry'];
                if (! $scope || $this->normalize($name) === $this->normalize($scope->name)) {
                    $codes[] = $code;
                }
            }
            $data['features'] = array_values(array_filter($data['features'], fn ($feature) => in_array(
                (string) ($feature['properties']['BARANGAY_C'] ?? ''), $codes, true
            )));
            if ($layer === 'building-points') {
                foreach ($data['features'] as &$feature) {
                    $code = (string) $feature['properties']['BARANGAY_C'];
                    // Source building points are reference geometry, not registry households.
                    [$longitude, $latitude] = $feature['geometry']['coordinates'];
                    $feature['properties'] = [
                        'barangay' => $names[$code], 'barangay_code' => $code,
                        'within_barangay_boundary' => $this->containsGeometry($geometries[$code], $latitude, $longitude),
                    ];
                }
                unset($feature);
            }
        }

        return $data;
    }

    public function possibleRbiMatches(?Barangay $scope, ?Household $target = null, ?int $categoryBarangayId = null): array
    {
        $areas = Barangay::query()->when($scope, fn ($query) => $query->whereKey($scope->id))
            ->get(['id', 'name'])->keyBy(fn ($area) => $this->normalize($area->name));
        $areasByCode = [];
        foreach ($this->read('barangay-boundaries', $scope)['features'] as $boundary) {
            $area = $areas->get($this->normalize($boundary['properties']['Name']));
            if ($area) {
                $areasByCode[$boundary['properties']['BARANGAY_C']] = [$area, $boundary['geometry']];
            }
        }

        $registry = Household::query()->whereIn('barangay_id', $areas->pluck('id'))
            ->when($target, fn ($query) => $query->where('household_number', $target->household_number))
            ->withRegistryName()->get()->groupBy(fn ($row) => $row->barangay_id.'|'.$row->household_number);
        $source = json_decode(file_get_contents($this->path('building-points')), true, 512, JSON_THROW_ON_ERROR);
        $sourceKey = static fn ($p) => $p['BARANGAY_C'].'|'.$p['HSN'];
        // Include out-of-boundary records when checking whether a source number repeats.
        $sourceCounts = collect($source['features'])->countBy(fn ($point) => $sourceKey($point['properties']));
        $matches = [];
        $categoryHouseholds = new ModelCollection();
        foreach ($source['features'] as $point) {
            $p = $point['properties'];
            if (!isset($areasByCode[$p['BARANGAY_C']]) || $p['HSN'] <= 0 || $sourceCounts[$sourceKey($p)] !== 1) {
                continue;
            }
            [$area, $geometry] = $areasByCode[$p['BARANGAY_C']];
            [$lng, $lat] = $point['geometry']['coordinates'];
            $group = $registry->get($area->id.'|'.$p['HSN']);
            if ($group?->count() !== 1) {
                continue;
            }
            $household = $group->first();
            if (! $target && $household->latitude !== null && $household->longitude !== null
                && abs((float) $household->latitude) <= 90 && abs((float) $household->longitude) <= 180) {
                continue;
            }
            if ($this->containsGeometry($geometry, $lat, $lng)) {
                if (! $target && ($categoryBarangayId === null || $area->id === $categoryBarangayId)) {
                    $categoryHouseholds->put($household->id, $household);
                }
                $matches[] = [
                    'type' => 'Feature',
                    'geometry' => $point['geometry'],
                    'properties' => [
                        'barangay' => $area->name, 'barangay_id' => $area->id, 'hsn' => $p['HSN'],
                        'household_id' => $household->id, 'household_number' => $household->household_number,
                        'household_name' => $household->registryMapName(),
                    ],
                ];
            }
        }

        $categoryHouseholds->load('inhabitants:id,household_id,barangay_id,status,residence_status,birth_date,remarks');
        $cutoff = today()->subYearsNoOverflow(60)->toDateString();
        foreach ($matches as &$match) {
            $household = $categoryHouseholds->get($match['properties']['household_id']);
            $match['properties']['pin_category'] = $household?->pinCategory($cutoff) ?? 'household';
        }
        unset($match);
        return ['type' => 'FeatureCollection', 'features' => $matches];
    }

    private function normalize(string $name): string
    {
        $name = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', preg_replace('/\([^)]*\)/', '', $name)));

        return ['ponong' => 'punong', 'higosan' => 'higosoan'][$name] ?? $name;
    }

    public function contains(Barangay $barangay, float $latitude, float $longitude): bool
    {
        foreach ($this->read('barangay-boundaries', $barangay)['features'] as $feature) {
            if ($this->containsGeometry($feature['geometry'], $latitude, $longitude)) {
                return true;
            }
        }

        return false;
    }

    public function containsGeometry(array $geometry, float $latitude, float $longitude): bool
    {
        if (! in_array($geometry['type'] ?? null, ['Polygon', 'MultiPolygon'], true)) return false;
        $polygons = $geometry['type'] === 'Polygon' ? [$geometry['coordinates']] : $geometry['coordinates'];
        foreach ($polygons as $rings) {
            if (! $this->insideRing($rings[0], $longitude, $latitude)) {
                continue;
            }
            foreach (array_slice($rings, 1) as $hole) {
                if ($this->insideRing($hole, $longitude, $latitude)) {
                    continue 2;
                }
            }

            return true;
        }

        return false;
    }

    private function insideRing(array $ring, float $x, float $y): bool
    {
        $inside = false;
        for ($i = 0, $j = count($ring) - 1; $i < count($ring); $j = $i++) {
            [$xi, $yi] = $ring[$i];
            [$xj, $yj] = $ring[$j];
            // Include an outer boundary point; the same check excludes hole edges.
            $cross = ($x - $xi) * ($yj - $yi) - ($y - $yi) * ($xj - $xi);
            $tolerance = 1e-10;
            if (abs($cross) <= $tolerance * max(abs($xj - $xi), abs($yj - $yi))
                && $x >= min($xi, $xj) - $tolerance && $x <= max($xi, $xj) + $tolerance
                && $y >= min($yi, $yj) - $tolerance && $y <= max($yi, $yj) + $tolerance) {
                return true;
            }
            if (($yi > $y) !== ($yj > $y) && $x < ($xj - $xi) * ($y - $yi) / ($yj - $yi) + $xi) {
                $inside = ! $inside;
            }
        }

        return $inside;
    }
}
