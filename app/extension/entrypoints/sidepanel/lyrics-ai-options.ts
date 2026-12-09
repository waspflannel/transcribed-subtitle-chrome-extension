import type { LyricsCorrectionRequest, SubtitleJobHistoryItem } from '../../utils/contracts';
import type { PanelState } from '../../utils/messages';
import { aiSelectionLabel } from '../../utils/settings-model';
import { t } from '../../utils/i18n';
import { analysisReadiness, bindAiPicker, type AiPickerSelection } from './ai-picker';

type Selection = Pick<SubtitleJobHistoryItem, 'aiProvider' | 'aiModel' | 'aiFastMode'>;

export function correctionAiLabel(selection: Partial<Selection>): string {
  if (!selection.aiProvider || !selection.aiModel) return '';
  return `${aiSelectionLabel(selection.aiProvider, selection.aiModel)}${selection.aiFastMode ? ` · ${t('Fast mode')}` : ''}`;
}

export function bindLyricsAiOptions(
  root: HTMLElement,
  onChange: () => void,
  onOpenSettings?: () => void,
) {
  const pickerHost = root.querySelector<HTMLElement>('[data-lyrics-ai-picker]')!;
  // The summary sits on the AI row of the correction form; the options live in their own sheet.
  const summary = root.ownerDocument.querySelector<HTMLElement>('[data-lyrics-ai-summary]')!;

  let latest: PanelState | null = null;
  let context = '';
  let selection: AiPickerSelection | null = null;
  let changed = false;
  let busy = false;
  let savedJobs: SubtitleJobHistoryItem[] = [];

  const draw = (): void => {
    picker.render(latest, selection, busy);
    summary.textContent = selection && selection.aiProvider !== 'local_fast_translator' && selection.aiProvider !== 'local_hy_translator'
      ? correctionAiLabel({ aiProvider: selection.aiProvider, aiModel: selection.aiModel, aiFastMode: selection.aiFastMode })
      : t('Uses this generation’s saved AI settings.');
  };

  const picker = bindAiPicker(pickerHost, {
    radioName: 'lyricsAiProvider',
    mode: 'lyrics',
    onChange(next) {
      if (next.aiProvider === 'local_fast_translator' || next.aiProvider === 'local_hy_translator') return;
      selection = next;
      changed = true;
      draw();
      onChange();
    },
    onOpenSettings,
  });

  const render = (state: PanelState, disabled: boolean): void => {
    latest = state;
    busy = disabled;
    const track = state.subtitleState.type === 'ready' ? state.subtitleState.track : null;
    const nextContext = track ? `${state.backendUrl}:${state.activeTabId}:${track.jobId}:${track.trackId}` : '';
    if (nextContext !== context) {
      context = nextContext;
      selection = null;
      changed = false;
    }
    if (!changed && track) {
      const job = savedJobs.find(job => job.jobId === track.jobId) ?? state.jobHistory.find(job => job.jobId === track.jobId);
      if (job) selection = { aiProvider: job.aiProvider, aiModel: job.aiModel, aiFastMode: job.aiFastMode ?? false };
    }
    draw();
  };

  return {
    render,
    ready: () => !analysisReadiness(selection, latest, 'lyrics').message,
    readinessMessage: () => analysisReadiness(selection, latest, 'lyrics').message,
    setSavedJobs(jobs: SubtitleJobHistoryItem[]): void {
      savedJobs = jobs;
      if (latest) render(latest, busy);
      onChange();
    },
    payload(): Pick<LyricsCorrectionRequest, 'aiProvider' | 'aiModel' | 'aiFastMode'> {
      if (!changed || !selection || selection.aiProvider === 'local_fast_translator' || selection.aiProvider === 'local_hy_translator') return {};
      return {
        aiProvider: selection.aiProvider,
        ...(selection.aiProvider === 'codex' || selection.aiProvider === 'anthropic'
          ? { aiModel: selection.aiModel, aiFastMode: selection.aiFastMode ?? false }
          : selection.aiProvider === 'claude' ? { aiModel: selection.aiModel } : {}),
      };
    },
  };
}
