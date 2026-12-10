import type { CreateSubtitleJobRequest } from '@transcribed-subtitle-extension/contracts';
import { isInterfaceLocale, type InterfaceLocale } from './i18n';

import {
  DEFAULT_SOURCE_LANGUAGE,
  DEFAULT_TARGET_LANGUAGE,
  normalizeSourceLanguage,
  normalizeTargetLanguage,
  type SourceLanguage,
  type TargetLanguage,
} from './languages';

export type OverlayPosition = 'bottom' | 'top' | 'compact';
export type CaptionFontSize = 'small' | 'medium' | 'large';
export type CaptionDensity = 'compact' | 'comfortable';
export type CaptionContrastTheme = 'default' | 'high';

export type AiProviderId = NonNullable<CreateSubtitleJobRequest['aiProvider']>;
export type InitialAiProviderId = 'auto' | AiProviderId;
export const ALL_INITIAL_AI_PROVIDERS: readonly InitialAiProviderId[] = [
  'auto',
  'openai',
  'anthropic',
  'gemini',
  'openrouter',
  'cerebras',
  'groq',
  'deepseek',
  'mistral',
  'xai',
  'openai_compatible',
  'claude',
  'codex',
];

export interface ApiProviderSpec {
  id: Exclude<AiProviderId, 'codex' | 'claude'>;
  label: string;
  defaultModel: string;
  hint: string;
  customizableModel: boolean;
  customEndpoint?: boolean;
}

export const API_PROVIDERS: readonly ApiProviderSpec[] = [
  { id: 'openai', label: 'OpenAI', defaultModel: 'gpt-6-luna', hint: 'API key · Best for non-Latin scripts', customizableModel: true },
  { id: 'anthropic', label: 'Claude API', defaultModel: 'claude-opus-5-5', hint: 'API key', customizableModel: true },
  { id: 'gemini', label: 'Google Gemini', defaultModel: 'gemini-2.5-flash', hint: 'API key', customizableModel: true },
  { id: 'openrouter', label: 'OpenRouter', defaultModel: 'openai/gpt-4.1-mini', hint: 'API key · Any OpenRouter model', customizableModel: true },
  { id: 'cerebras', label: 'Cerebras', defaultModel: 'gpt-oss-120b', hint: 'API key · Fastest for Latin scripts', customizableModel: true },
  { id: 'groq', label: 'Groq', defaultModel: 'openai/gpt-oss-120b', hint: 'API key', customizableModel: true },
  { id: 'deepseek', label: 'DeepSeek', defaultModel: 'deepseek-chat', hint: 'API key', customizableModel: true },
  { id: 'mistral', label: 'Mistral', defaultModel: 'mistral-small-latest', hint: 'API key', customizableModel: true },
  { id: 'xai', label: 'xAI', defaultModel: 'grok-3-mini', hint: 'API key', customizableModel: true },
  {
    id: 'openai_compatible',
    label: 'Custom (OpenAI-compatible)',
    defaultModel: '',
    hint: 'Custom or local OpenAI-compatible server',
    customizableModel: true,
    customEndpoint: true,
  },
] as const;

export type TranscriptionProviderId = NonNullable<CreateSubtitleJobRequest['transcriptionProvider']>;

export function isCohereTranscriptionProvider(provider: string | null | undefined): provider is 'cohere_local' | 'cohere_local_nano' {
  return provider === 'cohere_local' || provider === 'cohere_local_nano';
}

export interface TranscriptionProviderSpec {
  id: TranscriptionProviderId;
  label: string;
  defaultModel: string;
  defaultBaseUrl?: string;
  hint: string;
  customizableModel: boolean;
  customEndpoint: boolean;
}

export const TRANSCRIPTION_PROVIDERS: readonly TranscriptionProviderSpec[] = [
  {
    id: 'elevenlabs',
    label: 'ElevenLabs',
    defaultModel: 'scribe_v3',
    hint: 'Scribe · API key',
    customizableModel: false,
    customEndpoint: false,
  },
  {
    id: 'gemini_transcribe',
    label: 'Gemini Transcribe 1',
    defaultModel: 'gemini-transcribe-1',
    hint: 'Gemini API key',
    customizableModel: false,
    customEndpoint: false,
  },
  {
    id: 'whisper_compatible',
    label: 'OpenAI Whisper / Compatible',
    defaultModel: 'whisper-1',
    defaultBaseUrl: 'https://api.openai.com/v1',
    hint: 'OpenAI Whisper or local compatible server',
    customizableModel: true,
    customEndpoint: true,
  },
  {
    id: 'cohere_local',
    label: 'Cohere Transcribe 2 (2B)',
    defaultModel: 'cohere-transcribe-2.0',
    defaultBaseUrl: 'http://127.0.0.1:8787',
    hint: 'Local Cohere ASR endpoint',
    customizableModel: true,
    customEndpoint: true,
  },
  {
    id: 'cohere_local_nano',
    label: 'Cohere Transcribe 2 Nano',
    defaultModel: 'cohere-transcribe-2.0-nano',
    defaultBaseUrl: 'http://127.0.0.1:8787',
    hint: 'Local Cohere ASR endpoint',
    customizableModel: true,
    customEndpoint: true,
  },
] as const;

export const TRANSCRIPTION_ENGINES = TRANSCRIPTION_PROVIDERS;

export function isLoopbackEndpointUrl(value: string): boolean {
  return /^https?:\/\/(localhost|127\.0\.0\.1|\[::1\])(?::\d+)?(?:\/|$)/i.test(value.trim());
}

export type ApiProviderId = ApiProviderSpec['id'];
export type CustomModelApiProviderId = ApiProviderId;

export const ALL_AI_PROVIDERS: readonly AiProviderId[] = [
  ...API_PROVIDERS.map(provider => provider.id),
  'claude',
  'codex',
];

export function isApiProvider(value: unknown): value is ApiProviderId {
  return typeof value === 'string' && API_PROVIDERS.some(provider => provider.id === value);
}

export function apiProviderSpec(id: ApiProviderId): ApiProviderSpec {
  return API_PROVIDERS.find(provider => provider.id === id)!;
}

// Subscription aliases opus/sonnet/haiku are pinned to the 5.5 models by the backend.
export const CLAUDE_MODELS = {
  opus: 'Opus 5.5', sonnet: 'Sonnet 5.5', haiku: 'Haiku 5.5',
  'claude-fable-5-1': 'Fable 5.1', 'claude-opus-5': 'Opus 5', 'claude-opus-4-8': 'Opus 4.8', 'claude-sonnet-5': 'Sonnet 5',
} as const;
export type ClaudeModel = keyof typeof CLAUDE_MODELS;
export const CLAUDE_API_MODELS = {
  'claude-opus-5-5': 'Opus 5.5', 'claude-sonnet-5-5': 'Sonnet 5.5', 'claude-haiku-5-5': 'Haiku 5.5',
  'claude-fable-5-1': 'Fable 5.1', 'claude-opus-5': 'Opus 5', 'claude-opus-4-8': 'Opus 4.8', 'claude-sonnet-5': 'Sonnet 5',
} as const;
export type ClaudeApiModel = string;
/** Anthropic fast mode exists only for these models on the Claude API. */
export const CLAUDE_FAST_MODELS: readonly string[] = ['claude-opus-5-5', 'claude-opus-5', 'claude-opus-4-8'];

export function isValidModelSlug(value: unknown): value is string {
  return typeof value === 'string' && /^[A-Za-z0-9][A-Za-z0-9._/:-]{0,127}$/.test(value) && !value.includes('..');
}

export function isClaudeModel(value: unknown): value is ClaudeModel {
  return typeof value === 'string' && Object.hasOwn(CLAUDE_MODELS, value);
}

export function isClaudeApiModel(value: unknown): value is string {
  return isValidModelSlug(value) && value !== 'opus' && value !== 'sonnet' && value !== 'haiku';
}

export interface ExtensionSettings {
  interfaceLocale: InterfaceLocale | 'auto';
  aiProvider: AiProviderId;
  codexModel: string;
  codexFastMode: boolean;
  claudeModel: ClaudeModel;
  claudeApiModel: ClaudeApiModel;
  claudeApiFastMode: boolean;
  initialAiProvider: InitialAiProviderId;
  initialCodexModel: string;
  initialCodexFastMode: boolean;
  initialClaudeModel: ClaudeModel;
  initialClaudeApiModel: ClaudeApiModel;
  initialClaudeApiFastMode: boolean;
  refinementEnabled: boolean;
  sourceLanguage: SourceLanguage;
  targetLanguage: TargetLanguage;
  overlayVisible: boolean;
  overlayAttachedToVideo: boolean;
  overlayPosition: OverlayPosition;
  captionFontSize: CaptionFontSize;
  captionDensity: CaptionDensity;
  captionContrastTheme: CaptionContrastTheme;
  keyboardShortcutsEnabled: boolean;
  showRomanization: boolean;
  showTranslation: boolean;
  showGloss: boolean;
  blurSourceWords: boolean;
  blurRomanization: boolean;
  blurTranslation: boolean;
  pauseOnWordHover: boolean;
  speculativePrefetchEnabled: boolean;
  subtitleTimingOffsetSeconds: number;
}

export const MIN_SUBTITLE_TIMING_OFFSET_SECONDS = -10;
export const MAX_SUBTITLE_TIMING_OFFSET_SECONDS = 10;

export const DEFAULT_EXTENSION_SETTINGS: ExtensionSettings = {
  interfaceLocale: 'auto',
  aiProvider: 'openai',
  codexModel: '',
  codexFastMode: false,
  claudeModel: 'sonnet',
  claudeApiModel: 'claude-opus-5-5',
  claudeApiFastMode: false,
  initialAiProvider: 'auto',
  initialCodexModel: '',
  initialCodexFastMode: false,
  initialClaudeModel: 'sonnet',
  initialClaudeApiModel: 'claude-opus-5-5',
  initialClaudeApiFastMode: false,
  refinementEnabled: true,
  sourceLanguage: DEFAULT_SOURCE_LANGUAGE,
  targetLanguage: DEFAULT_TARGET_LANGUAGE,
  overlayVisible: true,
  overlayAttachedToVideo: true,
  overlayPosition: 'bottom',
  captionFontSize: 'medium',
  captionDensity: 'comfortable',
  captionContrastTheme: 'default',
  keyboardShortcutsEnabled: true,
  showRomanization: true,
  showTranslation: false,
  showGloss: true,
  blurSourceWords: false,
  blurRomanization: false,
  blurTranslation: false,
  pauseOnWordHover: true,
  speculativePrefetchEnabled: true,
  subtitleTimingOffsetSeconds: 0,
};

export function createExtensionSettingsFromPartial(value: Partial<ExtensionSettings> | null | undefined): ExtensionSettings {
  const settings: ExtensionSettings = { ...DEFAULT_EXTENSION_SETTINGS };
  if (isInterfaceLocale(value?.interfaceLocale)) settings.interfaceLocale = value.interfaceLocale;
  const sourceLanguage = normalizeSourceLanguage(value?.sourceLanguage);
  const targetLanguage = normalizeTargetLanguage(value?.targetLanguage);

  if (typeof value?.aiProvider === 'string' && ALL_AI_PROVIDERS.includes(value.aiProvider)) {
    settings.aiProvider = value.aiProvider;
  }
  if (typeof value?.codexModel === 'string' && /^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/.test(value.codexModel)) settings.codexModel = value.codexModel;
  if (typeof value?.codexFastMode === 'boolean') settings.codexFastMode = value.codexFastMode;
  if (isClaudeModel(value?.claudeModel)) settings.claudeModel = value.claudeModel;
  if (isClaudeApiModel(value?.claudeApiModel)) settings.claudeApiModel = value.claudeApiModel;
  if (typeof value?.claudeApiFastMode === 'boolean') settings.claudeApiFastMode = value.claudeApiFastMode;

  if (typeof value?.initialAiProvider === 'string' && ALL_INITIAL_AI_PROVIDERS.includes(value.initialAiProvider)) {
    settings.initialAiProvider = value.initialAiProvider;
  }
  if (typeof value?.initialCodexModel === 'string' && /^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/.test(value.initialCodexModel)) settings.initialCodexModel = value.initialCodexModel;
  if (typeof value?.initialCodexFastMode === 'boolean') settings.initialCodexFastMode = value.initialCodexFastMode;
  if (isClaudeModel(value?.initialClaudeModel)) settings.initialClaudeModel = value.initialClaudeModel;
  if (isClaudeApiModel(value?.initialClaudeApiModel)) settings.initialClaudeApiModel = value.initialClaudeApiModel;
  if (typeof value?.initialClaudeApiFastMode === 'boolean') settings.initialClaudeApiFastMode = value.initialClaudeApiFastMode;
  if (typeof value?.refinementEnabled === 'boolean') settings.refinementEnabled = value.refinementEnabled;

  if (sourceLanguage) {
    settings.sourceLanguage = sourceLanguage;
  }

  if (targetLanguage) {
    settings.targetLanguage = targetLanguage;
  }

  if (typeof value?.overlayVisible === 'boolean') {
    settings.overlayVisible = value.overlayVisible;
  }

  if (typeof value?.overlayAttachedToVideo === 'boolean') {
    settings.overlayAttachedToVideo = value.overlayAttachedToVideo;
  }

  if (
    value?.overlayPosition === 'bottom' ||
    value?.overlayPosition === 'top' ||
    value?.overlayPosition === 'compact'
  ) {
    settings.overlayPosition = value.overlayPosition;
  }

  if (value?.captionFontSize === 'small' || value?.captionFontSize === 'medium' || value?.captionFontSize === 'large') {
    settings.captionFontSize = value.captionFontSize;
  }

  if (value?.captionDensity === 'compact' || value?.captionDensity === 'comfortable') {
    settings.captionDensity = value.captionDensity;
  }

  if (value?.captionContrastTheme === 'default' || value?.captionContrastTheme === 'high') {
    settings.captionContrastTheme = value.captionContrastTheme;
  }

  if (typeof value?.keyboardShortcutsEnabled === 'boolean') {
    settings.keyboardShortcutsEnabled = value.keyboardShortcutsEnabled;
  }

  if (typeof value?.showRomanization === 'boolean') {
    settings.showRomanization = value.showRomanization;
  }

  if (typeof value?.showTranslation === 'boolean') {
    settings.showTranslation = value.showTranslation;
  }

  if (typeof value?.showGloss === 'boolean') {
    settings.showGloss = value.showGloss;
  }

  if (typeof value?.blurSourceWords === 'boolean') {
    settings.blurSourceWords = value.blurSourceWords;
  }

  if (typeof value?.blurRomanization === 'boolean') {
    settings.blurRomanization = value.blurRomanization;
  }

  if (typeof value?.blurTranslation === 'boolean') {
    settings.blurTranslation = value.blurTranslation;
  }

  if (typeof value?.pauseOnWordHover === 'boolean') {
    settings.pauseOnWordHover = value.pauseOnWordHover;
  }

  if (typeof value?.speculativePrefetchEnabled === 'boolean') {
    settings.speculativePrefetchEnabled = value.speculativePrefetchEnabled;
  }

  settings.subtitleTimingOffsetSeconds = normalizeSubtitleTimingOffsetSeconds(value?.subtitleTimingOffsetSeconds);

  return settings;
}

export function normalizeSubtitleTimingOffsetSeconds(value: unknown): number {
  if (typeof value !== 'number' || !Number.isFinite(value)) {
    return 0;
  }

  const clamped = Math.min(
    MAX_SUBTITLE_TIMING_OFFSET_SECONDS,
    Math.max(MIN_SUBTITLE_TIMING_OFFSET_SECONDS, value),
  );

  return Math.round(clamped * 10) / 10;
}

export function aiProviderLabel(provider: AiProviderId): string {
  if (provider === 'codex') return 'Codex';
  if (provider === 'claude' || provider === 'anthropic') return 'Claude';
  if (provider === 'openai_compatible') return 'Custom';
  return API_PROVIDERS.find(item => item.id === provider)?.label ?? 'OpenAI';
}

/** "Codex · gpt-x", "Claude · sonnet", "OpenAI API · gpt-6-luna", "OpenRouter · openai/gpt-4.1-mini". */
export function aiSelectionLabel(provider: AiProviderId, model: string, customLabel?: string): string {
  if (provider === 'openai_compatible') {
    const name = customLabel?.trim() || 'Custom';
    return model ? `${name} · ${model}` : name;
  }
  const suffix = provider === 'openai' || provider === 'cerebras' || provider === 'anthropic' ? ' API' : '';
  return `${aiProviderLabel(provider)}${suffix} · ${model}`;
}

export function createAnonymousInstallId(): string {
  return `install_${globalThis.crypto.randomUUID().replaceAll('-', '')}`;
}

export function isAnonymousInstallId(value: unknown): value is string {
  return typeof value === 'string' && /^install_[0-9a-f]{32}$/.test(value);
}
