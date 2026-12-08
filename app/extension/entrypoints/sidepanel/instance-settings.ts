import { interfaceLocale, t } from '../../utils/i18n';
import type { PanelState } from '../../utils/messages';
import type { InstanceSettings, UpdateInstanceSettings } from '../../utils/contracts';
import { escapeHtml } from '../../utils/html';
import {
  API_PROVIDERS,
  isLoopbackEndpointUrl,
  TRANSCRIPTION_PROVIDERS,
  type ApiProviderId,
  type TranscriptionProviderId,
} from '../../utils/settings-model';

type KeyProvider = AnyProviderSpec['id'] | 'claude';
type AnyProviderSpec = (typeof API_PROVIDERS)[number] | (typeof TRANSCRIPTION_PROVIDERS)[number];
type ProviderPatchFields = {
  apiKey?: string | null;
  model?: string | null;
  baseUrl?: string | null;
  label?: string | null;
};

export function bindInstanceSettings(
  root: Document,
  save: (patch: UpdateInstanceSettings) => Promise<boolean>,
): { render(state: PanelState): void } {
  const transcriptionHost = root.querySelector<HTMLElement>('[data-transcription-providers]')!;
  const addTxDisclosure = root.querySelector<HTMLDetailsElement>('[data-add-transcription-disclosure]')!;
  const addTxForm = root.querySelector<HTMLFormElement>('[data-add-transcription-form]')!;
  const configuredHost = root.querySelector<HTMLElement>('[data-configured-providers]')!;
  const addDisclosure = root.querySelector<HTMLDetailsElement>('[data-add-provider-disclosure]')!;
  const addForm = root.querySelector<HTMLFormElement>('[data-add-provider-form]')!;
  const claudeTokenSlot = root.querySelector<HTMLElement>('[data-claude-token-slot]')!;
  const claudeCliMissing = root.querySelector<HTMLElement>('[data-claude-cli-missing]')!;
  const status = root.querySelector<HTMLElement>('[data-instance-settings-status]')!;
  const retentionForm = root.querySelector<HTMLFormElement>('[data-retention-form]')!;
  const retentionInput = retentionForm.elements.namedItem('retentionDays') as HTMLInputElement;
  const retentionStatus = root.querySelector<HTMLElement>('[data-retention-status]')!;
  const address = root.querySelector<HTMLElement>('[data-backend-url]')!;

  const transcriptionSummary = root.querySelector<HTMLElement>('[data-transcription-summary]');
  const transcriptionBadge = root.querySelector<HTMLElement>('[data-transcription-badge]');
  const cohereModelGroup = root.querySelector<HTMLElement>('[data-cohere-model-group]');
  const cohereStatus = root.querySelector<HTMLElement>('[data-cohere-status]');
  const transcriptionButtons = root.querySelectorAll<HTMLButtonElement>('[data-transcription-choice]');
  const cohereModelButtons = root.querySelectorAll<HTMLButtonElement>('[data-cohere-model]');
  let busy = false;
  let loadError: string | undefined;
  let retentionDirty = false;
  let latestInstanceSettings: InstanceSettings | undefined;
  const dirtyFields = new Set<string>();

  const setBusy = (next: boolean): void => {
    busy = next;
    for (const button of root.querySelectorAll<HTMLButtonElement>(
      '[data-provider-form] button, [data-add-provider-form] button, [data-add-transcription-form] button, [data-retention-form] button, [data-transcription-choice], [data-cohere-model]',
    )) {
      button.disabled = next;
    }
  };

  for (const button of transcriptionButtons) {
    button.addEventListener('click', async () => {
      const choice = button.dataset.transcriptionChoice as TranscriptionProviderId | undefined;
      if (!choice || busy) return;
      setBusy(true);
      try {
        await save({ transcriptionProvider: choice });
      } finally {
        setBusy(false);
      }
    });
  }
  for (const button of cohereModelButtons) {
    button.addEventListener('click', async () => {
      const model = button.dataset.cohereModel as 'cohere-transcribe-2.0' | 'cohere-transcribe-2.0-nano' | undefined;
      if (!model || busy) return;
      setBusy(true);
      try {
        await save({ transcriptionProvider: 'cohere_local', cohereModel: model });
      } finally {
        setBusy(false);
      }
    });
  }
  const submitProviderPatch = async (
    provider: KeyProvider,
    fields: ProviderPatchFields,
    successMessage: string,
    clearInputs?: HTMLInputElement[],
    extraPatch?: Partial<UpdateInstanceSettings>,
  ): Promise<boolean> => {
    if (busy) return false;
    setBusy(true);
    const patch: UpdateInstanceSettings = {
      ...extraPatch,
      providers: { [provider]: fields },
    };
    for (const input of clearInputs ?? []) input.value = '';
    try {
      const ok = await save(patch);
      status.textContent = ok ? t(successMessage) : t('Could not save settings. Re-enter keys to try again.');
      return ok;
    } finally {
      // Credentials only exist in this submission and never enter extension storage.
      for (const entry of Object.values(patch.providers ?? {})) if (entry) delete entry.apiKey;
      setBusy(false);
    }
  };

  const syncKeyRequirement = (
    spec: AnyProviderSpec,
    keyInput: HTMLInputElement,
    baseUrlInput: HTMLInputElement | null,
    isEditRow: boolean,
  ): void => {
    const loopback = Boolean(spec.customEndpoint && baseUrlInput && isLoopbackEndpointUrl(baseUrlInput.value));
    keyInput.required = !isEditRow && !loopback;
    if (isEditRow) {
      keyInput.placeholder = t('Leave blank to keep saved key');
    } else {
      keyInput.placeholder = loopback ? t('Optional for local servers') : t('Paste API key');
    }
  };

  const bindAddSection = (options: {
    specs: readonly AnyProviderSpec[];
    disclosure: HTMLDetailsElement;
    form: HTMLFormElement;
    defaultId: KeyProvider;
    setActiveTranscription?: boolean;
  }): { render(settings: InstanceSettings | undefined): void } => {
    const select = options.form.elements.namedItem('provider') as HTMLSelectElement;
    const endpointWrap = options.form.querySelector<HTMLElement>('[data-add-endpoint-wrap], [data-add-tx-endpoint-wrap]');
    const labelInput = options.form.elements.namedItem('label') as HTMLInputElement | null;
    const baseUrlInput = options.form.elements.namedItem('baseUrl') as HTMLInputElement | null;
    const modelWrap = options.form.querySelector<HTMLElement>('[data-add-model-wrap]');
    const modelInput = options.form.elements.namedItem('model') as HTMLInputElement | null;
    const keyInput = options.form.elements.namedItem('apiKey') as HTMLInputElement;

    let optionsKey = '';
    let dirtyModel = false;
    let dirtyLabel = false;
    let dirtyBaseUrl = false;

    const currentSpec = (): AnyProviderSpec =>
      options.specs.find(item => item.id === select.value) ?? options.specs[0]!;

    const syncOptions = (): void => {
      const nextKey = JSON.stringify([
        interfaceLocale(),
        options.specs.map(item => [item.id, Boolean(latestInstanceSettings?.providers[item.id]?.configured)]),
      ]);
      if (nextKey === optionsKey) return;
      optionsKey = nextKey;
      const selected = select.value || options.defaultId;
      select.replaceChildren();
      for (const item of options.specs) {
        const configured = Boolean(latestInstanceSettings?.providers[item.id]?.configured);
        const option = root.createElement('option');
        option.value = item.id;
        option.textContent = configured ? `${t(item.label)} (${t('Ready')})` : t(item.label);
        select.append(option);
      }
      select.value = options.specs.some(item => item.id === selected) ? selected : options.defaultId;
    };

    const syncFields = (): void => {
      const spec = currentSpec();
      const providerState = latestInstanceSettings?.providers[spec.id];
      if (endpointWrap) endpointWrap.hidden = !spec.customEndpoint;
      if (modelWrap) modelWrap.hidden = !spec.customizableModel;

      if (spec.customEndpoint) {
        const rawLabel = providerState && 'label' in providerState && typeof providerState.label === 'string'
          ? providerState.label.trim()
          : '';
        const savedLabel = rawLabel && !['Custom', 'OpenAI Whisper'].includes(rawLabel) ? rawLabel : '';
        const savedBaseUrl = providerState && 'baseUrl' in providerState && typeof providerState.baseUrl === 'string'
          ? providerState.baseUrl
          : ('defaultBaseUrl' in spec ? spec.defaultBaseUrl ?? '' : '');
        if (labelInput && !dirtyLabel) labelInput.value = savedLabel;
        if (baseUrlInput) {
          baseUrlInput.required = true;
          if (!dirtyBaseUrl) baseUrlInput.value = savedBaseUrl;
        }
      } else {
        if (labelInput && !dirtyLabel) labelInput.value = '';
        if (baseUrlInput) {
          baseUrlInput.required = false;
          if (!dirtyBaseUrl) baseUrlInput.value = '';
        }
      }

      if (modelInput) {
        if (!spec.customizableModel) {
          modelInput.value = '';
        } else {
          const currentModel = providerState && 'model' in providerState && typeof providerState.model === 'string'
            ? providerState.model
            : spec.defaultModel;
          modelInput.placeholder = spec.defaultModel || 'desired-model-slug';
          if (!dirtyModel) modelInput.value = currentModel || spec.defaultModel;
        }
      }

      syncKeyRequirement(spec, keyInput, baseUrlInput, false);
    };

    syncOptions();
    syncFields();

    select.addEventListener('change', () => {
      dirtyModel = false;
      dirtyLabel = false;
      dirtyBaseUrl = false;
      syncFields();
    });
    labelInput?.addEventListener('input', () => { dirtyLabel = true; });
    baseUrlInput?.addEventListener('input', () => {
      dirtyBaseUrl = true;
      syncKeyRequirement(currentSpec(), keyInput, baseUrlInput, false);
    });
    modelInput?.addEventListener('input', () => { dirtyModel = true; });

    options.form.addEventListener('submit', async event => {
      event.preventDefault();
      const spec = currentSpec();
      const apiKey = keyInput.value.trim();
      const baseUrl = spec.customEndpoint ? (baseUrlInput?.value.trim() ?? '') : '';
      const loopback = spec.customEndpoint && isLoopbackEndpointUrl(baseUrl);
      if (spec.customEndpoint && !baseUrl) {
        baseUrlInput?.reportValidity?.();
        return;
      }
      if (!loopback && !apiKey) {
        keyInput.reportValidity?.();
        return;
      }

      const fields: ProviderPatchFields = {};
      if (apiKey) fields.apiKey = apiKey;
      if (spec.customEndpoint) {
        fields.baseUrl = baseUrl;
        const labelVal = labelInput?.value.trim() ?? '';
        fields.label = labelVal === '' ? null : labelVal;
      }
      if (spec.customizableModel && modelInput) {
        const rawModel = modelInput.value.trim();
        fields.model = rawModel === '' ? null : rawModel;
      }

      const extraPatch = options.setActiveTranscription
        ? { transcriptionProvider: spec.id as TranscriptionProviderId }
        : undefined;
      const ok = await submitProviderPatch(spec.id, fields, 'Provider added.', [keyInput], extraPatch);
      if (ok) {
        dirtyModel = false;
        dirtyLabel = false;
        dirtyBaseUrl = false;
        options.disclosure.open = false;
      }
    });

    return {
      render(): void {
        syncOptions();
        syncFields();
      },
    };
  };

  const bindConfiguredList = (options: {
    host: HTMLElement;
    specs: readonly AnyProviderSpec[];
    emptyDatasetKey: 'emptyTranscriptionProviders' | 'emptyProviders';
    emptyMessage: string;
  }): { render(settings: InstanceSettings): void } => {
    let listKey = '';

    const dirtyKey = (providerId: string, field: string): string => `${providerId}:${field}`;

    return {
      render(settings): void {
        const configuredSpecs = options.specs.filter(item => settings.providers[item.id]?.configured);
        const nextKey = JSON.stringify([interfaceLocale(), configuredSpecs.map(item => item.id)]);
        if (nextKey !== listKey) {
          listKey = nextKey;
          options.host.replaceChildren();
          if (configuredSpecs.length === 0) {
            const empty = root.createElement('p');
            empty.className = 'empty-providers';
            empty.dataset[options.emptyDatasetKey] = '';
            empty.dataset.i18n = options.emptyMessage;
            empty.textContent = t(options.emptyMessage);
            options.host.append(empty);
          } else {
            for (const spec of configuredSpecs) {
              const row = root.createElement('details');
              row.className = 'prow provider-field';
              row.dataset.providerRow = spec.id;
              const endpointFields = spec.customEndpoint
                ? `<label class="field" for="${spec.id}Label"><span data-i18n="Name">${escapeHtml(t('Name'))}</span><input id="${spec.id}Label" type="text" name="${spec.id}Label" maxlength="60" autocomplete="off" spellcheck="false"></label>
                   <label class="field" for="${spec.id}BaseUrl"><span data-i18n="Base URL">${escapeHtml(t('Base URL'))}</span><input id="${spec.id}BaseUrl" type="url" name="${spec.id}BaseUrl" maxlength="512" autocomplete="off" spellcheck="false" required></label>`
                : '';
              const modelField = spec.customizableModel
                ? `<label class="field" for="${spec.id}Model"><span data-i18n="desired-model-slug">${escapeHtml(t('desired-model-slug'))}</span><input id="${spec.id}Model" type="text" name="${spec.id}Model" placeholder="${escapeHtml(spec.defaultModel || 'desired-model-slug')}" maxlength="128" autocomplete="off" spellcheck="false"></label>`
                : '';
              row.innerHTML = `<summary class="row"><span class="row-key"><b data-provider-title="${spec.id}" data-i18n="${escapeHtml(spec.label)}">${escapeHtml(t(spec.label))}</b><small data-provider-subtitle="${spec.id}"></small></span><span class="spacer"></span>
                  <span class="row-status"><span data-provider-status="${spec.id}" role="img">✓</span><span data-provider-label="${spec.id}">${escapeHtml(t('Ready'))}</span></span><span class="chev" data-icon="chevron" aria-hidden="true"></span></summary>
                <form class="prow-body" data-provider-form="${spec.id}">
                  ${endpointFields}
                  ${modelField}
                  <label class="field" for="${spec.id}Key"><span data-i18n="API key">${escapeHtml(t('API key'))}</span><input id="${spec.id}Key" type="password" name="${spec.id}Key" autocomplete="new-password" maxlength="4096" placeholder="${escapeHtml(t('Leave blank to keep saved key'))}" data-i18n-placeholder="Leave blank to keep saved key"></label>
                  <div class="hstack"><button type="submit" class="btn sm" data-i18n="Save changes">${escapeHtml(t('Save changes'))}</button>
                    <button type="button" class="btn sm danger provider-remove" data-provider-remove="${spec.id}" name="${spec.id}Clear" data-i18n="Remove">${escapeHtml(t('Remove'))}</button></div>
                </form>`;

              const form = row.querySelector<HTMLFormElement>(`[data-provider-form="${spec.id}"]`)!;
              const keyInput = form.querySelector<HTMLInputElement>(`#${spec.id}Key`)!;
              const labelInput = form.querySelector<HTMLInputElement>(`#${spec.id}Label`);
              const baseUrlInput = form.querySelector<HTMLInputElement>(`#${spec.id}BaseUrl`);
              const modelInput = form.querySelector<HTMLInputElement>(`#${spec.id}Model`);
              const remove = form.querySelector<HTMLButtonElement>(`[data-provider-remove="${spec.id}"]`)!;
              remove.setAttribute('aria-label', `${t('Remove')}: ${t(spec.label)}`);

              labelInput?.addEventListener('input', () => dirtyFields.add(dirtyKey(spec.id, 'label')));
              baseUrlInput?.addEventListener('input', () => dirtyFields.add(dirtyKey(spec.id, 'baseUrl')));
              modelInput?.addEventListener('input', () => dirtyFields.add(dirtyKey(spec.id, 'model')));

              form.addEventListener('submit', async event => {
                event.preventDefault();
                const fields: ProviderPatchFields = {};
                const nextKeyVal = keyInput.value.trim();
                if (nextKeyVal) fields.apiKey = nextKeyVal;
                if (spec.customEndpoint && labelInput && baseUrlInput) {
                  const nextBaseUrl = baseUrlInput.value.trim();
                  if (!nextBaseUrl) {
                    baseUrlInput.reportValidity?.();
                    return;
                  }
                  if (!isLoopbackEndpointUrl(nextBaseUrl) && !nextKeyVal) {
                    const prevUrl = (latestInstanceSettings?.providers[spec.id] as { baseUrl?: string | null } | undefined)?.baseUrl ?? '';
                    const originChanged = prevUrl !== '' && (() => {
                      try { return new URL(prevUrl).origin !== new URL(nextBaseUrl).origin; } catch { return true; }
                    })();
                    if (originChanged) {
                      keyInput.required = true;
                      keyInput.reportValidity?.();
                      keyInput.required = false;
                      return;
                    }
                  }
                  fields.baseUrl = nextBaseUrl;
                  const nextLabel = labelInput.value.trim();
                  fields.label = nextLabel === '' ? null : nextLabel;
                }
                if (spec.customizableModel && modelInput) {
                  const nextModel = modelInput.value.trim();
                  fields.model = nextModel === '' ? null : nextModel;
                }
                if (Object.keys(fields).length === 0) return;
                const ok = await submitProviderPatch(spec.id, fields, 'Settings saved.', [keyInput]);
                if (ok) {
                  dirtyFields.delete(dirtyKey(spec.id, 'label'));
                  dirtyFields.delete(dirtyKey(spec.id, 'baseUrl'));
                  dirtyFields.delete(dirtyKey(spec.id, 'model'));
                }
              });

              remove.addEventListener('click', () => {
                dirtyFields.delete(dirtyKey(spec.id, 'label'));
                dirtyFields.delete(dirtyKey(spec.id, 'baseUrl'));
                dirtyFields.delete(dirtyKey(spec.id, 'model'));
                const clearFields: ProviderPatchFields = spec.customEndpoint
                  ? { apiKey: null, baseUrl: null, model: null, label: null }
                  : { apiKey: null };
                const extraPatch = spec.id === 'whisper_compatible' && latestInstanceSettings?.transcriptionProvider === 'whisper_compatible'
                  ? { transcriptionProvider: 'elevenlabs' as const }
                  : undefined;
                void submitProviderPatch(spec.id, clearFields, 'Key removed.', [keyInput], extraPatch);
              });

              options.host.append(row);
            }
          }
        }

        for (const spec of configuredSpecs) {
          const providerState = settings.providers[spec.id];
          const indicator = options.host.querySelector<HTMLElement>(`[data-provider-status="${spec.id}"]`);
          if (indicator) {
            indicator.textContent = '✓';
            indicator.dataset.configured = 'true';
            indicator.setAttribute('aria-label', t('Configured'));
            indicator.title = t('Configured');
          }
          const labelEl = options.host.querySelector<HTMLElement>(`[data-provider-label="${spec.id}"]`);
          if (labelEl) labelEl.textContent = t('Ready');

          const rawLabel = providerState && 'label' in providerState && typeof providerState.label === 'string'
            ? providerState.label.trim()
            : '';
          const savedLabel = rawLabel && !['Custom', 'OpenAI Whisper'].includes(rawLabel) ? rawLabel : '';
          const titleEl = options.host.querySelector<HTMLElement>(`[data-provider-title="${spec.id}"]`);
          if (titleEl) {
            titleEl.textContent = spec.customEndpoint && savedLabel ? savedLabel : t(spec.label);
          }

          const model = providerState && 'model' in providerState && typeof providerState.model === 'string'
            ? providerState.model
            : '';
          const baseUrl = providerState && 'baseUrl' in providerState && typeof providerState.baseUrl === 'string'
            ? providerState.baseUrl
            : '';
          const subtitle = options.host.querySelector<HTMLElement>(`[data-provider-subtitle="${spec.id}"]`);
          if (subtitle) {
            if (spec.id === 'elevenlabs') {
              subtitle.textContent = `${model || 'scribe_v3'} · ${t('API key')}`;
            } else if (spec.customEndpoint) {
              subtitle.textContent = [model || t('API key'), baseUrl].filter(Boolean).join(' · ');
            } else {
              subtitle.textContent = model || t('API key');
            }
          }

          const labelInput = options.host.querySelector<HTMLInputElement>(`#${spec.id}Label`);
          if (labelInput && !dirtyFields.has(dirtyKey(spec.id, 'label'))) {
            labelInput.value = savedLabel;
          }
          const baseUrlInput = options.host.querySelector<HTMLInputElement>(`#${spec.id}BaseUrl`);
          if (baseUrlInput && !dirtyFields.has(dirtyKey(spec.id, 'baseUrl'))) {
            baseUrlInput.value = baseUrl;
          }
          const modelInput = options.host.querySelector<HTMLInputElement>(`#${spec.id}Model`);
          if (modelInput && !dirtyFields.has(dirtyKey(spec.id, 'model'))) {
            modelInput.value = model || spec.defaultModel;
          }
        }
        setBusy(busy);
      },
    };
  };

  const configuredTranscriptionList = bindConfiguredList({
    host: transcriptionHost,
    specs: TRANSCRIPTION_PROVIDERS,
    emptyDatasetKey: 'emptyTranscriptionProviders',
    emptyMessage: 'No transcription providers added yet.',
  });
  const addTranscriptionSection = bindAddSection({
    specs: TRANSCRIPTION_PROVIDERS,
    disclosure: addTxDisclosure,
    form: addTxForm,
    defaultId: 'elevenlabs',
    setActiveTranscription: true,
  });

  const configuredAnalysisList = bindConfiguredList({
    host: configuredHost,
    specs: API_PROVIDERS,
    emptyDatasetKey: 'emptyProviders',
    emptyMessage: 'No API keys added yet.',
  });
  const addAnalysisSection = bindAddSection({
    specs: API_PROVIDERS,
    disclosure: addDisclosure,
    form: addForm,
    defaultId: 'openai',
  });

  // Claude setup-token lives inside the Claude subscription row (no duplicate top-level row).
  const claudeTokenForm = root.createElement('form');
  claudeTokenForm.className = 'stack';
  claudeTokenForm.dataset.providerForm = 'claude';
  claudeTokenForm.innerHTML = `<label class="field" for="claudeKey"><span data-i18n="Subscription token">${t('Subscription token')}</span><input id="claudeKey" type="password" name="claudeKey" autocomplete="new-password" maxlength="4096"></label>
    <div class="hstack"><button type="submit" class="btn sm" data-i18n="Save token">${t('Save token')}</button>
      <button type="button" class="btn sm danger provider-remove" data-provider-remove="claude" name="claudeClear" hidden data-i18n="Remove token">${t('Remove token')}</button></div>`;
  const claudeKeyInput = claudeTokenForm.querySelector<HTMLInputElement>('#claudeKey')!;
  const claudeRemove = claudeTokenForm.querySelector<HTMLButtonElement>('[data-provider-remove="claude"]')!;
  claudeRemove.setAttribute('aria-label', `${t('Remove token')}: ${t('Claude subscription')}`);
  claudeTokenForm.addEventListener('submit', event => {
    event.preventDefault();
    const apiKey = claudeKeyInput.value.trim();
    if (!apiKey) return;
    void submitProviderPatch('claude', { apiKey }, 'Settings saved.', [claudeKeyInput]);
  });
  claudeRemove.addEventListener('click', () => {
    void submitProviderPatch('claude', { apiKey: null }, 'Key removed.', [claudeKeyInput]);
  });
  claudeTokenSlot.replaceChildren(claudeTokenForm);

  // Storage retention is decoupled from provider API keys.
  retentionInput.addEventListener('input', () => {
    retentionDirty = true;
    retentionStatus.textContent = '';
  });
  retentionForm.addEventListener('submit', async event => {
    event.preventDefault();
    if (busy) return;
    setBusy(true);
    const retentionDays = retentionInput.value === '' ? null : Number(retentionInput.value);
    try {
      if (await save({ retentionDays })) {
        retentionDirty = false;
        retentionStatus.textContent = t('Settings saved.');
      } else {
        retentionStatus.textContent = t('Could not save settings.');
      }
    } finally {
      setBusy(false);
    }
  });

  return {
    render(state): void {
      address.textContent = state.backendUrl;
      if (state.instanceSettingsError) status.textContent = t(state.instanceSettingsError);
      else if (loadError) status.textContent = '';
      loadError = state.instanceSettingsError;
      const settings = state.instanceSettings;
      latestInstanceSettings = settings;
      addTranscriptionSection.render(settings);
      addAnalysisSection.render(settings);
      if (!settings) {
        transcriptionBadge?.classList.remove('ok');
        return;
      }
      if (!retentionDirty) retentionInput.value = settings.retentionDays === null ? '' : String(settings.retentionDays);

      const activeTranscription = settings.transcriptionProvider ?? 'elevenlabs';
      const cohere = settings.cohereLocal;
      for (const button of transcriptionButtons) {
      button.setAttribute('aria-pressed', String(button.dataset.transcriptionChoice === activeTranscription));
      }
      if (cohereModelGroup) {
      cohereModelGroup.hidden = activeTranscription !== 'cohere_local';
      }
      for (const button of cohereModelButtons) {
        button.setAttribute('aria-pressed', String(button.dataset.cohereModel === cohere?.model));
      }
      if (transcriptionSummary) {
        transcriptionSummary.textContent = activeTranscription === 'cohere_local'
          ? t('Cohere {model} ({device})', {
            model: cohere?.model === 'cohere-transcribe-2.0' ? '2.0' : '2.0 Nano',
            device: cohere?.device ?? t('local'),
          })
          : activeTranscription === 'whisper_compatible'
            ? ((settings.providers.whisper_compatible?.label && settings.providers.whisper_compatible.label !== 'OpenAI Whisper')
              ? settings.providers.whisper_compatible.label
              : t('OpenAI Whisper'))
            : t('ElevenLabs Scribe');
      }
      if (transcriptionBadge) {
        const transcriptionReady = activeTranscription === 'cohere_local'
          ? Boolean(cohere?.configured)
          : Boolean(settings.providers[activeTranscription]?.configured);
        transcriptionBadge.classList.toggle('ok', transcriptionReady);
        transcriptionBadge.textContent = activeTranscription === 'cohere_local'
          ? (transcriptionReady ? `✓ ${t('Ready')}` : `✕ ${t('Offline')}`)
          : (transcriptionReady ? '✓' : '✕');
      }
      if (cohereStatus) {
        cohereStatus.textContent = cohere?.configured
          ? t('Local sidecar ready ({backend}/{device}) · 14 native languages.', {
            backend: cohere.backend ?? 'auto',
            device: cohere.device ?? 'cpu',
          }) + (settings.providers.elevenlabs.configured ? ` ${t('(ElevenLabs fallback active for others)')}` : '')
          : t('Start local Cohere ASR sidecar (-WithLocalAsr) or switch to ElevenLabs.');
      }

      configuredTranscriptionList.render(settings);
      configuredAnalysisList.render(settings);

      claudeRemove.hidden = !settings.providers.claude.configured;
      claudeCliMissing.hidden = settings.providers.claude.available;
    },
  };
}
