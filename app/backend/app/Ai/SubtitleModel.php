<?php

namespace App\Ai;

use App\Exceptions\SubtitleProcessingException;
use App\Models\SubtitleJob;
use App\Models\SubtitleTrackLyricsCorrection;
use App\Services\ClaudeCode\ClaudeCodeService;
use App\Services\Codex\CodexService;
use Closure;
use Illuminate\Validation\Rule;

final class SubtitleModel
{
    public const PROVIDERS = [
        'openai',
        'cerebras',
        'gemini',
        'openrouter',
        'groq',
        'deepseek',
        'mistral',
        'xai',
        'openai_compatible',
        'codex',
        'claude',
        'anthropic',
    ];

    /** Bare subscription aliases reserved for Claude Code CLI, rejected on the Claude API. */
    public const SUBSCRIPTION_ALIASES = ['opus', 'sonnet', 'haiku'];

    /** Claude API (Anthropic API key) preset models. */
    public const CLAUDE_API_MODELS = ['claude-opus-5-5', 'claude-sonnet-5-5', 'claude-haiku-5-5', 'claude-fable-5-1', 'claude-opus-5', 'claude-opus-4-8', 'claude-sonnet-5'];

    /** Anthropic fast mode exists only on these models, and only on the Claude API. */
    public const CLAUDE_FAST_MODELS = ['claude-opus-5-5', 'claude-opus-5', 'claude-opus-4-8'];

    public function __construct(
        public readonly string $provider,
        public readonly string $model,
        public readonly bool $fastMode = false,
    ) {}

    public static function isValidSlug(mixed $model): bool
    {
        return is_string($model)
            && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._\/:-]{0,127}\z/D', $model) === 1
            && ! str_contains($model, '..');
    }

    public static function configured(?string $provider = null, ?string $model = null, bool $fastMode = false): self
    {
        $provider = self::provider($provider);
        if ($provider === 'codex') {
            app(CodexService::class)->validateSelection($model ?? '', $fastMode);

            return new self($provider, $model, $fastMode);
        }
        if ($provider === 'claude') {
            if (! in_array($model, ClaudeCodeService::MODELS, true) || $fastMode) {
                throw new SubtitleProcessingException('validation_failed', 'Choose a Claude model: opus, sonnet or haiku.', 422);
            }

            return new self($provider, $model);
        }
        if ($provider === 'anthropic') {
            $resolvedModel = $model ?? self::model('anthropic');
            if (
                ! self::isValidSlug($resolvedModel)
                || in_array($resolvedModel, self::SUBSCRIPTION_ALIASES, true)
                || ($fastMode && ! in_array($resolvedModel, self::CLAUDE_FAST_MODELS, true))
            ) {
                throw new SubtitleProcessingException('validation_failed', 'Choose a valid Claude API model slug. Fast mode works only with Opus 5.5, Opus 5 and Opus 4.8.', 422);
            }

            return new self($provider, $resolvedModel, $fastMode);
        }
        if ($model !== null || $fastMode) {
            throw new SubtitleProcessingException('validation_failed', 'Choose Codex or Claude to select a model, and Codex or Claude API for fast mode.', 422);
        }

        return new self($provider, self::model($provider));
    }

    /** Request rules for aiProvider, aiModel and aiFastMode, shared by generation and lyrics correction. */
    public static function requestRules(mixed $provider, mixed $model, mixed $fastMode): array
    {
        $required = in_array($provider, ['codex', 'claude'], true);
        $allowsModel = in_array($provider, ['codex', 'claude', 'anthropic'], true);
        $fast = in_array($provider, ['codex', 'anthropic'], true);

        $modelRules = [
            $required ? Rule::requiredIf(true) : 'sometimes',
            Rule::prohibitedIf(! $allowsModel),
            'string',
            'max:128',
            'regex:/\A[A-Za-z0-9][A-Za-z0-9._\/:-]{0,127}\z/D',
            function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && str_contains($value, '..')) {
                    $fail('Invalid model identifier.');
                }
            },
        ];

        if ($provider === 'claude') {
            $modelRules[] = Rule::in(ClaudeCodeService::MODELS);
        } elseif ($provider === 'anthropic') {
            $modelRules[] = Rule::notIn(self::SUBSCRIPTION_ALIASES);
            if ($fastMode === true) {
                $modelRules[] = Rule::in(self::CLAUDE_FAST_MODELS);
            }
        } elseif ($provider === 'codex') {
            $modelRules[] = 'regex:/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/D';
        }

        return [
            'aiProvider' => ['sometimes', 'string', Rule::in(self::PROVIDERS)],
            'aiModel' => $modelRules,
            'aiFastMode' => [
                'sometimes',
                'boolean:strict',
                Rule::prohibitedIf(! $fast && $fastMode !== false),
                function (string $attribute, mixed $value, Closure $fail) use ($provider, $model): void {
                    if ($provider === 'anthropic' && $value === true && $model === null) {
                        $configuredModel = config('ai.providers.anthropic.models.text.default');
                        if (! is_string($configuredModel) || ! in_array($configuredModel, self::CLAUDE_FAST_MODELS, true)) {
                            $fail('Fast mode works only with Opus 5.5, Opus 5 and Opus 4.8.');
                        }
                    }
                },
            ],
        ];
    }

    /** Request rules for optional Speed 1 initialAiProvider, initialAiModel and initialAiFastMode. */
    public static function initialRequestRules(mixed $provider, mixed $model, mixed $fastMode): array
    {
        $hasProvider = is_string($provider) && $provider !== '';
        $required = in_array($provider, ['codex', 'claude'], true);
        $allowsModel = in_array($provider, ['codex', 'claude', 'anthropic'], true);
        $fast = in_array($provider, ['codex', 'anthropic'], true);

        $modelRules = [
            $required ? Rule::requiredIf(true) : 'sometimes',
            Rule::prohibitedIf(! $hasProvider || ! $allowsModel),
            'string',
            'max:128',
            'regex:/\A[A-Za-z0-9][A-Za-z0-9._\/:-]{0,127}\z/D',
            function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && str_contains($value, '..')) {
                    $fail('Invalid model identifier.');
                }
            },
        ];

        if ($provider === 'claude') {
            $modelRules[] = Rule::in(ClaudeCodeService::MODELS);
        } elseif ($provider === 'anthropic') {
            $modelRules[] = Rule::notIn(self::SUBSCRIPTION_ALIASES);
            if ($fastMode === true) {
                $modelRules[] = Rule::in(self::CLAUDE_FAST_MODELS);
            }
        } elseif ($provider === 'codex') {
            $modelRules[] = 'regex:/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/D';
        }

        return [
            'initialAiProvider' => ['sometimes', 'string', Rule::in(['local_fast_translator', 'local_hy_translator', ...self::PROVIDERS])],
            'initialAiModel' => $modelRules,
            'initialAiFastMode' => [
                'sometimes',
                'boolean:strict',
                Rule::prohibitedIf((! $hasProvider || ! $fast) && $fastMode !== false),
                function (string $attribute, mixed $value, Closure $fail) use ($provider, $model): void {
                    if ($provider === 'anthropic' && $value === true && $model === null) {
                        $configuredModel = config('ai.providers.anthropic.models.text.default');
                        if (! is_string($configuredModel) || ! in_array($configuredModel, self::CLAUDE_FAST_MODELS, true)) {
                            $fail('Fast mode works only with Opus 5.5, Opus 5 and Opus 4.8.');
                        }
                    }
                },
            ],
        ];
    }

    public static function forJob(SubtitleJob $job): self
    {
        return new self($job->ai_provider, $job->ai_model, (bool) $job->ai_fast_mode);
    }

    public static function forCorrection(SubtitleTrackLyricsCorrection $correction): self
    {
        if ($correction->ai_provider === null) {
            return self::forJob($correction->track->job);
        }

        return new self($correction->ai_provider, $correction->ai_model, (bool) $correction->ai_fast_mode);
    }

    public static function provider(?string $provider = null): string
    {
        $provider ??= config('ai.default');
        if (! in_array($provider, self::PROVIDERS, true)) {
            throw SubtitleProcessingException::enrichmentFailed('Subtitle AI provider is not configured.');
        }

        return $provider;
    }

    public static function adapter(string $provider): string
    {
        return match ($provider) {
            'codex' => 'codex-app-server',
            'claude' => 'claude-code-cli',
            default => 'laravel-ai-sdk',
        };
    }

    public static function model(?string $provider = null): string
    {
        $provider = self::provider($provider);
        $model = config('ai.providers.'.$provider.'.models.text.default');
        if (! is_string($model) || trim($model) === '') {
            throw SubtitleProcessingException::enrichmentFailed('Subtitle AI model is not configured.');
        }

        return trim($model);
    }
}
