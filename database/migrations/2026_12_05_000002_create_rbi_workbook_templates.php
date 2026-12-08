<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rbi_workbook_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->mediumText('workbook');
            $table->json('mapping');
        });
        Schema::table('rbi_form_versions', function (Blueprint $table) {
            $table->foreignId('workbook_template_id')->nullable()->constrained('rbi_workbook_templates');
        });
    }

    public function down(): void
    {
        Schema::table('rbi_form_versions', fn (Blueprint $table) => $table->dropConstrainedForeignId('workbook_template_id'));
        Schema::dropIfExists('rbi_workbook_templates');
    }
};
