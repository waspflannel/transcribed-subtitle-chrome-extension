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
  if (track.expiresAt === null || track.expiresAt === undefined) {
    return false;
  }
  if (typeof track.expiresAt !== 'string' || track.expiresAt === '') {
    return true;
  }

  const expiresAt = Date.parse(track.expiresAt);
  return !Number.isFinite(expiresAt) || expiresAt <= nowMs;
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

function awaitTransaction(tx: IDBTransaction): Promise<void> {
  return new Promise((resolve, reject) => {
    tx.oncomplete = () => resolve();
    tx.onerror = () => reject(tx.error ?? new Error('IndexedDB transaction failed'));
    tx.onabort = () => reject(tx.error ?? new Error('IndexedDB transaction aborted'));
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
    const txDone = awaitTransaction(tx);
    const store = tx.objectStore(STORE_NAME);
    const record = await runRequest<CachedTrackRecord | undefined>(store.get(youtubeVideoId));

    if (!record?.track) {
      await txDone;
      return null;
    }

    if (isTrackExpired(record.track, nowMs)) {
      await runRequest(store.delete(youtubeVideoId));
      await txDone;
      return null;
    }

    await runRequest(store.put({
      ...record,
      lastAccessedAt: nowMs,
    }));
    await txDone;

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
    const txDone = awaitTransaction(tx);
    const store = tx.objectStore(STORE_NAME);

    await runRequest(store.put({
      youtubeVideoId: track.youtubeVideoId,
      track,
      lastAccessedAt: nowMs,
    } satisfies CachedTrackRecord));

    const totalCount = await runRequest<number>(store.count());
    if (totalCount > maxEntries) {
      const overflow = totalCount - maxEntries;
      await evictOldestViaIndex(store, overflow, track.youtubeVideoId, nowMs);
    }

    await txDone;
  } catch {
    // Cache writes are best-effort and must never fail track display.
  } finally {
    db?.close();
  }
}

function evictOldestViaIndex(
  store: IDBObjectStore,
  targetEvictions: number,
  protectedVideoId: string,
  nowMs: number,
): Promise<void> {
  return new Promise((resolve, reject) => {
    const index = store.index(LAST_ACCESSED_INDEX);
    const request = index.openCursor(null, 'next');
    let evicted = 0;

    request.onsuccess = () => {
      const cursor = request.result;
      if (!cursor) {
        resolve();
        return;
      }

      const entry = cursor.value as CachedTrackRecord | undefined;
      const expired = !entry?.track || isTrackExpired(entry.track, nowMs);
      const shouldEvict = expired || (evicted < targetEvictions && entry?.youtubeVideoId !== protectedVideoId);

      if (shouldEvict) {
        const delReq = cursor.delete();
        delReq.onerror = () => reject(delReq.error ?? new Error('IndexedDB cursor delete failed'));
        delReq.onsuccess = () => {
          evicted += 1;
          if (evicted >= targetEvictions) {
            resolve();
            return;
          }
          cursor.continue();
        };
        return;
      }

      if (evicted >= targetEvictions) {
        resolve();
        return;
      }
      cursor.continue();
    };
    request.onerror = () => reject(request.error ?? new Error('IndexedDB cursor failed'));
  });
}

export async function deleteCachedTrack(
  youtubeVideoId: string,
  expectedTrackId?: string,
  options?: TrackCacheOptions,
  expectedJobId?: string,
): Promise<void> {
  const factory = resolveIndexedDb(options);
  if (!factory) {
    return;
  }

  let db: IDBDatabase | null = null;

  try {
    db = await openTrackCacheDb(factory);
    const tx = db.transaction(STORE_NAME, 'readwrite');
    const txDone = awaitTransaction(tx);
    const store = tx.objectStore(STORE_NAME);

    if (expectedTrackId !== undefined || expectedJobId !== undefined) {
      const existing = await runRequest<CachedTrackRecord | undefined>(store.get(youtubeVideoId));
      const matchesTrack = expectedTrackId !== undefined && existing?.track.trackId === expectedTrackId;
      const matchesJob = expectedJobId !== undefined && existing?.track.jobId === expectedJobId;
      if (!existing || (!matchesTrack && !matchesJob)) {
        await txDone;
        return;
      }
    }

    await runRequest(store.delete(youtubeVideoId));
    await txDone;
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
    const txDone = awaitTransaction(tx);
    await runRequest(tx.objectStore(STORE_NAME).clear());
    await txDone;
  } catch {
    // Ignore cache clear errors.
  } finally {
    db?.close();
  }
}
