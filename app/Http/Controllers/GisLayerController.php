<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\GisLayers;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class GisLayerController extends Controller
{
    public function __invoke(Request $request, string $layer, GisLayers $layers): Response
    {
        $scope = $layers->scope($request);
        // Stream large municipal hazard files without decoding their coordinates in PHP.
        if (! in_array($layer, ['barangay-boundaries', 'building-points', 'possible-rbi-matches'], true)) {
            return response()->file($layers->path($layer), [
                'Content-Type' => 'application/geo+json',
                'Cache-Control' => 'private, no-store',
            ]);
        }

        $data = $layer === 'possible-rbi-matches'
            ? $layers->possibleRbiMatches($scope, categoryBarangayId: $request->user()->hasRole(User::ROLE_BARANGAY) ? $request->user()->barangay_id : null)
            : $layers->read($layer, $scope);
        return response()->json($data)
            ->header('Content-Type', 'application/geo+json')
            ->header('Cache-Control', 'private, no-store');
    }
}
