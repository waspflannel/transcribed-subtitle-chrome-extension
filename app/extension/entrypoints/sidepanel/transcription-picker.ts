import { interfaceLocale, t } from '../../utils/i18n';
import type { UpdateInstanceSettings } from '../../utils/contracts';
import type { PanelState } from '../../utils/messages';
import { TRANSCRIPTION_ENGINES, type TranscriptionProviderId } from '../../utils/settings-model';

export interface TranscriptionPickerHandle {
  render(state: PanelState | null, disabled: boolean): void;
}

export function transcriptionSummaryLabel(state: PanelState | null): string {
  const settings = state?.instanceSettings;
  if (!settings) return '—';
  const active = settings.transcriptionProvider ?? 'elevenlabs';
  if (active === 'cohere_local') {
    const model = settings.cohereLocal?.model === 'cohere-transcribe-2.0' ? '2.0' : '2.0 Nano';
    return t('Cohere {model}', { model });
  }
  if (active === 'gemini_transcribe') {
    const model = settings.providers.gemini_transcribe?.model || 'gemini-transcribe-1';
    return `${t('Gemini Transcribe 1')} · ${model}`;
  }
  if (active === 'whisper_compatible') {
    const provider = settings.providers.whisper_compatible;
    const label = provider?.label && provider.label !== 'OpenAI Whisper'
      ? provider.label
      : t('OpenAI Whisper');
    return provider?.model ? `${label} · ${provider.model}` : label;
  }
  const model = settings.providers.elevenlabs?.model || 'scribe_v3';
  return `${t('ElevenLabs')} · ${model}`;
}

export function bindTranscriptionPicker(
  root: HTMLElement,
  options: {
    radioName: string;
    onChange: (patch: Pick<UpdateInstanceSettings, 'transcriptionProvider' | 'cohereModel'>) => void;
    onOpenSettings?: () => void;
  },
): TranscriptionPickerHandle {
  const doc = root.ownerDocument;
  const prefix = options.radioName;

  root.innerHTML = `
    <div class="ai-section" data-transcription-section>
      <p class="micro ai-section-label" data-i18n="Audio transcription">${t('Audio transcription')}</p>
      <fieldset class="provider-list" data-transcription-picker>
        <legend class="sr-only" data-i18n="Audio transcription">${t('Audio transcription')}</legend>
      </fieldset>
      <div class="stack" data-picker-cohere-options hidden>
        <div class="seg full" role="group" aria-label="Cohere model" data-i18n-aria-label="Cohere model" data-picker-cohere-model-group>
          <button type="button" data-picker-cohere-model="cohere-transcribe-2.0-nano" aria-pressed="true" data-i18n="2.0 Nano (Fast)">${t('2.0 Nano (Fast)')}</button>
          <button type="button" data-picker-cohere-model="cohere-transcribe-2.0" aria-pressed="false" data-i18n="2.0 (2B)">${t('2.0 (2B)')}</button>
        </div>
        <p class="microcopy" data-picker-cohere-status></p>
      </div>
      ${options.onOpenSettings ? `
        <button type="button" class="link-button add-provider-link" data-action="open-settings" data-i18n="Manage providers">${t('Manage providers')}</button>
      ` : ''}
      <div class="readiness-row" data-transcription-readiness hidden>
        <p class="error-copy" data-transcription-readiness-text role="status"></p>
        <button type="button" class="link-button" data-action="open-settings" data-i18n="Open provider settings">${t('Open provider settings')}</button>
      </div>
    </div>
  `;

  const transcriptionList = root.querySelector<HTMLFieldSetElement>('[data-transcription-picker]')!;
  const cohereOptions = root.querySelector<HTMLElement>('[data-picker-cohere-options]')!;
  const cohereModelButtons = root.querySelectorAll<HTMLButtonElement>('[data-picker-cohere-model]');
  const cohereStatus = root.querySelector<HTMLElement>('[data-picker-cohere-status]')!;
  const transcriptionReadiness = root.querySelector<HTMLElement>('[data-transcription-readiness]')!;
  const transcriptionReadinessText = root.querySelector<HTMLElement>('[data-transcription-readiness-text]')!;

  let busy = false;
  let renderedTxKey = '';
  let txRadios: HTMLInputElement[] = [];

  transcriptionList.addEventListener('change', event => {
    const target = event.target;
    if (!(target instanceof HTMLInputElement) || target.name !== prefix || !target.checked || busy) return;
    options.onChange({ transcriptionProvider: target.value as TranscriptionProviderId });
  });

  for (const button of cohereModelButtons) {
    button.addEventListener('click', () => {
      const model = button.dataset.pickerCohereModel as 'cohere-transcribe-2.0' | 'cohere-transcribe-2.0-nano' | undefined;
      if (!model || busy) return;
      options.onChange({ transcriptionProvider: 'cohere_local', cohereModel: model });
    });
  }

  if (options.onOpenSettings) {
    for (const btn of root.querySelectorAll<HTMLButtonElement>('[data-action="open-settings"]')) {
      btn.addEventListener('click', () => options.onOpenSettings?.());
    }
  }

  return {
    render(state, disabled): void {
      busy = disabled;
      const settings = state?.instanceSettings;
      const activeTx: TranscriptionProviderId = settings?.transcriptionProvider ?? 'elevenlabs';
      const visibleTx = !settings
        ? TRANSCRIPTION_ENGINES.filter(item => item.id === 'elevenlabs')
        : TRANSCRIPTION_ENGINES.filter(item =>
            item.id === activeTx || Boolean(item.id === 'cohere_local'
              ? settings.cohereLocal?.available
              : settings.providers[item.id]?.configured),
          );

      const txKey = JSON.stringify([interfaceLocale(), visibleTx.map(item => item.id)]);
      if (txKey !== renderedTxKey) {
        renderedTxKey = txKey;
        const legend = transcriptionList.querySelector('legend')!;
        transcriptionList.replaceChildren(legend);
        for (const item of visibleTx) {
          const card = doc.createElement('label');
          card.className = 'provider-option';
          card.dataset.transcriptionCard = item.id;
          card.innerHTML = `
            <input type="radio" name="${prefix}" value="${item.id}">
            <span class="provider-main">
              <b data-transcription-title="${item.id}" data-i18n="${item.label}">${t(item.label)}</b>
              <small data-transcription-hint="${item.id}" data-i18n="${item.hint}">${t(item.hint)}</small>
            </span>
            <span class="row-status" data-transcription-status="${item.id}">—</span>
          `;
          transcriptionList.append(card);
        }
        txRadios = [...transcriptionList.querySelectorAll<HTMLInputElement>(`input[name="${prefix}"]`)];
      }

      for (const radio of txRadios) {
        const id = radio.value as TranscriptionProviderId;
        const spec = TRANSCRIPTION_ENGINES.find(item => item.id === id)!;
        const providerState = id === 'cohere_local'
          ? settings?.cohereLocal
          : settings?.providers[id];
        radio.checked = activeTx === id;
        radio.disabled = disabled;

        const titleEl = root.querySelector<HTMLElement>(`[data-transcription-title="${id}"]`);
        const customLabel = providerState && 'label' in providerState && typeof providerState.label === 'string'
          ? providerState.label.trim()
          : '';
        if (titleEl) titleEl.textContent = spec.customEndpoint && customLabel ? customLabel : t(spec.label);

        const hintEl = root.querySelector<HTMLElement>(`[data-transcription-hint="${id}"]`);
        if (hintEl) {
          if (id === 'elevenlabs') {
            hintEl.textContent = `${providerState?.model || 'scribe_v3'} · ${t('API key')}`;
          } else if (id === 'gemini_transcribe') {
            hintEl.textContent = `${providerState?.model || 'gemini-transcribe-1'} · ${t('API key')}`;
          } else if (id === 'cohere_local') {
            const modelLabel = providerState?.model || t('Local ASR sidecar');
            const cohereState = settings?.cohereLocal;
            hintEl.textContent = cohereState?.configured && cohereState.loaded === false
              ? `${modelLabel} · ${t('Standby (loads on generate)')}`
              : modelLabel;
          } else {
            const baseUrl = providerState && 'baseUrl' in providerState && typeof providerState.baseUrl === 'string'
              ? providerState.baseUrl
              : '';
            hintEl.textContent = [providerState?.model || 'whisper-1', baseUrl].filter(Boolean).join(' · ');
          }
        }

        const badge = root.querySelector<HTMLElement>(`[data-transcription-status="${id}"]`)!;
        const ok = Boolean(providerState?.configured);
        badge.classList.toggle('ok', ok);
        if (providerState === undefined) {
          badge.textContent = '—';
        } else if (id === 'cohere_local') {
          const loaded = settings?.cohereLocal?.loaded;
          badge.textContent = !ok
            ? t('Offline')
            : loaded === false
              ? `✓ ${t('Standby')}`
              : loaded === true
                ? `✓ ${t('Loaded')}`
                : `✓ ${t('Ready')}`;
        } else {
          badge.textContent = ok ? `✓ ${t('Ready')}` : t('No key');
        }
      }

      const cohere = settings?.cohereLocal;
      cohereOptions.hidden = activeTx !== 'cohere_local';
      for (const button of cohereModelButtons) {
        button.disabled = disabled;
        button.setAttribute('aria-pressed', String(button.dataset.pickerCohereModel === (cohere?.model ?? 'cohere-transcribe-2.0-nano')));
      }
      if (!cohereOptions.hidden) {
        const fallbackSuffix = settings?.providers.elevenlabs.configured ? ` ${t('(ElevenLabs fallback active for others)')}` : '';
        if (!cohere?.configured) {
          cohereStatus.textContent = t('Start local Cohere ASR sidecar (-WithLocalAsr) or switch to ElevenLabs.');
        } else if (cohere.loaded === false) {
          cohereStatus.textContent = t('Local sidecar in standby ({backend}/{device}) · loads on generate · 14 native languages.', {
            backend: cohere.backend ?? 'auto',
            device: cohere.device ?? 'cpu',
          }) + fallbackSuffix;
        } else {
          cohereStatus.textContent = t('Local sidecar ready ({backend}/{device}) · 14 native languages.', {
            backend: cohere.backend ?? 'auto',
            device: cohere.device ?? 'cpu',
          }) + fallbackSuffix;
        }
      }

      const activeState = activeTx === 'cohere_local'
        ? settings?.cohereLocal
        : settings?.providers[activeTx];
      const missing = activeState !== undefined && !activeState.configured
        && !(activeTx === 'cohere_local' && settings?.providers.elevenlabs.configured);
      transcriptionReadiness.hidden = !missing;
      transcriptionReadinessText.textContent = missing
        ? (activeTx === 'elevenlabs'
          ? t('Add an ElevenLabs API key in Settings before generating subtitles.')
          : activeTx === 'gemini_transcribe'
            ? t('Add a Google Gemini API key in Settings before generating subtitles.')
            : t('Configure an audio transcription provider in Settings before generating subtitles.'))
        : '';
    },
  };
}
