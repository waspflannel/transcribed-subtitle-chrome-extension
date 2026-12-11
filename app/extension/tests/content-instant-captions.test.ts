// @vitest-environment jsdom

import { afterEach, assert, beforeEach, describe, expect, it, vi } from 'vitest';
import { DEFAULT_EXTENSION_SETTINGS, type ExtensionSettings } from '../utils/settings-model';

const mocks = vi.hoisted(() => {
  const listeners: Array<(message: unknown, sender: unknown, sendResponse: (response?: unknown) => void) => boolean> = [];
  let currentUrl = 'https://www.youtube.com/watch?v=video-1';
  let currentSettings: ExtensionSettings | null = null;

  return {
    listeners,
    get currentUrl() {
      return currentUrl;
    },
    set currentUrl(url: string) {
      currentUrl = url;
    },
    get currentSettings() {
      return currentSettings;
    },
    set currentSettings(next: ExtensionSettings | null) {
      currentSettings = next;
    },
    sendMessage: vi.fn(async (message: { type?: string }) => {
      if (message.type === 'content.getState') {
        return { settings: currentSettings, subtitleState: { type: 'no-track' } };
      }
      return undefined;
    }),
  };
});

vi.mock('wxt/browser', () => ({
  browser: {
    runtime: {
      sendMessage: mocks.sendMessage,
      onMessage: {
        addListener(listener: (message: unknown, sender: unknown, sendResponse: (response?: unknown) => void) => boolean) {
          mocks.listeners.push(listener);
        },
        removeListener(listener: (message: unknown, sender: unknown, sendResponse: (response?: unknown) => void) => boolean) {
          const index = mocks.listeners.indexOf(listener);
          if (index >= 0) mocks.listeners.splice(index, 1);
        },
      },
    },
  },
}));

vi.mock('../utils/settings', () => ({
  watchExtensionSettings() {
    return () => {};
  },
}));

vi.mock('../utils/youtube', () => ({
  parseYoutubePage: () => {
    const url = new URL(mocks.currentUrl);
    const videoId = url.searchParams.get('v');
    if (url.pathname === '/watch' && videoId) {
      return {
        supported: true as const,
        videoId,
        url: mocks.currentUrl,
        mediaKind: 'video' as const,
      };
    }
    return { supported: false as const, reason: 'not-video-page' as const };
  },
}));

function contentMessageListener() {
  const listener = mocks.listeners[0];
  assert(listener, 'Content script must register a runtime message listener');
  return listener;
}

describe('near-instant caption discovery, hydration cache, and in-place partial track diffing', () => {
  let bridgeCleanup: (() => void) | null = null;

  beforeEach(() => {
    mocks.listeners.length = 0;
    mocks.currentUrl = 'https://www.youtube.com/watch?v=video-1';
    mocks.currentSettings = { ...DEFAULT_EXTENSION_SETTINGS, sourceLanguage: 'eng', showTranslation: true };
    mocks.sendMessage.mockClear();
    vi.stubGlobal('defineContentScript', (config: unknown) => config);
  });

  afterEach(() => {
    bridgeCleanup?.();
    bridgeCleanup = null;
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
    delete (window as unknown as { ytInitialPlayerResponse?: unknown }).ytInitialPlayerResponse;
  });

  async function mountMainWorldBridge() {
    const beforeListeners = new Set<(event: MessageEvent) => void>();
    const origAdd = window.addEventListener.bind(window);
    const origRemove = window.removeEventListener.bind(window);
    vi.spyOn(window, 'addEventListener').mockImplementation(((type: string, listener: any, options?: any) => {
      if (type === 'message' && typeof listener === 'function') {
        beforeListeners.add(listener);
      }
      return origAdd(type, listener, options);
    }) as typeof window.addEventListener);

    const { default: bridgeScript } = await import('../entrypoints/youtube-player-bridge.content');
    (bridgeScript as { main: () => void }).main();

    vi.mocked(window.addEventListener).mockRestore();
    bridgeCleanup = () => {
      for (const listener of beforeListeners) {
        origRemove('message', listener as EventListener);
      }
    };
  }

  it('prioritizes manual creator captions over ASR captions even when ASR appears first in captionTracks', async () => {
    await mountMainWorldBridge();
    (window as unknown as { ytInitialPlayerResponse?: unknown }).ytInitialPlayerResponse = {
      videoDetails: { videoId: 'video-1' },
      captions: {
        playerCaptionsTracklistRenderer: {
          captionTracks: [
            {
              kind: 'asr',
              languageCode: 'en',
              baseUrl: 'https://www.youtube.com/api/timedtext?v=video-1&lang=en&kind=asr',
              vssId: 'a.en',
            },
            {
              languageCode: 'en',
              baseUrl: 'https://www.youtube.com/api/timedtext?v=video-1&lang=en',
              vssId: '.en',
            },
          ],
        },
      },
    };

    const fetchMock = vi.fn(async (input: RequestInfo | URL) => {
      const url = String(input);
      if (url.includes('kind=asr')) {
        return new Response('WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nasr text\n', { status: 200 });
      }
      return new Response('WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nmanual creator text\n', { status: 200 });
    });
    vi.stubGlobal('fetch', fetchMock);

    const { default: contentScript } = await import('../entrypoints/content');
    let invalidate!: () => void;
    (contentScript as any).main({ onInvalidated: (cb: () => void) => { invalidate = cb; } });

    // Wait for watch-page hydration to finish warming the in-memory caption cache.
    await vi.waitFor(() => {
      expect(fetchMock).toHaveBeenCalledTimes(1);
    });

    // Now background.getPageSnapshot must resolve synchronously from memory without a second fetch!
    let snapshotResponse: any;
    const asyncReturn = contentMessageListener()({ type: 'background.getPageSnapshot' }, {}, (res) => {
      snapshotResponse = res;
    });

    expect(asyncReturn).toBe(false);
    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(snapshotResponse).toMatchObject({
      ok: true,
      prefetchedCaptions: {
        language: 'en',
        webVtt: 'WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nmanual creator text\n',
        isAutoGenerated: false,
      },
    });

    invalidate();
  });

  it('falls back to ASR captions with isAutoGenerated=true when no manual track matches, skips oversized VTT, and replaces cache on video change', async () => {
    await mountMainWorldBridge();
    (window as unknown as { ytInitialPlayerResponse?: unknown }).ytInitialPlayerResponse = {
      videoDetails: { videoId: 'video-1' },
      microformat: { playerMicroformatRenderer: { defaultAudioLanguage: 'en' } },
      captions: {
        playerCaptionsTracklistRenderer: {
          captionTracks: [
            {
              languageCode: 'fr',
              baseUrl: 'https://www.youtube.com/api/timedtext?v=video-1&lang=fr',
              vssId: '.fr',
            },
            {
              kind: 'asr',
              languageCode: 'en',
              baseUrl: 'https://www.youtube.com/api/timedtext?v=video-1&lang=en&kind=asr',
              vssId: 'a.en',
            },
          ],
        },
      },
    };

    const fetchMock = vi.fn(async (input: RequestInfo | URL) => {
      const url = String(input);
      if (url.includes('v=video-2')) {
        // Oversized VTT (> 524288 bytes) must be skipped.
        return new Response(`WEBVTT\n\n00:00:00.000 --> 00:00:02.000\n${'x'.repeat(530000)}\n`, { status: 200 });
      }
      if (url.includes('v=video-3')) {
        return new Response('WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nvideo three asr\n', { status: 200 });
      }
      return new Response('WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nvideo one asr\n', { status: 200 });
    });
    vi.stubGlobal('fetch', fetchMock);

    const { default: contentScript } = await import('../entrypoints/content');
    let invalidate!: () => void;
    (contentScript as any).main({ onInvalidated: (cb: () => void) => { invalidate = cb; } });

    await vi.waitFor(() => {
      expect(fetchMock).toHaveBeenCalledTimes(1);
    });

    let firstSnapshot: any;
    expect(contentMessageListener()({ type: 'background.getPageSnapshot' }, {}, (res) => {
      firstSnapshot = res;
    })).toBe(false);
    expect(firstSnapshot.prefetchedCaptions).toEqual({
      language: 'en',
      webVtt: 'WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nvideo one asr\n',
      isAutoGenerated: true,
    });

    // Navigate to video-2 whose ASR VTT is oversized (> 524288 bytes): old video-1 cache must clear and oversized VTT skipped.
    mocks.currentUrl = 'https://www.youtube.com/watch?v=video-2';
    (window as unknown as { ytInitialPlayerResponse?: unknown }).ytInitialPlayerResponse = {
      videoDetails: { videoId: 'video-2' },
      captions: {
        playerCaptionsTracklistRenderer: {
          captionTracks: [
            {
              kind: 'asr',
              languageCode: 'en',
              baseUrl: 'https://www.youtube.com/api/timedtext?v=video-2&lang=en&kind=asr',
            },
          ],
        },
      },
    };
    window.dispatchEvent(new Event('yt-navigate-finish'));

    const secondSnapshot = await new Promise<any>((resolve) => {
      const pending = contentMessageListener()({ type: 'background.getPageSnapshot' }, {}, resolve);
      if (!pending) resolve(undefined);
    });
    expect(secondSnapshot.prefetchedCaptions).toBeUndefined();

    // Navigate to video-3: cache updates to video-3's ASR captions.
    mocks.currentUrl = 'https://www.youtube.com/watch?v=video-3';
    (window as unknown as { ytInitialPlayerResponse?: unknown }).ytInitialPlayerResponse = {
      videoDetails: { videoId: 'video-3' },
      captions: {
        playerCaptionsTracklistRenderer: {
          captionTracks: [
            {
              kind: 'asr',
              languageCode: 'en',
              baseUrl: 'https://www.youtube.com/api/timedtext?v=video-3&lang=en&kind=asr',
            },
          ],
        },
      },
    };
    window.dispatchEvent(new Event('yt-navigate-finish'));

    const thirdSnapshot = await new Promise<any>((resolve) => {
      contentMessageListener()({ type: 'background.getPageSnapshot' }, {}, resolve);
    });
    expect(thirdSnapshot.prefetchedCaptions).toEqual({
      language: 'en',
      webVtt: 'WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nvideo three asr\n',
      isAutoGenerated: true,
    });

    invalidate();
  });

  it('replaces Speed-0 preview cues with Speed-1 verbatim cues in-place on the live video TextTrack without reloading <track>', async () => {
    vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:content-live-track');
    vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => undefined);

    class FakeDomCue {
      public id = '';
      public constructor(
        public readonly startTime: number,
        public readonly endTime: number,
        public readonly text: string,
      ) {}
    }
    vi.stubGlobal('VTTCue', FakeDomCue);

    const liveCues: FakeDomCue[] = [];
    const fakeTextTrack = Object.assign(new EventTarget(), {
      mode: 'disabled' as TextTrackMode,
      cues: null as any,
      activeCues: null as any,
      addCue: vi.fn((cue: FakeDomCue) => {
        liveCues.push(cue);
        refreshCueLists();
      }),
      removeCue: vi.fn((cue: FakeDomCue) => {
        const idx = liveCues.indexOf(cue);
        if (idx >= 0) liveCues.splice(idx, 1);
        refreshCueLists();
      }),
    });
    const refreshCueLists = () => {
      const list: any = { length: liveCues.length };
      liveCues.forEach((c, idx) => { list[idx] = c; });
      fakeTextTrack.cues = list;
      fakeTextTrack.activeCues = list;
    };

    const origCreateElement = document.createElement.bind(document);
    vi.spyOn(document, 'createElement').mockImplementation(((tagName: string, options?: ElementCreationOptions) => {
      const el = origCreateElement(tagName, options);
      if (tagName.toLowerCase() === 'track') {
        Object.defineProperty(el, 'track', { configurable: true, value: fakeTextTrack });
      }
      return el;
    }) as typeof document.createElement);

    const video = document.createElement('video');
    video.getBoundingClientRect = () => ({
      left: 100, right: 700, top: 100, bottom: 400, width: 600, height: 300, x: 100, y: 100, toJSON: () => ({}),
    });
    document.body.append(video);

    const { default: contentScript } = await import('../entrypoints/content');
    let invalidate!: () => void;
    (contentScript as any).main({ onInvalidated: (cb: () => void) => { invalidate = cb; } });
    await Promise.resolve();
    await Promise.resolve();

    const publish = (subtitleState: unknown) =>
      contentMessageListener()({ type: 'background.subtitleStateChanged', subtitleState }, {}, () => {});

    publish({
      type: 'loading',
      status: 'running',
      youtubeVideoId: 'video-1',
      jobId: 'job-live',
      message: 'Generating',
      stage: 'acquiring-audio',
      progressPercent: 10,
      partialTrack: {
        jobId: 'job-live',
        youtubeVideoId: 'video-1',
        sourceLanguage: 'eng',
        targetLanguage: 'fra',
        revision: 1,
        readyThroughMs: 0,
        cues: [
          { cueId: 'preview-cue-0', index: 0, startMs: 0, endMs: 2500, sourceText: 'rough auto preview' },
        ],
      },
    });

    const trackEl = video.querySelector('track')!;
    assert(trackEl, 'Video must have an attached <track>');
    const initialCue = new FakeDomCue(0, 2.5, 'rough auto preview');
    initialCue.id = 'preview-cue-0';
    liveCues.push(initialCue);
    refreshCueLists();

    // Publish Speed-1 verbatim replacement of preview-cue-0 -> cue-0001.
    publish({
      type: 'loading',
      status: 'running',
      youtubeVideoId: 'video-1',
      jobId: 'job-live',
      message: 'Subtitles ready through 0:02. Preparing the rest...',
      stage: 'translating',
      progressPercent: 45,
      partialTrack: {
        jobId: 'job-live',
        youtubeVideoId: 'video-1',
        sourceLanguage: 'eng',
        targetLanguage: 'fra',
        revision: 2,
        readyThroughMs: 2500,
        cues: [
          {
            cueId: 'cue-0001',
            index: 0,
            startMs: 100,
            endMs: 2450,
            sourceText: 'Verbatim spoken line.',
            translatedText: 'Ligne parlée exacte.',
          },
        ],
      },
    });

    // The exact same <track> element stays mounted; preview-cue-0 was removed and cue-0001 added in-place!
    expect(video.querySelectorAll('track')).toHaveLength(1);
    expect(video.querySelector('track')).toBe(trackEl);
    expect(fakeTextTrack.removeCue).toHaveBeenCalledTimes(1);
    expect(fakeTextTrack.addCue).toHaveBeenCalledTimes(1);
    expect(liveCues.map((c) => c.id)).toEqual(['cue-0001']);
    expect(document.getElementById('tse-overlay-host')?.shadowRoot?.textContent).toContain('Verbatim spoken line.');
    expect(document.getElementById('tse-overlay-host')?.shadowRoot?.textContent).toContain('Ligne parlée exacte.');

    invalidate();
  });
});
