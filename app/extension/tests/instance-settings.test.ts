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

it('renders only configured API providers, supports adding any provider with a custom model, updating models, removing keys, and decoupling retention', async () => {
  document.documentElement.innerHTML = markup;
  const submissions: UpdateInstanceSettings[] = [];
  const save = vi.fn(async (patch: UpdateInstanceSettings) => { submissions.push(structuredClone(patch)); return true; });
  const view = bindInstanceSettings(document, save);
  const state = { installId: 'install_test', backendUrl: 'http://127.0.0.1:8001/v1', settings: DEFAULT_EXTENSION_SETTINGS, instanceSettings: settings, subtitleState: { type: 'no-track' as const }, jobHistory: [] };
  view.render(state);

  expect(document.querySelectorAll('[data-transcription-providers] details.provider-field')).toHaveLength(1);
  expect(document.querySelector<HTMLDetailsElement>('[data-add-transcription-disclosure]')?.open).toBe(false);
  expect(document.querySelector<HTMLDetailsElement>('[data-add-provider-disclosure]')?.open).toBe(false);
  // Only configured API providers appear in the active list (here: openai).
  expect(document.querySelectorAll('[data-configured-providers] details.provider-field')).toHaveLength(1);
  expect(document.querySelector('[data-provider-label="openai"]')?.textContent).toBe('Ready');
  expect(document.querySelector('[data-provider-row="cerebras"]')).toBeNull();

  expect(document.querySelector<HTMLButtonElement>('[data-provider-remove="openai"]')?.hidden).toBe(false);
  expect(document.querySelector('[data-add-model-wrap] span')?.textContent).toBe('desired-model-slug');
  expect(document.querySelector('[data-provider-form="openai"] label span')?.textContent).toBe('desired-model-slug');

  // Opening Add API key under Text analysis and selecting Claude API exposes desired-model-slug too.
  const addDisclosure = document.querySelector<HTMLDetailsElement>('[data-add-provider-disclosure]')!;
  addDisclosure.open = true;
  const addForm = document.querySelector<HTMLFormElement>('[data-add-provider-form]')!;
  const addProvider = addForm.elements.namedItem('provider') as HTMLSelectElement;
  const addModelWrap = addForm.querySelector<HTMLElement>('[data-add-model-wrap]')!;
  const addModel = addForm.elements.namedItem('model') as HTMLInputElement;
  const addKey = addForm.elements.namedItem('apiKey') as HTMLInputElement;
  addProvider.value = 'anthropic';
  addProvider.dispatchEvent(new Event('change', { bubbles: true }));
  expect(addModelWrap.hidden).toBe(false);
  expect(addModel.value).toBe('claude-sonnet-5-5');
  addProvider.value = 'openrouter';
  addProvider.dispatchEvent(new Event('change', { bubbles: true }));
  expect(addModel.value).toBe('openai/gpt-4.1-mini');
  addModel.value = 'anthropic/claude-sonnet-4';
  addModel.dispatchEvent(new Event('input', { bubbles: true }));
  addKey.value = 'or-secret-key';
  addForm.dispatchEvent(new Event('submit', { cancelable: true }));
  await vi.waitFor(() => expect(document.querySelector('[data-instance-settings-status]')?.textContent).toBe('Provider added.'));
  expect(addDisclosure.open).toBe(false);
  expect(submissions[0]).toEqual({ providers: { openrouter: { apiKey: 'or-secret-key', model: 'anthropic/claude-sonnet-4' } } });
  expect(addKey.value).toBe('');
  expect(JSON.stringify(save.mock.calls)).not.toContain('or-secret-key');
  expect(document.body.textContent).not.toContain('or-secret-key');

  // Re-render with OpenRouter now configured; update its model without re-entering the key.
  view.render({
    ...state,
    instanceSettings: {
      ...settings,
      providers: { ...settings.providers, openrouter: { configured: true, model: 'anthropic/claude-sonnet-4' } },
    },
  });
  expect(document.querySelectorAll('[data-configured-providers] details.provider-field')).toHaveLength(2);
  const orForm = document.querySelector<HTMLFormElement>('[data-provider-form="openrouter"]')!;
  const orModel = orForm.querySelector<HTMLInputElement>('#openrouterModel')!;
  expect(orModel.value).toBe('anthropic/claude-sonnet-4');
  orModel.value = 'google/gemini-2.5-flash';
  orModel.dispatchEvent(new Event('input', { bubbles: true }));
  orForm.dispatchEvent(new Event('submit', { cancelable: true }));
  await vi.waitFor(() => expect(submissions).toHaveLength(2));
  expect(submissions[1]).toEqual({ providers: { openrouter: { model: 'google/gemini-2.5-flash' } } });

  // Remove OpenAI key immediately.
  document.querySelector<HTMLButtonElement>('[data-provider-remove="openai"]')!.click();
  await vi.waitFor(() => expect(submissions).toHaveLength(3));
  expect(submissions[2]).toEqual({ providers: { openai: { apiKey: null } } });
  expect(document.querySelector('[data-instance-settings-status]')?.textContent).toBe('Key removed.');

  // Storage retention saves independently of API keys.
  const retentionForm = document.querySelector<HTMLFormElement>('[data-retention-form]')!;
  const retentionInput = retentionForm.elements.namedItem('retentionDays') as HTMLInputElement;
  retentionInput.value = '30';
  retentionInput.dispatchEvent(new Event('input', { bubbles: true }));
  retentionForm.dispatchEvent(new Event('submit', { cancelable: true }));
  await vi.waitFor(() => expect(submissions).toHaveLength(4));
  expect(submissions[3]).toEqual({ retentionDays: 30 });
  expect(document.querySelector('[data-retention-status]')?.textContent).toBe('Settings saved.');
});

it('shows an empty message when no text-analysis API keys are configured', () => {
  document.documentElement.innerHTML = markup;
  const view = bindInstanceSettings(document, async () => true);
  view.render({
    installId: 'install_test',
    backendUrl: 'http://127.0.0.1:8001/v1',
    settings: DEFAULT_EXTENSION_SETTINGS,
    instanceSettings: { ...settings, providers: { ...settings.providers, openai: { configured: false, model: 'gpt-6-luna' } } },
    subtitleState: { type: 'no-track' },
    jobHistory: [],
  });
  expect(document.querySelector('[data-empty-providers]')?.textContent).toBe('No API keys added yet.');
});

it('shows an empty message when no transcription providers are configured and allows local endpoints without API keys', async () => {
  document.documentElement.innerHTML = markup;
  const submissions: UpdateInstanceSettings[] = [];
  const view = bindInstanceSettings(document, async patch => { submissions.push(structuredClone(patch)); return true; });
  const emptyTxSettings: InstanceSettings = {
    ...settings,
    providers: {
      ...settings.providers,
      elevenlabs: { configured: false, model: 'scribe_v3' },
      whisper_compatible: { configured: false, model: 'whisper-1', baseUrl: 'https://api.openai.com/v1', label: 'OpenAI Whisper' },
    },
  };
  const state = {
    installId: 'install_test',
    backendUrl: 'http://127.0.0.1:8001/v1',
    settings: DEFAULT_EXTENSION_SETTINGS,
    instanceSettings: emptyTxSettings,
    subtitleState: { type: 'no-track' as const },
    jobHistory: [],
  };
  view.render(state);
  expect(document.querySelector('[data-empty-transcription-providers]')?.textContent).toBe('No transcription providers added yet.');

  // Add a local OpenAI-compatible LLM without an API key.
  const addDisclosure = document.querySelector<HTMLDetailsElement>('[data-add-provider-disclosure]')!;
  const addForm = document.querySelector<HTMLFormElement>('[data-add-provider-form]')!;
  addDisclosure.open = true;
  const llmProvider = addForm.elements.namedItem('provider') as HTMLSelectElement;
  const llmLabel = addForm.elements.namedItem('label') as HTMLInputElement;
  const llmBaseUrl = addForm.elements.namedItem('baseUrl') as HTMLInputElement;
  const llmModel = addForm.elements.namedItem('model') as HTMLInputElement;
  const llmKey = addForm.elements.namedItem('apiKey') as HTMLInputElement;
  llmProvider.value = 'openai_compatible';
  llmProvider.dispatchEvent(new Event('change', { bubbles: true }));
  expect(llmKey.required).toBe(true);
  llmLabel.value = 'LM Studio';
  llmLabel.dispatchEvent(new Event('input', { bubbles: true }));
  llmBaseUrl.value = 'http://127.0.0.1:1234/v1';
  llmBaseUrl.dispatchEvent(new Event('input', { bubbles: true }));
  expect(llmKey.required).toBe(false);
  llmModel.value = 'qwen2.5-7b';
  llmModel.dispatchEvent(new Event('input', { bubbles: true }));
  addForm.dispatchEvent(new Event('submit', { cancelable: true }));
  await vi.waitFor(() => expect(addDisclosure.open).toBe(false));
  expect(submissions[0]).toEqual({
    providers: {
      openai_compatible: {
        baseUrl: 'http://127.0.0.1:1234/v1',
        label: 'LM Studio',
        model: 'qwen2.5-7b',
      },
    },
  });

  // Add a local Whisper-compatible transcription provider and remove it cleanly.
  const txDisclosure = document.querySelector<HTMLDetailsElement>('[data-add-transcription-disclosure]')!;
  const txForm = document.querySelector<HTMLFormElement>('[data-add-transcription-form]')!;
  txDisclosure.open = true;
  const txProvider = txForm.elements.namedItem('provider') as HTMLSelectElement;
  const txLabel = txForm.elements.namedItem('label') as HTMLInputElement;
  const txBaseUrl = txForm.elements.namedItem('baseUrl') as HTMLInputElement;
  const txModel = txForm.elements.namedItem('model') as HTMLInputElement;
  const txKey = txForm.elements.namedItem('apiKey') as HTMLInputElement;
  txProvider.value = 'whisper_compatible';
  txProvider.dispatchEvent(new Event('change', { bubbles: true }));
  txLabel.value = 'Cohere Transcribe';
  txLabel.dispatchEvent(new Event('input', { bubbles: true }));
  txBaseUrl.value = 'http://127.0.0.1:8080/v1';
  txBaseUrl.dispatchEvent(new Event('input', { bubbles: true }));
  expect(txKey.required).toBe(false);
  txModel.value = 'whisper-large-v3';
  txModel.dispatchEvent(new Event('input', { bubbles: true }));
  txForm.dispatchEvent(new Event('submit', { cancelable: true }));
  await vi.waitFor(() => expect(txDisclosure.open).toBe(false));
  expect(submissions[1]).toEqual({
    transcriptionProvider: 'whisper_compatible',
    providers: {
      whisper_compatible: {
        baseUrl: 'http://127.0.0.1:8080/v1',
        label: 'Cohere Transcribe',
        model: 'whisper-large-v3',
      },
    },
  });

  view.render({
    ...state,
    instanceSettings: {
      ...emptyTxSettings,
      transcriptionProvider: 'whisper_compatible',
      providers: {
        ...emptyTxSettings.providers,
        whisper_compatible: {
          configured: true,
          model: 'whisper-large-v3',
          baseUrl: 'http://127.0.0.1:8080/v1',
          label: 'Cohere Transcribe',
        },
      },
    },
  });
  document.querySelector<HTMLButtonElement>('[data-provider-remove="whisper_compatible"]')!.click();
  await vi.waitFor(() => expect(submissions).toHaveLength(3));
  expect(submissions[2]).toEqual({
    transcriptionProvider: 'elevenlabs',
    providers: {
      whisper_compatible: { apiKey: null, baseUrl: null, model: null, label: null },
    },
  });
});

it('folds the Claude setup token inside Claude subscription and shows the missing CLI notice only when unavailable', async () => {
  document.documentElement.innerHTML = markup;
  const submissions: UpdateInstanceSettings[] = [];
  const view = bindInstanceSettings(document, async patch => { submissions.push(structuredClone(patch)); return true; });
  const state = { installId: 'install_test', backendUrl: 'http://127.0.0.1:8001/v1', settings: DEFAULT_EXTENSION_SETTINGS, instanceSettings: settings, subtitleState: { type: 'no-track' as const }, jobHistory: [] };
  view.render(state);
  const notice = document.querySelector<HTMLElement>('[data-claude-cli-missing]')!;
  expect(notice.hidden).toBe(false);
  view.render({ ...state, instanceSettings: { ...settings, providers: { ...settings.providers, claude: { configured: true, available: true } } } });
  expect(notice.hidden).toBe(true);
  const form = document.querySelector<HTMLFormElement>('[data-claude-account] [data-provider-form="claude"]')!;
  const key = form.querySelector<HTMLInputElement>('#claudeKey')!;
  key.value = 'claude-token';
  key.dispatchEvent(new Event('input', { bubbles: true }));
  form.dispatchEvent(new Event('submit', { cancelable: true }));
  await vi.waitFor(() => expect(submissions).toHaveLength(1));
  expect(submissions[0]).toEqual({ providers: { claude: { apiKey: 'claude-token' } } });
  expect(key.value).toBe('');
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
  const badge = document.querySelector<HTMLElement>('[data-transcription-badge]');
  expect(badge?.textContent).toBe('✓ Ready');
  expect(badge?.classList.contains('ok')).toBe(true);

  view.render({
    installId: 'install_test',
    backendUrl: 'http://127.0.0.1:8001/v1',
    settings: DEFAULT_EXTENSION_SETTINGS,
    instanceSettings: {
      ...cohereSettings,
      cohereLocal: { ...cohereSettings.cohereLocal!, configured: false },
    },
    subtitleState: { type: 'no-track' as const },
    jobHistory: [],
  });
  expect(badge?.textContent).toBe('✕ Offline');
  expect(badge?.classList.contains('ok')).toBe(false);

  view.render({
    installId: 'install_test',
    backendUrl: 'http://127.0.0.1:8001/v1',
    settings: DEFAULT_EXTENSION_SETTINGS,
    instanceSettings: cohereSettings,
    subtitleState: { type: 'no-track' as const },
    jobHistory: [],
  });
  document.querySelector<HTMLButtonElement>('[data-cohere-model="cohere-transcribe-2.0"]')?.click();
  await vi.waitFor(() => expect(submissions).toHaveLength(1));
  expect(submissions[0]).toEqual({ transcriptionProvider: 'cohere_local', cohereModel: 'cohere-transcribe-2.0' });
});
