<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('signer_defaults', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('barangay_id')->constrained()->cascadeOnDelete();
            $table->string('slot', 24);
            $table->string('name');
            $table->string('path')->nullable();
            $table->foreignId('population_id')->nullable()->constrained('population_report_submissions')->cascadeOnDelete();
            $table->unique(['user_id', 'barangay_id', 'slot']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('signer_defaults');
    }
};
