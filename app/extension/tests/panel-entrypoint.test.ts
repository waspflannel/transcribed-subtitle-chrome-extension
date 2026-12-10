import { afterEach, expect, it, vi } from 'vitest';
import { JSDOM } from 'jsdom';
import markup from '../entrypoints/sidepanel/index.html?raw';
import { DEFAULT_EXTENSION_SETTINGS } from '../utils/settings-model';
import type { PanelState } from '../utils/messages';
import type { TrackResponse } from '../utils/contracts';
import trackFixture from '../../../packages/contracts/fixtures/valid-track-response.json';

const mocks = vi.hoisted(() => ({
  sendMessage: vi.fn(() => new Promise(() => {})),
  connect: vi.fn(() => ({ onDisconnect: { addListener: vi.fn() }, onMessage: { addListener: vi.fn() } })),
  messages: vi.fn(),
  activated: vi.fn(),
  updated: vi.fn(),
  createTab: vi.fn(async (_options: { url: string }) => ({})),
}));
vi.mock('wxt/browser', () => ({ browser: {
  runtime: { sendMessage: mocks.sendMessage, connect: mocks.connect, onMessage: { addListener: mocks.messages } },
  windows: { getCurrent: vi.fn(async () => ({ id: 7 })) },
  tabs: { create: mocks.createTab, onActivated: { addListener: mocks.activated }, onUpdated: { addListener: mocks.updated } },
} }));

afterEach(() => {
  vi.clearAllTimers();
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

function stubPanelDom(dom: JSDOM): void {
  vi.stubGlobal('window', dom.window);
  vi.stubGlobal('document', dom.window.document);
  vi.stubGlobal('Element', dom.window.Element);
  for (const name of ['HTMLElement', 'HTMLButtonElement', 'HTMLInputElement', 'HTMLTextAreaElement', 'HTMLSelectElement', 'HTMLDetailsElement', 'HTMLFormElement', 'HTMLOutputElement', 'HTMLDialogElement']) {
    vi.stubGlobal(name, dom.window[name as keyof Window]);
  }
}

it('imports the real panel entrypoint and attaches synchronization without a lexical startup error', async () => {
  vi.useFakeTimers();
  const dom = new JSDOM(markup);
  stubPanelDom(dom);
  await import('../entrypoints/sidepanel/main');
  await Promise.resolve();
  expect(mocks.connect).toHaveBeenCalledOnce();
  expect(mocks.messages).toHaveBeenCalledOnce();
  expect(mocks.activated).toHaveBeenCalledOnce();
  expect(mocks.updated).toHaveBeenCalledOnce();
  expect(vi.getTimerCount()).toBe(1);

  const panelMessageListener = mocks.messages.mock.calls[0]?.[0] as ((message: unknown) => unknown) | undefined;
  expect(panelMessageListener?.({
    type: 'panel.cancelSubtitleJob',
    jobId: 'job-1',
    youtubeVideoId: 'dQw4w9WgXcQ',
  })).toBe(false);

  dom.window.close();
});

it('cancels generation and saves the model selected for the next generation', async () => {
  vi.resetModules();
  vi.useFakeTimers();
  const dom = new JSDOM(markup);
  stubPanelDom(dom);
  const preparingState: PanelState = {
    installId: 'install_test',
    settings: DEFAULT_EXTENSION_SETTINGS,
    activeTabId: 1,
    pageStatus: {
      supported: true,
      videoId: 'dQw4w9WgXcQ',
      url: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
      mediaKind: 'video',
    },
    backendUrl: 'http://127.0.0.1:8001/v1',
    subtitleState: {
      type: 'loading',
      status: 'running',
      youtubeVideoId: 'dQw4w9WgXcQ',
      message: 'Preparing request...',
      stage: 'preparing',
      progressPercent: 5,
    },
    jobHistory: [],
    lyricsCorrection: null,
  };
  const runningState: PanelState = {
    ...preparingState,
    subtitleState: {
      type: 'loading',
      status: 'running',
      jobId: 'job-1',
      youtubeVideoId: 'dQw4w9WgXcQ',
      message: 'Generating subtitles...',
      stage: 'preparing',
      progressPercent: 5,
    },
  };
  let responseState = preparingState;
  let resolveCancellation!: (state: PanelState) => void;
  const cancellationResponse = new Promise<PanelState>((resolve) => {
    resolveCancellation = resolve;
  });
  mocks.sendMessage.mockReset().mockImplementation(async (request?: { type?: string; patch?: Partial<PanelState['settings']> }) => {
    if (request?.type === 'panel.cancelSubtitleJob') return cancellationResponse;
    if (request?.type === 'panel.updateSettings') responseState = { ...responseState, settings: { ...responseState.settings, ...request.patch } };
    return structuredClone(responseState);
  });

  await import('../entrypoints/sidepanel/main');
  await vi.advanceTimersByTimeAsync(0);

  const cancelButton = dom.window.document.querySelector<HTMLButtonElement>('[data-action="cancel-generation"]');
  expect(cancelButton?.hidden).toBe(false);
  expect(cancelButton?.disabled).toBe(true);
  expect(cancelButton?.textContent).toBe('Cancel generation');
  expect(dom.window.document.querySelector<HTMLElement>('[data-panel="watch"]')?.hidden).toBe(false);
  expect(dom.window.document.querySelector<HTMLElement>('[data-progress]')?.hidden).toBe(false);
  expect(dom.window.document.querySelector('[data-progress-activity]')?.textContent).toBe('Preparing request');
  expect(dom.window.document.querySelector<HTMLElement>('[data-progress-stages]')?.hidden).toBe(true);

  responseState = runningState;
  Object.defineProperty(dom.window.document, 'visibilityState', { configurable: true, value: 'visible' });
  dom.window.document.dispatchEvent(new dom.window.Event('visibilitychange'));
  await vi.advanceTimersByTimeAsync(0);

  expect(cancelButton?.hidden).toBe(false);
  expect(cancelButton?.disabled).toBe(false);
  expect(cancelButton?.dataset.jobId).toBe('job-1');
  expect(cancelButton?.dataset.youtubeVideoId).toBe('dQw4w9WgXcQ');
  expect(cancelButton?.dataset.tabId).toBe('1');

  cancelButton?.click();
  await vi.advanceTimersByTimeAsync(0);
  expect(cancelButton?.disabled).toBe(true);
  expect(cancelButton?.textContent).toBe('Cancelling…');
  expect(mocks.sendMessage).toHaveBeenCalledWith(expect.objectContaining({
    type: 'panel.cancelSubtitleJob',
    jobId: 'job-1',
    youtubeVideoId: 'dQw4w9WgXcQ',
    tabId: 1,
    windowId: 7,
  }));

  resolveCancellation({
    ...preparingState,
    subtitleState: { type: 'no-track' },
  });
  await vi.advanceTimersByTimeAsync(0);
  expect(cancelButton?.hidden).toBe(true);
  expect(dom.window.document.querySelector<HTMLElement>('[data-progress]')?.hidden).toBe(true);

  responseState = { ...preparingState, subtitleState: { type: 'no-track' } };
  const openaiRadio = dom.window.document.querySelector<HTMLInputElement>('input[name="generationAiProvider"][value="openai"]')!;
  const cerebrasRadio = dom.window.document.querySelector<HTMLInputElement>('input[name="generationAiProvider"][value="cerebras"]')!;
  expect(openaiRadio.disabled).toBe(false);
  expect(openaiRadio.checked).toBe(true);
  cerebrasRadio.click();
  await vi.advanceTimersByTimeAsync(0);
  expect(mocks.sendMessage).toHaveBeenCalledWith(expect.objectContaining({ type: 'panel.updateSettings', patch: { aiProvider: 'cerebras' } }));
  expect(cerebrasRadio.checked).toBe(true);
  expect([...dom.window.document.querySelectorAll<HTMLInputElement>('input[name="generationAiProvider"]')].map(input => input.value))
    .toEqual(['openai', 'cerebras', 'anthropic', 'claude', 'codex']);

  const attachInput = dom.window.document.querySelector<HTMLInputElement>('input[name="overlayAttachedToVideo"]')!;
  expect(attachInput.disabled).toBe(false);
  expect(attachInput.checked).toBe(true);
  for (const checked of [false, true]) {
    attachInput.checked = checked;
    attachInput.dispatchEvent(new dom.window.Event('change'));
    await vi.advanceTimersByTimeAsync(0);
    expect(mocks.sendMessage).toHaveBeenCalledWith(expect.objectContaining({
      type: 'panel.updateSettings', patch: { overlayAttachedToVideo: checked },
    }));
    expect(attachInput.checked).toBe(checked);
  }

  dom.window.close();
});

it('preserves the saved video language on startup, refresh and video changes', async () => {
  vi.resetModules();
  vi.useFakeTimers();
  const dom = new JSDOM(markup, { pretendToBeVisual: true });
  stubPanelDom(dom);
  let state: PanelState = {
    installId: 'install_test', activeTabId: 1,
    settings: { ...DEFAULT_EXTENSION_SETTINGS, sourceLanguage: 'jpn', targetLanguage: 'fra' },
    pageStatus: { supported: true, videoId: 'dQw4w9WgXcQ', url: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', mediaKind: 'video' },
    backendUrl: 'http://127.0.0.1:8001/v1', subtitleState: { type: 'no-track' }, jobHistory: [],
  };
  mocks.sendMessage.mockReset().mockImplementation(async (request?: { type?: string; patch?: Partial<PanelState['settings']> }) => {
    if (request?.type === 'panel.listGenerations') return { jobs: [] };
    if (request?.type === 'panel.updateSettings') state = { ...state, settings: { ...state.settings, ...request.patch } };
    return structuredClone(state);
  });
  await import('../entrypoints/sidepanel/main');
  await vi.advanceTimersByTimeAsync(0);
  const selected = () => dom.window.document.querySelector('[data-source-language-selected]')?.textContent;
  const refresh = async () => {
    dom.window.document.dispatchEvent(new dom.window.Event('visibilitychange'));
    await vi.advanceTimersByTimeAsync(0);
  };
  expect(state.settings.sourceLanguage).toBe('jpn');
  expect(selected()).toContain('Japanese');
  expect(dom.window.document.querySelector('[data-source-language-list]')?.getAttribute('aria-label')).toBe('Video language');

  dom.window.document.querySelector<HTMLButtonElement>('[data-source-language-list] [data-language-code="jpn"]')!.click();
  await vi.advanceTimersByTimeAsync(0);
  await refresh();
  expect(state.settings.sourceLanguage).toBe('jpn');
  expect(selected()).toContain('Japanese');

  const interfaceSelector = dom.window.document.querySelector<HTMLSelectElement>('[data-interface-language]')!;
  for (const locale of ['es', 'ja', 'en']) {
    interfaceSelector.value = locale;
    interfaceSelector.dispatchEvent(new dom.window.Event('change'));
    await vi.advanceTimersByTimeAsync(0);
    await refresh();
    expect(mocks.sendMessage).toHaveBeenCalledWith(expect.objectContaining({
      type: 'panel.updateSettings', patch: { interfaceLocale: locale },
    }));
    expect(dom.window.document.documentElement.lang).toBe(locale);
    expect(interfaceSelector.value).toBe(locale);
    expect(state.settings.sourceLanguage).toBe('jpn');
    expect(state.settings.targetLanguage).toBe('fra');
    const settingsTab = dom.window.document.querySelector('[data-i18n="Settings"]')?.textContent?.trim();
    if (locale === 'en') expect(settingsTab).toBe('Settings');
    else expect(settingsTab).not.toBe('Settings');
  }

  state.pageStatus = { supported: true, videoId: 'M7lc1UVf-VE', url: 'https://www.youtube.com/watch?v=M7lc1UVf-VE', mediaKind: 'video' };
  await refresh();
  expect(state.settings.sourceLanguage).toBe('jpn');
  expect(selected()).toContain('Japanese');
  expect(state.settings.targetLanguage).toBe('fra');
  dom.window.close();
});

it('switches API and Codex billing and stores a discovered model with capability-aware fast mode', async () => {
  vi.resetModules();
  vi.useFakeTimers();
  const dom = new JSDOM(markup);
  stubPanelDom(dom);
  let state: PanelState = {
    installId: 'install_test', settings: DEFAULT_EXTENSION_SETTINGS, backendUrl: 'http://localhost/v1',
    subtitleState: { type: 'no-track' }, jobHistory: [],
    codexAccount: { available: true, connected: true, login: null, models: [
      { id: 'fast-model', name: 'Fast model', supportsFastMode: true },
      { id: 'standard-model', name: 'Standard model', supportsFastMode: false },
    ] },
  };
  mocks.sendMessage.mockReset().mockImplementation(async (request?: { type?: string; patch?: Partial<PanelState['settings']> }) => {
    if (request?.type === 'panel.updateSettings') state = { ...state, settings: { ...state.settings, ...request.patch } };
    return structuredClone(state);
  });
  await import('../entrypoints/sidepanel/main');
  await vi.advanceTimersByTimeAsync(0);
  const codexRadio = dom.window.document.querySelector<HTMLInputElement>('input[name="generationAiProvider"][value="codex"]')!;
  codexRadio.click();
  await vi.advanceTimersByTimeAsync(0);
  expect(state.settings).toMatchObject({ aiProvider: 'codex', codexModel: 'fast-model' });
  const model = dom.window.document.querySelector<HTMLSelectElement>('[data-refinement-ai-picker] [data-picker-codex-model]')!;
  expect([...model.options].map(option => option.value)).toEqual(['', 'fast-model', 'standard-model']);
  const fast = dom.window.document.querySelector<HTMLInputElement>('[data-refinement-ai-picker] [data-picker-codex-fast]')!;
  expect(fast.disabled).toBe(false);
  fast.click();
  await vi.advanceTimersByTimeAsync(0);
  expect(state.settings.codexFastMode).toBe(true);
  model.value = 'standard-model';
  model.dispatchEvent(new dom.window.Event('change'));
  await vi.advanceTimersByTimeAsync(0);
  expect(state.settings).toMatchObject({ codexModel: 'standard-model', codexFastMode: false });
  expect(fast.disabled).toBe(true);
  state = { ...state, settings: { ...state.settings, codexFastMode: true } };
  Object.defineProperty(dom.window.document, 'visibilityState', { configurable: true, value: 'visible' });
  dom.window.document.dispatchEvent(new dom.window.Event('visibilitychange'));
  await vi.advanceTimersByTimeAsync(0);
  expect(fast.disabled).toBe(false); // A saved unsupported preference must still be removable.
  fast.click();
  await vi.advanceTimersByTimeAsync(0);
  expect(state.settings.codexFastMode).toBe(false);
  dom.window.document.querySelector<HTMLInputElement>('input[name="generationAiProvider"][value="openai"]')!.click();
  await vi.advanceTimersByTimeAsync(0);
  expect(state.settings.aiProvider).toBe('openai');
  expect(dom.window.document.querySelector<HTMLElement>('[data-refinement-ai-picker] [data-codex-options]')!.hidden).toBe(true);
  dom.window.close();
});

it('shows the Claude model picker for Claude billing and stores the chosen model', async () => {
  vi.resetModules();
  vi.useFakeTimers();
  const dom = new JSDOM(markup);
  stubPanelDom(dom);
  let state: PanelState = {
    installId: 'install_test', settings: DEFAULT_EXTENSION_SETTINGS, backendUrl: 'http://localhost/v1',
    subtitleState: { type: 'no-track' }, jobHistory: [],
  };
  mocks.sendMessage.mockReset().mockImplementation(async (request?: { type?: string; patch?: Partial<PanelState['settings']> }) => {
    if (request?.type === 'panel.updateSettings') state = { ...state, settings: { ...state.settings, ...request.patch } };
    return structuredClone(state);
  });
  await import('../entrypoints/sidepanel/main');
  await vi.advanceTimersByTimeAsync(0);
  const claudeOptions = dom.window.document.querySelector<HTMLElement>('[data-refinement-ai-picker] [data-claude-options]')!;
  expect(claudeOptions.hidden).toBe(true);
  dom.window.document.querySelector<HTMLInputElement>('input[name="generationAiProvider"][value="claude"]')!.click();
  await vi.advanceTimersByTimeAsync(0);
  expect(state.settings.aiProvider).toBe('claude');
  expect(claudeOptions.hidden).toBe(false);
  const model = dom.window.document.querySelector<HTMLSelectElement>('[data-refinement-ai-picker] [data-picker-claude-model]')!;
  expect([...model.options].map(option => option.value)).toEqual(['opus', 'sonnet', 'haiku', 'claude-fable-5-1', 'claude-opus-5', 'claude-opus-4-8', 'claude-sonnet-5']);
  expect(model.value).toBe('sonnet');
  model.value = 'haiku';
  model.dispatchEvent(new dom.window.Event('change'));
  await vi.advanceTimersByTimeAsync(0);
  expect(state.settings.claudeModel).toBe('haiku');
  dom.window.document.querySelector<HTMLInputElement>('input[name="generationAiProvider"][value="codex"]')!.click();
  await vi.advanceTimersByTimeAsync(0);
  expect(claudeOptions.hidden).toBe(true);
  dom.window.close();
});

it('shows the Claude API model picker with fast mode only for fast-capable models', async () => {
  vi.resetModules();
  vi.useFakeTimers();
  const dom = new JSDOM(markup);
  stubPanelDom(dom);
  let state: PanelState = {
    installId: 'install_test', settings: DEFAULT_EXTENSION_SETTINGS, backendUrl: 'http://localhost/v1',
    subtitleState: { type: 'no-track' }, jobHistory: [],
  };
  mocks.sendMessage.mockReset().mockImplementation(async (request?: { type?: string; patch?: Partial<PanelState['settings']> }) => {
    if (request?.type === 'panel.updateSettings') state = { ...state, settings: { ...state.settings, ...request.patch } };
    return structuredClone(state);
  });
  await import('../entrypoints/sidepanel/main');
  await vi.advanceTimersByTimeAsync(0);
  const document = dom.window.document;
  const options = document.querySelector<HTMLElement>('[data-refinement-ai-picker] [data-claude-api-options]')!;
  expect(options.hidden).toBe(true);
  document.querySelector<HTMLInputElement>('input[name="generationAiProvider"][value="anthropic"]')!.click();
  await vi.advanceTimersByTimeAsync(0);
  expect(state.settings.aiProvider).toBe('anthropic');
  expect(options.hidden).toBe(false);
  const fast = document.querySelector<HTMLInputElement>('[data-refinement-ai-picker] [data-picker-claude-api-fast]')!;
  expect(fast.disabled).toBe(false);
  fast.click();
  await vi.advanceTimersByTimeAsync(0);
  expect(state.settings.claudeApiFastMode).toBe(true);
  const model = document.querySelector<HTMLInputElement>('[data-refinement-ai-picker] [data-picker-claude-api-model]')!;
  model.value = 'claude-sonnet-4-6';
  model.dispatchEvent(new dom.window.Event('change'));
  await vi.advanceTimersByTimeAsync(0);
  expect(state.settings).toMatchObject({ claudeApiModel: 'claude-sonnet-4-6', claudeApiFastMode: false });
  expect(fast.disabled).toBe(true);
  expect(document.querySelector('[data-refinement-ai-picker] [data-claude-api-options] label span')?.textContent).toBe('desired-model-slug');
  dom.window.close();
});

it('opens the website provider settings page from Settings and Watch pickers and refreshes on return', async () => {
  vi.resetModules();
  vi.useFakeTimers();
  const dom = new JSDOM(markup);
  stubPanelDom(dom);
  mocks.createTab.mockClear();
  let syncCalls = 0;
  let state: PanelState = {
    installId: 'install_test',
    settings: DEFAULT_EXTENSION_SETTINGS,
    backendUrl: 'http://127.0.0.1:8001/v1',
    subtitleState: { type: 'no-track' },
    jobHistory: [],
    codexAccount: { available: true, connected: false, models: [], login: null },
  };
  mocks.sendMessage.mockReset().mockImplementation(async (request?: { type?: string; syncBackend?: boolean }) => {
    if (request?.type === 'panel.getState' && request.syncBackend) syncCalls += 1;
    return structuredClone(state);
  });
  await import('../entrypoints/sidepanel/main');
  await vi.advanceTimersByTimeAsync(0);

  dom.window.document.querySelector<HTMLButtonElement>('[data-action="open-provider-settings"]')!.click();
  expect(mocks.createTab).toHaveBeenCalledExactlyOnceWith({ url: 'http://127.0.0.1:8001/settings' });

  const watchManageBtn = dom.window.document.querySelector<HTMLButtonElement>('[data-generation-transcription-picker] [data-action="open-settings"]')!;
  watchManageBtn.click();
  expect(mocks.createTab).toHaveBeenCalledTimes(2);
  expect(mocks.createTab).toHaveBeenLastCalledWith({ url: 'http://127.0.0.1:8001/settings' });

  const callsBeforeRefresh = syncCalls;
  dom.window.document.querySelector<HTMLButtonElement>('[data-action="refresh-provider-settings"]')!.click();
  await vi.advanceTimersByTimeAsync(0);
  expect(syncCalls).toBeGreaterThan(callsBeforeRefresh);

  const callsBeforeReturn = syncCalls;
  Object.defineProperty(dom.window.document, 'visibilityState', { configurable: true, value: 'visible' });
  dom.window.document.dispatchEvent(new dom.window.Event('visibilitychange'));
  await vi.advanceTimersByTimeAsync(0);
  expect(syncCalls).toBeGreaterThan(callsBeforeReturn);

  dom.window.close();
});

it.each(['read', 'mutation'])('keeps the newer %s rendered when an earlier backend poll returns last', async (kind) => {
  vi.resetModules();
  vi.useFakeTimers();
  const dom = new JSDOM(markup);
  stubPanelDom(dom);
  mocks.activated.mockClear();
  const original: PanelState = { installId: 'install_test', settings: DEFAULT_EXTENSION_SETTINGS,
    backendUrl: 'http://localhost/v1', subtitleState: { type: 'no-track' }, jobHistory: [] };
  let state = original;
  let resolvePoll!: (state: PanelState) => void;
  const oldPoll = new Promise<PanelState>(resolve => { resolvePoll = resolve; });
  mocks.sendMessage.mockReset().mockImplementation(async (request?: { type?: string; syncBackend?: boolean; patch?: Partial<PanelState['settings']> }) => {
    if (request?.type === 'panel.getState' && request.syncBackend) return oldPoll;
    if (request?.type === 'panel.updateSettings') state = { ...state, settings: { ...state.settings, ...request.patch } };
    return structuredClone(state);
  });
  await import('../entrypoints/sidepanel/main');
  await vi.advanceTimersByTimeAsync(0);
  const attach = dom.window.document.querySelector<HTMLInputElement>('input[name="overlayAttachedToVideo"]')!;
  expect(attach.checked).toBe(true);
  if (kind === 'mutation') {
    attach.checked = false;
    attach.dispatchEvent(new dom.window.Event('change'));
  } else {
    state = { ...original, settings: { ...original.settings, overlayAttachedToVideo: false } };
    const onActivated = mocks.activated.mock.calls[0]?.[0] as (info: { windowId: number }) => void;
    onActivated({ windowId: 7 });
  }
  await vi.advanceTimersByTimeAsync(60);
  expect(attach.checked).toBe(false);
  resolvePoll(original);
  await vi.advanceTimersByTimeAsync(0);
  expect(attach.checked).toBe(false);
  dom.window.close();
});

it.each([false, true])('deletes the shown track with one click and undo restores it (other saved track: %s)', async (hasOther) => {
  vi.resetModules();
  vi.useFakeTimers();
  const dom = new JSDOM(markup);
  stubPanelDom(dom);
  const track = { ...trackFixture, expiresAt: null } as TrackResponse;
  const other = { ...track, jobId: 'other-job', trackId: 'other-track' } as TrackResponse;
  const otherJob = { jobId: other.jobId, trackId: other.trackId, youtubeVideoId: track.youtubeVideoId, status: 'completed',
    sourceLanguage: 'auto', targetLanguage: 'eng', aiProvider: 'openai', aiModel: 'gpt-6-luna' };
  let shown = track;
  const state = (): PanelState => ({ installId: 'install_test', settings: DEFAULT_EXTENSION_SETTINGS,
    activeTabId: 1, backendUrl: 'http://localhost/v1', jobHistory: [],
    pageStatus: { supported: true, videoId: track.youtubeVideoId,
      url: `https://www.youtube.com/watch?v=${track.youtubeVideoId}`, mediaKind: 'video' },
    subtitleState: { type: 'ready', track: shown } });
  mocks.sendMessage.mockReset().mockImplementation(async (request?: { type?: string; jobId?: string }) => {
    if (request?.type === 'panel.listGenerations') return { jobs: hasOther ? [otherJob] : [] };
    if (request?.type === 'panel.getActiveCue') return { ok: false };
    if (request?.type === 'panel.selectGeneration') shown = request.jobId === other.jobId ? other : track;
    return structuredClone(state());
  });
  await import('../entrypoints/sidepanel/main');
  await vi.advanceTimersByTimeAsync(0);
  const document = dom.window.document;
  const remove = document.querySelector<HTMLButtonElement>('[data-action="delete-current"]')!;
  expect(remove.disabled).toBe(false);
  remove.click();
  await vi.advanceTimersByTimeAsync(0);

  const calls = (mocks.sendMessage.mock.calls as unknown as Array<[{ type: string; jobs?: unknown }]>).map(([request]) => request);
  // A shown track with nothing to switch to is unloaded by the background when the delete commits.
  expect(calls.find(request => request.type === 'panel.deleteJobs')?.jobs).toEqual([hasOther
    ? { jobId: track.jobId, youtubeVideoId: track.youtubeVideoId, trackId: track.trackId }
    : { jobId: track.jobId, youtubeVideoId: track.youtubeVideoId, trackId: track.trackId, tabId: 1 }]);
  expect(calls.some(request => request.type === 'panel.selectGeneration')).toBe(hasOther);
  expect(calls.some(request => request.type === 'panel.deleteGeneration')).toBe(false);
  expect(document.querySelector<HTMLElement>('[data-watch-setup]')!.hidden).toBe(hasOther);
  const toast = document.querySelector<HTMLElement>('[data-toast]')!;
  expect(toast.hidden).toBe(false);
  expect(toast.textContent).toContain('Track deleted');

  toast.querySelector<HTMLButtonElement>('[data-toast-action="undo"]')!.click();
  await vi.advanceTimersByTimeAsync(0);
  expect(mocks.sendMessage).toHaveBeenCalledWith(expect.objectContaining({ type: 'panel.undoDeleteJobs', jobIds: [track.jobId] }));
  expect(shown).toBe(track);
  expect(document.querySelector<HTMLElement>('[data-watch-ready]')!.hidden).toBe(false);
  expect(document.querySelector<HTMLElement>('[data-watch-setup]')!.hidden).toBe(true);
  dom.window.close();
});

it('shows configured flexible BYOK providers like OpenRouter in Watch AI and saves the selection', async () => {
  vi.resetModules();
  vi.useFakeTimers();
  const dom = new JSDOM(markup);
  stubPanelDom(dom);
  let state: PanelState = {
    installId: 'install_test',
    settings: DEFAULT_EXTENSION_SETTINGS,
    backendUrl: 'http://localhost/v1',
    subtitleState: { type: 'no-track' },
    jobHistory: [],
    instanceSettings: {
      providers: {
        openai: { configured: false, model: 'gpt-6-luna' },
        cerebras: { configured: false, model: 'gpt-oss-120b' },
        gemini: { configured: false, model: 'gemini-2.5-flash' },
        openrouter: { configured: true, model: 'anthropic/claude-sonnet-4' },
        groq: { configured: false, model: 'llama-3.3-70b-versatile' },
        deepseek: { configured: false, model: 'deepseek-chat' },
        mistral: { configured: false, model: 'mistral-small-latest' },
        xai: { configured: false, model: 'grok-3-mini' },
        elevenlabs: { configured: true, model: 'scribe_v3' },
        gemini_transcribe: { configured: false, model: 'gemini-transcribe-1' },
        whisper_compatible: { configured: true, model: 'whisper-large-v3', baseUrl: 'http://127.0.0.1:8080/v1', label: 'Local Whisper' },
        cohere_local: { configured: false, model: 'cohere-transcribe-2.0', baseUrl: null, label: 'Cohere Transcribe 2 (2B)' },
        cohere_local_nano: { configured: false, model: 'cohere-transcribe-2.0-nano', baseUrl: null, label: 'Cohere Transcribe 2 Nano' },
        claude: { configured: false, available: false },
        anthropic: { configured: false, model: 'claude-sonnet-5-5' },
        openai_compatible: { configured: false, model: '', baseUrl: null, label: 'Custom' },
      },
      transcriptionProvider: 'elevenlabs',
      retentionDays: null,
    },
  };
  const savedInstancePatches: unknown[] = [];
  mocks.sendMessage.mockReset().mockImplementation(async (request?: { type?: string; patch?: Partial<PanelState['settings']> }) => {
    if (request?.type === 'panel.updateSettings') state = { ...state, settings: { ...state.settings, ...request.patch } };
    if (request?.type === 'panel.saveInstanceSettings') savedInstancePatches.push(request.patch);
    return structuredClone(state);
  });
  await import('../entrypoints/sidepanel/main');
  await vi.advanceTimersByTimeAsync(0);
  const orRadio = dom.window.document.querySelector<HTMLInputElement>('input[name="generationAiProvider"][value="openrouter"]')!;
  expect(orRadio).not.toBeNull();
  orRadio.click();
  await vi.advanceTimersByTimeAsync(0);
  expect(state.settings.aiProvider).toBe('openrouter');
  expect(dom.window.document.querySelector('[data-ai-initial-summary]')?.textContent).toBe('Initial: OpenRouter · anthropic/claude-sonnet-4');
  expect(dom.window.document.querySelector('[data-ai-refinement-summary]')?.textContent).toBe('Refinement: OpenRouter · anthropic/claude-sonnet-4');
  expect(dom.window.document.querySelector('[data-watch-transcription-summary]')?.textContent).toBe('ElevenLabs · scribe_v3');
  const whisperRadio = dom.window.document.querySelector<HTMLInputElement>('input[name="generationTranscriptionProvider"][value="whisper_compatible"]')!;
  expect(whisperRadio).not.toBeNull();
  whisperRadio.click();
  await vi.advanceTimersByTimeAsync(0);
  expect(savedInstancePatches).toContainEqual({ transcriptionProvider: 'whisper_compatible' });
  dom.window.close();
});

it('shows Watch Analysis (Initial analysis + Refinement) and Transcription pickers with local Qwen and Cohere controls', async () => {
  vi.resetModules();
  vi.useFakeTimers();
  const dom = new JSDOM(markup);
  stubPanelDom(dom);
  let state: PanelState = {
    installId: 'install_test',
    settings: DEFAULT_EXTENSION_SETTINGS,
    activeTabId: 1,
    pageStatus: {
      supported: true,
      videoId: 'dQw4w9WgXcQ',
      url: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
      mediaKind: 'video',
    },
    backendUrl: 'http://localhost/v1',
    subtitleState: { type: 'no-track' },
    jobHistory: [],
    instanceSettings: {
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
        cohere_local: { configured: true, model: 'cohere-transcribe-2.0', baseUrl: 'http://127.0.0.1:8787', label: 'Cohere Transcribe 2 (2B)' },
        cohere_local_nano: { configured: true, model: 'cohere-transcribe-2.0-nano', baseUrl: 'http://127.0.0.1:8787', label: 'Cohere Transcribe 2 Nano' },
        claude: { configured: false, available: false },
        anthropic: { configured: false, model: 'claude-sonnet-5-5' },
        openai_compatible: { configured: true, model: 'Qwen3-14B-Q4_K_M', baseUrl: 'http://127.0.0.1:8788/v1', label: 'jinference' },
      },
      transcriptionProvider: 'cohere_local_nano',
      cohereLocal: {
        available: true,
        configured: true,
        model: 'cohere-transcribe-2.0-nano',
        backend: 'transformers',
        device: 'cuda',
        languages: ['eng', 'jpn'],
      },
      retentionDays: null,
    },
  };
  const savedInstancePatches: unknown[] = [];
  mocks.sendMessage.mockReset().mockImplementation(async (request?: { type?: string; patch?: Record<string, unknown> }) => {
    if (request?.type === 'panel.updateSettings') state = { ...state, settings: { ...state.settings, ...(request.patch as Partial<PanelState['settings']>) } };
    if (request?.type === 'panel.saveInstanceSettings') {
      savedInstancePatches.push(request.patch);
      if (state.instanceSettings && request.patch) {
        state = {
          ...state,
          instanceSettings: {
            ...state.instanceSettings,
            ...(typeof request.patch.transcriptionProvider === 'string'
              ? { transcriptionProvider: request.patch.transcriptionProvider as 'elevenlabs' | 'whisper_compatible' | 'cohere_local' | 'cohere_local_nano' | 'gemini_transcribe' }
              : {}),
            ...(typeof request.patch.cohereModel === 'string' && state.instanceSettings.cohereLocal
              ? { cohereLocal: { ...state.instanceSettings.cohereLocal, model: request.patch.cohereModel } }
              : {}),
          },
        };
      }
    }
    return structuredClone(state);
  });

  await import('../entrypoints/sidepanel/main');
  await vi.advanceTimersByTimeAsync(0);

  const doc = dom.window.document;
  // Watch setup clearly shows Initial (defaults to refinement provider when auto) + Refinement (OpenAI) and Transcription (Cohere 2.0 Nano).
  expect(doc.querySelector('[data-sheet="ai"] .row-key')?.textContent).toBe('Analysis');
  expect(doc.querySelector('[data-sheet="transcription"] .row-key')?.textContent).toBe('Transcription');
  expect(doc.querySelector('[data-ai-initial-summary]')?.textContent).toBe('Initial: OpenAI API · gpt-6-luna');
  expect(doc.querySelector('[data-ai-refinement-summary]')?.textContent).toBe('Refinement: OpenAI API · gpt-6-luna');
  expect(doc.querySelector('[data-watch-transcription-summary]')?.textContent).toBe('Cohere Transcribe 2 Nano · cohere-transcribe-2.0-nano');

  // Settings summarizes configured backend providers and links out to /settings.
  expect(doc.querySelector('[data-provider-settings-summary]')?.textContent).toBe('3 analysis ready · Cohere Transcribe 2 Nano · cohere-transcribe-2.0-nano');

  // Switching Initial analysis to custom local endpoint updates initialAiProvider without changing Refinement.
  const localEndpointInitial = doc.querySelector<HTMLInputElement>('input[name="generationInitialAiProvider"][value="openai_compatible"]')!;
  expect(localEndpointInitial).not.toBeNull();
  localEndpointInitial.click();
  await vi.advanceTimersByTimeAsync(0);
  expect(state.settings.initialAiProvider).toBe('openai_compatible');
  expect(state.settings.aiProvider).toBe('openai');
  expect(doc.querySelector('[data-ai-initial-summary]')?.textContent).toBe('Initial: jinference · Qwen3-14B-Q4_K_M');
  expect(doc.querySelector('[data-ai-refinement-summary]')?.textContent).toBe('Refinement: OpenAI API · gpt-6-luna');

  // Turning Refinement off updates the summary and hides the refinement picker.
  const refinementToggle = doc.querySelector<HTMLInputElement>('[data-refinement-enabled]')!;
  refinementToggle.click();
  await vi.advanceTimersByTimeAsync(0);
  expect(state.settings.refinementEnabled).toBe(false);
  expect(doc.querySelector<HTMLElement>('[data-refinement-ai-picker]')!.hidden).toBe(true);
  expect(doc.querySelector('[data-ai-refinement-summary]')?.textContent).toBe('Refinement: Off');

  // Watch Transcription sheet switches between split Cohere 2B and ElevenLabs providers.
  doc.querySelector<HTMLInputElement>('input[name="generationTranscriptionProvider"][value="cohere_local"]')!.click();
  await vi.advanceTimersByTimeAsync(0);
  expect(savedInstancePatches).toContainEqual({ transcriptionProvider: 'cohere_local' });
  expect(doc.querySelector('[data-watch-transcription-summary]')?.textContent).toBe('Cohere Transcribe 2 (2B) · cohere-transcribe-2.0');

  doc.querySelector<HTMLInputElement>('input[name="generationTranscriptionProvider"][value="elevenlabs"]')!.click();
  await vi.advanceTimersByTimeAsync(0);
  expect(savedInstancePatches).toContainEqual({ transcriptionProvider: 'elevenlabs' });
  expect(doc.querySelector('[data-watch-transcription-summary]')?.textContent).toBe('ElevenLabs · scribe_v3');

  dom.window.close();
});

it('shows speculative prefetch spinner -> green ready badge and respects the Settings toggle', async () => {
  vi.resetModules();
  vi.useFakeTimers();
  const dom = new JSDOM(markup);
  stubPanelDom(dom);
  let portListener: ((message: unknown) => void) | undefined;
  mocks.connect.mockReturnValueOnce({
    onDisconnect: { addListener: vi.fn() },
    onMessage: { addListener: vi.fn((fn: (message: unknown) => void) => { portListener = fn; }) },
  });
  let state: PanelState = {
    installId: 'install_test',
    settings: { ...DEFAULT_EXTENSION_SETTINGS, speculativePrefetchEnabled: true },
    activeTabId: 1,
    pageStatus: {
      supported: true,
      videoId: 'dQw4w9WgXcQ',
      url: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
      mediaKind: 'video',
    },
    backendUrl: 'http://127.0.0.1:8001/v1',
    subtitleState: { type: 'no-track' },
    prefetchState: {
      youtubeVideoId: 'dQw4w9WgXcQ',
      status: 'running',
      audioReady: false,
      chunk0Ready: false,
    },
    jobHistory: [],
  };
  mocks.sendMessage.mockReset().mockImplementation(async (request?: { type?: string; patch?: Partial<PanelState['settings']> }) => {
    if (request?.type === 'panel.updateSettings') {
      state = {
        ...state,
        settings: { ...state.settings, ...request.patch },
        prefetchState: request.patch?.speculativePrefetchEnabled === false ? null : state.prefetchState,
      };
    }
    return structuredClone(state);
  });

  await import('../entrypoints/sidepanel/main');
  await vi.advanceTimersByTimeAsync(0);

  const badge = dom.window.document.querySelector<HTMLElement>('[data-prefetch-status]')!;
  const label = dom.window.document.querySelector<HTMLElement>('[data-prefetch-status-label]')!;
  expect(badge.hidden).toBe(false);
  expect(badge.dataset.state).toBe('running');
  expect(label.textContent).toBe('Preloading audio…');

  portListener?.({
    type: 'background.prefetchStateChanged',
    youtubeVideoId: 'dQw4w9WgXcQ',
    prefetchState: {
      youtubeVideoId: 'dQw4w9WgXcQ',
      status: 'ready',
      audioReady: true,
      chunk0Ready: true,
    },
  });
  expect(badge.hidden).toBe(false);
  expect(badge.dataset.state).toBe('ready');
  expect(label.textContent).toBe('Preloaded');

  const toggle = dom.window.document.querySelector<HTMLInputElement>('input[name="speculativePrefetchEnabled"]')!;
  expect(toggle.checked).toBe(true);
  toggle.click();
  await vi.advanceTimersByTimeAsync(0);
  expect(state.settings.speculativePrefetchEnabled).toBe(false);
  expect(badge.hidden).toBe(true);
  dom.window.close();
});

it('Watch header shows Audio cached status and clears cached audio on click', async () => {
  vi.resetModules();
  vi.useFakeTimers();
  const dom = new JSDOM(markup);
  stubPanelDom(dom);
  let state: PanelState = {
    installId: 'install_test',
    settings: { ...DEFAULT_EXTENSION_SETTINGS },
    activeTabId: 1,
    pageStatus: {
      supported: true,
      videoId: 'dQw4w9WgXcQ',
      url: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
      mediaKind: 'video',
    },
    backendUrl: 'http://127.0.0.1:8001/v1',
    subtitleState: { type: 'no-track' },
    audioCacheState: {
      youtubeVideoId: 'dQw4w9WgXcQ',
      cached: true,
      cachedCount: 1,
    },
    jobHistory: [],
  };
  mocks.sendMessage.mockReset().mockImplementation(async (request?: { type?: string }) => {
    if (request?.type === 'panel.clearAudioCache') {
      state = {
        ...state,
        audioCacheState: {
          youtubeVideoId: 'dQw4w9WgXcQ',
          cached: false,
          cachedCount: 0,
        },
      };
    }
    return structuredClone(state);
  });

  await import('../entrypoints/sidepanel/main');
  await vi.advanceTimersByTimeAsync(0);

  const row = dom.window.document.querySelector<HTMLElement>('[data-audio-cache-row]')!;
  const pill = dom.window.document.querySelector<HTMLElement>('[data-audio-cache-status]')!;
  const label = dom.window.document.querySelector<HTMLElement>('[data-audio-cache-label]')!;
  const clearBtn = dom.window.document.querySelector<HTMLButtonElement>('[data-action="clear-audio-cache"]')!;

  expect(row.hidden).toBe(false);
  expect(pill.dataset.state).toBe('cached');
  expect(label.textContent).toBe('Audio cached');
  expect(clearBtn.hidden).toBe(false);

  clearBtn.click();
  await vi.advanceTimersByTimeAsync(0);

  expect(pill.dataset.state).toBe('empty');
  expect(label.textContent).toBe('Audio not cached');
  expect(clearBtn.hidden).toBe(true);
  dom.window.close();
});

it('keeps standby local models selectable with clear Standby/Loaded/GPU+CPU labels and updates live via port push', async () => {
  vi.resetModules();
  vi.useFakeTimers();
  const dom = new JSDOM(markup);
  stubPanelDom(dom);
  let portListener: ((message: unknown) => void) | undefined;
  mocks.connect.mockReturnValueOnce({
    onDisconnect: { addListener: vi.fn() },
    onMessage: { addListener: vi.fn((fn: (message: unknown) => void) => { portListener = fn; }) },
  });
  let state: PanelState = {
    installId: 'install_test',
    settings: { ...DEFAULT_EXTENSION_SETTINGS, initialAiProvider: 'openai_compatible' },
    activeTabId: 1,
    pageStatus: {
      supported: true,
      videoId: 'dQw4w9WgXcQ',
      url: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
      mediaKind: 'video',
    },
    backendUrl: 'http://localhost/v1',
    subtitleState: { type: 'no-track' },
    jobHistory: [],
    instanceSettings: {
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
        gemini_transcribe: { configured: false, model: 'gemini-transcribe-1' },
        whisper_compatible: { configured: false, model: 'whisper-1', baseUrl: 'https://api.openai.com/v1', label: 'OpenAI Whisper' },
        cohere_local: { configured: true, model: 'cohere-transcribe-2.0', baseUrl: 'http://127.0.0.1:8787', label: 'Cohere Transcribe 2 (2B)' },
        cohere_local_nano: { configured: false, model: 'cohere-transcribe-2.0-nano', baseUrl: null, label: 'Cohere Transcribe 2 Nano' },
        claude: { configured: false, available: false },
        anthropic: { configured: false, model: 'claude-sonnet-5-5' },
        openai_compatible: { configured: true, model: 'Qwen3-14B-Q4_K_M', baseUrl: 'http://127.0.0.1:8788/v1', label: 'jinference' },
      },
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
      retentionDays: null,
    },
  };
  mocks.sendMessage.mockReset().mockImplementation(async (request?: { type?: string; patch?: Partial<PanelState['settings']> }) => {
    if (request?.type === 'panel.updateSettings') state = { ...state, settings: { ...state.settings, ...request.patch } };
    return structuredClone(state);
  });

  await import('../entrypoints/sidepanel/main');
  await vi.advanceTimersByTimeAsync(0);

  const doc = dom.window.document;
  const customRadio = doc.querySelector<HTMLInputElement>('input[name="generationInitialAiProvider"][value="openai_compatible"]')!;
  const customBadge = doc.querySelector<HTMLElement>('[data-initial-ai-picker] [data-picker-status="openai_compatible"]')!;
  const cohereRadio = doc.querySelector<HTMLInputElement>('input[name="generationTranscriptionProvider"][value="cohere_local"]')!;
  const cohereBadge = doc.querySelector<HTMLElement>('[data-transcription-status="cohere_local"]')!;
  const cohereHint = doc.querySelector<HTMLElement>('[data-transcription-hint="cohere_local"]')!;

  // Custom local endpoint and configured Cohere 2B endpoint remain selectable with green ok badges.
  expect(customRadio.disabled).toBe(false);
  expect(customRadio.checked).toBe(true);
  expect(customBadge.textContent).toBe('✓ Ready');
  expect(customBadge.classList.contains('ok')).toBe(true);
  expect(doc.querySelector<HTMLElement>('[data-initial-ai-picker] [data-picker-readiness]')!.hidden).toBe(true);

  expect(cohereRadio.disabled).toBe(false);
  expect(cohereRadio.checked).toBe(true);
  expect(cohereBadge.textContent).toBe('✓ Ready');
  expect(cohereBadge.classList.contains('ok')).toBe(true);
  expect(cohereHint.textContent).toContain('cohere-transcribe-2.0');
  expect(cohereHint.textContent).toContain('http://127.0.0.1:8787');
  expect(doc.querySelector('input[name="generationTranscriptionProvider"][value="cohere_local_nano"]')).toBeNull();
  expect(doc.querySelector<HTMLElement>('[data-transcription-readiness]')!.hidden).toBe(true);

  // Port push from background local-models sync keeps configured Cohere 2B ready.
  portListener?.({
    type: 'background.instanceSettingsChanged',
    instanceSettings: {
      ...state.instanceSettings!,
      cohereLocal: { ...state.instanceSettings!.cohereLocal!, loaded: true },
    },
  });
  expect(cohereBadge.textContent).toBe('✓ Ready');

  dom.window.close();
});
