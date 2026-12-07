// @vitest-environment jsdom
import { expect, it, vi } from 'vitest';
import markup from '../entrypoints/sidepanel/index.html?raw';
import { bindInstanceSettings } from '../entrypoints/sidepanel/instance-settings';
import { guardClaudeAccount, guardInstanceSettings } from '../utils/api-response-guards';
import { DEFAULT_EXTENSION_SETTINGS } from '../utils/settings-model';
import type { InstanceSettings, UpdateInstanceSettings } from '../utils/contracts';
import { SubtitleApiClient } from '../utils/api';

const settings: InstanceSettings = {
  providers: {
    openai: { configured: true, model: 'gpt-6-luna' },
    cerebras: { configured: false, model: 'gpt-oss-120b' },
    elevenlabs: { configured: true, model: 'scribe_v2' },
    claude: { configured: false, available: false },
    anthropic: { configured: false },
  },
  retentionDays: null,
};

it('submits keys only to the backend, clears inputs, preserves drafts on refresh and supports removing a key', async () => {
  document.documentElement.innerHTML = markup;
  const submissions: UpdateInstanceSettings[] = [];
  const save = vi.fn(async (patch: UpdateInstanceSettings) => { submissions.push(structuredClone(patch)); return true; });
  const view = bindInstanceSettings(document, save);
  const state = { installId: 'install_test', backendUrl: 'http://127.0.0.1:8001/v1', settings: DEFAULT_EXTENSION_SETTINGS, instanceSettings: settings, subtitleState: { type: 'no-track' as const }, jobHistory: [] };
  view.render(state);
  const form = document.querySelector<HTMLFormElement>('[data-instance-settings-form]')!;
  expect(form.querySelectorAll('[data-provider-fields] input')).toHaveLength(5);
  expect(form.querySelectorAll('details.provider-field')).toHaveLength(5);
  expect(form.querySelector('[data-provider-label="cerebras"]')?.textContent).toBe('No key');
  expect(form.querySelectorAll('[data-provider-fields] fieldset')).toHaveLength(0);
  expect(form.querySelector('[name="openaiModel"]')).toBeNull();
  expect(form.querySelector('[data-provider-status="openai"]')?.textContent).toBe('✓');
  expect(form.querySelector('[data-provider-status="cerebras"]')?.textContent).toBe('✕');
  expect(form.querySelector('[data-provider-status="cerebras"]')?.getAttribute('aria-label')).toBe('Not configured');
  const key = form.elements.namedItem('openaiKey') as HTMLInputElement;
  key.value = 'test-secret-key';
  key.dispatchEvent(new Event('input', { bubbles: true }));
  view.render(state);
  expect(key.value).toBe('test-secret-key');
  (form.elements.namedItem('cerebrasClear') as HTMLButtonElement).click();
  form.dispatchEvent(new Event('submit', { cancelable: true }));
  await vi.waitFor(() => expect(document.querySelector('[data-instance-settings-status]')?.textContent).toBe('Settings saved.'));
  expect(submissions[0]).toMatchObject({ providers: { openai: { apiKey: 'test-secret-key' }, cerebras: { apiKey: null } }, retentionDays: null });
  expect(submissions[0]?.providers?.openai).not.toHaveProperty('model');
  view.render({ ...state, instanceSettings: { ...settings, providers: { ...settings.providers, openai: { ...settings.providers.openai, configured: false }, cerebras: { ...settings.providers.cerebras, configured: true } } } });
  expect(form.querySelector('[data-provider-status="openai"]')?.textContent).toBe('✕');
  expect(form.querySelector('[data-provider-status="cerebras"]')?.textContent).toBe('✓');
  expect(key.value).toBe('');
  expect(JSON.stringify(save.mock.calls)).not.toContain('test-secret-key');
  expect(document.body.textContent).not.toContain('test-secret-key');
});

it('submits the Claude Code token and shows the missing CLI notice only when unavailable', async () => {
  document.documentElement.innerHTML = markup;
  const submissions: UpdateInstanceSettings[] = [];
  const view = bindInstanceSettings(document, async patch => { submissions.push(structuredClone(patch)); return true; });
  const state = { installId: 'install_test', backendUrl: 'http://127.0.0.1:8001/v1', settings: DEFAULT_EXTENSION_SETTINGS, instanceSettings: settings, subtitleState: { type: 'no-track' as const }, jobHistory: [] };
  view.render(state);
  const notice = document.querySelector<HTMLElement>('[data-claude-cli-missing]')!;
  expect(notice.hidden).toBe(false);
  view.render({ ...state, instanceSettings: { ...settings, providers: { ...settings.providers, claude: { configured: true, available: true } } } });
  expect(notice.hidden).toBe(true);
  const form = document.querySelector<HTMLFormElement>('[data-instance-settings-form]')!;
  const key = form.elements.namedItem('claudeKey') as HTMLInputElement;
  key.value = 'claude-token';
  key.dispatchEvent(new Event('input', { bubbles: true }));
  form.dispatchEvent(new Event('submit', { cancelable: true }));
  await vi.waitFor(() => expect(submissions).toHaveLength(1));
  expect(submissions[0]?.providers?.claude).toEqual({ apiKey: 'claude-token' });
  expect(key.value).toBe('');
});

it('has no Claude model or thinking dropdowns; the model is picked on the generation page', () => {
  document.documentElement.innerHTML = markup;
  bindInstanceSettings(document, async () => true);
  const form = document.querySelector<HTMLFormElement>('[data-instance-settings-form]')!;
  expect(form.elements.namedItem('claudeModel')).toBeNull();
  expect(form.elements.namedItem('claudeThinking')).toBeNull();
  expect(form.querySelectorAll('select')).toHaveLength(0);
});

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

it('switches transcription engine to Local Cohere Transcribe 2 and selects Nano vs 2.0', async () => {
  document.documentElement.innerHTML = markup;
  const submissions: UpdateInstanceSettings[] = [];
  const view = bindInstanceSettings(document, async patch => { submissions.push(structuredClone(patch)); return true; });
  const cohereSettings: InstanceSettings = {
    ...settings,
    transcriptionProvider: 'cohere_local',
    cohereLocal: {
      available: true,
      configured: true,
      model: 'cohere-transcribe-2.0-nano',
      backend: 'onnx',
      device: 'cpu',
      languages: ['eng', 'jpn'],
    },
  };
  view.render({
    installId: 'install_test',
    backendUrl: 'http://127.0.0.1:8001/v1',
    settings: DEFAULT_EXTENSION_SETTINGS,
    instanceSettings: cohereSettings,
    subtitleState: { type: 'no-track' as const },
    jobHistory: [],
  });
  expect(document.querySelector('[data-transcription-summary]')?.textContent).toContain('Cohere 2.0 Nano');
  document.querySelector<HTMLButtonElement>('[data-cohere-model="cohere-transcribe-2.0"]')?.click();
  await vi.waitFor(() => expect(submissions).toHaveLength(1));
  expect(submissions[0]).toEqual({ transcriptionProvider: 'cohere_local', cohereModel: 'cohere-transcribe-2.0' });
});
