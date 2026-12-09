<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subtitle_jobs', function (Blueprint $table): void {
            $table->string('initial_ai_provider', 32)->nullable();
            $table->string('initial_ai_model', 128)->nullable();
            $table->boolean('initial_ai_fast_mode')->default(false);
            $table->boolean('refinement_enabled')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('subtitle_jobs', function (Blueprint $table): void {
            $table->dropColumn([
                'initial_ai_provider',
                'initial_ai_model',
                'initial_ai_fast_mode',
                'refinement_enabled',
            ]);
        });
    }
};
