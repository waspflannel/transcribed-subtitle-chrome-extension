<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subtitle_jobs', function (Blueprint $table): void {
            $table->string('quality_tier', 16)->default('refined');
            $table->string('refinement_status', 24)->default('none');
            $table->string('refinement_run_id', 64)->nullable();
        });

        Schema::table('subtitle_tracks', function (Blueprint $table): void {
            $table->string('quality_tier', 16)->default('refined');
            $table->string('refinement_status', 24)->default('none');
        });
    }

    public function down(): void
    {
        Schema::table('subtitle_jobs', function (Blueprint $table): void {
            $table->dropColumn(['quality_tier', 'refinement_status', 'refinement_run_id']);
        });

        Schema::table('subtitle_tracks', function (Blueprint $table): void {
            $table->dropColumn(['quality_tier', 'refinement_status']);
        });
    }
};
