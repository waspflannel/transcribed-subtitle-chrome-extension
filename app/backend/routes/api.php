<?php

use App\Http\Controllers\Api\ClaudeAccountController;
use App\Http\Controllers\Api\CodexAccountController;
use App\Http\Controllers\Api\InstanceSettingsController;
use App\Http\Controllers\Api\LearningTokenController;
use App\Http\Controllers\Api\LocalModelLifecycleController;
use App\Http\Controllers\Api\SubtitleJobController;
use App\Http\Middleware\RequireExtensionInstallId;
use Illuminate\Support\Facades\Route;

Route::get('/up', static fn (): array => ['status' => 'ok'])->name('health');

Route::prefix('v1')
    ->middleware(RequireExtensionInstallId::class)
    ->group(function (): void {
        Route::get('/settings', [InstanceSettingsController::class, 'show']);
        Route::put('/settings', [InstanceSettingsController::class, 'update']);
        Route::post('/local-models/sync', [LocalModelLifecycleController::class, 'sync'])
            ->name('local-models.sync');

        Route::get('/codex', [CodexAccountController::class, 'show']);
        Route::post('/codex/login', [CodexAccountController::class, 'login'])
            ->middleware('throttle:codex-login');
        Route::delete('/codex', [CodexAccountController::class, 'destroy'])
            ->middleware('throttle:codex-login');

        Route::get('/claude', [ClaudeAccountController::class, 'show']);
        Route::post('/claude/login', [ClaudeAccountController::class, 'login'])
            ->middleware('throttle:claude-login');
        Route::post('/claude/login/code', [ClaudeAccountController::class, 'code'])
            ->middleware('throttle:claude-login');
        Route::delete('/claude', [ClaudeAccountController::class, 'destroy'])
            ->middleware('throttle:claude-login');

        Route::get('/subtitle-jobs', [SubtitleJobController::class, 'index'])
            ->name('subtitle-jobs.index');

        Route::get('/subtitle-jobs/{jobId}/events', [SubtitleJobController::class, 'events']);

        Route::get('/subtitle-jobs/{jobId}', [SubtitleJobController::class, 'show'])
            ->name('subtitle-jobs.show');

        Route::delete('/subtitle-jobs/{jobId}', [SubtitleJobController::class, 'cancel'])
            ->name('subtitle-jobs.cancel');

        Route::delete('/subtitle-generations/{jobId}', [SubtitleJobController::class, 'destroyGeneration'])
            ->name('subtitle-generations.destroy');

        Route::post('/subtitle-jobs/{jobId}/lyrics', [SubtitleJobController::class, 'correctLyrics'])
            ->name('subtitle-jobs.lyrics.store');

        Route::get('/subtitle-jobs/{jobId}/lyrics', [SubtitleJobController::class, 'lyricsCorrectionStatus'])
            ->name('subtitle-jobs.lyrics.show');

        Route::delete('/subtitle-jobs/{jobId}/lyrics', [SubtitleJobController::class, 'cancelLyrics'])
            ->name('subtitle-jobs.lyrics.destroy');

        Route::patch('/subtitle-jobs/{jobId}/cues/{cueId}/tokens/{tokenIndex}', [SubtitleJobController::class, 'quickFixToken'])
            ->name('subtitle-jobs.tokens.update')
            ->where('tokenIndex', '[0-9]{1,4}');

        Route::post('/subtitle-jobs', [SubtitleJobController::class, 'store'])
            ->name('subtitle-jobs.store');

        Route::post('/prefetch', [SubtitleJobController::class, 'prefetch'])
            ->name('audio.prefetch');

        Route::get('/prefetch/{youtubeVideoId}', [SubtitleJobController::class, 'prefetchStatus'])
            ->name('audio.prefetch.show')
            ->where('youtubeVideoId', '[A-Za-z0-9_-]{1,64}');

        Route::get('/audio-cache/{youtubeVideoId}', [SubtitleJobController::class, 'audioCacheStatus'])
            ->name('audio-cache.show')
            ->where('youtubeVideoId', '[A-Za-z0-9_-]{1,64}');

        Route::delete('/audio-cache/{youtubeVideoId}', [SubtitleJobController::class, 'clearAudioCache'])
            ->name('audio-cache.destroy')
            ->where('youtubeVideoId', '[A-Za-z0-9_-]{1,64}');

        Route::post('/learning-tokens', [LearningTokenController::class, 'store'])
            ->name('learning-tokens.store');
    });
