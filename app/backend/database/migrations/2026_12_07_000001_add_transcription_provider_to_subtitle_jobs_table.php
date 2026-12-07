<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $columns = Schema::getColumnListing('subtitle_jobs');

        Schema::table('subtitle_jobs', function (Blueprint $table) use ($columns): void {
            if (! in_array('transcription_provider', $columns, true)) {
                $table->string('transcription_provider', 32)->default('elevenlabs')->index();
            }
            if (! in_array('transcription_model', $columns, true)) {
                $table->string('transcription_model', 128)->nullable();
            }
            if (! in_array('playhead_seconds', $columns, true)) {
                $table->unsignedInteger('playhead_seconds')->nullable();
            }
        });

        DB::table('subtitle_jobs')
            ->where('transcription_provider', 'eleven')
            ->update(['transcription_provider' => 'elevenlabs']);
    }

    public function down(): void
    {
        $hasProviderIndex = Schema::hasIndex('subtitle_jobs', 'subtitle_jobs_transcription_provider_index');

        Schema::table('subtitle_jobs', function (Blueprint $table) use ($hasProviderIndex): void {
            if ($hasProviderIndex) {
                $table->dropIndex(['transcription_provider']);
            }
            $table->dropColumn(['transcription_provider', 'transcription_model', 'playhead_seconds']);
        });
    }
};
