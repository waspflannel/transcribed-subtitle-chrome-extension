<?php

namespace App\Http\Requests;

use App\Ai\SubtitleModel;
use App\Services\InstanceSettings;
use App\Services\Languages\LanguageCatalog;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CreateSubtitleJobRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'youtubeVideoId' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{11}$/'],
            'youtubeUrl' => ['required', 'string', 'url', 'max:2048'],
            'videoDurationSeconds' => ['sometimes', 'integer', 'min:1'],
            'sourceLanguage' => ['required', 'string', Rule::in(LanguageCatalog::sourceLanguageCodes())],
            'targetLanguage' => ['required', 'string', Rule::in(LanguageCatalog::targetLanguageCodes())],
            ...SubtitleModel::requestRules($this->input('aiProvider', config('ai.default')), $this->input('aiModel'), $this->input('aiFastMode')),
            'includeRomanization' => ['required', 'boolean'],
            'includeTranslation' => ['required', 'boolean'],
            'forceRegenerate' => ['sometimes', 'boolean:strict'],
        ];
    }

    public function extensionInstallId(): string
    {
        return (string) $this->header('X-Extension-Install-Id');
    }

    /**
     * @return array{youtubeVideoId: string, youtubeUrl: string, videoDurationSeconds?: int, sourceLanguage: string, targetLanguage: string, aiProvider?: string, aiModel?: string, aiFastMode?: bool, includeRomanization: bool, includeTranslation: bool, forceRegenerate?: bool}
     */
    public function subtitlePayload(): array
    {
        $validated = $this->validated();
        $payload = [
            'youtubeVideoId' => $validated['youtubeVideoId'],
            'youtubeUrl' => $validated['youtubeUrl'],
            'sourceLanguage' => $validated['sourceLanguage'],
            'targetLanguage' => $validated['targetLanguage'],
            'includeRomanization' => $this->boolean('includeRomanization'),
            'includeTranslation' => $this->boolean('includeTranslation'),
        ];

        if (isset($validated['aiProvider'])) {
            $payload['aiProvider'] = $validated['aiProvider'];
        }
        if (isset($validated['aiModel'])) {
            $payload['aiModel'] = $validated['aiModel'];
        }
        if (array_key_exists('aiFastMode', $validated)) {
            $payload['aiFastMode'] = $validated['aiFastMode'];
        }

        if (array_key_exists('forceRegenerate', $validated)) {
            $payload['forceRegenerate'] = $validated['forceRegenerate'];
        }

        if (array_key_exists('videoDurationSeconds', $validated)) {
            $payload['videoDurationSeconds'] = $validated['videoDurationSeconds'];
        }

        return $payload;
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $provider = $this->input('aiProvider', config('ai.default'));
                if ($provider === 'anthropic' && blank(config('ai.providers.anthropic.key'))) {
                    $validator->errors()->add('aiProvider', 'Add a Claude API key in Settings before using the Claude API.');
                }
                if ($provider === 'openai_compatible') {
                    if (! app(InstanceSettings::class)->isCustomEndpointConfiguredFor('openai_compatible')) {
                        $label = config('ai.providers.openai_compatible.label') ?: 'Custom provider';
                        $validator->errors()->add('aiProvider', "{$label} is not configured on the backend.");
                    }
                } elseif ($provider !== 'anthropic' && in_array($provider, InstanceSettings::customModelProviders(), true)) {
                    $key = config("ai.providers.{$provider}.key");
                    $model = config("ai.providers.{$provider}.models.text.default");
                    if (! is_string($key) || trim($key) === '' || ! is_string($model) || trim($model) === '') {
                        $label = InstanceSettings::PROVIDER_LABELS[$provider] ?? $provider;
                        $validator->errors()->add('aiProvider', "{$label} is not configured on the backend.");
                    }
                }

                $txProvider = app(InstanceSettings::class)->activeTranscriptionProvider();
                if ($txProvider === 'whisper_compatible') {
                    if (! app(InstanceSettings::class)->isCustomEndpointConfiguredFor('whisper_compatible')) {
                        $validator->errors()->add('providers.whisper_compatible', 'Configure the transcription provider in Settings before generating.');
                    }
                } elseif (blank(config('ai.providers.eleven.key'))) {
                    $validator->errors()->add('providers.elevenlabs', 'Add an ElevenLabs API key in Settings before generating.');
                }

                $url = $this->input('youtubeUrl');

                if (! is_string($url) || $url === '') {
                    return;
                }

                if (! $this->youtubeUrlMatchesVideoId($url, (string) $this->input('youtubeVideoId'))) {
                    $validator->errors()->add('youtubeUrl', 'The YouTube URL must be a supported YouTube URL for the requested video ID.');
                }
            },
        ];
    }

    private function youtubeUrlMatchesVideoId(string $url, string $videoId): bool
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'https') {
            return false;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');

        if ($host === 'youtu.be') {
            return trim($path, '/') === $videoId;
        }

        if (! in_array($host, ['youtube.com', 'www.youtube.com', 'm.youtube.com'], true)) {
            return false;
        }

        if ($path === '/watch') {
            parse_str((string) ($parts['query'] ?? ''), $query);

            return ($query['v'] ?? null) === $videoId;
        }

        return trim($path, '/') === 'shorts/'.$videoId;
    }
}
