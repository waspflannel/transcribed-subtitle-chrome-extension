import { expect, it, vi } from 'vitest';
import { guardClaudeAccount, guardInstanceSettings } from '../utils/api-response-guards';
import type { InstanceSettings } from '../utils/contracts';
import { SubtitleApiClient } from '../utils/api';

const settings: InstanceSettings = {
  providers: {
    openai: { configured: true, model: 'gpt-6-luna' },
    cerebras: { configured: false, model: 'gpt-oss-120b' },
    gemini: { configured: false, model: 'gemini-2.5-flash' },
    openrouter: { configured: false, model: 'openai/gpt-4.1-mini' },
    groq: { configured: false, model: 'llama-3.3-70b-versatile' },
    deepseek: { configured: false, model: 'deepseek-chat' },
    mistral: { configured: false, model: 'mistral-small-latest' },
    xai: { configured: false, model: 'grok-3-mini' },
    elevenlabs: { configured: true, model: 'scribe_v3' },
    whisper_compatible: { configured: false, model: 'whisper-1', baseUrl: 'https://api.openai.com/v1', label: 'OpenAI Whisper' },
    claude: { configured: false, available: false },
    anthropic: { configured: false, model: 'claude-sonnet-5-5' },
    openai_compatible: { configured: false, model: '', baseUrl: null, label: 'Custom' },
  },
  transcriptionProvider: 'elevenlabs',
  retentionDays: null,
};

it('uses anonymous settings endpoints and rejects any returned credential fields', async () => {
  const fetcher = vi.fn(async () => new Response(JSON.stringify(settings)));
  const api = new SubtitleApiClient('http://localhost:8001/v1', fetcher as typeof fetch);
  await expect(api.updateInstanceSettings('install_test', { providers: { openai: { apiKey: 'test-key' } }, retentionDays: null })).resolves.toEqual(settings);
  expect(fetcher).toHaveBeenCalledWith('http://localhost:8001/v1/settings', expect.objectContaining({ method: 'PUT', headers: expect.not.objectContaining({ Authorization: expect.anything() }) }));
  expect(() => guardInstanceSettings({ ...settings, providers: { ...settings.providers, openai: { ...settings.providers.openai, apiKey: 'must-not-return' } } })).toThrow();
  expect(() => guardInstanceSettings({ ...settings, retentionDays: 0 })).toThrow();
  expect(guardInstanceSettings({ ...settings, providers: { ...settings.providers, claude: { configured: true, available: true } } }).providers.claude.available).toBe(true);
  const { claude: _claude, ...withoutClaude } = settings.providers;
  expect(() => guardInstanceSettings({ ...settings, providers: withoutClaude })).toThrow();
  expect(() => guardInstanceSettings({ ...settings, providers: { ...settings.providers, claude: { ...settings.providers.claude, apiKey: 'must-not-return' } } })).toThrow();
  expect(() => guardInstanceSettings({ ...settings, providers: { ...settings.providers, openai: { ...settings.providers.openai, available: true } } })).toThrow();
  expect(() => guardInstanceSettings({ ...settings, providers: { ...settings.providers, typesafe: { configured: false, model: 'retired' } } })).toThrow();
});

it('accepts Claude sign-in links only on Claude hosts', () => {
  const account = { available: true, connected: false, email: null, login: { status: 'awaiting_code', authUrl: 'https://claude.com/cai/oauth/authorize?code=true' } };
  expect(guardClaudeAccount(account).login?.authUrl).toContain('claude.com');
  expect(() => guardClaudeAccount({ ...account, login: { status: 'awaiting_code', authUrl: 'https://evil.example/claude.com' } })).toThrow();
  expect(() => guardClaudeAccount({ ...account, login: { status: 'awaiting_code', authUrl: 'http://claude.ai/oauth' } })).toThrow();
  expect(() => guardClaudeAccount({ ...account, token: 'secret' })).toThrow();
});

it('accepts standby and loaded local model lifecycle fields on instance settings', () => {
  const withLocalLifecycle: InstanceSettings = {
    ...settings,
    transcriptionProvider: 'cohere_local',
    cohereLocal: {
      available: true,
      configured: true,
      loaded: false,
      model: 'cohere-transcribe-2.0-nano',
      backend: 'transformers',
      device: 'cuda',
      languages: ['eng', 'jpn'],
    },
    localFastTranslator: {
      enabled: true,
      available: true,
      configured: true,
      loaded: true,
      gpuLayers: 28,
      cpuLayers: 12,
      model: 'Qwen3-14B-Q4_K_M',
      url: 'http://127.0.0.1:8788/v1',
    },
  };
  const parsed = guardInstanceSettings(withLocalLifecycle);
  expect(parsed.cohereLocal?.loaded).toBe(false);
  expect(parsed.localFastTranslator?.loaded).toBe(true);
  expect(parsed.localFastTranslator?.gpuLayers).toBe(28);
  expect(parsed.localFastTranslator?.cpuLayers).toBe(12);
});
