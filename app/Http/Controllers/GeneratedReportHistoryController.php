<?php

namespace App\Http\Controllers;

use App\Models\Barangay;
use App\Models\BarangayRbiUpdate;
use App\Models\User;
use App\Services\GeneratedTinagoReportHistory;
use App\Services\RbiSpreadsheet;
use Illuminate\Http\Request;
use Illuminate\View\View;

class GeneratedReportHistoryController extends Controller
{
    public function show(Request $request, Barangay $barangay, string $month, GeneratedTinagoReportHistory $history): View
    {
        $user = $request->user();
        abort_unless($user->isApproved(), 403);
        abort_unless($user->role === User::ROLE_MUNICIPAL_LGU ||
            ($user->role === User::ROLE_BARANGAY && (int) $user->barangay_id === (int) $barangay->id), 403);
        $saved = collect($history->reports($barangay))->firstWhere('month', $month);
        abort_unless($saved, 404);
        $report = $history->form($saved);
        $pages = $history->pages($saved);
        $logo = public_path('images/tomas-oppus-seal.png');

        return view('rbi-updates.generated-show', [
            'barangay' => $barangay, 'saved' => $saved, 'rbiUpdate' => $report,
            'wordPages' => $pages, 'generatedHistory' => true,
            'spreadsheet' => app(RbiSpreadsheet::class)->layout($report, $pages),
            'logoDataUri' => is_file($logo) ? 'data:image/png;base64,'.base64_encode(file_get_contents($logo)) : null,
            'rbiDeceasedRowFields' => BarangayRbiUpdate::deceasedRowFields(),
        ]);
    }
}
