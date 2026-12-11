import { t } from '../utils/i18n';
import { browser, type Browser } from 'wxt/browser';

import {
  DEFAULT_EXTENSION_SETTINGS,
  createExtensionSettingsFromPartial,
  type ExtensionSettings,
} from '../utils/settings-model';
import { watchExtensionSettings } from '../utils/settings';
import {
  DEFAULT_SUBTITLE_STATE,
  isRuntimeMessage,
  type PartialSubtitleTrack,
  type PrefetchedCaptionsSnapshot,
  type SubtitleState,
} from '../utils/messages';
import { languageTag } from '../utils/languages';
import { OverlayShell } from '../utils/overlay';
import { cueForNavigation, cueForPlaybackTime, cueStartPlaybackSeconds } from '../utils/cue-navigation';
import { CueHoldController } from '../utils/cue-hold';
import { shortcutActionFromKeyboardEvent, type KeyboardShortcutAction } from '../utils/keyboard-shortcuts';
import { hasLearningMetadata, tokenKey, trackWithLearningToken } from '../utils/track-tokens';
import { bindWebVttTrackToVideo, type WebVttTrackBinding } from '../utils/webvtt-track';
import { webVttTrackLogger } from '../utils/webvtt-track-logger';
import type { LearningToken, PartialSubtitleCue, SubtitleCue, TrackResponse } from '../utils/contracts';
import { parseYoutubePage } from '../utils/youtube';
import { findActiveYoutubeVideo } from '../utils/youtube-video';

const YOUTUBE_ROUTE_EVENTS = ['yt-navigate-finish', 'yt-page-data-updated', 'popstate', 'hashchange'];
const ROUTE_REHYDRATE_DELAY_MS = 150;
const VIDEO_BIND_RETRY_LIMIT = 10;
const VIDEO_BIND_RETRY_DELAY_MS = 300;
const STUDY_HOVER_RELEASE_DELAY_MS = 150;
const MAX_PREFETCHED_WEBVTT_BYTES = 524288;

export default defineContentScript({
  matches: ['*://*.youtube.com/*'],
  runAt: 'document_idle',
  main(ctx) {
    let settings = DEFAULT_EXTENSION_SETTINGS;
    let settingsRevision = 0;
    let subtitleState: SubtitleState = DEFAULT_SUBTITLE_STATE;
    let activeCue: SubtitleCue | null = null;
    let activePartialCue: PartialSubtitleCue | null = null;
    let boundPartialTrackKey: string | null = null;
    let boundReadyTrackId: string | null = null;
    let activeVideo: HTMLVideoElement | null = null;
    let stopWebVttTrack: WebVttTrackBinding<any> | null = null;
    let stopVideoStateListeners: (() => void) | null = null;
    let bindingError: string | null = null;
    let routeHydrateTimer: number | undefined;
    let videoBindRetryTimer: number | undefined;
    let videoBindRetriesLeft = 0;
    let studyHoverActive = false;
    let studyFocusActive = false;
    let studyPauseOwned = false;
    let studyPauseRequestVideo: HTMLVideoElement | null = null;
    let studyPauseCycle = 0;
    let studyHoverReleaseTimer: number | undefined;
    const pendingTokenKeys = new Set<string>();
    const failedTokenKeys = new Set<string>();
    let disposed = false;
    let stateEpoch = 0;
    let hydrationRequest = 0;
    let lastBroadcastCue: string | null = null;
    let cachedCaptionsEntry: {
      videoId: string;
      key: string;
      promise: Promise<PrefetchedCaptionsSnapshot | undefined>;
      settled: boolean;
      value: PrefetchedCaptionsSnapshot | undefined;
    } | null = null;
    const cueHold = new CueHoldController({
      holdMs: 1800,
      view: window,
      onExpire: () => {
        activeCue = null;
        updateOverlay();
      },
    });

    const overlay = new OverlayShell(document, {
      onCopyCue: (cue) => copyCueToClipboard(cue),
      onReplayCue: (cue) => replayCue(cue),
      onRetryBinding: () => retryVideoBinding(),
      onStudyHoverEnd: () => endStudyHover(),
      onTokenPreview: () => beginStudyHover(),
      onTokenPreviewEnd: () => endStudyHover(),
      onTokenFocus: () => beginStudyFocus(),
      onTokenBlur: () => endStudyFocus(),
      onTokenClick: (cue, token) => {
        beginStudyFocus();
        void enrichLearningToken(cue, token);
      },
    });
    // YouTube swaps videos without reloading the page, so this content script
    // never restarts on SPA navigation. Clearing alone left the overlay empty
    // until a manual refresh, because the background only pushes state on
    // panel activity — re-pull once the navigation settles.
    const handleYoutubeRouteChange = (): void => {
      const nextPage = parseYoutubePage(window.location.href);
      if (!nextPage.supported || (cachedCaptionsEntry && cachedCaptionsEntry.videoId !== nextPage.videoId)) {
        cachedCaptionsEntry = null;
      }
      clearSubtitles();

      if (routeHydrateTimer !== undefined) {
        window.clearTimeout(routeHydrateTimer);
      }

      routeHydrateTimer = window.setTimeout(() => {
        routeHydrateTimer = undefined;
        void hydrateContentState();
      }, ROUTE_REHYDRATE_DELAY_MS);
    };

    for (const eventName of YOUTUBE_ROUTE_EVENTS) {
      window.addEventListener(eventName, handleYoutubeRouteChange);
    }

    window.addEventListener('keydown', handleKeyboardShortcut, true);
    let playerPositionFrame: number | undefined;
    const schedulePlayerRecovery = (): void => {
      if (playerPositionFrame !== undefined) return;
      playerPositionFrame = window.requestAnimationFrame(() => {
        playerPositionFrame = undefined;
        recoverPlayerBinding();
      });
    };
    window.addEventListener('fullscreenchange', schedulePlayerRecovery);
    window.addEventListener('resize', schedulePlayerRecovery);
    window.addEventListener('scroll', schedulePlayerRecovery, true);
    const playerRecoveryTimer = window.setInterval(recoverPlayerBinding, 1000);
    let refinementRefreshPending = false;
    let refinementRefreshAttempts = 0;
    let refinementRefreshTrackKey = '';
    const MAX_REFINEMENT_POLL_ATTEMPTS = 120;
    const refinementRefreshTimer = window.setInterval(() => {
      if (document.hidden || navigator.onLine === false) return;
      if (refinementRefreshPending || subtitleState.type !== 'ready' || subtitleState.track.refinementStatus !== 'refining') {
        if (subtitleState.type !== 'ready' || subtitleState.track.refinementStatus !== 'refining') {
          refinementRefreshAttempts = 0;
          refinementRefreshTrackKey = '';
        }
        return;
      }
      const trackKey = `${subtitleState.track.trackId}:${subtitleState.track.qualityTier ?? ''}`;
      if (trackKey !== refinementRefreshTrackKey) {
        refinementRefreshTrackKey = trackKey;
        refinementRefreshAttempts = 0;
      }
      if (refinementRefreshAttempts >= MAX_REFINEMENT_POLL_ATTEMPTS) return;
      refinementRefreshAttempts += 1;
      refinementRefreshPending = true;
      void hydrateContentState().finally(() => { refinementRefreshPending = false; });
    }, 3000);
    browser.runtime.onMessage.addListener(handleRuntimeMessage);
    // Settings changed in the panel or another tab reach every YouTube tab.
    const stopSettingsWatch = watchExtensionSettings(applySettings);
    void hydrateContentState();

    updateOverlay();

    ctx.onInvalidated(() => {
      disposed = true;
      stateEpoch += 1;
      cachedCaptionsEntry = null;
      if (routeHydrateTimer !== undefined) {
        window.clearTimeout(routeHydrateTimer);
        routeHydrateTimer = undefined;
      }
      for (const eventName of YOUTUBE_ROUTE_EVENTS) {
        window.removeEventListener(eventName, handleYoutubeRouteChange);
      }
      window.removeEventListener('keydown', handleKeyboardShortcut, true);
      browser.runtime.onMessage.removeListener(handleRuntimeMessage);
      stopSettingsWatch();
      window.clearInterval(playerRecoveryTimer);
      window.clearInterval(refinementRefreshTimer);
      if (playerPositionFrame !== undefined) window.cancelAnimationFrame(playerPositionFrame);
      window.removeEventListener('fullscreenchange', schedulePlayerRecovery);
      window.removeEventListener('resize', schedulePlayerRecovery);
      window.removeEventListener('scroll', schedulePlayerRecovery, true);
      clearBoundWebVttTrack();
      overlay.unmount();
    });

    function handleRuntimeMessage(
      message: unknown,
      _sender: Browser.runtime.MessageSender,
      sendResponse: (response?: unknown) => void,
    ): boolean {
      if (!isRuntimeMessage(message)) {
        return false;
      }

      if (message.type === 'background.settingsChanged') {
        applySettings(createExtensionSettingsFromPartial(message.settings));
        sendResponse({ ok: true });

        return false;
      }

      if (message.type === 'background.subtitleStateChanged') {
        applySubtitleState(message.subtitleState);
        sendResponse({ ok: true });

        return false;
      }

      if (message.type === 'background.getPageSnapshot') {
        const videoDurationSeconds = currentVideoDurationSeconds();
        const playheadSeconds = currentPlayheadSeconds();
        const page = parseYoutubePage(window.location.href);

        if (!page.supported) {
          cachedCaptionsEntry = null;
          sendResponse({
            ok: true,
            videoDurationSeconds,
            ...(playheadSeconds !== undefined ? { playheadSeconds } : {}),
          });

          return false;
        }

        const cachedPrefetchedCaptions = getCachedPrefetchedCaptions(page.videoId, settings.sourceLanguage);
        if (cachedPrefetchedCaptions !== undefined) {
          sendResponse({
            ok: true,
            videoDurationSeconds,
            ...(playheadSeconds !== undefined ? { playheadSeconds } : {}),
            prefetchedCaptions: cachedPrefetchedCaptions,
          });

          return false;
        }

        void resolvePrefetchedCaptions(page.videoId, settings.sourceLanguage)
          .then((prefetchedCaptions) => {
            sendResponse({
              ok: true,
              videoDurationSeconds,
              ...(playheadSeconds !== undefined ? { playheadSeconds } : {}),
              ...(prefetchedCaptions ? { prefetchedCaptions } : {}),
            });
          })
          .catch(() => {
            sendResponse({
              ok: true,
              videoDurationSeconds,
              ...(playheadSeconds !== undefined ? { playheadSeconds } : {}),
            });
          });

        return true;
      }

      if (message.type === 'background.getActiveCue') {
        const matches = subtitleState.type === 'ready' && subtitleStateMatchesCurrentPage(subtitleState)
          && subtitleState.track.youtubeVideoId === message.youtubeVideoId && subtitleState.track.trackId === message.trackId;
        sendResponse({ ok: matches, youtubeVideoId: message.youtubeVideoId, trackId: message.trackId,
          cueId: matches ? activeCueFromState()?.cueId ?? null : null });
        return false;
      }

      if (message.type === 'background.seekToCue') {
        const page = parseYoutubePage(window.location.href);
        if (page.supported && page.videoId === message.youtubeVideoId
          && subtitleState.type === 'ready' && subtitleState.track.youtubeVideoId === message.youtubeVideoId
          && subtitleState.track.trackId === message.trackId) {
          // The player can mount after the track state arrives. Refresh the
          // binding at the delivery boundary so a panel jump never silently
          // no-ops just because the initial bind raced YouTube's player.
          recoverPlayerBinding();
          const cue = subtitleState.track.cues.find((c) => c.cueId === message.cueId);
          if (cue) {
            if (message.mode === 'replay') {
              replayCue(cue);
            } else {
              // Transcript "jump" should take you to the cue AND play it — seeking
              // without playing looks like nothing happened on a paused video.
              jumpToCue(cue);
              void activeVideo?.play()?.catch(() => {});
            }
          }
        }
        sendResponse({ ok: true });
        return false;
      }

      return false;
    }

    function applySettings(nextSettings: ExtensionSettings): void {
      settingsRevision += 1;
      const timingOffsetChanged =
        nextSettings.subtitleTimingOffsetSeconds !== settings.subtitleTimingOffsetSeconds;
      const sourceLanguageChanged = nextSettings.sourceLanguage !== settings.sourceLanguage;

      settings = nextSettings;

      if (sourceLanguageChanged) {
        const currentPage = parseYoutubePage(window.location.href);
        if (currentPage.supported) {
          void resolvePrefetchedCaptions(currentPage.videoId, settings.sourceLanguage);
        } else {
          cachedCaptionsEntry = null;
        }
      }

      if (!settings.overlayVisible || !settings.pauseOnWordHover) {
        releaseStudyPause();
      }

      if (timingOffsetChanged && subtitleState.type === 'ready') {
        clearBoundWebVttTrack();
        videoBindRetriesLeft = VIDEO_BIND_RETRY_LIMIT;
        bindGeneratedSubtitles(subtitleState.track);
      } else if (timingOffsetChanged && subtitleState.type === 'loading' && subtitleState.partialTrack) {
        const partialKey = partialTrackKey(subtitleState);
        clearBoundWebVttTrack();
        videoBindRetriesLeft = VIDEO_BIND_RETRY_LIMIT;
        bindPartialSubtitles(subtitleState.partialTrack, partialKey);
      } else {
        updateOverlay();
      }
    }

    function handleKeyboardShortcut(event: KeyboardEvent): void {
      if (!parseYoutubePage(window.location.href).supported) return;
      const action = shortcutActionFromKeyboardEvent(event, {
        enabled: settings.keyboardShortcutsEnabled,
      });

      if (!action) {
        return;
      }

      event.preventDefault();
      event.stopPropagation();
      void handleShortcutAction(action);
    }

    async function handleShortcutAction(action: KeyboardShortcutAction): Promise<void> {
      switch (action) {
        case 'replay-current-cue':
          replayCueFromShortcut();
          return;

        case 'previous-cue':
          jumpToNeighborCue('previous');
          return;

        case 'next-cue':
          jumpToNeighborCue('next');
          return;

        case 'toggle-translation':
          if (await updateSettingsFromShortcut({ showTranslation: !settings.showTranslation })) {
            overlay.showActionStatus(settings.showTranslation ? t("Translation shown.") : t("Translation hidden."), 'success');
          }

          return;

        case 'toggle-source-blur':
          if (await updateSettingsFromShortcut({ blurSourceWords: !settings.blurSourceWords })) {
            overlay.showActionStatus(settings.blurSourceWords ? t("Source words blurred.") : t("Source words revealed."), 'success');
          }

          return;

        case 'toggle-auto-pause':
          if (await updateSettingsFromShortcut({ pauseOnWordHover: !settings.pauseOnWordHover })) {
            overlay.showActionStatus(settings.pauseOnWordHover ? t("Hover pause on.") : t("Hover pause off."), 'success');
          }

          return;

        case 'toggle-transcript':
          void browser.runtime.sendMessage({ type: 'content.focusPanelTranscript' }).catch(() => {});
          overlay.showActionStatus(t("Open the side panel for the transcript."), 'info');
          return;

        case 'copy-current-cue':
          await copyCueFromShortcut();
          return;

      }
    }

    async function hydrateContentState(): Promise<void> {
      const initialPage = parseYoutubePage(window.location.href);
      if (!initialPage.supported) {
        cachedCaptionsEntry = null;
        return;
      }
      if (cachedCaptionsEntry && cachedCaptionsEntry.videoId !== initialPage.videoId) {
        cachedCaptionsEntry = null;
      }
      const request = ++hydrationRequest;
      const epoch = stateEpoch;
      const url = window.location.href;
      const requestSettingsRevision = settingsRevision;
      try {
        const state = await browser.runtime.sendMessage({ type: 'content.getState', revalidateSavedGeneration: true });
        if (disposed) return;
        // Settings are not page state. A subtitle push that superseded this
        // reply must not also drop the saved settings it carries.
        const replySettings = state?.settings && requestSettingsRevision === settingsRevision
          ? createExtensionSettingsFromPartial(state.settings) : null;
        if (request !== hydrationRequest || epoch !== stateEpoch || url !== window.location.href) {
          if (replySettings) applySettings(replySettings);
          return;
        }

        if (replySettings) {
          settings = replySettings;
        }

        const currentPage = parseYoutubePage(window.location.href);
        if (currentPage.supported) {
          void resolvePrefetchedCaptions(currentPage.videoId, settings.sourceLanguage);
        }

        if (state?.subtitleState) {
          applySubtitleState(state.subtitleState);

          return;
        }
      } catch {
        if (disposed || request !== hydrationRequest || epoch !== stateEpoch || url !== window.location.href) return;
        // The overlay can still render its default local state when background state is unavailable.
      }

      updateOverlay();
    }

    function updateOverlay(video = activeVideo ?? findActiveYoutubeVideo(document)): void {
      if (disposed) {
        return;
      }

      if (!parseYoutubePage(window.location.href).supported) {
        overlay.unmount();
        return;
      }

      overlay.update({
        page: parseYoutubePage(window.location.href),
        subtitleState,
        settings,
        activeCue,
        activePartialCue,
        pendingTokenKeys,
        failedTokenKeys,
        bindingError,
      }, video);
      const page = parseYoutubePage(window.location.href);
      if (page.supported) {
        const cueId = activeCue?.cueId ?? null;
        const identity = JSON.stringify([page.videoId, boundReadyTrackId, cueId]);
        if (identity !== lastBroadcastCue) {
          lastBroadcastCue = identity;
          void browser.runtime.sendMessage({
            type: 'content.activeCueChanged',
            youtubeVideoId: page.videoId,
            trackId: boundReadyTrackId,
            cueId,
          }).catch(() => {});
        }
      }
    }

    function recoverPlayerBinding(): void {
      if (disposed || !subtitleStateMatchesCurrentPage(subtitleState)) return;
      const rectangles = new Map<HTMLVideoElement, DOMRect>();
      const video = findActiveYoutubeVideo(document, rectangles);
      const hasTrack = subtitleState.type === 'ready' || (subtitleState.type === 'loading' && subtitleState.partialTrack);
      if (hasTrack && (video !== activeVideo || (activeVideo !== null && !activeVideo.isConnected)
        || (video && !stopWebVttTrack))) {
        applySubtitleState(subtitleState);
        return;
      }
      overlay.position(video, video ? rectangles.get(video) : undefined);
    }

    /**
     * Right after navigation the target `<video>` element is often not
     * mounted yet, so the first bind attempt can find nothing. Instead of
     * giving up (which used to leave the overlay empty until a refresh),
     * retry briefly while the current subtitle state stays unchanged.
     */
    function scheduleVideoBindRetry(bind: () => void): boolean {
      if (disposed || videoBindRetriesLeft <= 0) {
        return false;
      }

      videoBindRetriesLeft -= 1;
      const stateAtSchedule = subtitleState;

      if (videoBindRetryTimer !== undefined) {
        window.clearTimeout(videoBindRetryTimer);
      }

      videoBindRetryTimer = window.setTimeout(() => {
        videoBindRetryTimer = undefined;

        if (disposed || subtitleState !== stateAtSchedule) {
          return;
        }

        bind();
      }, VIDEO_BIND_RETRY_DELAY_MS);

      return true;
    }

    function clearBoundWebVttTrack(): void {
      stateEpoch += 1;
      stopWebVttTrack?.();
      stopVideoStateListeners?.();
      stopWebVttTrack = null;
      stopVideoStateListeners = null;
      if (videoBindRetryTimer !== undefined) {
        window.clearTimeout(videoBindRetryTimer);
        videoBindRetryTimer = undefined;
      }
      releaseStudyPause();
      clearStudyHoverRelease();
      studyHoverActive = false;
      studyFocusActive = false;
      studyPauseRequestVideo = null;
      cueHold.clear();
      bindingError = null;
      activeCue = null;
      activePartialCue = null;
      boundPartialTrackKey = null;
      boundReadyTrackId = null;
      activeVideo = null;
      pendingTokenKeys.clear();
      failedTokenKeys.clear();
    }

    function clearSubtitles(): void {
      clearBoundWebVttTrack();
      subtitleState = DEFAULT_SUBTITLE_STATE;
      updateOverlay();
    }

    function retryVideoBinding(): void {
      if (disposed) return;
      const state = subtitleState;
      if (state.type !== 'ready' && !(state.type === 'loading' && state.partialTrack)) return;
      clearBoundWebVttTrack();
      videoBindRetriesLeft = VIDEO_BIND_RETRY_LIMIT;
      if (state.type === 'ready') {
        bindGeneratedSubtitles(state.track);
      } else {
        const partialTrack = state.partialTrack;
        if (!partialTrack) return;
        bindPartialSubtitles(partialTrack, partialTrackKey(state));
      }
      updateOverlay();
    }

    function applySubtitleState(nextSubtitleState: SubtitleState): void {
      if (disposed || !subtitleStateMatchesCurrentPage(nextSubtitleState)) return;
      hydrationRequest += 1;
      // Progress and annotation updates keep the native timing track. Only
      // changed cue identity, timing, or source text needs a new binding.
      const nextPartialKey = partialTrackKey(nextSubtitleState);

      if (
        nextPartialKey !== null
        && boundPartialTrackKey !== null
        && subtitleState.type === 'loading' && subtitleState.partialTrack
        && nextSubtitleState.type === 'loading' && nextSubtitleState.partialTrack
        && subtitleState.partialTrack.jobId === nextSubtitleState.partialTrack.jobId
        && activeVideo?.isConnected && activeVideo === findActiveYoutubeVideo(document)
        && subtitleStateMatchesCurrentPage(nextSubtitleState)
      ) {
        const sameCues = subtitleState.partialTrack.cues.length === nextSubtitleState.partialTrack.cues.length
          && subtitleState.partialTrack.cues.every((cue, index) => {
            const next = nextSubtitleState.partialTrack!.cues[index];
            return next !== undefined && cue.cueId === next.cueId && cue.startMs === next.startMs && cue.endMs === next.endMs
              && cue.sourceText === next.sourceText;
          });
        if (sameCues) {
          subtitleState = nextSubtitleState;
          boundPartialTrackKey = nextPartialKey;
          activePartialCue = nextSubtitleState.partialTrack.cues.find((cue) => cue.cueId === activePartialCue?.cueId) ?? null;
          updateOverlay();

          return;
        }
        const previousSubtitleState = subtitleState;
        const previousPartialKey = boundPartialTrackKey;
        const previousPartialCue = activePartialCue;
        subtitleState = nextSubtitleState;
        boundPartialTrackKey = nextPartialKey;
        if (stopWebVttTrack?.appendCues?.(nextSubtitleState.partialTrack)) {
          activePartialCue = nextSubtitleState.partialTrack.cues.find((cue) => cue.cueId === activePartialCue?.cueId)
            ?? (previousPartialCue
              ? nextSubtitleState.partialTrack.cues.find((cue) => cue.cueId === previousPartialCue.cueId) ?? null
              : null);
          updateOverlay();

          return;
        }
        subtitleState = previousSubtitleState;
        boundPartialTrackKey = previousPartialKey;
        activePartialCue = previousPartialCue;
      }

      // Metadata-only updates do not need a native timing-track replacement.
      if (
        nextSubtitleState.type === 'ready'
        && boundReadyTrackId === nextSubtitleState.track.trackId
        && subtitleState.type === 'ready'
        && subtitleState.track.webVtt === nextSubtitleState.track.webVtt
        && JSON.stringify(subtitleState.track.cues.map(({ cueId, startMs, endMs }) => [cueId, startMs, endMs]))
          === JSON.stringify(nextSubtitleState.track.cues.map(({ cueId, startMs, endMs }) => [cueId, startMs, endMs]))
        && activeVideo?.isConnected && activeVideo === findActiveYoutubeVideo(document)
        && subtitleStateMatchesCurrentPage(nextSubtitleState)
      ) {
        const tierChanged = subtitleState.track.qualityTier !== nextSubtitleState.track.qualityTier;
        subtitleState = nextSubtitleState;
        if (tierChanged) {
          pendingTokenKeys.clear();
          failedTokenKeys.clear();
          overlay.clearPinnedToken();
        }
        activeCue = nextSubtitleState.track.cues.find((cue) => cue.cueId === activeCue?.cueId) ?? null;
        updateOverlay();
        return;
      }

      // Appended preview cues rebuild the timing track. Keep showing the
      // current cue until the new track loads instead of flashing Generating.
      const carriedPartialCueId = subtitleState.type === 'loading' && nextSubtitleState.type === 'loading'
        && subtitleState.partialTrack?.jobId === nextSubtitleState.partialTrack?.jobId
        ? activePartialCue?.cueId ?? null : null;
      clearBoundWebVttTrack();
      videoBindRetriesLeft = VIDEO_BIND_RETRY_LIMIT;

      subtitleState = nextSubtitleState;
      pendingTokenKeys.clear();
      failedTokenKeys.clear();

      if (nextSubtitleState.type === 'loading' && nextSubtitleState.partialTrack) {
        bindPartialSubtitles(nextSubtitleState.partialTrack, nextPartialKey, carriedPartialCueId);

        return;
      }

      if (nextSubtitleState.type !== 'ready') {
        updateOverlay();

        return;
      }

      bindGeneratedSubtitles(nextSubtitleState.track);
    }

    function partialTrackKey(state: SubtitleState): string | null {
      if (state.type !== 'loading' || !state.partialTrack) {
        return null;
      }

      return `${state.partialTrack.jobId}:${state.partialTrack.revision}`;
    }

    function subtitleStateMatchesCurrentPage(nextSubtitleState: SubtitleState): boolean {
      const page = parseYoutubePage(window.location.href);

      if (nextSubtitleState.type === 'no-track') {
        return true;
      }

      if (!page.supported) {
        return false;
      }

      if (nextSubtitleState.type === 'ready') {
        return nextSubtitleState.track.youtubeVideoId === page.videoId;
      }

      return nextSubtitleState.youtubeVideoId === page.videoId;
    }

    /**
     * Binds the cues of a still-running job to the video so subtitles render
     * while the pipeline finishes. Passive display only: no cue hold, token
     * cards, or study controls until the finalized track arrives.
     */
    function bindPartialSubtitles(
      partialTrack: PartialSubtitleTrack,
      partialKey: string | null,
      carriedCueId: string | null = null,
    ): void {
      const page = parseYoutubePage(window.location.href);

      if (!page.supported || page.videoId !== partialTrack.youtubeVideoId) {
        updateOverlay();

        return;
      }

      const video = findActiveYoutubeVideo(document);

      if (!video) {
        if (!scheduleVideoBindRetry(() => bindPartialSubtitles(partialTrack, partialKey))) {
          bindingError = t("The video player is unavailable. Retry attachment when it is visible.");
        }
        updateOverlay();

        return;
      }

      activeVideo = video;
      boundPartialTrackKey = partialKey;
      bindingError = null;
      const bindingEpoch = stateEpoch;
      activePartialCue = partialTrack.cues.find((cue) => cue.cueId === carriedCueId) ?? null;
      let binding = true;

      stopWebVttTrack = bindWebVttTrackToVideo({
        video,
        track: partialTrack,
        timingOffsetSeconds: settings.subtitleTimingOffsetSeconds,
        onCueChange(change) {
          // A new track has no cues until it loads; ignore its immediate empty report.
          if (binding && !change.activeCue) return;
          activePartialCue = subtitleState.type === 'loading' && subtitleState.partialTrack?.jobId === partialTrack.jobId
            ? subtitleState.partialTrack.cues.find((cue) => cue.cueId === change.activeCue?.cueId) ?? null : null;
          updateOverlay();
        },
        onTrackLoaded: () => {
          if (stateEpoch === bindingEpoch && subtitleState.type === 'loading' && subtitleState.partialTrack?.jobId === partialTrack.jobId && activeVideo === video) {
            bindingError = null;
            updateOverlay();
          }
        },
        onTrackLoadError: () => {
          if (stateEpoch === bindingEpoch && subtitleState.type === 'loading' && subtitleState.partialTrack?.jobId === partialTrack.jobId && activeVideo === video) {
            bindingError = t("The partial subtitle track could not load. Retry attachment.");
            updateOverlay();
          }
        },
        logger: webVttTrackLogger,
      });
      binding = false;

      updateOverlay();
    }

    function bindGeneratedSubtitles(track: TrackResponse): void {
      const page = parseYoutubePage(window.location.href);

      if (!page.supported || page.videoId !== track.youtubeVideoId) {
        subtitleState = DEFAULT_SUBTITLE_STATE;
        updateOverlay();

        return;
      }

      const video = findActiveYoutubeVideo(document);

      if (!video) {
        webVttTrackLogger.videoMissing(track);
        if (!scheduleVideoBindRetry(() => bindGeneratedSubtitles(track))) {
          bindingError = t("The video player is unavailable. Retry attachment when it is visible.");
        }
        updateOverlay();

        return;
      }

      bindVideoStateListeners(video);
      boundReadyTrackId = track.trackId;
      bindingError = null;
      const bindingEpoch = stateEpoch;

      stopWebVttTrack = bindWebVttTrackToVideo({
        video,
        track,
        timingOffsetSeconds: settings.subtitleTimingOffsetSeconds,
        onCueChange(change) {
          const isPlaying = typeof video.currentTime === 'number' && !video.paused && !video.ended;
          const currentCue = subtitleState.type === 'ready' && subtitleState.track.trackId === track.trackId
            ? subtitleState.track.cues.find((cue) => cue.cueId === change.activeCue?.cueId) ?? null : null;
          const next = cueHold.select(currentCue, isPlaying, activeCue);

          if (next === activeCue && activeCue !== null) {
            updateOverlay(); // hold: keep prior cue rendered, no broadcast change
            return;
          }

          activeCue = next;
          updateOverlay();
        },
        onTrackLoaded: () => {
          if (stateEpoch === bindingEpoch && subtitleState.type === 'ready' && subtitleState.track.trackId === track.trackId && activeVideo === video) {
            bindingError = null;
            updateOverlay();
          }
        },
        onTrackLoadError: () => {
          if (stateEpoch === bindingEpoch && subtitleState.type === 'ready' && subtitleState.track.trackId === track.trackId && activeVideo === video) {
            bindingError = t("The subtitle track could not load. Retry attachment.");
            updateOverlay();
          }
        },
        logger: webVttTrackLogger,
      });

      if (settings.subtitleTimingOffsetSeconds !== 0) {
        console.info('extension.subtitle_timing_offset_applied', {
          youtubeVideoId: track.youtubeVideoId,
          trackId: track.trackId,
          offsetSeconds: settings.subtitleTimingOffsetSeconds,
        });
      }
    }

    function bindVideoStateListeners(video: HTMLVideoElement): void {
      activeVideo = video;

      const handleVideoPause = (): void => {
        if (studyPauseRequestVideo === video) {
          studyPauseRequestVideo = null;
          return;
        }

        studyPauseOwned = false;
      };
      const handleVideoPlay = (): void => {
        if (studyPauseRequestVideo === video) {
          studyPauseRequestVideo = null;
        }

        studyPauseOwned = false;
      };

      video.addEventListener('pause', handleVideoPause);
      video.addEventListener('play', handleVideoPlay);
      video.addEventListener('playing', handleVideoPlay);
      video.addEventListener('seeked', handleSeeked);

      stopVideoStateListeners = () => {
        video.removeEventListener('pause', handleVideoPause);
        video.removeEventListener('play', handleVideoPlay);
        video.removeEventListener('playing', handleVideoPlay);
        video.removeEventListener('seeked', handleSeeked);
      };
    }

    function handleSeeked(): void {
      cueHold.clear();
      const next =
        subtitleState.type === 'ready'
          ? cueForPlaybackTime(subtitleState.track, activeVideo?.currentTime ?? 0, settings.subtitleTimingOffsetSeconds)
          : null;
      if (next?.cueId === activeCue?.cueId) {
        return;
      }
      activeCue = next;
      updateOverlay();
    }

    function beginStudyHover(): void {
      clearStudyHoverRelease();
      studyPauseCycle += 1;
      studyHoverActive = true;
      pauseVideoForStudy();
    }

    // Moving between adjacent words fires leave then enter. Wait briefly so
    // playback does not resume and pause again between them.
    function endStudyHover(): void {
      studyHoverActive = false;
      clearStudyHoverRelease();
      studyHoverReleaseTimer = window.setTimeout(() => {
        studyHoverReleaseTimer = undefined;
        if (!disposed) releaseStudyPauseWhenIdle();
      }, STUDY_HOVER_RELEASE_DELAY_MS);
    }

    function clearStudyHoverRelease(): void {
      if (studyHoverReleaseTimer === undefined) return;
      window.clearTimeout(studyHoverReleaseTimer);
      studyHoverReleaseTimer = undefined;
    }

    function beginStudyFocus(): void {
      studyPauseCycle += 1;
      studyFocusActive = true;
      pauseVideoForStudy();
    }

    function endStudyFocus(): void {
      studyFocusActive = false;
      releaseStudyPauseWhenIdle();
    }

    function pauseVideoForStudy(): void {
      if (!settings.pauseOnWordHover || !activeVideo || activeVideo.paused || studyPauseOwned) {
        return;
      }

      studyPauseOwned = true;
      cueHold.pause();
      const video = activeVideo;
      studyPauseRequestVideo = video;
      try {
        video.pause();
      } catch {
        studyPauseRequestVideo = null;
        studyPauseOwned = false;
      }
    }

    function releaseStudyPauseWhenIdle(): void {
      if (studyHoverActive || studyFocusActive) {
        return;
      }

      releaseStudyPause();
    }

    function releaseStudyPause(): void {
      const shouldResume = studyPauseOwned;
      studyPauseRequestVideo = null;
      studyPauseOwned = false;
      cueHold.resume(activeCue, Boolean(activeVideo && !activeVideo.paused));

      if (!shouldResume || !activeVideo || !activeVideo.paused) {
        return;
      }

      const video = activeVideo;
      const cue = activeCue;
      const epoch = stateEpoch;
      const cycle = studyPauseCycle;
      const playResult = video.play();
      const canResumeHold = (): boolean =>
        activeVideo === video
        && stateEpoch === epoch
        && activeCue === cue
        && studyPauseCycle === cycle
        && !studyPauseOwned
        && !video.paused
        && !video.ended;

      if (playResult && typeof playResult.catch === 'function') {
        playResult.then(() => {
          if (!canResumeHold()) return;
          cueHold.resume(cue, true);
        }).catch((error: unknown) => {
          console.warn('extension.subtitle_study_resume_failed', {
            error: error instanceof Error ? error.message : t("Unknown resume error"),
          });
        });
      } else {
        if (canResumeHold()) {
          cueHold.resume(cue, true);
        }
      }
    }

    function replayCueFromShortcut(): void {
      const cue = activeCueFromState();

      if (!cue) {
        overlay.showActionStatus(t("No active cue to replay."), 'error');

        return;
      }

      replayCue(cue);
      overlay.showActionStatus(t("Replaying cue."), 'success');
    }

    function jumpToNeighborCue(direction: 'previous' | 'next'): void {
      if (subtitleState.type !== 'ready') {
        overlay.showActionStatus(t("No generated track is active."), 'error');

        return;
      }

      const cue = cueForNavigation({
        track: subtitleState.track,
        activeCue,
        currentTimeSeconds: typeof activeVideo?.currentTime === 'number' ? activeVideo.currentTime : null,
        timingOffsetSeconds: settings.subtitleTimingOffsetSeconds,
        direction,
      });

      if (!cue) {
        overlay.showActionStatus(t("No cue to navigate to."), 'error');

        return;
      }

      jumpToCue(cue);
      overlay.showActionStatus(direction === 'previous' ? t("Previous cue.") : t("Next cue."), 'success');
    }

    function activeCueFromState(): SubtitleCue | null {
      if (activeCue) {
        return activeCue;
      }

      if (subtitleState.type !== 'ready' || !activeVideo) {
        return null;
      }

      return cueForPlaybackTime(subtitleState.track, activeVideo.currentTime, settings.subtitleTimingOffsetSeconds);
    }

    function jumpToCue(cue: SubtitleCue): void {
      if (!activeVideo) {
        return;
      }

      activeVideo.currentTime = cueStartPlaybackSeconds(cue, settings.subtitleTimingOffsetSeconds);
      activeCue = cue;
      updateOverlay();
    }

    function replayCue(cue: SubtitleCue): void {
      if (!activeVideo) {
        return;
      }

      const sourceCue = subtitleState.type === 'ready'
        ? subtitleState.track.cues.find((candidate) => candidate.cueId === cue.cueId) ?? cue
        : cue;

      activeVideo.currentTime = cueStartPlaybackSeconds(sourceCue, settings.subtitleTimingOffsetSeconds);
      activeCue = sourceCue;
      updateOverlay();
      const playResult = activeVideo.play();

      if (playResult && typeof playResult.catch === 'function') {
        playResult.catch((error: unknown) => {
          console.warn('extension.subtitle_replay_failed', {
            cueId: cue.cueId,
            error: error instanceof Error ? error.message : t("Unknown replay error"),
          });
        });
      }
    }

    async function copyCueFromShortcut(): Promise<void> {
      const cue = activeCueFromState();

      if (!cue) {
        overlay.showActionStatus(t("No active cue to copy."), 'error');

        return;
      }

      if (await copyCueToClipboard(cue)) {
        overlay.showActionStatus(t("Cue copied."), 'success');
      } else {
        overlay.showActionStatus(t("Copy failed."), 'error');
      }
    }

    async function copyCueToClipboard(cue: SubtitleCue): Promise<boolean> {
      const clipboard = navigator.clipboard;

      if (!clipboard) {
        return false;
      }

      try {
        await clipboard.writeText(clipboardTextForCue(cue));

        return true;
      } catch (error) {
        console.warn('extension.subtitle_copy_failed', {
          cueId: cue.cueId,
          error: error instanceof Error ? error.message : t("Unknown clipboard error"),
        });

        return false;
      }
    }

    function clipboardTextForCue(cue: SubtitleCue): string {
      const lines = [cue.sourceText.trim()];
      const cueRomanization = cue.romanization?.trim();
      const translatedText = cue.translatedText.trim();

      if (settings.showRomanization && cueRomanization) {
        lines.push(cueRomanization);
      }

      if (settings.showTranslation && translatedText !== '' && translatedText !== cue.sourceText.trim()) {
        lines.push(translatedText);
      }

      return lines.join('\n');
    }

    async function updateSettingsFromShortcut(patch: Partial<ExtensionSettings>): Promise<boolean> {
      try {
        const response = (await browser.runtime.sendMessage({
          type: 'content.updateSettings',
          patch,
        })) as { ok?: boolean; settings?: ExtensionSettings; error?: string };

        if (response?.settings) {
          applySettings(createExtensionSettingsFromPartial(response.settings));

          return true;
        }

        throw new Error(response?.error ?? t("Unable to update extension settings."));
      } catch (error) {
        overlay.showActionStatus(
          error instanceof Error ? error.message : t("Unable to update extension settings."),
          'error',
        );

        return false;
      }
    }

    function currentVideoDurationSeconds(): number | undefined {
      const video = findActiveYoutubeVideo(document);
      const duration = video?.duration;

      if (typeof duration !== 'number' || !Number.isFinite(duration) || duration <= 0) {
        return undefined;
      }

      return Math.round(duration);
    }

    function currentPlayheadSeconds(): number | undefined {
      const video = findActiveYoutubeVideo(document);
      const currentTime = video?.currentTime;

      if (typeof currentTime !== 'number' || !Number.isFinite(currentTime) || currentTime < 0) {
        return undefined;
      }

      return Math.floor(currentTime);
    }

    function getCachedPrefetchedCaptions(
      videoId: string,
      sourceLanguage: ExtensionSettings['sourceLanguage'],
    ): PrefetchedCaptionsSnapshot | undefined {
      const key = `${videoId}:${sourceLanguage}`;
      if (cachedCaptionsEntry && cachedCaptionsEntry.key === key && cachedCaptionsEntry.settled) {
        return cachedCaptionsEntry.value;
      }

      return undefined;
    }

    function resolvePrefetchedCaptions(
      videoId: string,
      sourceLanguage: ExtensionSettings['sourceLanguage'],
    ): Promise<PrefetchedCaptionsSnapshot | undefined> {
      const key = `${videoId}:${sourceLanguage}`;
      if (cachedCaptionsEntry && cachedCaptionsEntry.key === key) {
        return cachedCaptionsEntry.promise;
      }

      const entry: NonNullable<typeof cachedCaptionsEntry> = {
        videoId,
        key,
        promise: Promise.resolve(undefined),
        settled: false,
        value: undefined,
      };

      entry.promise = findPlayerCaptionTrack(videoId, sourceLanguage)
        .then((captionTrack) => (captionTrack ? fetchCaptionTrackWebVtt(captionTrack) : undefined))
        .catch(() => undefined)
        .then((result) => {
          if (!disposed && cachedCaptionsEntry === entry) {
            if (result !== undefined) {
              entry.settled = true;
              entry.value = result;
            } else {
              cachedCaptionsEntry = null;
            }
          }

          return result;
        });

      cachedCaptionsEntry = entry;

      return entry.promise;
    }

    async function findPlayerCaptionTrack(
      videoId: string,
      requestedSource: ExtensionSettings['sourceLanguage'],
    ): Promise<{ kind?: string; languageCode: string; baseUrl: string } | undefined> {
      try {
        const bridgeResult = await requestMainWorldPlayerCaptions(videoId);
        let tracks = bridgeResult?.tracks;
        let defaultAudioLanguage = bridgeResult?.defaultAudioLanguage;

        if (!tracks || tracks.length === 0) {
          const globalPlayer = (window as unknown as {
            ytInitialPlayerResponse?: {
              videoDetails?: { videoId?: string };
              captions?: {
                playerCaptionsTracklistRenderer?: {
                  captionTracks?: Array<{ kind?: string; languageCode?: string; baseUrl?: string; vssId?: string }>;
                };
              };
              microformat?: {
                playerMicroformatRenderer?: { defaultAudioLanguage?: string };
              };
            };
          }).ytInitialPlayerResponse;

          if (globalPlayer?.videoDetails?.videoId === videoId) {
            defaultAudioLanguage = globalPlayer.microformat?.playerMicroformatRenderer?.defaultAudioLanguage;
            const rawTracks = globalPlayer.captions?.playerCaptionsTracklistRenderer?.captionTracks;
            if (Array.isArray(rawTracks)) {
              tracks = rawTracks.filter(
                (track): track is { kind?: string; languageCode: string; baseUrl: string; vssId?: string } =>
                  Boolean(track)
                  && typeof track.languageCode === 'string'
                  && track.languageCode !== ''
                  && typeof track.baseUrl === 'string'
                  && track.baseUrl.startsWith('https://www.youtube.com/api/timedtext'),
              );
            }
          }
        }

        if (!Array.isArray(tracks) || tracks.length === 0) {
          return undefined;
        }

        let expectedLanguage: string | undefined;
        if (requestedSource !== 'auto') {
          expectedLanguage = languageTag(requestedSource).toLowerCase();
        } else if (defaultAudioLanguage) {
          expectedLanguage = defaultAudioLanguage;
        } else {
          const asrTracks = tracks.filter((track) => track.kind === 'asr');
          if (asrTracks.length === 1) {
            expectedLanguage = asrTracks[0]?.languageCode;
          }
        }

        if (!expectedLanguage) {
          return undefined;
        }

        const matchingTracks = tracks.filter((track) => captionLanguageMatches(track.languageCode, expectedLanguage));

        // Non-ASR manual creator tracks ALWAYS take priority over auto-generated ASR tracks.
        return matchingTracks.find((track) => track.kind !== 'asr')
          ?? matchingTracks.find((track) => track.kind === 'asr');
      } catch {
        // Ignore unavailable player metadata.
      }

      return undefined;
    }

    function captionLanguageMatches(trackLanguage: string, expectedLanguage: string): boolean {
      const a = trackLanguage.trim().toLowerCase().split(/[-_]/)[0];
      const b = expectedLanguage.trim().toLowerCase().split(/[-_]/)[0];
      return Boolean(a && b && a === b);
    }

    function requestMainWorldPlayerCaptions(videoId: string): Promise<{
      tracks: Array<{ kind?: string; languageCode: string; baseUrl: string; vssId?: string }>;
      defaultAudioLanguage?: string;
    } | undefined> {
      return new Promise((resolve) => {
        const requestId = `${Date.now()}-${Math.random().toString(36).slice(2)}`;
        let settled = false;
        const finish = (value?: {
          tracks: Array<{ kind?: string; languageCode: string; baseUrl: string; vssId?: string }>;
          defaultAudioLanguage?: string;
        }): void => {
          if (settled) return;
          settled = true;
          window.clearTimeout(timer);
          window.removeEventListener('message', onMessage);
          resolve(value);
        };

        const onMessage = (event: MessageEvent): void => {
          if (event.source !== window || !event.data || typeof event.data !== 'object') return;
          const data = event.data as {
            channel?: unknown;
            type?: unknown;
            requestId?: unknown;
            videoId?: unknown;
            tracks?: unknown;
            defaultAudioLanguage?: unknown;
          };
          if (
            data.channel !== 'tse-youtube-player-bridge'
            || data.type !== 'captions-response'
            || data.requestId !== requestId
            || data.videoId !== videoId
          ) {
            return;
          }
          const tracks = Array.isArray(data.tracks)
            ? data.tracks.filter(
              (item): item is { kind?: string; languageCode: string; baseUrl: string; vssId?: string } =>
                Boolean(item)
                && typeof item === 'object'
                && (!('kind' in item) || (item as { kind?: unknown }).kind === undefined || typeof (item as { kind?: unknown }).kind === 'string')
                && typeof (item as { languageCode?: unknown }).languageCode === 'string'
                && typeof (item as { baseUrl?: unknown }).baseUrl === 'string'
                && (item as { baseUrl: string }).baseUrl.startsWith('https://www.youtube.com/api/timedtext'),
            )
            : [];
          finish({
            tracks,
            ...(typeof data.defaultAudioLanguage === 'string' ? { defaultAudioLanguage: data.defaultAudioLanguage } : {}),
          });
        };

        const timer = window.setTimeout(() => finish(undefined), 250);
        window.addEventListener('message', onMessage);
        window.postMessage(
          {
            channel: 'tse-youtube-player-bridge',
            type: 'get-captions',
            requestId,
            videoId,
          },
          window.location.origin,
        );
      });
    }

    async function fetchCaptionTrackWebVtt(track: {
      kind?: string;
      languageCode: string;
      baseUrl: string;
    }): Promise<PrefetchedCaptionsSnapshot | undefined> {
      const controller = new AbortController();
      const timeoutId = globalThis.setTimeout(() => controller.abort(), 1200);

      try {
        const url = new URL(track.baseUrl);
        url.searchParams.set('fmt', 'vtt');
        const response = await fetch(url.toString(), { signal: controller.signal });
        if (!response.ok) {
          return undefined;
        }

        const webVtt = await response.text();
        if (
          !webVtt.trimStart().startsWith('WEBVTT')
          || webVtt.length > MAX_PREFETCHED_WEBVTT_BYTES
          || new TextEncoder().encode(webVtt).byteLength > MAX_PREFETCHED_WEBVTT_BYTES
        ) {
          return undefined;
        }

        return {
          language: track.languageCode,
          webVtt,
          isAutoGenerated: track.kind === 'asr',
        };
      } catch {
        return undefined;
      } finally {
        globalThis.clearTimeout(timeoutId);
      }
    }

    async function enrichLearningToken(cue: SubtitleCue, token: LearningToken): Promise<void> {
      if (subtitleState.type !== 'ready' || hasLearningMetadata(token)) {
        return;
      }

      const key = tokenKey(cue.cueId, token.index);

      if (pendingTokenKeys.has(key)) {
        return;
      }

      const { trackId, youtubeVideoId, qualityTier } = subtitleState.track;
      const epoch = stateEpoch;
      const isCurrent = (): boolean => !disposed && epoch === stateEpoch
        && subtitleState.type === 'ready' && subtitleState.track.trackId === trackId
        && subtitleState.track.qualityTier === qualityTier
        && subtitleState.track.youtubeVideoId === youtubeVideoId
        && subtitleStateMatchesCurrentPage(subtitleState);

      pendingTokenKeys.add(key);
      failedTokenKeys.delete(key);
      updateOverlay();

      try {
        const response = (await browser.runtime.sendMessage({
          type: 'content.enrichLearningToken',
          youtubeVideoId,
          trackId,
          cueId: cue.cueId,
          tokenIndex: token.index,
        })) as { ok?: boolean; stale?: boolean; track?: TrackResponse; error?: string };

        if (!isCurrent()) return;

        if (response?.ok === false || !response?.track) {
          if (response?.stale) {
            pendingTokenKeys.delete(key);
            updateOverlay();
            return;
          }

          throw new Error(response?.error ?? t("Unable to generate word card."));
        }
        if (response.track.trackId !== trackId || response.track.youtubeVideoId !== youtubeVideoId) return;

        const enrichedToken = response.track.cues.find((candidate) => candidate.cueId === cue.cueId)
          ?.tokens.find((candidate) => candidate.index === token.index);
        if (!enrichedToken || enrichedToken.text !== token.text) throw new Error(t("Word card does not match the requested token."));
        if (subtitleState.type === 'ready') {
          applyEnrichedTrack(trackWithLearningToken(subtitleState.track, cue.cueId, enrichedToken), cue.cueId, key);
        }
      } catch (error) {
        if (!isCurrent()) return;
        console.warn('extension.learning_token_enrichment_failed', {
          trackId,
          cueId: cue.cueId,
          tokenIndex: token.index,
          error: error instanceof Error ? error.message : t("Unknown extension enrichment error"),
        });
        pendingTokenKeys.delete(key);
        failedTokenKeys.add(key);
        updateOverlay();
      }
    }

    function applyEnrichedTrack(track: TrackResponse, cueId: string, tokenKeyValue: string): void {
      subtitleState = {
        type: 'ready',
        track,
      };

      if (activeCue?.cueId === cueId) {
        activeCue = track.cues.find((candidate) => candidate.cueId === cueId) ?? activeCue;
      }

      pendingTokenKeys.delete(tokenKeyValue);
      failedTokenKeys.delete(tokenKeyValue);
      updateOverlay();
    }
  },
});
