<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('barangays')->whereNull('logo_path')->get(['id', 'name']) as $area) {
            $logo = DB::table('barangay_rbi_updates')->where('barangay_name', $area->name)
                ->whereNotNull('logo_path')->orderByDesc('updated_at')->orderByDesc('id')->value('logo_path');
            if ($logo) {
                DB::table('barangays')->where('id', $area->id)->whereNull('logo_path')->update(['logo_path' => $logo]);
            }
        }
    }

    public function down(): void
    {
        // Barangay logo preferences can be edited independently after initialization.
    }
};
