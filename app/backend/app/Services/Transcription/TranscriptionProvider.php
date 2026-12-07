<?php

namespace App\Services\Transcription;

use App\Models\SubtitleJob;
use App\Services\Audio\TemporaryAudioFile;

interface TranscriptionProvider
{
    public function providerId(): string;

    public function defaultModel(): string;

    public function supportsLanguage(string $sourceLanguage): bool;

    public function supportsDirectAudioSlices(): bool;

    public function assertAudioCanBePrepared(TemporaryAudioFile $audio): void;

    public function prepareAudio(TemporaryAudioFile $audio): TemporaryAudioFile;

    /**
     * Transcribe one audio file or time-bounded slice and return normalized
     * word-level payload compatible with ScribeChunkPayloadMerger.
     *
     * @return array<string, mixed>
     */
    public function transcribeChunk(
        TemporaryAudioFile $audio,
        string $sourceLanguage,
        ?SubtitleJob $job = null,
        ?float $startSeconds = null,
        ?float $endSeconds = null,
    ): array;
}
