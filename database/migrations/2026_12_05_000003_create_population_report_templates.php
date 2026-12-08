<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('population_report_templates', function (Blueprint $table) {
            $table->id();
            $table->string('section', 30);
            $table->unsignedInteger('revision');
            $table->string('name')->nullable();
            $table->mediumText('workbook')->nullable();
            $table->json('mapping')->nullable();
            $table->unique(['section', 'revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('population_report_templates');
    }
};
