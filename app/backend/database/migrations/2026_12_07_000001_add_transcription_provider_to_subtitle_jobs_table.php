<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subtitle_jobs', function (Blueprint $table): void {
            $table->string('transcription_provider', 32)->default('elevenlabs')->index();
            $table->string('transcription_model', 128)->nullable();
            $table->unsignedInteger('playhead_seconds')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('subtitle_jobs', function (Blueprint $table): void {
            $table->dropIndex(['transcription_provider']);
            $table->dropColumn(['transcription_provider', 'transcription_model', 'playhead_seconds']);
        });
    }
};
