<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rbi_form_versions', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();
            $table->json('labels');
            $table->json('extra_columns');
            $table->timestamps();
        });
        Schema::table('barangay_rbi_updates', function (Blueprint $table) {
            $table->foreignId('rbi_form_version_id')->nullable()->constrained('rbi_form_versions');
        });
    }

    public function down(): void
    {
        Schema::table('barangay_rbi_updates', function (Blueprint $table) {
            $table->dropConstrainedForeignId('rbi_form_version_id');
        });
        Schema::dropIfExists('rbi_form_versions');
    }
};
