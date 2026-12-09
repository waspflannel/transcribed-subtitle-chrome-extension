import { describe, expect, it } from 'vitest';

import {
  aiProviderLabel,
  DEFAULT_EXTENSION_SETTINGS,
  createExtensionSettingsFromPartial,
  createAnonymousInstallId,
  isAnonymousInstallId,
  normalizeSubtitleTimingOffsetSeconds,
} from '../utils/settings-model';

describe('settings model', () => {
  it('stores only Codex preferences and validates model ids and fast mode', () => {
    expect(createExtensionSettingsFromPartial({ aiProvider: 'codex', codexModel: 'test-model', codexFastMode: true }))
      .toMatchObject({ aiProvider: 'codex', codexModel: 'test-model', codexFastMode: true });
    expect(createExtensionSettingsFromPartial({ codexModel: '../config', codexFastMode: 'true' as never, accessToken: 'secret' } as never))
      .toEqual(DEFAULT_EXTENSION_SETTINGS);
  });
  it('keeps the Claude provider and model, and labels it', () => {
    expect(createExtensionSettingsFromPartial({ aiProvider: 'claude' })).toMatchObject({ aiProvider: 'claude', claudeModel: 'sonnet' });
    expect(createExtensionSettingsFromPartial({ claudeModel: 'haiku' }).claudeModel).toBe('haiku');
    expect(createExtensionSettingsFromPartial({ claudeModel: 'claude-opus-4' as never }).claudeModel).toBe('sonnet');
    expect(aiProviderLabel('claude')).toBe('Claude');
    expect(createExtensionSettingsFromPartial({ aiProvider: 'anthropic', claudeApiModel: 'claude-opus-4-8', claudeApiFastMode: true }))
      .toMatchObject({ aiProvider: 'anthropic', claudeApiModel: 'claude-opus-4-8', claudeApiFastMode: true });
    expect(createExtensionSettingsFromPartial({ claudeApiModel: '../config' as never }).claudeApiModel).toBe('claude-opus-5-5');
    expect(createExtensionSettingsFromPartial({ claudeApiModel: 'sonnet' as never }).claudeApiModel).toBe('claude-opus-5-5');
    expect(createExtensionSettingsFromPartial({ claudeApiModel: 'claude-sonnet-4-6' }).claudeApiModel).toBe('claude-sonnet-4-6');
    expect(createExtensionSettingsFromPartial({ claudeModel: 'claude-fable-5-1' }).claudeModel).toBe('claude-fable-5-1');
  });
  it('keeps existing installs attached and saves only boolean movement preferences', () => {
    expect(createExtensionSettingsFromPartial(undefined).overlayAttachedToVideo).toBe(true);
    expect(createExtensionSettingsFromPartial({ overlayAttachedToVideo: false }).overlayAttachedToVideo).toBe(false);
    expect(createExtensionSettingsFromPartial({ overlayAttachedToVideo: 'false' as never }).overlayAttachedToVideo).toBe(true);
  });

  it('defaults to OpenAI, remembers Cerebras and added BYOK providers, and resets retired Auto and unknown providers', () => {
    expect(createExtensionSettingsFromPartial(undefined).aiProvider).toBe('openai');
    expect(createExtensionSettingsFromPartial({ aiProvider: 'auto' as never }).aiProvider).toBe('openai');
    expect(createExtensionSettingsFromPartial({ sourceLanguage: 'auto' }).sourceLanguage).toBe('auto');
    expect(createExtensionSettingsFromPartial({ aiProvider: 'cerebras' }).aiProvider).toBe('cerebras');
    expect(createExtensionSettingsFromPartial({ aiProvider: 'openrouter' }).aiProvider).toBe('openrouter');
    expect(createExtensionSettingsFromPartial({ aiProvider: 'gemini' }).aiProvider).toBe('gemini');
    expect(aiProviderLabel('openrouter')).toBe('OpenRouter');
    expect(createExtensionSettingsFromPartial({ aiProvider: 'hybrid' as never }).aiProvider).toBe('openai');
  });

  it('uses safe defaults for missing or invalid settings', () => {
    expect(
      createExtensionSettingsFromPartial({
        overlayVisible: false,
        overlayPosition: 'side' as never,
        sourceLanguage: 'spa',
        targetLanguage: 'jpn',
        captionFontSize: 'large',
        captionDensity: 'compact',
        captionContrastTheme: 'high',
        keyboardShortcutsEnabled: false,
        showTranslation: true,
        blurSourceWords: true,
        blurRomanization: true,
        blurTranslation: true,
        pauseOnWordHover: false,
        subtitleTimingOffsetSeconds: 4.54,
      }),
    ).toEqual({
      ...DEFAULT_EXTENSION_SETTINGS,
      sourceLanguage: 'spa',
      targetLanguage: 'jpn',
      captionFontSize: 'large',
      captionDensity: 'compact',
      captionContrastTheme: 'high',
      keyboardShortcutsEnabled: false,
      overlayVisible: false,
      showTranslation: true,
      blurSourceWords: true,
      blurRomanization: true,
      blurTranslation: true,
      pauseOnWordHover: false,
      subtitleTimingOffsetSeconds: 4.5,
    });
  });

  it('rejects invalid stored source and target languages', () => {
    expect(
      createExtensionSettingsFromPartial({
        sourceLanguage: 'zz' as never,
        targetLanguage: 'auto' as never,
      }),
    ).toEqual(DEFAULT_EXTENSION_SETTINGS);
  });

  it('rejects invalid caption and shortcut display settings', () => {
    expect(
      createExtensionSettingsFromPartial({
        captionFontSize: 'huge' as never,
        captionDensity: 'spacious' as never,
        captionContrastTheme: 'solarized' as never,
        keyboardShortcutsEnabled: 'yes' as never,
      }),
    ).toEqual(DEFAULT_EXTENSION_SETTINGS);
  });

  it('does not keep old stored ISO-639-1 language compatibility aliases', () => {
    expect(
      createExtensionSettingsFromPartial({
        sourceLanguage: 'es' as never,
        targetLanguage: 'ja' as never,
      }),
    ).toEqual(DEFAULT_EXTENSION_SETTINGS);
  });

  it('normalizes subtitle timing offsets to the supported slider range', () => {
    expect(normalizeSubtitleTimingOffsetSeconds(12)).toBe(10);
    expect(normalizeSubtitleTimingOffsetSeconds(-12)).toBe(-10);
    expect(normalizeSubtitleTimingOffsetSeconds(4.56)).toBe(4.6);
    expect(normalizeSubtitleTimingOffsetSeconds(Number.NaN)).toBe(0);
  });

  it('creates anonymous install IDs without personal data', () => {
    const installId = createAnonymousInstallId();

    expect(installId).toMatch(/^install_[0-9a-f]{32}$/);
    expect(isAnonymousInstallId(installId)).toBe(true);
    expect(isAnonymousInstallId('user@example.com')).toBe(false);
  });

  it('persists and validates two-stage initial analysis and refinement preferences', () => {
    expect(createExtensionSettingsFromPartial({
      initialAiProvider: 'local_fast_translator',
      refinementEnabled: false,
    })).toMatchObject({
      initialAiProvider: 'local_fast_translator',
      refinementEnabled: false,
    });
    expect(createExtensionSettingsFromPartial({
      initialAiProvider: 'cerebras',
      refinementEnabled: true,
    })).toMatchObject({
      initialAiProvider: 'cerebras',
      refinementEnabled: true,
    });
    expect(createExtensionSettingsFromPartial({
      initialAiProvider: 'invalid-provider' as never,
      refinementEnabled: 'no' as never,
    })).toMatchObject({
      initialAiProvider: 'auto',
      refinementEnabled: true,
    });
  });
});
