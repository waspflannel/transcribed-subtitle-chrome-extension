import type { TrackResponse } from './contracts';

const DB_NAME = 'transcribed-subtitles-track-cache';
const DB_VERSION = 1;
const STORE_NAME = 'tracks';
const LAST_ACCESSED_INDEX = 'lastAccessedAt';

export const DEFAULT_MAX_CACHED_TRACKS = 200;

export interface CachedTrackRecord {
  youtubeVideoId: string;
  track: TrackResponse;
  lastAccessedAt: number;
}

export interface TrackCacheOptions {
  indexedDb?: IDBFactory | null;
  maxEntries?: number;
  now?: () => number;
}

function resolveIndexedDb(options?: TrackCacheOptions): IDBFactory | null {
  if (options && 'indexedDb' in options) {
    return options.indexedDb ?? null;
  }

  if (typeof indexedDB === 'undefined') {
    return null;
  }

  return indexedDB;
}

function isTrackExpired(track: TrackResponse, nowMs: number): boolean {
  if (typeof track.expiresAt !== 'string' || track.expiresAt === '') {
    return false;
  }

  const expiresAt = Date.parse(track.expiresAt);
  return Number.isFinite(expiresAt) && expiresAt <= nowMs;
}

function openTrackCacheDb(factory: IDBFactory): Promise<IDBDatabase> {
  return new Promise((resolve, reject) => {
    const request = factory.open(DB_NAME, DB_VERSION);
    request.onupgradeneeded = () => {
      const db = request.result;
      if (!db.objectStoreNames.contains(STORE_NAME)) {
        const store = db.createObjectStore(STORE_NAME, { keyPath: 'youtubeVideoId' });
        store.createIndex(LAST_ACCESSED_INDEX, LAST_ACCESSED_INDEX, { unique: false });
      }
    };
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error ?? new Error('IndexedDB open failed'));
  });
}

function runRequest<T>(request: IDBRequest<T>): Promise<T> {
  return new Promise((resolve, reject) => {
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error ?? new Error('IndexedDB request failed'));
  });
}

export async function getCachedTrack(
  youtubeVideoId: string,
  options?: TrackCacheOptions,
): Promise<TrackResponse | null> {
  const factory = resolveIndexedDb(options);
  if (!factory) {
    return null;
  }

  const nowMs = (options?.now ?? Date.now)();
  let db: IDBDatabase | null = null;

  try {
    db = await openTrackCacheDb(factory);
    const tx = db.transaction(STORE_NAME, 'readwrite');
    const store = tx.objectStore(STORE_NAME);
    const record = await runRequest<CachedTrackRecord | undefined>(store.get(youtubeVideoId));

    if (!record?.track) {
      return null;
    }

    if (isTrackExpired(record.track, nowMs)) {
      await runRequest(store.delete(youtubeVideoId));
      return null;
    }

    await runRequest(store.put({
      ...record,
      lastAccessedAt: nowMs,
    }));

    return record.track;
  } catch {
    return null;
  } finally {
    db?.close();
  }
}

export async function putCachedTrack(
  track: TrackResponse,
  options?: TrackCacheOptions,
): Promise<void> {
  const factory = resolveIndexedDb(options);
  if (!factory) {
    return;
  }

  const nowMs = (options?.now ?? Date.now)();
  const maxEntries = Math.max(1, options?.maxEntries ?? DEFAULT_MAX_CACHED_TRACKS);
  let db: IDBDatabase | null = null;

  try {
    db = await openTrackCacheDb(factory);
    const tx = db.transaction(STORE_NAME, 'readwrite');
    const store = tx.objectStore(STORE_NAME);

    await runRequest(store.put({
      youtubeVideoId: track.youtubeVideoId,
      track,
      lastAccessedAt: nowMs,
    } satisfies CachedTrackRecord));

    const allRecords = await runRequest<CachedTrackRecord[]>(store.getAll());
    const expiredIds: string[] = [];
    const liveRecords: CachedTrackRecord[] = [];

    for (const entry of allRecords) {
      if (!entry?.track || isTrackExpired(entry.track, nowMs)) {
        expiredIds.push(entry.youtubeVideoId);
      } else {
        liveRecords.push(entry);
      }
    }

    for (const videoId of expiredIds) {
      await runRequest(store.delete(videoId));
    }

    if (liveRecords.length > maxEntries) {
      liveRecords.sort((a, b) => a.lastAccessedAt - b.lastAccessedAt);
      const evictCount = liveRecords.length - maxEntries;
      for (const stale of liveRecords.slice(0, evictCount)) {
        await runRequest(store.delete(stale.youtubeVideoId));
      }
    }
  } catch {
    // Cache writes are best-effort and must never fail track display.
  } finally {
    db?.close();
  }
}

export async function deleteCachedTrack(
  youtubeVideoId: string,
  expectedTrackId?: string,
  options?: TrackCacheOptions,
): Promise<void> {
  const factory = resolveIndexedDb(options);
  if (!factory) {
    return;
  }

  let db: IDBDatabase | null = null;

  try {
    db = await openTrackCacheDb(factory);
    const tx = db.transaction(STORE_NAME, 'readwrite');
    const store = tx.objectStore(STORE_NAME);

    if (expectedTrackId !== undefined) {
      const existing = await runRequest<CachedTrackRecord | undefined>(store.get(youtubeVideoId));
      if (!existing || existing.track.trackId !== expectedTrackId) {
        return;
      }
    }

    await runRequest(store.delete(youtubeVideoId));
  } catch {
    // Ignore cache delete errors.
  } finally {
    db?.close();
  }
}

export async function clearCachedTracks(options?: TrackCacheOptions): Promise<void> {
  const factory = resolveIndexedDb(options);
  if (!factory) {
    return;
  }

  let db: IDBDatabase | null = null;

  try {
    db = await openTrackCacheDb(factory);
    const tx = db.transaction(STORE_NAME, 'readwrite');
    await runRequest(tx.objectStore(STORE_NAME).clear());
  } catch {
    // Ignore cache clear errors.
  } finally {
    db?.close();
  }
}
