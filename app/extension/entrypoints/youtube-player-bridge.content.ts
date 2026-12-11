interface PlayerCaptionTrack {
  kind?: string;
  languageCode?: string;
  baseUrl?: string;
  vssId?: string;
  isTranslatable?: boolean;
}

interface PlayerAudioTrack {
  defaultCaptionTrackIndex?: number;
  audioTrackId?: string;
}

interface PlayerResponseShape {
  videoDetails?: {
    videoId?: string;
  };
  captions?: {
    playerCaptionsTracklistRenderer?: {
      captionTracks?: PlayerCaptionTrack[];
      audioTracks?: PlayerAudioTrack[];
    };
  };
  microformat?: {
    playerMicroformatRenderer?: {
      defaultAudioLanguage?: string;
    };
  };
}

export default defineContentScript({
  matches: ['*://*.youtube.com/*'],
  world: 'MAIN',
  runAt: 'document_start',
  main() {
    window.addEventListener('message', (event: MessageEvent) => {
      if (event.source !== window || !event.data || typeof event.data !== 'object') {
        return;
      }

      const payload = event.data as {
        channel?: unknown;
        type?: unknown;
        requestId?: unknown;
        videoId?: unknown;
      };

      if (payload.channel !== 'tse-youtube-player-bridge' || payload.type !== 'get-captions') {
        return;
      }

      const requestedVideoId = typeof payload.videoId === 'string' ? payload.videoId : '';
      const requestId = typeof payload.requestId === 'string' ? payload.requestId : '';

      let tracks: Array<{ kind?: string; languageCode: string; baseUrl: string; vssId?: string }> = [];
      let defaultAudioLanguage: string | undefined;

      try {
        const player = document.querySelector('#movie_player') as { getPlayerResponse?: () => unknown } | null;
        const raw = (
          typeof player?.getPlayerResponse === 'function' ? player.getPlayerResponse() : undefined
        ) ?? (window as unknown as { ytInitialPlayerResponse?: unknown }).ytInitialPlayerResponse;

        const response = raw && typeof raw === 'object' ? (raw as PlayerResponseShape) : undefined;
        const responseVideoId = response?.videoDetails?.videoId;

        if (requestedVideoId !== '' && responseVideoId === requestedVideoId) {
          defaultAudioLanguage = response?.microformat?.playerMicroformatRenderer?.defaultAudioLanguage;
          const renderer = response?.captions?.playerCaptionsTracklistRenderer;
          const rawTracks = renderer?.captionTracks;

          if (Array.isArray(rawTracks)) {
            tracks = rawTracks
              .filter(
                (track): track is PlayerCaptionTrack & { languageCode: string; baseUrl: string } =>
                  Boolean(track)
                  && typeof track.languageCode === 'string'
                  && track.languageCode !== ''
                  && typeof track.baseUrl === 'string'
                  && track.baseUrl.startsWith('https://www.youtube.com/api/timedtext'),
              )
              .map((track) => ({
                ...(typeof track.kind === 'string' ? { kind: track.kind } : {}),
                languageCode: track.languageCode,
                baseUrl: track.baseUrl,
                ...(typeof track.vssId === 'string' ? { vssId: track.vssId } : {}),
              }));
          }
        }
      } catch {
        tracks = [];
      }

      window.postMessage(
        {
          channel: 'tse-youtube-player-bridge',
          type: 'captions-response',
          requestId,
          videoId: requestedVideoId,
          tracks,
          ...(defaultAudioLanguage ? { defaultAudioLanguage } : {}),
        },
        window.location.origin,
      );
    });
  },
});
