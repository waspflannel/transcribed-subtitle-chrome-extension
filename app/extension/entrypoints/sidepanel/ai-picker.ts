import { interfaceLocale, t } from '../../utils/i18n';
import type { PanelState } from '../../utils/messages';
import {
  aiProviderLabel,
  API_PROVIDERS,
  CLAUDE_API_MODELS,
  CLAUDE_FAST_MODELS,
  CLAUDE_MODELS,
  isClaudeApiModel,
  type AiProviderId,
} from '../../utils/settings-model';

export type { AiProviderId };
export type AiPickerProviderId = AiProviderId | 'local_fast_translator' | 'local_hy_translator';

export interface AiPickerSelection {
  aiProvider: AiPickerProviderId;
  aiModel: string;
  aiFastMode: boolean;
}

export interface GenerationAnalysisSelection {
  initial: AiPickerSelection;
  refinement: AiPickerSelection;
  refinementEnabled: boolean;
  explicitSinglePassInitial: boolean;
}

export interface ReadinessResult {
  message: string;
  needsSettings: boolean;
}

export function analysisReadiness(
  selection: AiPickerSelection | null,
  state: PanelState | null,
  mode: 'generate' | 'lyrics',
): ReadinessResult {
  if (!selection) return { message: '', needsSettings: false };
  const suffix = mode === 'lyrics' ? 'before replacing lyrics.' : 'before generating subtitles.';

  if (selection.aiProvider === 'local_fast_translator') {
    const local = state?.instanceSettings?.localFastTranslator;
    if (local && !local.configured) {
      return {
        message: t('Local fast model is offline. Start the local server or pick another provider.'),
        needsSettings: false,
      };
    }
    return { message: '', needsSettings: false };
  }

  if (selection.aiProvider === 'local_hy_translator') {
    const local = state?.instanceSettings?.localHyTranslator;
    if (local && !local.configured) {
      return {
        message: t('Local Hy-MT3 model is offline. Start the local server or pick another provider.'),
        needsSettings: false,
      };
    }
    return { message: '', needsSettings: false };
  }

  if (selection.aiProvider === 'claude') {
    if (state?.instanceSettings?.providers.claude.available === false) {
      return { message: t('Install Claude Code CLI 2.1.280 or newer on the backend.'), needsSettings: false };
    }
    const ready = Boolean(state?.instanceSettings?.providers.claude.configured || state?.claudeAccount?.connected);
    return state?.instanceSettings && !ready
      ? { message: t(`Sign in with Claude in Settings ${suffix}`), needsSettings: true }
      : { message: '', needsSettings: false };
  }

  if (selection.aiProvider === 'codex') {
    if (!state?.codexAccount?.available || !state.codexAccount.connected) {
      return { message: t(`Connect Codex in Settings ${suffix}`), needsSettings: true };
    }
    const selectedModel = state.codexAccount.models.find(model => model.id === selection.aiModel);
    if (!selectedModel) {
      return { message: t(`Select an available Codex model ${suffix}`), needsSettings: false };
    }
    if (selection.aiFastMode && !selectedModel.supportsFastMode) {
      return { message: t('Fast mode is unavailable for this Codex model.'), needsSettings: false };
    }
    return { message: '', needsSettings: false };
  }

  const providerState = state?.instanceSettings?.providers[selection.aiProvider];
  if (providerState && !providerState.configured) {
    const label = t(aiProviderLabel(selection.aiProvider));
    const template = selection.aiProvider === 'openai_compatible'
      ? (mode === 'lyrics'
        ? 'Configure {provider} in Settings before replacing lyrics.'
        : 'Configure {provider} in Settings before generating subtitles.')
      : (mode === 'lyrics'
        ? 'Add a {provider} API key in Settings before replacing lyrics.'
        : 'Add a {provider} API key in Settings before generating subtitles.');
    return { message: t(template, { provider: label }), needsSettings: true };
  }
  return { message: '', needsSettings: false };
}

export interface AiPickerHandle {
  render(state: PanelState | null, selection: AiPickerSelection | null, disabled: boolean): void;
}

export interface GenerationAnalysisPickerHandle {
  render(state: PanelState | null, selection: GenerationAnalysisSelection, disabled: boolean): void;
}

interface VisibleProvider {
  id: AiPickerProviderId;
  label: string;
  hint: string;
}

const DEFAULT_FALLBACK_IDS: readonly AiProviderId[] = ['openai', 'cerebras', 'anthropic', 'claude', 'codex'];

function visibleProvidersForState(
  state: PanelState | null,
  selection: AiPickerSelection | null,
  allowLocalFastTranslator: boolean,
): VisibleProvider[] {
  const specs = new Map<AiPickerProviderId, VisibleProvider>();
  specs.set('local_fast_translator', {
    id: 'local_fast_translator',
    label: 'Local fast model',
    hint: 'Local fast translation server',
  });
  specs.set('local_hy_translator', {
    id: 'local_hy_translator',
    label: 'Local Hy-MT3 model',
    hint: 'Local Hy-MT3 translation server',
  });
  for (const item of API_PROVIDERS) {
    specs.set(item.id, { id: item.id, label: item.label, hint: item.hint });
  }
  specs.set('claude', { id: 'claude', label: 'Claude subscription', hint: 'Claude sign-in' });
  specs.set('codex', { id: 'codex', label: 'Codex', hint: 'ChatGPT sign-in' });

  const ids: AiPickerProviderId[] = [];
  const push = (id: AiPickerProviderId | undefined): void => {
    if (id && specs.has(id) && !ids.includes(id)) ids.push(id);
  };

  if (allowLocalFastTranslator) {
    const local = state?.instanceSettings?.localFastTranslator;
    if (local?.enabled || local?.available || selection?.aiProvider === 'local_fast_translator') {
      push('local_fast_translator');
    }
    const localHy = state?.instanceSettings?.localHyTranslator;
    if (localHy?.enabled || localHy?.available || selection?.aiProvider === 'local_hy_translator') {
      push('local_hy_translator');
    }
  }

  if (!state?.instanceSettings) {
    for (const id of DEFAULT_FALLBACK_IDS) push(id);
    push(selection?.aiProvider);
    return ids.map(id => specs.get(id)!);
  }

  for (const item of API_PROVIDERS) {
    if (state.instanceSettings.providers[item.id]?.configured) push(item.id);
  }
  if (state.instanceSettings.providers.claude.configured || state.claudeAccount?.connected) push('claude');
  if (state.codexAccount?.connected) push('codex');
  push(selection?.aiProvider);

  if (ids.length === 0) push('openai');
  return ids.map(id => specs.get(id)!);
}

export function bindAiPicker(
  root: HTMLElement,
  options: {
    radioName: string;
    mode: 'generate' | 'lyrics';
    sectionLabel?: string;
    sectionHint?: string;
    allowLocalFastTranslator?: boolean;
    showAddProviderLink?: boolean;
    onChange: (next: AiPickerSelection) => void;
    onOpenSettings?: () => void;
  },
): AiPickerHandle {
  const doc = root.ownerDocument;
  const prefix = options.radioName;
  const sectionLabel = options.sectionLabel ?? 'Text analysis';
  const allowLocalFastTranslator = options.allowLocalFastTranslator ?? false;
  const showAddProviderLink = options.showAddProviderLink ?? Boolean(options.onOpenSettings);

  root.innerHTML = `
    <div class="ai-section">
      ${sectionLabel ? `<p class="micro ai-section-label" data-i18n="${sectionLabel}">${t(sectionLabel)}</p>` : ''}
      ${options.sectionHint ? `<p class="meta ai-section-hint" data-i18n="${options.sectionHint}">${t(options.sectionHint)}</p>` : ''}
      <fieldset class="provider-list" data-analysis-picker>
        <legend class="sr-only" data-i18n="${sectionLabel || 'Text analysis'}">${t(sectionLabel || 'Text analysis')}</legend>
      </fieldset>
      ${showAddProviderLink && options.onOpenSettings ? `
        <button type="button" class="link-button add-provider-link" data-action="open-settings" data-i18n="Manage providers">${t('Manage providers')}</button>
      ` : ''}
    </div>
    <div class="stack" data-fixed-model-info hidden>
      <p class="meta" data-fixed-model-label></p>
    </div>
    <div class="stack" data-claude-api-options hidden>
      <label class="field">
        <span data-i18n="desired-model-slug">${t('desired-model-slug')}</span>
        <input type="text" data-picker-claude-api-model name="${prefix}ClaudeApiModel" list="${prefix}-claude-api-models" maxlength="128" autocomplete="off" spellcheck="false" placeholder="claude-sonnet-5-5">
        <datalist id="${prefix}-claude-api-models"></datalist>
      </label>
      <label class="row inline-row"><span class="row-key grow"><b data-i18n="Fast mode">${t('Fast mode')}</b><small id="${prefix}-claude-api-fast-help" data-i18n="Fast mode answers faster and costs twice as much. Only Opus 5.5, Opus 5 and Opus 4.8 support it.">${t('Fast mode answers faster and costs twice as much. Only Opus 5.5, Opus 5 and Opus 4.8 support it.')}</small></span><input type="checkbox" class="switch" data-picker-claude-api-fast name="${prefix}ClaudeApiFastMode" aria-describedby="${prefix}-claude-api-fast-help"></label>
    </div>
    <div class="stack" data-claude-options hidden>
      <label class="field"><span data-i18n="Claude model">${t('Claude model')}</span><select data-picker-claude-model name="${prefix}ClaudeModel"></select></label>
    </div>
    <div class="stack" data-codex-options hidden>
      <label class="field"><span data-i18n="Codex model">${t('Codex model')}</span><select data-picker-codex-model name="${prefix}CodexModel"></select></label>
      <label class="row inline-row"><span class="row-key grow"><b data-i18n="Fast mode">${t('Fast mode')}</b><small id="${prefix}-codex-fast-help" data-i18n="Fast mode uses more Codex credits when supported by the model.">${t('Fast mode uses more Codex credits when supported by the model.')}</small></span><input type="checkbox" class="switch" data-picker-codex-fast name="${prefix}CodexFastMode" aria-describedby="${prefix}-codex-fast-help"></label>
    </div>
    <div class="readiness-row" data-picker-readiness hidden>
      <p class="error-copy" data-picker-readiness-text role="status"></p>
      <button type="button" class="link-button" data-picker-open-settings data-action="open-settings" data-i18n="Open provider settings">${t('Open provider settings')}</button>
    </div>
  `;

  const providerList = root.querySelector<HTMLFieldSetElement>('[data-analysis-picker]')!;
  const fixedModelInfo = root.querySelector<HTMLElement>('[data-fixed-model-info]')!;
  const fixedModelLabel = root.querySelector<HTMLElement>('[data-fixed-model-label]')!;
  const claudeApiOptions = root.querySelector<HTMLElement>('[data-claude-api-options]')!;
  const claudeApiModel = root.querySelector<HTMLInputElement>('[data-picker-claude-api-model]')!;
  const claudeApiDatalist = root.querySelector<HTMLDataListElement>(`#${prefix}-claude-api-models`)!;
  const claudeApiFast = root.querySelector<HTMLInputElement>('[data-picker-claude-api-fast]')!;
  const claudeOptions = root.querySelector<HTMLElement>('[data-claude-options]')!;
  const claudeModel = root.querySelector<HTMLSelectElement>('[data-picker-claude-model]')!;
  const codexOptions = root.querySelector<HTMLElement>('[data-codex-options]')!;
  const codexModel = root.querySelector<HTMLSelectElement>('[data-picker-codex-model]')!;
  const codexFast = root.querySelector<HTMLInputElement>('[data-picker-codex-fast]')!;
  const readinessBox = root.querySelector<HTMLElement>('[data-picker-readiness]')!;
  const readinessText = root.querySelector<HTMLElement>('[data-picker-readiness-text]')!;
  const readinessSettingsBtn = root.querySelector<HTMLButtonElement>('[data-picker-open-settings]')!;

  for (const [value, label] of Object.entries(CLAUDE_MODELS)) {
    claudeModel.append(Object.assign(doc.createElement('option'), { value, textContent: label }));
  }
  for (const [value, label] of Object.entries(CLAUDE_API_MODELS)) {
    claudeApiDatalist.append(Object.assign(doc.createElement('option'), { value, label }));
  }

  let latestState: PanelState | null = null;
  let currentSelection: AiPickerSelection | null = null;
  let busy = false;
  let codexOptionsKey = '';
  let renderedProvidersKey = '';
  let radios: HTMLInputElement[] = [];

  const defaultForProvider = (provider: AiPickerProviderId): AiPickerSelection => {
    if (provider === 'local_fast_translator') {
      return {
        aiProvider: 'local_fast_translator',
        aiModel: latestState?.instanceSettings?.localFastTranslator?.model ?? '',
        aiFastMode: false,
      };
    }
    if (provider === 'local_hy_translator') {
      return {
        aiProvider: 'local_hy_translator',
        aiModel: latestState?.instanceSettings?.localHyTranslator?.model ?? '',
        aiFastMode: false,
      };
    }
    switch (provider) {
      case 'anthropic': {
        const model = latestState?.instanceSettings?.providers.anthropic?.model
          || (allowLocalFastTranslator ? latestState?.settings.initialClaudeApiModel : latestState?.settings.claudeApiModel)
          || 'claude-opus-5-5';
        const fast = allowLocalFastTranslator
          ? latestState?.settings.initialClaudeApiFastMode
          : latestState?.settings.claudeApiFastMode;
        return {
          aiProvider: 'anthropic',
          aiModel: model,
          aiFastMode: Boolean(fast && CLAUDE_FAST_MODELS.includes(model)),
        };
      }
      case 'claude':
        return {
          aiProvider: 'claude',
          aiModel: (allowLocalFastTranslator ? latestState?.settings.initialClaudeModel : latestState?.settings.claudeModel) ?? 'sonnet',
          aiFastMode: false,
        };
      case 'codex': {
        const saved = (allowLocalFastTranslator ? latestState?.settings.initialCodexModel : latestState?.settings.codexModel)
          || latestState?.settings.codexModel
          || '';
        const models = latestState?.codexAccount?.models ?? [];
        const model = (saved && models.some(m => m.id === saved) ? saved : models[0]?.id) ?? saved;
        const supportsFast = Boolean(models.find(m => m.id === model)?.supportsFastMode);
        const fast = allowLocalFastTranslator ? latestState?.settings.initialCodexFastMode : latestState?.settings.codexFastMode;
        return { aiProvider: 'codex', aiModel: model, aiFastMode: Boolean(fast && supportsFast) };
      }
      default: {
        const providerState = latestState?.instanceSettings?.providers[provider];
        const model = providerState && 'model' in providerState ? providerState.model : '';
        return { aiProvider: provider, aiModel: model, aiFastMode: false };
      }
    }
  };

  providerList.addEventListener('change', event => {
    const target = event.target;
    if (!(target instanceof HTMLInputElement) || target.name !== prefix || !target.checked || busy) return;
    options.onChange(defaultForProvider(target.value as AiPickerProviderId));
  });

  claudeApiModel.addEventListener('input', () => {
    const trimmed = claudeApiModel.value.trim();
    claudeApiFast.disabled = busy || !CLAUDE_FAST_MODELS.includes(trimmed);
  });
  claudeApiModel.addEventListener('change', () => {
    if (busy) return;
    const model = claudeApiModel.value.trim();
    if (!isClaudeApiModel(model)) {
      claudeApiModel.value = currentSelection?.aiProvider === 'anthropic' ? currentSelection.aiModel : '';
      return;
    }
    options.onChange({
      aiProvider: 'anthropic',
      aiModel: model,
      aiFastMode: Boolean(currentSelection?.aiFastMode && CLAUDE_FAST_MODELS.includes(model)),
    });
  });
  claudeApiFast.addEventListener('change', () => {
    if (busy || !currentSelection) return;
    options.onChange({ ...currentSelection, aiFastMode: claudeApiFast.checked });
  });
  claudeModel.addEventListener('change', () => {
    if (busy) return;
    options.onChange({ aiProvider: 'claude', aiModel: claudeModel.value, aiFastMode: false });
  });
  codexModel.addEventListener('change', () => {
    if (busy) return;
    const selectedModel = latestState?.codexAccount?.models.find(item => item.id === codexModel.value);
    options.onChange({
      aiProvider: 'codex',
      aiModel: selectedModel?.id ?? '',
      aiFastMode: Boolean(selectedModel?.supportsFastMode && currentSelection?.aiFastMode),
    });
  });
  codexFast.addEventListener('change', () => {
    if (busy || !currentSelection) return;
    options.onChange({ ...currentSelection, aiFastMode: codexFast.checked });
  });

  if (options.onOpenSettings) {
    for (const btn of root.querySelectorAll<HTMLButtonElement>('[data-action="open-settings"]')) {
      btn.addEventListener('click', () => options.onOpenSettings?.());
    }
  }

  const badgeText = (provider: AiPickerProviderId, state: PanelState | null): { text: string; ok: boolean } => {
    if (!state) return { text: '—', ok: false };
    if (provider === 'local_fast_translator' || provider === 'local_hy_translator') {
      const local = provider === 'local_hy_translator'
        ? state.instanceSettings?.localHyTranslator
        : state.instanceSettings?.localFastTranslator;
      if (!local) return { text: '—', ok: false };
      if (!local.configured) return { text: t('Offline'), ok: false };
      if (local.loaded === false) return { text: `✓ ${t('Standby')}`, ok: true };
      if (local.loaded === true) return { text: `✓ ${t('Loaded')}`, ok: true };
      return { text: `✓ ${t('Ready')}`, ok: true };
    }
    if (provider === 'codex') {
      if (!state.codexAccount) return { text: '—', ok: false };
      if (!state.codexAccount.available) return { text: t('Unavailable'), ok: false };
      return state.codexAccount.connected ? { text: `✓ ${t('Ready')}`, ok: true } : { text: t('Not connected'), ok: false };
    }
    if (provider === 'claude') {
      if (state.instanceSettings?.providers.claude.available === false || state.claudeAccount?.available === false) {
        return { text: t('Unavailable'), ok: false };
      }
      const ok = Boolean(state.instanceSettings?.providers.claude.configured || state.claudeAccount?.connected);
      return state.instanceSettings || state.claudeAccount
        ? (ok ? { text: `✓ ${t('Ready')}`, ok: true } : { text: t('Not connected'), ok: false })
        : { text: '—', ok: false };
    }
    const configured = state.instanceSettings?.providers[provider]?.configured;
    if (configured === undefined) return { text: '—', ok: false };
    return configured ? { text: `✓ ${t('Ready')}`, ok: true } : { text: t('No key'), ok: false };
  };

  const syncProviderCards = (state: PanelState | null, selection: AiPickerSelection | null): void => {
    const visible = visibleProvidersForState(state, selection, allowLocalFastTranslator);
    const nextKey = JSON.stringify([interfaceLocale(), visible.map(item => item.id)]);
    if (nextKey === renderedProvidersKey) return;
    renderedProvidersKey = nextKey;

    const legend = providerList.querySelector('legend')!;
    providerList.replaceChildren(legend);
    for (const item of visible) {
      const card = doc.createElement('label');
      card.className = 'provider-option';
      card.dataset.providerCard = item.id;
      card.innerHTML = `
        <input type="radio" name="${prefix}" value="${item.id}">
        <span class="provider-main">
          <b data-i18n="${item.label}">${t(item.label)}</b>
          <small data-provider-hint="${item.id}" data-i18n="${item.hint}">${t(item.hint)}</small>
        </span>
        <span class="row-status" data-picker-status="${item.id}">—</span>
      `;
      providerList.append(card);
    }
    radios = [...providerList.querySelectorAll<HTMLInputElement>(`input[name="${prefix}"]`)];
  };

  return {
    render(state, selection, disabled): void {
      latestState = state;
      currentSelection = selection;
      busy = disabled;

      syncProviderCards(state, selection);

      for (const radio of radios) {
        const id = radio.value as AiPickerProviderId;
        radio.checked = selection?.aiProvider === id;
        radio.disabled = disabled;
        const badge = root.querySelector<HTMLElement>(`[data-picker-status="${id}"]`)!;
        const status = badgeText(id, state);
        badge.textContent = status.text;
        badge.classList.toggle('ok', status.ok);

        const titleEl = radio.closest('.provider-option')?.querySelector<HTMLElement>('.provider-main > b');
        const hint = root.querySelector<HTMLElement>(`[data-provider-hint="${id}"]`);

        if (id === 'local_fast_translator' || id === 'local_hy_translator') {
          const isHy = id === 'local_hy_translator';
          const local = isHy
            ? state?.instanceSettings?.localHyTranslator
            : state?.instanceSettings?.localFastTranslator;
          if (titleEl) titleEl.textContent = t(isHy ? 'Local Hy-MT3 model' : 'Local fast model');
          if (hint) {
            const parts: string[] = [];
            if (local?.model) parts.push(local.model);
            if (local?.configured && local.loaded === false) {
              parts.push(t('Standby (loads on generate)'));
            } else if (local?.configured && local.loaded === true && (local.cpuLayers ?? 0) > 0) {
              parts.push(t('GPU+CPU ({gpu}/{cpu})', { gpu: local.gpuLayers ?? 0, cpu: local.cpuLayers ?? 0 }));
            } else if (local?.url) {
              parts.push(local.url);
            }
            hint.textContent = parts.length > 0
              ? parts.join(' · ')
              : t(isHy ? 'Local Hy-MT3 translation server' : 'Local fast translation server');
          }
          continue;
        }

        const spec = API_PROVIDERS.find(item => item.id === id);
        const providerState = id !== 'codex' && id !== 'claude' ? state?.instanceSettings?.providers[id] : undefined;
        if (titleEl && id === 'openai_compatible') {
          const customLabel = providerState && 'label' in providerState && typeof providerState.label === 'string'
            ? providerState.label.trim()
            : '';
          if (customLabel && customLabel !== 'Custom') {
            titleEl.textContent = customLabel;
          } else if (spec) {
            titleEl.textContent = t(spec.label);
          }
        }
        if (hint && providerState) {
          const model = 'model' in providerState && typeof providerState.model === 'string' ? providerState.model : '';
          const baseUrl = 'baseUrl' in providerState && typeof providerState.baseUrl === 'string' && providerState.baseUrl ? providerState.baseUrl : '';
          const summary = id === 'openai_compatible'
            ? [model, baseUrl].filter(Boolean).join(' · ')
            : model;
          if (summary) {
            hint.textContent = summary;
          } else if (spec) {
            hint.textContent = t(spec.hint);
          }
        }
      }

      const provider = selection?.aiProvider;
      const isConfigurableApi = Boolean(
        provider
        && provider !== 'local_fast_translator'
        && provider !== 'local_hy_translator'
        && provider !== 'codex'
        && provider !== 'claude'
        && provider !== 'anthropic',
      );
      const providerState = provider && isConfigurableApi
        ? state?.instanceSettings?.providers[provider as Exclude<AiProviderId, 'codex' | 'claude' | 'anthropic'>]
        : undefined;
      const savedModel = providerState && 'model' in providerState && typeof providerState.model === 'string' ? providerState.model : '';
      const fixedModel = isConfigurableApi ? (savedModel || selection?.aiModel || '') : '';
      fixedModelInfo.hidden = !isConfigurableApi || !fixedModel;
      if (!fixedModelInfo.hidden) fixedModelLabel.textContent = `${t('Model')}: ${fixedModel}`;

      claudeApiOptions.hidden = provider !== 'anthropic';
      if (selection && provider === 'anthropic' && doc.activeElement !== claudeApiModel) {
        claudeApiModel.value = selection.aiModel;
      }
      claudeApiModel.disabled = disabled;
      claudeApiFast.checked = Boolean(selection && provider === 'anthropic' && selection.aiFastMode && CLAUDE_FAST_MODELS.includes(selection.aiModel));
      claudeApiFast.disabled = disabled || !CLAUDE_FAST_MODELS.includes(selection?.aiModel ?? '');

      claudeOptions.hidden = provider !== 'claude';
      if (selection && provider === 'claude') claudeModel.value = selection.aiModel;
      claudeModel.disabled = disabled;

      const codexModels = state?.codexAccount?.models ?? [];
      const nextKey = JSON.stringify([interfaceLocale(), codexModels]);
      if (nextKey !== codexOptionsKey) {
        codexOptionsKey = nextKey;
        const makeOption = (label: string, value: string) => Object.assign(doc.createElement('option'), { textContent: label, value });
        codexModel.replaceChildren(makeOption(t('Select a Codex model'), ''));
        for (const item of codexModels) {
          codexModel.add(makeOption(item.name === item.id ? item.id : `${item.name} (${item.id})`, item.id));
        }
      }
      codexOptions.hidden = provider !== 'codex';
      codexModel.value = selection && provider === 'codex' ? selection.aiModel : '';
      codexModel.disabled = disabled || !state?.codexAccount?.connected;
      codexFast.checked = Boolean(selection && provider === 'codex' && selection.aiFastMode);
      codexFast.disabled = disabled || (!codexFast.checked && (!state?.codexAccount?.connected || !codexModels.find(item => item.id === selection?.aiModel)?.supportsFastMode));

      const readiness = analysisReadiness(selection, state, options.mode);
      readinessText.textContent = readiness.message;
      readinessBox.hidden = !readiness.message;
      readinessSettingsBtn.hidden = !readiness.needsSettings || !options.onOpenSettings;
    },
  };
}

export function bindGenerationAnalysisPicker(
  root: HTMLElement,
  options: {
    onInitialChange: (next: AiPickerSelection) => void;
    onRefinementChange: (next: AiPickerSelection) => void;
    onRefinementToggle: (enabled: boolean) => void;
    onOpenSettings?: () => void;
  },
): GenerationAnalysisPickerHandle {
  root.innerHTML = `
    <div class="stack analysis-stage" data-initial-ai-picker></div>
    <hr class="analysis-divider">
    <div class="stack analysis-stage" data-refinement-section>
      <div class="ai-section">
        <p class="micro ai-section-label" data-i18n="Refinement">${t('Refinement')}</p>
        <p class="meta ai-section-hint" data-i18n="Background pass for higher-quality translation and readings.">${t('Background pass for higher-quality translation and readings.')}</p>
        <label class="row inline-row refinement-toggle-row">
          <span class="row-key grow">
            <b data-i18n="Refine in background">${t('Refine in background')}</b>
            <small data-refinement-toggle-note></small>
          </span>
          <input type="checkbox" class="switch" name="refinementEnabled" data-refinement-enabled>
        </label>
      </div>
      <div class="stack" data-refinement-ai-picker></div>
    </div>
  `;

  const initialHost = root.querySelector<HTMLElement>('[data-initial-ai-picker]')!;
  const refinementHost = root.querySelector<HTMLElement>('[data-refinement-ai-picker]')!;
  const refinementToggle = root.querySelector<HTMLInputElement>('[data-refinement-enabled]')!;
  const refinementToggleNote = root.querySelector<HTMLElement>('[data-refinement-toggle-note]')!;

  let busy = false;

  const initialPicker = bindAiPicker(initialHost, {
    radioName: 'generationInitialAiProvider',
    mode: 'generate',
    sectionLabel: 'Initial analysis',
    sectionHint: 'Fast first pass for immediate subtitles.',
    allowLocalFastTranslator: true,
    showAddProviderLink: Boolean(options.onOpenSettings),
    onChange: options.onInitialChange,
    onOpenSettings: options.onOpenSettings,
  });

  const refinementPicker = bindAiPicker(refinementHost, {
    radioName: 'generationAiProvider',
    mode: 'generate',
    sectionLabel: '',
    allowLocalFastTranslator: false,
    showAddProviderLink: Boolean(options.onOpenSettings),
    onChange: options.onRefinementChange,
    onOpenSettings: options.onOpenSettings,
  });

  refinementToggle.addEventListener('change', () => {
    if (busy) return;
    options.onRefinementToggle(refinementToggle.checked);
  });

  return {
    render(state, selection, disabled): void {
      busy = disabled;
      initialPicker.render(state, selection.initial, disabled);
      const singlePassCli = selection.explicitSinglePassInitial;
      refinementToggle.checked = !singlePassCli && selection.refinementEnabled;
      refinementToggle.disabled = disabled || singlePassCli;
      refinementToggleNote.textContent = singlePassCli
        ? t('Initial provider already runs full single-pass analysis.')
        : selection.refinementEnabled
          ? t('Upgrades translations and tokens after initial subtitles appear.')
          : t('Off — keeps initial analysis only.');
      refinementHost.hidden = singlePassCli || !selection.refinementEnabled;
      refinementPicker.render(state, selection.refinement, disabled);
    },
  };
}
