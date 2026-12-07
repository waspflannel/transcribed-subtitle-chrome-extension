import { describe, expect, it } from 'vitest';
import type { TrackResponse } from '../utils/contracts';
import {
  clearCachedTracks,
  deleteCachedTrack,
  getCachedTrack,
  putCachedTrack,
  type CachedTrackRecord,
} from '../utils/track-cache';

function makeTrack(videoId: string, overrides: Partial<TrackResponse> = {}): TrackResponse {
  return {
    trackId: `track-${videoId}`,
    jobId: `job-${videoId}`,
    youtubeVideoId: videoId,
    sourceLanguage: 'fra',
    targetLanguage: 'eng',
    generatedAt: '2026-12-07T00:00:00Z',
    expiresAt: '2027-01-07T00:00:00Z',
    webVtt: "WEBVTT\n\n00:00:00.000 --> 00:00:01.000\nBonjour\n",
    cues: [{
      cueId: 'cue-0001',
      index: 0,
      startMs: 0,
      endMs: 1000,
      sourceText: 'Bonjour',
      translatedText: 'Hello',
      tokens: [{ index: 0, text: 'Bonjour', normalizedText: 'bonjour' }],
    }],
    ...overrides,
  };
}

function createFakeIndexedDb(): IDBFactory {
  const rows = new Map<string, CachedTrackRecord>();

  const makeRequest = <T>(executor: () => T): IDBRequest<T> => {
    const req = {
      result: undefined as unknown as T,
      error: null as DOMException | null,
      onsuccess: null as null | ((ev: Event) => void),
      onerror: null as null | ((ev: Event) => void),
    };
    queueMicrotask(() => {
      try {
        req.result = executor();
        req.onsuccess?.(new Event('success'));
      } catch (err) {
        req.error = err as DOMException;
        req.onerror?.(new Event('error'));
      }
    });
    return req as unknown as IDBRequest<T>;
  };

  const store = {
    get: (key: string) => makeRequest(() => rows.get(key)),
    put: (value: CachedTrackRecord) => makeRequest(() => {
      rows.set(value.youtubeVideoId, value);
      return value.youtubeVideoId;
    }),
    getAll: () => makeRequest(() => Array.from(rows.values())),
    delete: (key: string) => makeRequest(() => {
      rows.delete(key);
      return undefined;
    }),
    clear: () => makeRequest(() => {
      rows.clear();
      return undefined;
    }),
    createIndex: () => ({}),
  };

  const db = {
    objectStoreNames: { contains: () => true },
    createObjectStore: () => store,
    transaction: () => ({ objectStore: () => store }),
    close: () => {},
  } as unknown as IDBDatabase;

  return {
    open: () => {
      const req = {
        result: db,
        error: null,
        onupgradeneeded: null as null | ((ev: IDBVersionChangeEvent) => void),
        onsuccess: null as null | ((ev: Event) => void),
        onerror: null as null | ((ev: Event) => void),
      };
      queueMicrotask(() => {
        req.onupgradeneeded?.(new Event('upgradeneeded') as IDBVersionChangeEvent);
        req.onsuccess?.(new Event('success'));
      });
      return req as unknown as IDBOpenDBRequest;
    },
  } as unknown as IDBFactory;
}

describe('track-cache (IndexedDB LRU)', () => {
  it('gracefully no-ops when indexedDB is unavailable', async () => {
    const track = makeTrack('dQw4w9WgXcQ');
    await expect(putCachedTrack(track, { indexedDb: null })).resolves.toBeUndefined();
    await expect(getCachedTrack('dQw4w9WgXcQ', { indexedDb: null })).resolves.toBeNull();
    await expect(deleteCachedTrack('dQw4w9WgXcQ', track.trackId, { indexedDb: null })).resolves.toBeUndefined();
    await expect(clearCachedTracks({ indexedDb: null })).resolves.toBeUndefined();
  });

  it('stores, prunes expired entries, and evicts oldest accessed entries past capacity', async () => {
    const fakeDb = createFakeIndexedDb();
    let clock = 1000;
    const now = () => clock;

    await putCachedTrack(makeTrack('video000001'), { indexedDb: fakeDb, maxEntries: 2, now });
    clock = 2000;
    await putCachedTrack(makeTrack('video000002'), { indexedDb: fakeDb, maxEntries: 2, now });

    // Touch video000001 so video000002 becomes the least recently used entry.
    clock = 3000;
    const touched = await getCachedTrack('video000001', { indexedDb: fakeDb, now });
    expect(touched?.youtubeVideoId).toBe('video000001');

    clock = 4000;
    await putCachedTrack(makeTrack('video000003'), { indexedDb: fakeDb, maxEntries: 2, now });

    await expect(getCachedTrack('video000001', { indexedDb: fakeDb, now })).resolves.not.toBeNull();
    await expect(getCachedTrack('video000002', { indexedDb: fakeDb, now })).resolves.toBeNull();
    await expect(getCachedTrack('video000003', { indexedDb: fakeDb, now })).resolves.not.toBeNull();

    // Expired entries are not returned.
    const expiredTrack = makeTrack('video000004', { expiresAt: '2026-12-01T00:00:00Z' });
    clock = Date.parse('2026-12-08T00:00:00Z');
    await putCachedTrack(expiredTrack, { indexedDb: fakeDb, maxEntries: 10, now });
    await expect(getCachedTrack('video000004', { indexedDb: fakeDb, now })).resolves.toBeNull();

    await deleteCachedTrack('video000001', 'wrong-id', { indexedDb: fakeDb });
    await expect(getCachedTrack('video000001', { indexedDb: fakeDb, now })).resolves.not.toBeNull();
    await deleteCachedTrack('video000001', 'track-video000001', { indexedDb: fakeDb });
    await expect(getCachedTrack('video000001', { indexedDb: fakeDb, now })).resolves.toBeNull();

    await clearCachedTracks({ indexedDb: fakeDb });
    await expect(getCachedTrack('video000003', { indexedDb: fakeDb, now })).resolves.toBeNull();
  });
});
