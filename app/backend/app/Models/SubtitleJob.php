<?php

namespace App\Models;

use Database\Factories\SubtitleJobFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SubtitleJob extends Model
{
    /** @use HasFactory<SubtitleJobFactory> */
    use HasFactory;

    protected $fillable = [
        'public_id',
        'reuse_key',
        'run_id',
        'youtube_video_id',
        'youtube_url',
        'video_duration_seconds',
        'source_language',
        'detected_source_language',
        'target_language',
        'processing_version',
        'ai_provider',
        'ai_model',
        'ai_fast_mode',
        'initial_ai_provider',
        'initial_ai_model',
        'initial_ai_fast_mode',
        'refinement_enabled',
        'transcription_provider',
        'transcription_model',
        'playhead_seconds',
        'include_romanization',
        'include_translation',
        'transcription_ingestion_mode',
        'use_creator_captions',
        'transcript_source',
        'transcription_options_hash',
        'status',
        'stage',
        'progress_percent',
        'error_code',
        'error_message',
        'quality_tier',
        'refinement_status',
        'refinement_run_id',
        'install_id',
        'expires_at',
    ];

    public function track(): HasOne
    {
        return $this->hasOne(SubtitleTrack::class);
    }

    public function artifacts(): HasMany
    {
        return $this->hasMany(SubtitleJobArtifact::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(SubtitleJobEvent::class);
    }

    public function hasReadyTrack(): bool
    {
        $track = $this->relationLoaded('track')
            ? $this->track
            : $this->track()->first();

        return $track !== null && ! $track->isExpired();
    }

    public function usesTwoSpeedPipeline(): bool
    {
        if (! config('subtitles.two_speed.enabled', true)) {
            return false;
        }

        $effectiveInitial = is_string($this->initial_ai_provider) && $this->initial_ai_provider !== ''
            ? $this->initial_ai_provider
            : $this->ai_provider;

        return ! in_array($effectiveInitial, ['codex', 'claude'], true);
    }

    public function isRefinementEnabled(): bool
    {
        if (is_bool($this->refinement_enabled)) {
            return $this->refinement_enabled;
        }

        return (bool) config('subtitles.two_speed.refinement_enabled', true);
    }

    protected function casts(): array
    {
        return [
            'ai_fast_mode' => 'boolean',
            'initial_ai_fast_mode' => 'boolean',
            'refinement_enabled' => 'boolean',
            'expires_at' => 'immutable_datetime',
            'include_romanization' => 'boolean',
            'include_translation' => 'boolean',
            'use_creator_captions' => 'boolean',
            'progress_percent' => 'integer',
            'video_duration_seconds' => 'integer',
            'playhead_seconds' => 'integer',
        ];
    }
}
