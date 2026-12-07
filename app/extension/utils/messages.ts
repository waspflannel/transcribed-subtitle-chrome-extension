import type { ExtensionSettings } from './settings-model';
import type { YoutubePageInfo } from './youtube';
import type { ClaudeAccount, CodexAccount, InstanceSettings, UpdateInstanceSettings, LyricsCorrectionStatus, PartialSubtitleCue, SubtitleJobHistoryItem, TrackResponse } from './contracts';

export interface PageSnapshot {
  videoDurationSeconds?: number;
}

/**
 * Cues already available for a still-running job, composed from the
 * partial-track response plus the job's effective source language. The
 * content script binds these to the video so subtitles render while the
 * pipeline is still translating and romanizing.
 */
export interface PartialSubtitleTrack {
  readyThroughMs?: number;
  jobId: string;
  youtubeVideoId: string;
  sourceLanguage: string;
  targetLanguage?: string;
  revision: number;
  cues: PartialSubtitleCue[];
}

export type SubtitleState =
  | {
      type: 'no-track';
    }
  | {
      type: 'loading';
      status?: 'queued' | 'running';
      jobId?: string;
      youtubeVideoId: string;
      youtubeUrl?: string;
      message: string;
      stage: SubtitleJobHistoryItem['stage'];
      progressPercent: number;
      startedAt?: string;
      lastUpdatedAt?: string;
      partialTrack?: PartialSubtitleTrack;
    }
  | {
      type: 'ready';
      track: TrackResponse;
    }
  | {
      type: 'error';
      jobId?: string;
      youtubeVideoId?: string;
      message: string;
    };

export const DEFAULT_SUBTITLE_STATE: SubtitleState = { type: 'no-track' };

/** How long a delete can be undone before the background sends it to the backend. */
export const UNDO_DELETE_MS = 6000;

/** A job waiting out its undo window. `tabId` + `trackId` mark a track still shown in that tab. */
export interface PendingJobDelete {
  jobId: string;
  youtubeVideoId: string;
  trackId?: string;
  tabId?: number;
}

export interface PanelState {
  installId: string;
  settings: ExtensionSettings;
  activeTabId?: number;
  pageStatus?: YoutubePageInfo;
  pageTitle?: string;
  pageVideoDurationSeconds?: number;
  backendUrl: string;
  instanceSettings?: InstanceSettings;
  instanceSettingsError?: string;
  codexAccount?: CodexAccount;
  codexAccountError?: string;
  claudeAccount?: ClaudeAccount;
  claudeAccountError?: string;
  subtitleState: SubtitleState;
  jobHistory: SubtitleJobHistoryItem[];
  jobHistoryError?: string;
  /** Page titles the panel has seen, by YouTube video ID, so History can show titles. */
  videoTitles?: Record<string, string>;
  lyricsCorrection?: LyricsCorrectionStatus | null;
  lyricsCorrectionSyncError?: string;
}

export type BackgroundRequest =
  | { type: 'panel.getCodexAccount' | 'panel.loginCodex' | 'panel.disconnectCodex' }
  | { type: 'panel.getClaudeAccount' | 'panel.loginClaude' | 'panel.disconnectClaude' }
  | { type: 'panel.submitClaudeCode'; code: string }
  | { type: 'panel.listGenerations'; youtubeVideoId: string; windowId?: number }
  | { type: 'panel.selectGeneration' | 'panel.deleteGeneration'; jobId: string; currentJobId: string; trackId: string; youtubeVideoId: string; tabId: number; windowId?: number }
  | { type: 'panel.deleteJobs'; jobs: PendingJobDelete[]; windowId?: number }
  | { type: 'panel.undoDeleteJobs'; jobIds: string[]; windowId?: number }
  | { type: 'panel.flushDeletes'; windowId?: number }
  | {
      type: 'content.getState';
      revalidateSavedGeneration?: boolean;
    }
  | {
      type: 'panel.getState';
      syncBackend?: boolean;
      syncLyricsCorrection?: boolean;
      windowId?: number;
    }
  | {
      type: 'panel.updateSettings';
      patch: Partial<ExtensionSettings>;
      windowId?: number;
    }
  | {
      type: 'content.updateSettings';
      patch: Partial<ExtensionSettings>;
    }
  | {
      type: 'panel.generateSubtitles';
      youtubeVideoId: string;
      tabId: number;
      windowId?: number;
    }
  | {
      type: 'panel.cancelSubtitleJob';
      jobId: string;
      youtubeVideoId: string;
      tabId?: number;
      windowId?: number;
    }
  | {
      type: 'panel.submitLyricsCorrection';
      jobId: string;
      trackId: string;
      youtubeVideoId: string;
      lyrics: string;
      aiProvider?: SubtitleJobHistoryItem['aiProvider'];
      aiModel?: string;
      aiFastMode?: boolean;
      windowId?: number;
    }
  | {
      type: 'panel.cancelLyricsCorrection';
      jobId: string;
      trackId: string;
      attemptId: string;
      youtubeVideoId: string;
      windowId?: number;
    }
  | {
      type: 'panel.quickFixToken';
      jobId: string;
      trackId: string;
      youtubeVideoId: string;
      cueId: string;
      tokenIndex: number;
      text: string;
      windowId?: number;
    }
  | { type: 'panel.saveInstanceSettings'; patch: UpdateInstanceSettings; windowId?: number }
  | {
      type: 'content.enrichLearningToken';
      youtubeVideoId: string;
      trackId: string;
      cueId: string;
      tokenIndex: number;
    }
  | {
      type: 'panel.clearLocalState';
      windowId?: number;
    }
  | { type: 'content.activeCueChanged'; cueId: string | null; youtubeVideoId: string; trackId: string | null }
  | { type: 'panel.getActiveCue'; tabId: number; youtubeVideoId: string; trackId: string; windowId?: number }
  | { type: 'panel.seekToCue'; youtubeVideoId: string; trackId: string; cueId: string; mode: 'jump' | 'replay'; tabId: number; windowId?: number }
  | { type: 'content.focusPanelTranscript' };

export type ContentRequest =
  | { type: 'background.getActiveCue'; youtubeVideoId: string; trackId: string }
  | {
      type: 'background.getPageSnapshot';
    }
  | {
      type: 'background.settingsChanged';
      settings: ExtensionSettings;
    }
  | {
      type: 'background.subtitleStateChanged';
      subtitleState: SubtitleState;
    }
  | { type: 'background.seekToCue'; youtubeVideoId: string; trackId: string; cueId: string; mode: 'jump' | 'replay' };

export type PanelNotice =
  | { type: 'background.activeCueChanged'; cueId: string | null; youtubeVideoId: string; trackId: string; tabId: number; windowId?: number }
  | { type: 'background.focusTranscript'; windowId?: number };

export type PanelRequest = Extract<BackgroundRequest, { type: `panel.${string}` }>;
export type RuntimeMessage = BackgroundRequest | ContentRequest | PanelNotice;

export function isRuntimeMessage(value: unknown): value is RuntimeMessage {
  if (!isRecord(value) || typeof value.type !== 'string') {
    return false;
  }

  switch (value.type) {
    case 'panel.getCodexAccount':
    case 'panel.loginCodex':
    case 'panel.disconnectCodex':
    case 'panel.getClaudeAccount':
    case 'panel.loginClaude':
    case 'panel.disconnectClaude':
      return true;
    case 'panel.submitClaudeCode':
      return typeof value.code === 'string' && value.code.trim() !== '' && value.code.length <= 4096;
    case 'panel.getActiveCue':
      return isNonNegativeInteger(value.tabId) && hasString(value, 'youtubeVideoId') && hasString(value, 'trackId')
        && optionalNumber(value, 'windowId');
    case 'background.getActiveCue':
      return hasString(value, 'youtubeVideoId') && hasString(value, 'trackId');
    case 'panel.generateSubtitles':
      return hasString(value, 'youtubeVideoId') && isNonNegativeInteger(value.tabId) && optionalNumber(value, 'windowId');
    case 'content.getState':
      return optionalBoolean(value, 'revalidateSavedGeneration');
    case 'panel.clearLocalState':
    case 'background.getPageSnapshot':
      return optionalNumber(value, 'windowId');

    case 'panel.submitLyricsCorrection':
      return hasString(value, 'jobId')
        && hasString(value, 'trackId')
        && hasString(value, 'youtubeVideoId')
        && hasString(value, 'lyrics')
        && !('allowPartial' in value)
        && isLyricsAiSelection(value)
        && optionalNumber(value, 'windowId');

    case 'panel.cancelSubtitleJob':
      return hasString(value, 'jobId')
        && hasString(value, 'youtubeVideoId')
        && (!('tabId' in value) || isNonNegativeInteger(value.tabId))
        && optionalNumber(value, 'windowId');

    case 'panel.cancelLyricsCorrection':
      return hasString(value, 'jobId')
        && hasString(value, 'trackId')
        && hasString(value, 'attemptId')
        && hasString(value, 'youtubeVideoId')
        && optionalNumber(value, 'windowId');

    case 'panel.quickFixToken':
      return hasString(value, 'jobId')
        && hasString(value, 'trackId')
        && hasString(value, 'youtubeVideoId')
        && hasString(value, 'cueId')
        && isNonNegativeInteger(value.tokenIndex)
        && hasString(value, 'text')
        && optionalNumber(value, 'windowId');

    case 'panel.saveInstanceSettings':
      return isRecord(value.patch) && optionalNumber(value, 'windowId');

    case 'panel.getState':
      return optionalBoolean(value, 'syncBackend') && optionalBoolean(value, 'syncLyricsCorrection') && optionalNumber(value, 'windowId');

    case 'panel.listGenerations':
      return hasString(value, 'youtubeVideoId') && optionalNumber(value, 'windowId');
    case 'panel.deleteJobs':
      return Array.isArray(value.jobs) && value.jobs.length > 0 && value.jobs.length <= 100
        && value.jobs.every(job => isRecord(job) && hasString(job, 'jobId') && hasString(job, 'youtubeVideoId')
          && optionalString(job, 'trackId') && (job.tabId === undefined || isNonNegativeInteger(job.tabId)))
        && optionalNumber(value, 'windowId');
    case 'panel.undoDeleteJobs':
      return Array.isArray(value.jobIds) && value.jobIds.length <= 100
        && value.jobIds.every(id => typeof id === 'string' && id !== '') && optionalNumber(value, 'windowId');
    case 'panel.flushDeletes':
      return optionalNumber(value, 'windowId');
    case 'panel.selectGeneration':
    case 'panel.deleteGeneration':
      return hasString(value, 'jobId') && hasString(value, 'currentJobId') && hasString(value, 'trackId')
        && hasString(value, 'youtubeVideoId') && isNonNegativeInteger(value.tabId) && optionalNumber(value, 'windowId');

    case 'panel.updateSettings':
    case 'content.updateSettings':
      return isRecord(value.patch) && optionalNumber(value, 'windowId');

    case 'content.enrichLearningToken':
      return hasString(value, 'youtubeVideoId')
        && hasString(value, 'trackId')
        && hasString(value, 'cueId')
        && isNonNegativeInteger(value.tokenIndex);

    case 'background.settingsChanged':
      return isRecord(value.settings);

    case 'background.subtitleStateChanged':
      return isSubtitleStateValue(value.subtitleState);

    case 'content.focusPanelTranscript':
    case 'background.focusTranscript':
      return true;

    case 'content.activeCueChanged':
      return (value.cueId === null || hasString(value, 'cueId')) && hasString(value, 'youtubeVideoId')
        && ('trackId' in value) && (value.trackId === null || hasString(value, 'trackId'));
    case 'background.activeCueChanged':
      return (value.cueId === null || hasString(value, 'cueId')) && hasString(value, 'youtubeVideoId')
        && hasString(value, 'trackId') && isNonNegativeInteger(value.tabId) && optionalNumber(value, 'windowId');

    case 'panel.seekToCue':
    case 'background.seekToCue':
      return hasString(value, 'cueId')
        && hasString(value, 'youtubeVideoId')
        && hasString(value, 'trackId')
        && (value.mode === 'jump' || value.mode === 'replay')
        && (value.type !== 'panel.seekToCue' || isNonNegativeInteger(value.tabId))
        && optionalNumber(value, 'windowId');

    default:
      return false;
  }
}

export function isBackgroundRequest(message: RuntimeMessage): message is BackgroundRequest {
  return !message.type.startsWith('background.');
}

function isSubtitleStateValue(value: unknown): value is SubtitleState {
  if (!isRecord(value) || typeof value.type !== 'string') {
    return false;
  }

  switch (value.type) {
    case 'no-track':
      return true;

    case 'loading':
      return hasString(value, 'youtubeVideoId')
        && hasString(value, 'message')
        && isSubtitleStage(value.stage)
        && isProgressPercent(value.progressPercent)
        && (!('status' in value) || value.status === 'queued' || value.status === 'running')
        && optionalString(value, 'jobId')
        && optionalString(value, 'youtubeUrl')
        && optionalString(value, 'startedAt')
        && optionalString(value, 'lastUpdatedAt')
        && (!('partialTrack' in value) || value.partialTrack === undefined || isPartialSubtitleTrack(value.partialTrack));

    case 'ready':
      return isRecord(value.track);

    case 'error':
      return hasString(value, 'message') && optionalString(value, 'jobId') && optionalString(value, 'youtubeVideoId');

    default:
      return false;
  }
}

function isPartialSubtitleTrack(value: unknown): value is PartialSubtitleTrack {
  return isRecord(value)
    && hasString(value, 'jobId')
    && hasString(value, 'youtubeVideoId')
    && hasString(value, 'sourceLanguage')
    && optionalString(value, 'targetLanguage')
    && isNonNegativeInteger(value.revision)
    && (value.readyThroughMs === undefined || isNonNegativeInteger(value.readyThroughMs))
    && Array.isArray(value.cues);
}

function isSubtitleStage(value: unknown): value is SubtitleJobHistoryItem['stage'] {
  return value === 'preparing'
    || value === 'acquiring-audio'
    || value === 'optimizing-audio'
    || value === 'transcribing'
    || value === 'tokenizing'
    || value === 'romanizing'
    || value === 'translating'
    || value === 'finalizing';
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null;
}

function hasString(value: Record<string, unknown>, key: string): boolean {
  return typeof value[key] === 'string' && value[key] !== '';
}

function optionalString(value: Record<string, unknown>, key: string): boolean {
  return !(key in value) || typeof value[key] === 'string';
}

function optionalBoolean(value: Record<string, unknown>, key: string): boolean {
  return !(key in value) || typeof value[key] === 'boolean';
}

function isLyricsAiSelection(value: Record<string, unknown>): boolean {
  if (!optionalBoolean(value, 'aiFastMode')) return false;
  if (value.aiProvider === 'codex' || value.aiProvider === 'claude') {
    return typeof value.aiModel === 'string' && /^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/.test(value.aiModel)
      && (value.aiProvider !== 'claude' || value.aiFastMode !== true);
  }
  if (value.aiProvider === 'anthropic') {
    return (!('aiModel' in value) || (typeof value.aiModel === 'string'
      && /^[A-Za-z0-9][A-Za-z0-9._/:-]{0,127}$/.test(value.aiModel)
      && !value.aiModel.includes('..')
      && value.aiModel !== 'opus' && value.aiModel !== 'sonnet' && value.aiModel !== 'haiku'));
  }
  const fixedModelProviders = ['openai', 'cerebras', 'gemini', 'openrouter', 'groq', 'deepseek', 'mistral', 'xai', 'openai_compatible'];
  return (!('aiProvider' in value) || (typeof value.aiProvider === 'string' && fixedModelProviders.includes(value.aiProvider)))
    && !('aiModel' in value) && value.aiFastMode !== true;
}

function optionalNumber(value: Record<string, unknown>, key: string): boolean {
  return !(key in value) || typeof value[key] === 'number';
}

function isNonNegativeInteger(value: unknown): value is number {
  return typeof value === 'number' && Number.isInteger(value) && value >= 0;
}

function isProgressPercent(value: unknown): value is number {
  return typeof value === 'number' && Number.isInteger(value) && value >= 0 && value <= 100;
}
