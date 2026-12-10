<?php

namespace App\Services\Transcription;

use App\Exceptions\SubtitleProcessingException;
use App\Services\InstanceSettings;

/**
 * Resolves the active TranscriptionProvider for a job and enforces Cohere's
 * 14-language boundary with explicit ElevenLabs fallback or 422 rejection.
 */
class TranscriptionProviderResolver
{
    public function __construct(
        private readonly ElevenLabsScribeTranscriptionService $elevenlabs,
        private readonly CohereLocalTranscriptionService $cohere,
        private readonly GeminiTranscribeService $geminiTranscribe,
    ) {}

    public function forProvider(string $provider): TranscriptionProvider
    {
        return match (true) {
            CohereLanguageSupport::isCohereProvider($provider) => $this->cohere->forProvider($provider),
            $provider === 'gemini_transcribe' => $this->geminiTranscribe,
            default => $this->elevenlabs->forProvider($provider),
        };
    }

    /**
     * @return array{provider: string, model: string, fallbackFrom: ?string}
     */
    public function resolveForJob(
        ?string $requestedProvider,
        string $sourceLanguage,
        ?string $requestedModel = null,
    ): array {
        $settings = app(InstanceSettings::class);
        $settings->apply();

        $provider = $requestedProvider ?: $settings->transcriptionProvider();
        if (! in_array($provider, InstanceSettings::TRANSCRIPTION_PROVIDERS, true)) {
            $provider = 'elevenlabs';
        }

        if (CohereLanguageSupport::isCohereProvider($provider)) {
            $cohereService = $this->cohere->forProvider($provider);
            $cohereHealthy = ! CohereLanguageSupport::supports($sourceLanguage)
                ? false
                : ($cohereService->healthSummary()['configured'] ?? false);

            if (CohereLanguageSupport::supports($sourceLanguage) && $cohereHealthy) {
                $model = $requestedModel && in_array($requestedModel, CohereLanguageSupport::MODELS, true)
                    ? $requestedModel
                    : $cohereService->defaultModel();

                return [
                    'provider' => $provider,
                    'model' => $model,
                    'fallbackFrom' => null,
                ];
            }

            if (config('subtitles.cohere.fallback_to_elevenlabs', true) && filled(config('ai.providers.eleven.key'))) {
                return [
                    'provider' => 'elevenlabs',
                    'model' => $this->elevenlabs->forProvider('elevenlabs')->defaultModel(),
                    'fallbackFrom' => $provider,
                ];
            }

            if (! CohereLanguageSupport::supports($sourceLanguage)) {
                throw new SubtitleProcessingException(
                    'transcription_language_unsupported',
                    'Cohere Transcribe 2 supports 14 languages natively. Configure ElevenLabs for fallback or choose a supported language.',
                    422,
                    ['source_language' => $sourceLanguage],
                );
            }

            throw SubtitleProcessingException::providerUnavailable(
                'Local Cohere ASR sidecar is not ready. Start the sidecar or configure ElevenLabs.',
                ['provider' => $provider],
            );
        }

        if ($provider === 'gemini_transcribe') {
            return [
                'provider' => 'gemini_transcribe',
                'model' => $this->geminiTranscribe->defaultModel(),
                'fallbackFrom' => null,
            ];
        }

        $resolvedModel = $provider === 'whisper_compatible' && is_string($requestedModel) && trim($requestedModel) !== ''
            ? trim($requestedModel)
            : $this->elevenlabs->forProvider($provider)->defaultModel();

        return [
            'provider' => $provider,
            'model' => $resolvedModel,
            'fallbackFrom' => null,
        ];
    }
}
