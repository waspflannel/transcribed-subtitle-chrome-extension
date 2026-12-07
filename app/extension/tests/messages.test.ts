import { describe, expect, it } from 'vitest';

import { isBackgroundRequest, isRuntimeMessage } from '../utils/messages';

describe('runtime message validation', () => {
  it.each([
    [{ aiProvider: 'codex', aiModel: 'gpt-codex', aiFastMode: true }, true],
    [{ aiProvider: 'cerebras' }, true],
    [{ aiProvider: 'claude', aiModel: 'sonnet' }, true],
    [{ aiProvider: 'claude' }, false],
    [{ aiProvider: 'claude', aiModel: 'sonnet', aiFastMode: true }, false],
    [{ aiProvider: 'anthropic', aiModel: 'claude-opus-5-5', aiFastMode: true }, true],
    [{ aiProvider: 'anthropic', aiModel: 'claude-sonnet-4-6' }, true],
    [{ aiProvider: 'anthropic' }, true],
    [{ aiProvider: 'anthropic', aiModel: 'sonnet' }, false],
    [{ aiProvider: 'codex' }, false],
    [{ aiProvider: 'codex', aiModel: '' }, false],
    [{ aiProvider: 'codex', aiModel: '../model' }, false],
    [{ aiProvider: 'codex', aiModel: 'gpt-codex', aiFastMode: 'true' }, false],
    [{ aiProvider: 'openai', aiModel: 'gpt-codex' }, false],
    [{ aiProvider: 'openai', aiFastMode: true }, false],
    [{ aiProvider: 'unknown' }, false],
    [{ aiModel: 'gpt-codex' }, false],
  ])('validates correction AI selection %j', (selection, valid) => {
    expect(isRuntimeMessage({ type: 'panel.submitLyricsCorrection', jobId: 'job', trackId: 'track', youtubeVideoId: 'video', lyrics: 'lyrics', ...selection })).toBe(valid);
  });
  it('accepts concrete extension messages with required payload fields', () => {
    expect(isRuntimeMessage({ type: 'content.getState' })).toBe(true);
    expect(isRuntimeMessage({ type: 'panel.submitClaudeCode', code: 'abc#def' })).toBe(true);
    expect(isRuntimeMessage({ type: 'panel.submitClaudeCode', code: ' ' })).toBe(false);
    expect(isRuntimeMessage({ type: 'panel.getState', syncBackend: false })).toBe(true);
    expect(isRuntimeMessage({ type: 'panel.generateSubtitles', youtubeVideoId: 'dQw4w9WgXcQ', tabId: 1 })).toBe(true);
    expect(isRuntimeMessage({ type: 'panel.updateSettings', patch: { showTranslation: true } })).toBe(true);
    expect(isRuntimeMessage({ type: 'content.updateSettings', patch: { blurSourceWords: true } })).toBe(true);
    expect(isRuntimeMessage({ type: 'panel.cancelSubtitleJob', jobId: 'job', youtubeVideoId: 'video', tabId: 12, windowId: 4 })).toBe(true);
    expect(isRuntimeMessage({ type: 'panel.cancelSubtitleJob', jobId: 'old-job', youtubeVideoId: 'video' })).toBe(true);
    expect(isRuntimeMessage({
      type: 'panel.submitLyricsCorrection', jobId: 'job', trackId: 'track', youtubeVideoId: 'video', lyrics: 'lyrics',
    })).toBe(true);
    expect(isRuntimeMessage({
      type: 'content.enrichLearningToken', youtubeVideoId: 'dQw4w9WgXcQ', trackId: 'track-1', cueId: 'cue-0001', tokenIndex: 0,
    })).toBe(true);
    expect(isRuntimeMessage({
      type: 'background.subtitleStateChanged', subtitleState: {
        type: 'loading', youtubeVideoId: 'dQw4w9WgXcQ', message: 'Optimizing audio...', stage: 'optimizing-audio', progressPercent: 35,
      },
    })).toBe(true);
  });

  it('rejects messages that only provide a type without the payload contract', () => {
    expect(isRuntimeMessage({ type: 'panel.updateSettings' })).toBe(false);
    expect(isRuntimeMessage({ type: 'panel.generateSubtitles' })).toBe(false);
    expect(isRuntimeMessage({ type: 'panel.generateSubtitles', confirmationContext: '' })).toBe(false);
    expect(isRuntimeMessage({ type: 'panel.cancelSubtitleJob', jobId: 'job', youtubeVideoId: 'video', tabId: '12' })).toBe(false);
    expect(isRuntimeMessage({ type: 'panel.submitLyricsCorrection', lyrics: 'lyrics' })).toBe(false);
    expect(isRuntimeMessage({
      type: 'panel.submitLyricsCorrection', jobId: 'job', trackId: 'track', youtubeVideoId: 'video', lyrics: 'lyrics', allowPartial: 'yes',
    })).toBe(false);
    expect(isRuntimeMessage({ type: 'content.updateSettings' })).toBe(false);
    expect(isRuntimeMessage({ type: 'panel.getState', syncBackend: 'yes' })).toBe(false);
    expect(isRuntimeMessage({ type: 'panel.login', email: 'learner@example.com' })).toBe(false);
    expect(isRuntimeMessage({
      type: 'content.enrichLearningToken', youtubeVideoId: 'dQw4w9WgXcQ', trackId: 'track-1', cueId: 'cue-0001', tokenIndex: -1,
    })).toBe(false);
    expect(isRuntimeMessage({
      type: 'background.subtitleStateChanged', subtitleState: {
        type: 'loading', youtubeVideoId: 'dQw4w9WgXcQ', message: 'Working', stage: 'old-stage', progressPercent: 10,
      },
    })).toBe(false);
  });

  it.each([true, false])('rejects the removed allowPartial field (%s)', allowPartial => {
    expect(isRuntimeMessage({ type: 'panel.submitLyricsCorrection', jobId: 'job', trackId: 'track',
      youtubeVideoId: 'video', lyrics: 'lyrics', allowPartial })).toBe(false);
  });

  it('accepts loading states carrying a partial track and rejects malformed ones', () => {
    const loadingState = { type: 'loading', youtubeVideoId: 'dQw4w9WgXcQ', message: 'Tokenizing subtitles...', stage: 'tokenizing', progressPercent: 65 };
    const partialTrack = {
      jobId: '018f9e2f-0d8c-7500-8f38-9f4c5d1b3001', youtubeVideoId: 'dQw4w9WgXcQ', sourceLanguage: 'spa', revision: 2,
      cues: [{ cueId: 'cue-0001', index: 0, startMs: 500, endMs: 2100, sourceText: 'hola a todos' }],
    };
    expect(isRuntimeMessage({ type: 'background.subtitleStateChanged', subtitleState: { ...loadingState, partialTrack } })).toBe(true);
    expect(isRuntimeMessage({ type: 'background.subtitleStateChanged', subtitleState: { ...loadingState, partialTrack: { ...partialTrack, revision: 'two' } } })).toBe(false);
    expect(isRuntimeMessage({ type: 'background.subtitleStateChanged', subtitleState: { ...loadingState, partialTrack: { ...partialTrack, cues: 'nope' } } })).toBe(false);
  });
});

describe('phase 2 transcript relay', () => {
  it('requires track and tab identity on cue changes', () => {
    expect(isRuntimeMessage({ type: 'content.activeCueChanged', cueId: 'cue-1', youtubeVideoId: 'v', trackId: 'track-1' })).toBe(true);
    expect(isRuntimeMessage({ type: 'content.activeCueChanged', cueId: null, youtubeVideoId: 'v', trackId: null })).toBe(true);
    expect(isRuntimeMessage({ type: 'background.activeCueChanged', cueId: 'cue-1', youtubeVideoId: 'v', trackId: 'track-1', tabId: 12 })).toBe(true);
    expect(isRuntimeMessage({ type: 'content.activeCueChanged', cueId: 'cue-1', youtubeVideoId: 'v' })).toBe(false);
    expect(isRuntimeMessage({ type: 'background.activeCueChanged', cueId: 'cue-1', youtubeVideoId: 'v' })).toBe(false);
    expect(isRuntimeMessage({ type: 'background.activeCueChanged', cueId: 'cue-1', youtubeVideoId: 'v', trackId: 'track-1', tabId: '12' })).toBe(false);
  });

  it('accepts exact-tab seek requests with valid modes', () => {
    expect(isRuntimeMessage({ type: 'panel.seekToCue', tabId: 12, youtubeVideoId: 'v', trackId: 'track-1', cueId: 'cue-1', mode: 'jump' })).toBe(true);
    expect(isRuntimeMessage({ type: 'panel.seekToCue', youtubeVideoId: 'v', trackId: 'track-1', cueId: 'cue-1', mode: 'jump' })).toBe(false);
    expect(isRuntimeMessage({ type: 'background.seekToCue', youtubeVideoId: 'v', trackId: 'track-1', cueId: 'cue-1', mode: 'replay', tabId: 12 })).toBe(true);
    expect(isRuntimeMessage({ type: 'panel.seekToCue', cueId: 'cue-1', mode: 'nope' })).toBe(false);
    expect(isRuntimeMessage({ type: 'panel.seekToCue', cueId: 'cue-1', mode: 'jump' })).toBe(false);
  });

  it('accepts transcript-focus signals scoped to a window', () => {
    expect(isRuntimeMessage({ type: 'content.focusPanelTranscript' })).toBe(true);
    expect(isRuntimeMessage({ type: 'background.focusTranscript', windowId: 4 })).toBe(true);
  });
});

describe('background-bound message narrowing', () => {
  it('accepts sender requests and rejects background notices', () => {
    const panelRequest = { type: 'panel.getState' as const, syncBackend: false };
    const backgroundNotice = { type: 'background.focusTranscript' as const };
    expect(isRuntimeMessage(panelRequest)).toBe(true);
    expect(isBackgroundRequest(panelRequest)).toBe(true);
    expect(isRuntimeMessage(backgroundNotice)).toBe(true);
    expect(isBackgroundRequest(backgroundNotice)).toBe(false);
  });
});
