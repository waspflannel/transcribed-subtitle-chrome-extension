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

  const db = {
    objectStoreNames: { contains: () => true },
    createObjectStore: () => ({ createIndex: () => ({}) }),
    transaction: () => {
      let pending = 0;
      let txSettled = false;
      const tx = {
        oncomplete: null as null | ((ev: Event) => void),
        onerror: null as null | ((ev: Event) => void),
        onabort: null as null | ((ev: Event) => void),
        error: null as DOMException | null,
      };
      const maybeComplete = (): void => {
        if (!txSettled && pending === 0) {
          queueMicrotask(() => {
            if (!txSettled && pending === 0) {
              txSettled = true;
              tx.oncomplete?.(new Event('complete'));
            }
          });
        }
      };

      const makeRequest = <T>(executor: () => T): IDBRequest<T> => {
        pending += 1;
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
          } finally {
            pending -= 1;
            maybeComplete();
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
        count: () => makeRequest(() => rows.size),
        delete: (key: string) => makeRequest(() => {
          rows.delete(key);
          return undefined;
        }),
        clear: () => makeRequest(() => {
          rows.clear();
          return undefined;
        }),
        index: () => ({
          openCursor: () => {
            const ordered = Array.from(rows.values()).sort((a, b) => a.lastAccessedAt - b.lastAccessedAt);
            let idx = 0;
            const req = {
              result: null as unknown as IDBCursorWithValue | null,
              error: null as DOMException | null,
              onsuccess: null as null | ((ev: Event) => void),
              onerror: null as null | ((ev: Event) => void),
            };
            const advance = (): void => {
              pending += 1;
              queueMicrotask(() => {
                try {
                  if (idx >= ordered.length) {
                    req.result = null;
                    req.onsuccess?.(new Event('success'));
                    return;
                  }
                  const record = ordered[idx];
                  idx += 1;
                  if (!record) {
                    req.result = null;
                    req.onsuccess?.(new Event('success'));
                    return;
                  }
                  req.result = {
                    value: record,
                    delete: () => makeRequest(() => {
                      rows.delete(record.youtubeVideoId);
                      return undefined;
                    }),
                    continue: () => {
                      advance();
                    },
                  } as unknown as IDBCursorWithValue;
                  req.onsuccess?.(new Event('success'));
                } finally {
                  pending -= 1;
                  maybeComplete();
                }
              });
            };
            advance();
            return req as unknown as IDBRequest<IDBCursorWithValue | null>;
          },
        }),
        createIndex: () => ({}),
      };

      return {
        ...tx,
        set oncomplete(cb: ((ev: Event) => void) | null) {
          tx.oncomplete = cb;
          maybeComplete();
        },
        get oncomplete() {
          return tx.oncomplete;
        },
        set onerror(cb: ((ev: Event) => void) | null) {
          tx.onerror = cb;
        },
        get onerror() {
          return tx.onerror;
        },
        set onabort(cb: ((ev: Event) => void) | null) {
          tx.onabort = cb;
        },
        get onabort() {
          return tx.onabort;
        },
        objectStore: () => store,
      } as unknown as IDBTransaction;
    },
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

    // Deleting by jobId also works.
    await putCachedTrack(makeTrack('video000005'), { indexedDb: fakeDb, maxEntries: 10, now });
    await deleteCachedTrack('video000005', undefined, { indexedDb: fakeDb }, 'job-video000005');
    await expect(getCachedTrack('video000005', { indexedDb: fakeDb, now })).resolves.toBeNull();

    await clearCachedTracks({ indexedDb: fakeDb });
    await expect(getCachedTrack('video000003', { indexedDb: fakeDb, now })).resolves.toBeNull();
  });
});
