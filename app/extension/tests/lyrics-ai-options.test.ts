// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { beforeEach, expect, it, vi } from 'vitest';
import { bindLyricsAiOptions, correctionAiLabel } from '../entrypoints/sidepanel/lyrics-ai-options';
import { DEFAULT_EXTENSION_SETTINGS } from '../utils/settings-model';
import type { PanelState } from '../utils/messages';
import type { InstanceSettings, SubtitleJobHistoryItem, TrackResponse } from '../utils/contracts';

const track = JSON.parse(readFileSync('../../packages/contracts/fixtures/valid-track-response.json', 'utf8')) as TrackResponse;
const originalJob = JSON.parse(readFileSync('../../packages/contracts/fixtures/valid-subtitle-job-history-response.json', 'utf8')).jobs[0] as SubtitleJobHistoryItem;
let state: PanelState;
const field = <T extends HTMLElement>(selector: string) => document.querySelector<T>(selector)!;
const change = (element: HTMLElement) => element.dispatchEvent(new Event('change'));
const radio = (provider: string) => field<HTMLInputElement>(`input[name="lyricsAiProvider"][value="${provider}"]`);

function makeProviders(overrides: Partial<InstanceSettings['providers']> = {}): InstanceSettings {
  return {
    providers: {
      openai: { configured: true, model: 'gpt-6-luna' },
      cerebras: { configured: true, model: 'gpt-oss-120b' },
      gemini: { configured: false, model: 'gemini-2.5-flash' },
      openrouter: { configured: false, model: 'openai/gpt-4.1-mini' },
      groq: { configured: false, model: 'llama-3.3-70b-versatile' },
      deepseek: { configured: false, model: 'deepseek-chat' },
      mistral: { configured: false, model: 'mistral-small-latest' },
      xai: { configured: false, model: 'grok-3-mini' },
      elevenlabs: { configured: true, model: 'scribe_v3' },
      gemini_transcribe: { configured: false, model: 'gemini-transcribe-1' },
      whisper_compatible: { configured: false, model: 'whisper-1', baseUrl: 'https://api.openai.com/v1', label: 'OpenAI Whisper' },
      cohere_local: { configured: false, model: 'cohere-transcribe-2.0', baseUrl: null, label: 'Cohere Transcribe 2 (2B)' },
      cohere_local_nano: { configured: false, model: 'cohere-transcribe-2.0-nano', baseUrl: null, label: 'Cohere Transcribe 2 Nano' },
      claude: { configured: false, available: true },
      anthropic: { configured: true, model: 'claude-opus-5-5' },
      openai_compatible: { configured: false, model: '', baseUrl: null, label: 'Custom' },
      ...overrides,
    },
    transcriptionProvider: 'elevenlabs',
    retentionDays: null,
  };
}

beforeEach(() => {
  document.documentElement.innerHTML = readFileSync('entrypoints/sidepanel/index.html', 'utf8');
  state = {
    installId: 'install_test', backendUrl: 'http://127.0.0.1:8001/v1', activeTabId: 1,
    settings: { ...DEFAULT_EXTENSION_SETTINGS, aiProvider: 'codex', codexModel: 'other-global-model', codexFastMode: true },
    subtitleState: { type: 'ready', track }, jobHistory: [],
    codexAccount: { available: true, connected: true, login: null, models: [
      { id: 'codex-model', name: 'Codex Model', supportsFastMode: true },
      { id: 'standard-model', name: 'Standard Model', supportsFastMode: false },
    ] },
  };
});

it('loads original job defaults outside global history and preserves a correction draft through polls and refreshes', () => {
  const onChange = vi.fn();
  const controls = bindLyricsAiOptions(field('[data-lyrics-ai-options]'), onChange);
  controls.render(state, false);
  expect(field('[data-lyrics-ai-summary]').textContent).toContain('saved AI settings');
  expect(controls.payload()).toEqual({});
  controls.setSavedJobs([{ ...originalJob, jobId: track.jobId, aiProvider: 'cerebras', aiModel: 'saved-api-model' }]);
  expect(radio('cerebras').checked).toBe(true);
  expect(field('[data-lyrics-ai-summary]').textContent).toBe('Cerebras API · saved-api-model');
  expect(controls.payload()).toEqual({});
  radio('codex').click();
  const fast = field<HTMLInputElement>('[data-lyrics-ai-options] [data-picker-codex-fast]');
  if (!fast.checked) fast.click();
  controls.render(structuredClone(state), false);
  controls.setSavedJobs([{ ...originalJob, jobId: track.jobId }]);
  expect(controls.payload()).toEqual({ aiProvider: 'codex', aiModel: 'codex-model', aiFastMode: true });
  expect(fast.checked).toBe(true);
  expect(state.settings.codexModel).toBe('other-global-model');
  expect(correctionAiLabel({ aiProvider: 'codex', aiModel: 'codex-model', aiFastMode: true })).toBe('Codex · codex-model · Fast mode');
  controls.render({ ...state, subtitleState: { type: 'ready', track: { ...track, trackId: 'next-track' } } }, false);
  expect(controls.payload()).toEqual({});
  expect(radio('openai').checked).toBe(true);
});

it('defaults to the saved Codex model and fast mode, then sends only API provider when overridden', () => {
  state.jobHistory = [{ ...originalJob, jobId: track.jobId, aiProvider: 'codex', aiModel: 'codex-model', aiFastMode: true }];
  const controls = bindLyricsAiOptions(field('[data-lyrics-ai-options]'), vi.fn());
  controls.render(state, false);
  expect(field<HTMLSelectElement>('[data-lyrics-ai-options] [data-picker-codex-model]').value).toBe('codex-model');
  expect(field<HTMLInputElement>('[data-lyrics-ai-options] [data-picker-codex-fast]').checked).toBe(true);
  expect(controls.ready()).toBe(true);
  expect(controls.payload()).toEqual({});
  radio('openai').click();
  expect(controls.payload()).toEqual({ aiProvider: 'openai' });
  radio('cerebras').click();
  expect(controls.payload()).toEqual({ aiProvider: 'cerebras' });
});

it('allows picking any newly added BYOK provider like OpenRouter', () => {
  state.instanceSettings = makeProviders({
    openrouter: { configured: true, model: 'anthropic/claude-sonnet-4' },
  });
  state.jobHistory = [{ ...originalJob, jobId: track.jobId, aiProvider: 'openai', aiModel: 'gpt-6-luna', aiFastMode: false }];
  const controls = bindLyricsAiOptions(field('[data-lyrics-ai-options]'), vi.fn());
  controls.render(state, false);
  radio('openrouter').click();
  expect(controls.ready()).toBe(true);
  expect(controls.payload()).toEqual({ aiProvider: 'openrouter' });
  expect(field('[data-lyrics-ai-summary]').textContent).toBe('OpenRouter · anthropic/claude-sonnet-4');
});

it('selects Claude with the generation page model, and blocks it until a token is configured', () => {
  state.instanceSettings = makeProviders({ claude: { configured: false, available: true } });
  state.jobHistory = [{ ...originalJob, jobId: track.jobId, aiProvider: 'claude', aiModel: 'haiku', aiFastMode: false }];
  const controls = bindLyricsAiOptions(field('[data-lyrics-ai-options]'), vi.fn());
  controls.render({ ...state, settings: { ...state.settings, claudeModel: 'haiku' } }, false);
  expect(controls.ready()).toBe(false);
  expect(field('[data-lyrics-ai-options] [data-picker-readiness-text]').textContent).toContain('Sign in with Claude');
  controls.render({ ...state, instanceSettings: makeProviders({ claude: { configured: true, available: true } }) }, false);
  expect(controls.ready()).toBe(true);
  expect(correctionAiLabel({ aiProvider: 'claude', aiModel: 'sonnet', aiFastMode: false })).toBe('Claude · sonnet');
  const model = field<HTMLSelectElement>('[data-lyrics-ai-options] [data-picker-claude-model]');
  model.value = 'claude-opus-5';
  change(model);
  expect(controls.payload()).toEqual({ aiProvider: 'claude', aiModel: 'claude-opus-5' });
});

it('selects the Claude API with its model and fast mode only on fast-capable models', () => {
  const controls = bindLyricsAiOptions(field('[data-lyrics-ai-options]'), vi.fn());
  controls.render({ ...state, instanceSettings: makeProviders() }, false);
  radio('anthropic').click();
  expect(controls.payload()).toEqual({ aiProvider: 'anthropic', aiModel: 'claude-opus-5-5', aiFastMode: false });
  const fast = field<HTMLInputElement>('[data-lyrics-ai-options] [data-picker-claude-api-fast]');
  fast.checked = true;
  change(fast);
  expect(controls.payload()).toEqual({ aiProvider: 'anthropic', aiModel: 'claude-opus-5-5', aiFastMode: true });
  const model = field<HTMLInputElement>('[data-lyrics-ai-options] [data-picker-claude-api-model]');
  model.value = 'claude-sonnet-4-6';
  change(model);
  expect(controls.payload()).toEqual({ aiProvider: 'anthropic', aiModel: 'claude-sonnet-4-6', aiFastMode: false });
  expect(fast.disabled).toBe(true);
  expect(controls.ready()).toBe(true);
  expect(correctionAiLabel({ aiProvider: 'anthropic', aiModel: 'claude-opus-5-5', aiFastMode: true })).toBe('Claude API · claude-opus-5-5 · Fast mode');
});

it('blocks disconnected, missing-model and unsupported-fast selections without silently choosing another provider', () => {
  state.jobHistory = [{ ...originalJob, jobId: track.jobId, aiProvider: 'codex', aiModel: 'standard-model', aiFastMode: true }];
  const controls = bindLyricsAiOptions(field('[data-lyrics-ai-options]'), vi.fn());
  controls.render(state, false);
  expect(controls.ready()).toBe(false);
  expect(field('[data-lyrics-ai-options] [data-picker-readiness-text]').textContent).toContain('Fast mode is unavailable');
  field<HTMLInputElement>('[data-lyrics-ai-options] [data-picker-codex-fast]').click();
  expect(controls.ready()).toBe(true);
  const model = field<HTMLSelectElement>('[data-lyrics-ai-options] [data-picker-codex-model]');
  model.value = '';
  change(model);
  expect(controls.ready()).toBe(false);
  expect(controls.payload()).toMatchObject({ aiProvider: 'codex', aiModel: '', aiFastMode: false });
  model.value = 'codex-model';
  change(model);
  expect(controls.ready()).toBe(true);
  controls.render({ ...state, codexAccount: { ...state.codexAccount!, connected: false } }, false);
  expect(controls.ready()).toBe(false);
  expect(field('[data-lyrics-ai-options] [data-picker-readiness-text]').textContent).toContain('Connect Codex in Settings');
  expect(controls.payload().aiProvider).toBe('codex');
  controls.render(state, true);
  expect(model.disabled).toBe(true);
  expect(radio('openai').disabled).toBe(true);
});
