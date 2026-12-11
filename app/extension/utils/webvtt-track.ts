import type { SubtitleCue } from './contracts';
import { languageTag } from './languages';
import type { WebVttTrackLogger } from './webvtt-track-logger';

/**
 * Minimum cue shape the video binding needs. Both finished track cues and
 * partial cues from a still-running job satisfy it.
 */
export interface WebVttBindableCue {
  cueId: string;
  startMs: number;
  endMs: number;
  sourceText: string;
}

/**
 * Minimum track shape the video binding needs. TrackResponse satisfies it;
 * partial tracks are composed locally from partial-track responses.
 */
export interface WebVttBindableTrack<TCue extends WebVttBindableCue = SubtitleCue> {
  youtubeVideoId: string;
  sourceLanguage: string;
  detectedSourceLanguage?: string;
  cues: readonly TCue[];
}

export interface WebVttCueChange<TCue extends WebVttBindableCue = SubtitleCue> {
  activeCue: TCue | null;
}

export interface WebVttVideoTrackOptions<TCue extends WebVttBindableCue> {
  video: HTMLVideoElement;
  track: WebVttBindableTrack<TCue>;
  onCueChange: (change: WebVttCueChange<TCue>) => void;
  onTrackLoaded?: () => void;
  onTrackLoadError?: () => void;
  logger?: Pick<WebVttTrackLogger, 'trackLoaded' | 'trackLoadError'>;
  timingOffsetSeconds?: number;
}

export type WebVttTrackBinding<TCue extends WebVttBindableCue = SubtitleCue> = (() => void) & {
  appendCues?: (nextTrack: WebVttBindableTrack<TCue>) => boolean;
};

export function bindWebVttTrackToVideo<TCue extends WebVttBindableCue>(
  options: WebVttVideoTrackOptions<TCue>,
): WebVttTrackBinding<TCue> {
  const { video, onCueChange, logger } = options;
  const timingOffsetSeconds = options.timingOffsetSeconds ?? 0;
  let track = offsetTrackTiming(options.track, timingOffsetSeconds);
  const trackElement = video.ownerDocument.createElement('track');
  // Always build from cues: backend WebVTT carries raw lyric text that can break parsing.
  const objectUrl = URL.createObjectURL(new Blob([buildWebVttFromCues(track.cues)], { type: 'text/vtt' }));
  let disposed = false;

  trackElement.kind = 'subtitles';
  trackElement.label = 'AI subtitles';
  trackElement.srclang = languageTag(track.detectedSourceLanguage ?? track.sourceLanguage);
  trackElement.src = objectUrl;

  const textTrack = trackElement.track;
  const managedCues = new Map<string, { cue: WebVttBindableCue; vttCue: VTTCue }>();

  const emitCueChange = (): void => {
    if (disposed) {
      return;
    }

    const activeTextCue = findActiveTextCue(textTrack);

    onCueChange({
      activeCue: activeTextCue ? findTrackCue(track, activeTextCue) : null,
    });
  };

  const handleLoad = (): void => {
    logger?.trackLoaded({ video, textTrack, track });
    options.onTrackLoaded?.();
    emitCueChange();
  };

  const handleError = (): void => {
    logger?.trackLoadError(track);
    options.onTrackLoadError?.();
  };

  textTrack.mode = 'hidden';
  textTrack.addEventListener('cuechange', emitCueChange);
  trackElement.addEventListener('load', handleLoad);
  trackElement.addEventListener('error', handleError);
  video.append(trackElement);
  emitCueChange();

  const findLiveTextCue = (cueId: string): TextTrackCue | undefined => {
    const managed = managedCues.get(cueId);
    if (managed) {
      return managed.vttCue;
    }
    const cueList = textTrack.cues;
    if (!cueList) {
      return undefined;
    }
    for (let index = 0; index < cueList.length; index += 1) {
      const candidate = cueList[index];
      if (candidate && candidate.id === cueId) {
        return candidate;
      }
    }
    return undefined;
  };

  const cleanup: WebVttTrackBinding<TCue> = () => {
    disposed = true;
    managedCues.clear();
    textTrack.removeEventListener('cuechange', emitCueChange);
    trackElement.removeEventListener('load', handleLoad);
    trackElement.removeEventListener('error', handleError);
    trackElement.remove();
    URL.revokeObjectURL(objectUrl);
  };

  cleanup.appendCues = (nextTrack: WebVttBindableTrack<TCue>): boolean => {
    if (
      disposed
      || typeof VTTCue !== 'function'
      || typeof textTrack.addCue !== 'function'
      || typeof textTrack.removeCue !== 'function'
    ) {
      return false;
    }
    if (track.cues.length > 0 && (!textTrack.cues || textTrack.cues.length === 0)) {
      return false;
    }

    const shifted = offsetTrackTiming(nextTrack, timingOffsetSeconds);
    const prevById = new Map<string, WebVttBindableCue>();
    for (const cue of track.cues) {
      prevById.set(cue.cueId, cue);
    }
    const nextById = new Map<string, WebVttBindableCue>();
    for (const cue of shifted.cues) {
      if (nextById.has(cue.cueId)) {
        return false;
      }
      nextById.set(cue.cueId, cue);
    }

    const removals: Array<{ cueId: string; textCue: TextTrackCue }> = [];
    for (const [cueId, prevCue] of prevById) {
      const nextCue = nextById.get(cueId);
      const changed = !nextCue
        || prevCue.startMs !== nextCue.startMs
        || prevCue.endMs !== nextCue.endMs
        || prevCue.sourceText !== nextCue.sourceText;
      if (changed) {
        const textCue = findLiveTextCue(cueId);
        if (!textCue) {
          return false;
        }
        removals.push({ cueId, textCue });
      }
    }

    for (const { cueId, textCue } of removals) {
      textTrack.removeCue(textCue);
      managedCues.delete(cueId);
    }

    for (const cue of shifted.cues) {
      const prevCue = prevById.get(cue.cueId);
      const addedOrChanged = !prevCue
        || prevCue.startMs !== cue.startMs
        || prevCue.endMs !== cue.endMs
        || prevCue.sourceText !== cue.sourceText;
      if (addedOrChanged) {
        const vttCue = new VTTCue(cue.startMs / 1000, cue.endMs / 1000, webVttCueText(cue.sourceText));
        vttCue.id = cue.cueId;
        textTrack.addCue(vttCue);
        managedCues.set(cue.cueId, { cue, vttCue });
      }
    }

    track = shifted;
    emitCueChange();
    return true;
  };

  return cleanup;
}

export function offsetTrackTiming<TTrack extends WebVttBindableTrack<WebVttBindableCue>>(
  track: TTrack,
  offsetSeconds: number,
): TTrack {
  if (!Number.isFinite(offsetSeconds) || offsetSeconds === 0) {
    return track;
  }

  const offsetMs = Math.round(offsetSeconds * 1000);
  const shifted: WebVttBindableCue[] = [];
  let previousEnd = Number.NEGATIVE_INFINITY;

  for (const cue of track.cues) {
    let startMs = cue.startMs + offsetMs;
    let endMs = cue.endMs + offsetMs;

    if (endMs <= 0) {
      continue; // entirely before the timeline start: drop
    }

    if (startMs < 0) {
      startMs = 0; // partially visible: clamp the leading edge
    }

    if (startMs < previousEnd) {
      startMs = previousEnd; // repair overlaps introduced by clamping/rounding
    }

    if (endMs <= startMs) {
      endMs = startMs + 1;
    }

    shifted.push({ ...cue, startMs, endMs });
    previousEnd = endMs;
  }

  return {
    ...track,
    cues: shifted as unknown as TTrack['cues'],
    webVtt: buildWebVttFromCues(shifted),
  };
}

export function buildWebVttFromCues(cues: readonly WebVttBindableCue[]): string {
  const blocks = ['WEBVTT'];

  for (const cue of cues) {
    blocks.push(`${cue.cueId}\n${formatTimestamp(cue.startMs)} --> ${formatTimestamp(cue.endMs)}\n${webVttCueText(cue.sourceText)}`);
  }

  return `${blocks.join('\n\n')}\n`;
}

/**
 * One-line cue payload that cannot end the cue or change parsing: a lyric
 * with "-->", "<" or "&" would otherwise drop or empty the cue. Cues are
 * matched by id, so the text only has to stay non-empty.
 */
function webVttCueText(text: string): string {
  const safe = text.replace(/\s+/g, ' ').trim()
    .replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;');

  return safe === '' ? '...' : safe;
}

function formatTimestamp(milliseconds: number): string {
  const hours = Math.floor(milliseconds / 3_600_000);
  const minutes = Math.floor((milliseconds % 3_600_000) / 60_000);
  const seconds = Math.floor((milliseconds % 60_000) / 1000);
  const ms = milliseconds % 1000;

  return `${pad(hours)}:${pad(minutes)}:${pad(seconds)}.${String(ms).padStart(3, '0')}`;
}

function pad(value: number): string {
  return String(value).padStart(2, '0');
}

function findActiveTextCue(textTrack: TextTrack): VTTCue | null {
  let cue: TextTrackCue | null = null;
  const active = textTrack.activeCues;
  for (let index = 0; active && index < active.length; index += 1) {
    const candidate = active[index];
    if (candidate && 'text' in candidate && String(candidate.text).trim() !== ''
      && (!cue || candidate.startTime >= cue.startTime)) cue = candidate;
  }

  if (!cue || !('text' in cue)) {
    return null;
  }

  const text = String((cue as VTTCue).text ?? '').trim();

  return text === '' ? null : (cue as VTTCue);
}

function findTrackCue<TCue extends WebVttBindableCue>(
  track: WebVttBindableTrack<TCue>,
  textCue: VTTCue,
): TCue | null {
  const id = typeof textCue.id === 'string' ? textCue.id : '';

  if (id !== '') {
    return track.cues.find((cue) => cue.cueId === id) ?? null;
  }

  return null;
}
