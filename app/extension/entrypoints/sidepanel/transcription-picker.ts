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
  if (active === 'cohere_local') {
    const provider = settings.providers.cohere_local;
    const label = provider?.label && provider.label !== 'Cohere Transcribe 2 (2B)'
      ? provider.label
      : t('Cohere Transcribe 2 (2B)');
    const model = provider?.model || 'cohere-transcribe-2.0';
    return `${label} · ${model}`;
  }
  if (active === 'cohere_local_nano') {
    const provider = settings.providers.cohere_local_nano;
    const label = provider?.label && provider.label !== 'Cohere Transcribe 2 Nano'
      ? provider.label
      : t('Cohere Transcribe 2 Nano');
    const model = provider?.model || 'cohere-transcribe-2.0-nano';
    return `${label} · ${model}`;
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
            item.id === activeTx || Boolean(settings.providers[item.id]?.configured),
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
        const providerState = settings?.providers[id];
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
          } else {
            const baseUrl = providerState && 'baseUrl' in providerState && typeof providerState.baseUrl === 'string'
              ? providerState.baseUrl
              : '';
            hintEl.textContent = [providerState?.model || spec.defaultModel, baseUrl].filter(Boolean).join(' · ');
          }
        }

        const badge = root.querySelector<HTMLElement>(`[data-transcription-status="${id}"]`)!;
        const ok = Boolean(providerState?.configured);
        badge.classList.toggle('ok', ok);
        if (providerState === undefined) {
          badge.textContent = '—';
        } else {
          badge.textContent = ok ? `✓ ${t('Ready')}` : (spec.customEndpoint ? t('Not configured') : t('No key'));
        }
      }

      const activeState = settings?.providers[activeTx];
      const missing = activeState !== undefined && !activeState.configured;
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
