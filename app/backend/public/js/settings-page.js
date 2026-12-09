(() => {
    const app = document.querySelector('[data-settings-app]');
    if (!app) return;

    const API_PROVIDERS = [
        { id: 'openai', label: 'OpenAI', defaultModel: 'gpt-6-luna', customizableModel: true, customEndpoint: false },
        { id: 'anthropic', label: 'Claude API', defaultModel: 'claude-opus-5-5', customizableModel: true, customEndpoint: false },
        { id: 'gemini', label: 'Google Gemini', defaultModel: 'gemini-2.5-flash', customizableModel: true, customEndpoint: false },
        { id: 'openrouter', label: 'OpenRouter', defaultModel: 'openai/gpt-4.1-mini', customizableModel: true, customEndpoint: false },
        { id: 'cerebras', label: 'Cerebras', defaultModel: 'gpt-oss-120b', customizableModel: true, customEndpoint: false },
        { id: 'groq', label: 'Groq', defaultModel: 'openai/gpt-oss-120b', customizableModel: true, customEndpoint: false },
        { id: 'deepseek', label: 'DeepSeek', defaultModel: 'deepseek-chat', customizableModel: true, customEndpoint: false },
        { id: 'mistral', label: 'Mistral', defaultModel: 'mistral-small-latest', customizableModel: true, customEndpoint: false },
        { id: 'xai', label: 'xAI', defaultModel: 'grok-3-mini', customizableModel: true, customEndpoint: false },
        { id: 'openai_compatible', label: 'Custom (OpenAI-compatible)', defaultModel: '', customizableModel: true, customEndpoint: true },
    ];

    const TRANSCRIPTION_PROVIDERS = [
        { id: 'elevenlabs', label: 'ElevenLabs', defaultModel: 'scribe_v3', customizableModel: false, customEndpoint: false },
        { id: 'whisper_compatible', label: 'OpenAI Whisper / Compatible', defaultModel: 'whisper-1', defaultBaseUrl: 'https://api.openai.com/v1', customizableModel: true, customEndpoint: true },
    ];

    const isLoopbackUrl = (value) => /^https?:\/\/(localhost|127\.0\.0\.1|\[::1\])(?::\d+)?(?:\/|$)/i.test((value || '').trim());

    const isTrustedAuthUrl = (url, hosts) => {
        try {
            const parsed = new URL(url);
            return parsed.protocol === 'https:' && hosts.includes(parsed.hostname) && !parsed.username && !parsed.password && !parsed.port;
        } catch {
            return false;
        }
    };

    const getOrCreateInstallId = () => {
        const key = 'transcribe_web_install_id';
        try {
            const existing = window.localStorage.getItem(key);
            if (existing && /^[A-Za-z0-9_-]{16,128}$/.test(existing)) return existing;
            const bytes = new Uint8Array(16);
            window.crypto.getRandomValues(bytes);
            const id = 'web_' + Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
            window.localStorage.setItem(key, id);
            return id;
        } catch {
            return 'web_00000000000000000000000000000001';
        }
    };

    const installId = getOrCreateInstallId();

    const apiRequest = async (path, options = {}) => {
        const response = await fetch(path, {
            method: options.method || 'GET',
            headers: {
                Accept: 'application/json',
                'X-Extension-Install-Id': installId,
                ...(options.body ? { 'Content-Type': 'application/json' } : {}),
            },
            ...(options.body ? { body: JSON.stringify(options.body) } : {}),
        });
        const data = await response.json().catch(() => null);
        if (!response.ok) {
            const msg = data?.error?.message || data?.message || `Request failed (${response.status}).`;
            throw new Error(msg);
        }
        return data;
    };

    const globalStatus = app.querySelector('[data-global-status]');
    const transcriptionHost = app.querySelector('[data-transcription-providers]');
    const addTxDisclosure = app.querySelector('[data-add-transcription-disclosure]');
    const addTxForm = app.querySelector('[data-add-transcription-form]');
    const transcriptionSummary = app.querySelector('[data-transcription-summary]');
    const transcriptionBadge = app.querySelector('[data-transcription-badge]');
    const cohereModelGroup = app.querySelector('[data-cohere-model-group]');
    const cohereStatus = app.querySelector('[data-cohere-status]');
    const transcriptionButtons = app.querySelectorAll('[data-transcription-choice]');
    const cohereModelButtons = app.querySelectorAll('[data-cohere-model]');

    const configuredHost = app.querySelector('[data-configured-providers]');
    const addDisclosure = app.querySelector('[data-add-provider-disclosure]');
    const addForm = app.querySelector('[data-add-provider-form]');
    const localFastRow = app.querySelector('[data-local-fast-translator-row]');
    const localFastSummary = app.querySelector('[data-local-fast-translator-summary]');
    const localFastBadge = app.querySelector('[data-local-fast-translator-badge]');
    const localHyRow = app.querySelector('[data-local-hy-translator-row]');
    const localHySummary = app.querySelector('[data-local-hy-translator-summary]');
    const localHyBadge = app.querySelector('[data-local-hy-translator-badge]');

    const claudeForm = app.querySelector('[data-provider-form="claude"]');
    const claudeKeyInput = app.querySelector('#claudeKey');
    const claudeRemoveBtn = app.querySelector('[data-provider-remove="claude"]');
    const claudeCliMissing = app.querySelector('[data-claude-cli-missing]');
    const claudeBadge = app.querySelector('[data-claude-badge]');
    const claudeStatus = app.querySelector('[data-claude-status]');
    const claudeConnect = app.querySelector('[data-claude-connect]');
    const claudeDisconnect = app.querySelector('[data-claude-disconnect]');
    const claudeRefresh = app.querySelector('[data-claude-refresh]');
    const claudeAuthForm = app.querySelector('[data-claude-authorization]');
    const claudeAuthLink = app.querySelector('[data-claude-auth-link]');
    const claudeCodeInput = claudeAuthForm.elements.namedItem('claudeCode');

    const codexBadge = app.querySelector('[data-codex-badge]');
    const codexStatus = app.querySelector('[data-codex-status]');
    const codexConnect = app.querySelector('[data-codex-connect]');
    const codexDisconnect = app.querySelector('[data-codex-disconnect]');
    const codexRefresh = app.querySelector('[data-codex-refresh]');
    const codexAuthWrap = app.querySelector('[data-codex-authorization]');
    const codexAuthLink = app.querySelector('[data-codex-auth-link]');

    const retentionForm = app.querySelector('[data-retention-form]');
    const retentionInput = retentionForm.elements.namedItem('retentionDays');
    const retentionStatus = app.querySelector('[data-retention-status]');

    let latestSettings = null;
    let busy = false;
    let retentionDirty = false;
    const dirtyFields = new Set();

    const setGlobalStatus = (message, isError = false) => {
        globalStatus.textContent = message || '';
        globalStatus.classList.toggle('error', Boolean(isError && message));
    };

    const setBusy = (next) => {
        busy = next;
        for (const btn of app.querySelectorAll(
            '[data-provider-form] button, [data-add-provider-form] button, [data-add-transcription-form] button, [data-retention-form] button, [data-transcription-choice], [data-cohere-model]',
        )) {
            btn.disabled = next;
        }
    };

    const saveSettings = async (patch, successMessage) => {
        if (busy) return false;
        setBusy(true);
        try {
            latestSettings = await apiRequest('/v1/settings', { method: 'PUT', body: patch });
            renderSettings();
            if (successMessage) setGlobalStatus(successMessage, false);
            return true;
        } catch (error) {
            setGlobalStatus(error instanceof Error ? error.message : 'Could not save settings.', true);
            return false;
        } finally {
            for (const entry of Object.values(patch.providers || {})) {
                if (entry) delete entry.apiKey;
            }
            setBusy(false);
        }
    };

    const syncKeyRequirement = (spec, keyInput, baseUrlInput, isEditRow) => {
        const loopback = Boolean(spec.customEndpoint && baseUrlInput && isLoopbackUrl(baseUrlInput.value));
        keyInput.required = !isEditRow && !loopback;
        if (isEditRow) {
            keyInput.placeholder = 'Leave blank to keep saved key';
        } else {
            keyInput.placeholder = loopback ? 'Optional for local servers' : 'Paste API key';
        }
    };

    const bindAddSection = ({ specs, disclosure, form, defaultId, setActiveTranscription }) => {
        const select = form.elements.namedItem('provider');
        const endpointWrap = form.querySelector('[data-add-endpoint-wrap], [data-add-tx-endpoint-wrap]');
        const labelInput = form.elements.namedItem('label');
        const baseUrlInput = form.elements.namedItem('baseUrl');
        const modelWrap = form.querySelector('[data-add-model-wrap]');
        const modelInput = form.elements.namedItem('model');
        const keyInput = form.elements.namedItem('apiKey');

        let optionsKey = '';
        let dirtyModel = false;
        let dirtyLabel = false;
        let dirtyBaseUrl = false;

        const currentSpec = () => specs.find((item) => item.id === select.value) || specs[0];

        const syncOptions = () => {
            const nextKey = JSON.stringify(specs.map((item) => [item.id, Boolean(latestSettings?.providers?.[item.id]?.configured)]));
            if (nextKey === optionsKey) return;
            optionsKey = nextKey;
            const selected = select.value || defaultId;
            select.replaceChildren();
            for (const item of specs) {
                const configured = Boolean(latestSettings?.providers?.[item.id]?.configured);
                const opt = document.createElement('option');
                opt.value = item.id;
                opt.textContent = configured ? `${item.label} (Ready)` : item.label;
                select.append(opt);
            }
            select.value = specs.some((item) => item.id === selected) ? selected : defaultId;
        };

        const syncFields = () => {
            const spec = currentSpec();
            const providerState = latestSettings?.providers?.[spec.id];
            if (endpointWrap) endpointWrap.hidden = !spec.customEndpoint;
            if (modelWrap) modelWrap.hidden = !spec.customizableModel;

            if (spec.customEndpoint) {
                const rawLabel = typeof providerState?.label === 'string' ? providerState.label.trim() : '';
                const savedLabel = rawLabel && !['Custom', 'OpenAI Whisper'].includes(rawLabel) ? rawLabel : '';
                const savedBaseUrl = typeof providerState?.baseUrl === 'string'
                    ? providerState.baseUrl
                    : (spec.defaultBaseUrl || '');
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
                    const currentModel = typeof providerState?.model === 'string' ? providerState.model : spec.defaultModel;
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

        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const spec = currentSpec();
            const apiKey = keyInput.value.trim();
            const baseUrl = spec.customEndpoint ? (baseUrlInput?.value.trim() || '') : '';
            const loopback = spec.customEndpoint && isLoopbackUrl(baseUrl);
            if (spec.customEndpoint && !baseUrl) {
                baseUrlInput?.reportValidity?.();
                return;
            }
            if (!loopback && !apiKey) {
                keyInput.reportValidity?.();
                return;
            }

            const fields = {};
            if (apiKey) fields.apiKey = apiKey;
            if (spec.customEndpoint) {
                fields.baseUrl = baseUrl;
                const labelVal = labelInput?.value.trim() || '';
                fields.label = labelVal === '' ? null : labelVal;
            }
            if (spec.customizableModel && modelInput) {
                const rawModel = modelInput.value.trim();
                fields.model = rawModel === '' ? null : rawModel;
            }
            keyInput.value = '';

            const patch = {
                ...(setActiveTranscription ? { transcriptionProvider: spec.id } : {}),
                providers: { [spec.id]: fields },
            };
            const ok = await saveSettings(patch, `${spec.label} saved.`);
            if (ok) {
                dirtyModel = false;
                dirtyLabel = false;
                dirtyBaseUrl = false;
                disclosure.open = false;
            }
        });

        return {
            render() {
                syncOptions();
                syncFields();
            },
        };
    };

    const createField = (id, labelText, inputAttrs) => {
        const label = document.createElement('label');
        label.className = 'settings-field';
        label.htmlFor = id;
        const span = document.createElement('span');
        span.textContent = labelText;
        const input = document.createElement('input');
        input.id = id;
        for (const [k, v] of Object.entries(inputAttrs)) {
            if (v === true) input.setAttribute(k, '');
            else if (v !== false && v !== undefined) input.setAttribute(k, String(v));
        }
        label.append(span, input);
        return { label, input };
    };

    const bindConfiguredList = ({ host, specs, emptyMessage }) => {
        let listKey = '';
        const dirtyKey = (providerId, field) => `${providerId}:${field}`;

        return {
            render(settings) {
                const configuredSpecs = specs.filter((item) => settings.providers?.[item.id]?.configured);
                const nextKey = JSON.stringify(configuredSpecs.map((item) => item.id));
                if (nextKey !== listKey) {
                    listKey = nextKey;
                    host.replaceChildren();
                    if (configuredSpecs.length === 0) {
                        const empty = document.createElement('p');
                        empty.className = 'settings-empty';
                        empty.textContent = emptyMessage;
                        host.append(empty);
                    } else {
                        for (const spec of configuredSpecs) {
                            const row = document.createElement('details');
                            row.className = 'settings-row-disclosure';
                            row.dataset.providerRow = spec.id;

                            const summary = document.createElement('summary');
                            summary.className = 'settings-row-summary';
                            const keyWrap = document.createElement('span');
                            keyWrap.className = 'settings-row-key';
                            const title = document.createElement('b');
                            title.dataset.providerTitle = spec.id;
                            title.textContent = spec.label;
                            const subtitle = document.createElement('small');
                            subtitle.dataset.providerSubtitle = spec.id;
                            keyWrap.append(title, subtitle);

                            const badge = document.createElement('span');
                            badge.className = 'settings-badge ok';
                            badge.textContent = '✓ Ready';
                            summary.append(keyWrap, badge);

                            const form = document.createElement('form');
                            form.className = 'settings-form';
                            form.dataset.providerForm = spec.id;

                            let labelInput = null;
                            let baseUrlInput = null;
                            let modelInput = null;

                            if (spec.customEndpoint) {
                                const nameField = createField(`${spec.id}Label`, 'Name', { type: 'text', name: `${spec.id}Label`, maxlength: 60, autocomplete: 'off', spellcheck: 'false' });
                                const urlField = createField(`${spec.id}BaseUrl`, 'Base URL', { type: 'url', name: `${spec.id}BaseUrl`, maxlength: 512, autocomplete: 'off', spellcheck: 'false', required: true });
                                labelInput = nameField.input;
                                baseUrlInput = urlField.input;
                                form.append(nameField.label, urlField.label);
                            }
                            if (spec.customizableModel) {
                                const modelField = createField(`${spec.id}Model`, 'desired-model-slug', { type: 'text', name: `${spec.id}Model`, maxlength: 128, autocomplete: 'off', spellcheck: 'false', placeholder: spec.defaultModel || 'desired-model-slug' });
                                modelInput = modelField.input;
                                form.append(modelField.label);
                            }

                            const keyField = createField(`${spec.id}Key`, 'API key', { type: 'password', name: `${spec.id}Key`, autocomplete: 'new-password', maxlength: 4096, placeholder: 'Leave blank to keep saved key' });
                            const keyInput = keyField.input;
                            form.append(keyField.label);

                            const actions = document.createElement('div');
                            actions.className = 'settings-actions';
                            const saveBtn = document.createElement('button');
                            saveBtn.type = 'submit';
                            saveBtn.className = 'btn-solid';
                            saveBtn.textContent = 'Save changes';
                            const removeBtn = document.createElement('button');
                            removeBtn.type = 'button';
                            removeBtn.className = 'btn-danger';
                            removeBtn.dataset.providerRemove = spec.id;
                            removeBtn.textContent = 'Remove';
                            actions.append(saveBtn, removeBtn);
                            form.append(actions);

                            labelInput?.addEventListener('input', () => dirtyFields.add(dirtyKey(spec.id, 'label')));
                            baseUrlInput?.addEventListener('input', () => dirtyFields.add(dirtyKey(spec.id, 'baseUrl')));
                            modelInput?.addEventListener('input', () => dirtyFields.add(dirtyKey(spec.id, 'model')));

                            form.addEventListener('submit', async (event) => {
                                event.preventDefault();
                                const fields = {};
                                const nextKeyVal = keyInput.value.trim();
                                if (nextKeyVal) fields.apiKey = nextKeyVal;
                                if (spec.customEndpoint && labelInput && baseUrlInput) {
                                    const nextBaseUrl = baseUrlInput.value.trim();
                                    if (!nextBaseUrl) {
                                        baseUrlInput.reportValidity?.();
                                        return;
                                    }
                                    if (!isLoopbackUrl(nextBaseUrl) && !nextKeyVal) {
                                        const prevUrl = latestSettings?.providers?.[spec.id]?.baseUrl || '';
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
                                keyInput.value = '';
                                const ok = await saveSettings({ providers: { [spec.id]: fields } }, `${spec.label} updated.`);
                                if (ok) {
                                    dirtyFields.delete(dirtyKey(spec.id, 'label'));
                                    dirtyFields.delete(dirtyKey(spec.id, 'baseUrl'));
                                    dirtyFields.delete(dirtyKey(spec.id, 'model'));
                                }
                            });

                            removeBtn.addEventListener('click', () => {
                                dirtyFields.delete(dirtyKey(spec.id, 'label'));
                                dirtyFields.delete(dirtyKey(spec.id, 'baseUrl'));
                                dirtyFields.delete(dirtyKey(spec.id, 'model'));
                                const clearFields = spec.customEndpoint
                                    ? { apiKey: null, baseUrl: null, model: null, label: null }
                                    : { apiKey: null };
                                const patch = {
                                    ...(spec.id === 'whisper_compatible' && latestSettings?.transcriptionProvider === 'whisper_compatible'
                                        ? { transcriptionProvider: 'elevenlabs' }
                                        : {}),
                                    providers: { [spec.id]: clearFields },
                                };
                                keyInput.value = '';
                                void saveSettings(patch, `${spec.label} removed.`);
                            });

                            row.append(summary, form);
                            host.append(row);
                        }
                    }
                }

                for (const spec of configuredSpecs) {
                    const providerState = settings.providers?.[spec.id];
                    const rawLabel = typeof providerState?.label === 'string' ? providerState.label.trim() : '';
                    const savedLabel = rawLabel && !['Custom', 'OpenAI Whisper'].includes(rawLabel) ? rawLabel : '';
                    const titleEl = host.querySelector(`[data-provider-title="${spec.id}"]`);
                    if (titleEl) titleEl.textContent = spec.customEndpoint && savedLabel ? savedLabel : spec.label;

                    const model = typeof providerState?.model === 'string' ? providerState.model : '';
                    const baseUrl = typeof providerState?.baseUrl === 'string' ? providerState.baseUrl : '';
                    const subtitleEl = host.querySelector(`[data-provider-subtitle="${spec.id}"]`);
                    if (subtitleEl) {
                        if (spec.id === 'elevenlabs') subtitleEl.textContent = `${model || 'scribe_v3'} · API key`;
                        else if (spec.customEndpoint) subtitleEl.textContent = [model || 'API key', baseUrl].filter(Boolean).join(' · ');
                        else subtitleEl.textContent = model || 'API key';
                    }

                    const labelInput = host.querySelector(`#${spec.id}Label`);
                    if (labelInput && !dirtyFields.has(dirtyKey(spec.id, 'label'))) labelInput.value = savedLabel;
                    const baseUrlInput = host.querySelector(`#${spec.id}BaseUrl`);
                    if (baseUrlInput && !dirtyFields.has(dirtyKey(spec.id, 'baseUrl'))) baseUrlInput.value = baseUrl;
                    const modelInput = host.querySelector(`#${spec.id}Model`);
                    if (modelInput && !dirtyFields.has(dirtyKey(spec.id, 'model'))) modelInput.value = model || spec.defaultModel;
                }
                setBusy(busy);
            },
        };
    };

    const configuredTxList = bindConfiguredList({
        host: transcriptionHost,
        specs: TRANSCRIPTION_PROVIDERS,
        emptyMessage: 'No transcription providers added yet.',
    });
    const addTxSection = bindAddSection({
        specs: TRANSCRIPTION_PROVIDERS,
        disclosure: addTxDisclosure,
        form: addTxForm,
        defaultId: 'elevenlabs',
        setActiveTranscription: true,
    });

    const configuredAnalysisList = bindConfiguredList({
        host: configuredHost,
        specs: API_PROVIDERS,
        emptyMessage: 'No API keys added yet.',
    });
    const addAnalysisSection = bindAddSection({
        specs: API_PROVIDERS,
        disclosure: addDisclosure,
        form: addForm,
        defaultId: 'openai',
        setActiveTranscription: false,
    });

    for (const button of transcriptionButtons) {
        button.addEventListener('click', () => {
            const choice = button.dataset.transcriptionChoice;
            if (!choice || busy) return;
            void saveSettings({ transcriptionProvider: choice }, 'Default transcription updated.');
        });
    }

    for (const button of cohereModelButtons) {
        button.addEventListener('click', () => {
            const model = button.dataset.cohereModel;
            if (!model || busy) return;
            void saveSettings({ transcriptionProvider: 'cohere_local', cohereModel: model }, 'Cohere model updated.');
        });
    }

    claudeForm.addEventListener('submit', (event) => {
        event.preventDefault();
        const apiKey = claudeKeyInput.value.trim();
        if (!apiKey) return;
        claudeKeyInput.value = '';
        void saveSettings({ providers: { claude: { apiKey } } }, 'Claude setup token saved.');
    });

    claudeRemoveBtn.addEventListener('click', () => {
        claudeKeyInput.value = '';
        void saveSettings({ providers: { claude: { apiKey: null } } }, 'Claude setup token removed.');
    });

    retentionInput.addEventListener('input', () => {
        retentionDirty = true;
        retentionStatus.textContent = '';
    });

    retentionForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        const retentionDays = retentionInput.value === '' ? null : Number(retentionInput.value);
        const ok = await saveSettings({ retentionDays }, '');
        retentionStatus.classList.toggle('error', !ok);
        retentionStatus.textContent = ok ? 'Retention saved.' : 'Could not save retention.';
        if (ok) retentionDirty = false;
    });

    const renderSettings = () => {
        addTxSection.render();
        addAnalysisSection.render();
        if (!latestSettings) return;

        if (!retentionDirty) {
            retentionInput.value = latestSettings.retentionDays === null ? '' : String(latestSettings.retentionDays);
        }

        const activeTx = latestSettings.transcriptionProvider || 'elevenlabs';
        const cohere = latestSettings.cohereLocal;
        for (const button of transcriptionButtons) {
            button.setAttribute('aria-pressed', String(button.dataset.transcriptionChoice === activeTx));
        }
        cohereModelGroup.hidden = activeTx !== 'cohere_local';
        for (const button of cohereModelButtons) {
            button.setAttribute('aria-pressed', String(button.dataset.cohereModel === cohere?.model));
        }

        if (activeTx === 'cohere_local') {
            const modelName = cohere?.model === 'cohere-transcribe-2.0' ? '2.0' : '2.0 Nano';
            transcriptionSummary.textContent = `Cohere ${modelName} (${cohere?.device || 'local'})`;
        } else if (activeTx === 'whisper_compatible') {
            const label = latestSettings.providers?.whisper_compatible?.label;
            transcriptionSummary.textContent = label && label !== 'OpenAI Whisper' ? label : 'OpenAI Whisper';
        } else {
            transcriptionSummary.textContent = 'ElevenLabs Scribe';
        }

        const txReady = activeTx === 'cohere_local'
            ? Boolean(cohere?.configured)
            : Boolean(latestSettings.providers?.[activeTx]?.configured);
        transcriptionBadge.classList.toggle('ok', txReady);
        if (activeTx === 'cohere_local') {
            transcriptionBadge.textContent = !txReady
                ? '✕ Offline'
                : cohere?.loaded === false
                    ? '✓ Standby'
                    : cohere?.loaded === true
                        ? '✓ Loaded'
                        : '✓ Ready';
        } else {
            transcriptionBadge.textContent = txReady ? '✓ Ready' : '✕ No key';
        }

        const fallbackSuffix = latestSettings.providers?.elevenlabs?.configured
            ? ' (ElevenLabs fallback active for others)'
            : '';
        cohereStatus.textContent = !cohere?.configured
            ? 'Start local Cohere ASR sidecar (-WithLocalAsr) or switch to ElevenLabs.'
            : cohere.loaded === false
                ? `Local sidecar in standby (${cohere.backend || 'auto'}/${cohere.device || 'cpu'}) · loads on generate · 14 native languages.${fallbackSuffix}`
                : `Local sidecar ready (${cohere.backend || 'auto'}/${cohere.device || 'cpu'}) · 14 native languages.${fallbackSuffix}`;

        configuredTxList.render(latestSettings);
        configuredAnalysisList.render(latestSettings);

        const renderLocalTranslatorRow = (info, row, summaryEl, badgeEl) => {
            row.hidden = !(info?.enabled || info?.available);
            if (!info) return;
            const summaryParts = [info.model, info.url].filter(Boolean);
            if (info.configured && info.loaded === false) {
                summaryParts.push('Standby (loads on generate)');
            } else if (info.configured && info.loaded === true && (info.cpuLayers || 0) > 0) {
                summaryParts.push(`GPU+CPU (${info.gpuLayers || 0}/${info.cpuLayers || 0})`);
            }
            summaryEl.textContent = summaryParts.join(' · ');
            badgeEl.classList.toggle('ok', Boolean(info.configured));
            badgeEl.textContent = !info.configured
                ? '✕ Offline'
                : info.loaded === false
                    ? '✓ Standby'
                    : info.loaded === true
                        ? '✓ Loaded'
                        : '✓ Ready';
        };
        renderLocalTranslatorRow(latestSettings.localFastTranslator, localFastRow, localFastSummary, localFastBadge);
        renderLocalTranslatorRow(latestSettings.localHyTranslator, localHyRow, localHySummary, localHyBadge);

        claudeRemoveBtn.hidden = !latestSettings.providers?.claude?.configured;
        claudeCliMissing.hidden = Boolean(latestSettings.providers?.claude?.available);
        drawClaudeAccount();
    };

    // ==================== Claude Subscription Account ====================
    let claudeAccount = null;
    let claudeError = '';
    let claudeBusy = false;
    let claudeAutoOpen = false;
    let claudeTimer = null;

    const claudePending = () => ['pending', 'awaiting_code', 'verifying'].includes(claudeAccount?.login?.status || '');

    const drawClaudeAccount = () => {
        const tokenConfigured = Boolean(latestSettings?.providers?.claude?.configured);
        const loginStatus = claudeAccount?.login?.status;
        let text = claudeError;
        if (!text) {
            if (!claudeAccount) text = 'Loading Claude connection…';
            else if (!claudeAccount.available) text = 'Install Claude Code CLI 2.1.280 or newer on the backend.';
            else if (claudeAccount.error) text = 'Unable to load Claude. Check the backend and refresh.';
            else if (claudeAccount.connected) text = claudeAccount.email ? `Claude connected. ${claudeAccount.email}` : 'Claude connected.';
            else if (loginStatus === 'awaiting_code') text = 'Waiting for the Claude sign-in code…';
            else if (claudePending()) text = 'Checking Claude sign-in…';
            else if (loginStatus === 'failed') text = 'Claude sign-in failed. Try signing in again.';
            else text = 'Claude is not connected.';
        }
        claudeStatus.textContent = text;
        claudeStatus.classList.toggle('error', Boolean(claudeError));

        claudeConnect.disabled = claudeBusy || !claudeAccount?.available || claudePending();
        claudeConnect.hidden = claudeAccount?.connected === true;
        claudeDisconnect.disabled = claudeBusy;
        claudeDisconnect.hidden = !claudeAccount || (!claudeAccount.connected && !claudePending());
        claudeRefresh.disabled = claudeBusy;

        const authUrl = claudeAccount?.login?.authUrl;
        const trustedUrl = authUrl && isTrustedAuthUrl(authUrl, ['claude.com', 'claude.ai']);
        claudeAuthForm.hidden = loginStatus !== 'awaiting_code' || !trustedUrl;
        if (!claudeAuthForm.hidden) {
            claudeAuthLink.href = authUrl;
        } else {
            claudeAuthLink.removeAttribute('href');
            claudeCodeInput.value = '';
        }

        const ok = Boolean(claudeAccount?.available !== false && (claudeAccount?.connected || tokenConfigured));
        claudeBadge.classList.toggle('ok', ok);
        claudeBadge.textContent = !claudeAccount && !tokenConfigured
            ? '—'
            : claudeAccount?.available === false ? 'Unavailable'
            : ok ? '✓ Ready'
            : claudePending() ? 'Signing in…'
            : 'Not connected';
    };

    const scheduleClaude = () => {
        if (claudeTimer) clearTimeout(claudeTimer);
        if (claudePending() && claudeAccount?.login?.status !== 'awaiting_code') {
            claudeTimer = setTimeout(() => void runClaude('GET', '/v1/claude'), 2000);
        }
    };

    const runClaude = async (method, path, body) => {
        if (claudeBusy) return;
        if (claudeTimer) clearTimeout(claudeTimer);
        claudeBusy = true;
        claudeError = '';
        drawClaudeAccount();
        try {
            claudeAccount = await apiRequest(path, { method, body });
            if (claudeAutoOpen && claudeAccount?.login?.status === 'awaiting_code' && isTrustedAuthUrl(claudeAccount.login.authUrl, ['claude.com', 'claude.ai'])) {
                claudeAutoOpen = false;
                window.open(claudeAccount.login.authUrl, '_blank', 'noopener,noreferrer');
            }
            if (!claudePending()) claudeAutoOpen = false;
            if (method !== 'GET') await loadSettingsOnly();
        } catch (error) {
            claudeError = error instanceof Error ? error.message : 'Unable to load Claude.';
        } finally {
            claudeBusy = false;
            drawClaudeAccount();
            scheduleClaude();
        }
    };

    claudeConnect.addEventListener('click', () => {
        claudeAutoOpen = true;
        void runClaude('POST', '/v1/claude/login');
    });
    claudeDisconnect.addEventListener('click', () => {
        claudeAutoOpen = false;
        void runClaude('DELETE', '/v1/claude');
    });
    claudeRefresh.addEventListener('click', () => void runClaude('GET', '/v1/claude'));
    claudeAuthForm.addEventListener('submit', (event) => {
        event.preventDefault();
        const code = claudeCodeInput.value.trim();
        if (code) void runClaude('POST', '/v1/claude/login/code', { code });
    });

    // ==================== Codex Account ====================
    let codexAccount = null;
    let codexError = '';
    let codexBusy = false;
    let codexAutoOpen = false;
    let codexTimer = null;

    const codexPending = () => ['pending', 'awaiting_authorization'].includes(codexAccount?.login?.status || '');

    const drawCodexAccount = () => {
        let text = codexError;
        if (!text) {
            if (!codexAccount) text = 'Loading Codex connection…';
            else if (!codexAccount.available) text = 'Codex is unavailable. Install the Codex CLI on the backend and refresh.';
            else if (codexAccount.error) text = codexAccount.error;
            else if (codexAccount.connected) text = 'Codex connected.';
            else if (codexPending()) text = 'Waiting for ChatGPT sign-in…';
            else if (codexAccount.login?.status === 'failed') text = 'Codex sign-in failed. Try signing in again.';
            else text = 'Codex is not connected.';
        }
        codexStatus.textContent = text;
        codexStatus.classList.toggle('error', Boolean(codexError));

        codexConnect.disabled = codexBusy || !codexAccount?.available || codexPending();
        codexConnect.hidden = codexAccount?.connected === true;
        codexDisconnect.disabled = codexBusy;
        codexDisconnect.hidden = !codexAccount || (!codexAccount.connected && !codexPending() && codexAccount.available && !codexAccount.error && !codexError);
        codexRefresh.disabled = codexBusy;

        const authUrl = codexAccount?.login?.authUrl;
        const trustedUrl = authUrl && isTrustedAuthUrl(authUrl, ['auth.openai.com', 'chatgpt.com']);
        codexAuthWrap.hidden = !codexPending() || !trustedUrl;
        if (!codexAuthWrap.hidden) codexAuthLink.href = authUrl;
        else codexAuthLink.removeAttribute('href');

        const ok = Boolean(codexAccount?.available && codexAccount?.connected);
        codexBadge.classList.toggle('ok', ok);
        codexBadge.textContent = !codexAccount
            ? '—'
            : !codexAccount.available ? 'Unavailable'
            : ok ? '✓ Ready'
            : codexPending() ? 'Signing in…'
            : 'Not connected';
    };

    const scheduleCodex = () => {
        if (codexTimer) clearTimeout(codexTimer);
        if (codexPending()) {
            codexTimer = setTimeout(() => void runCodex('GET', '/v1/codex'), 2000);
        }
    };

    const runCodex = async (method, path) => {
        if (codexBusy) return;
        if (codexTimer) clearTimeout(codexTimer);
        codexBusy = true;
        codexError = '';
        drawCodexAccount();
        try {
            codexAccount = await apiRequest(path, { method });
            if (!codexPending()) codexAutoOpen = false;
            if (codexAutoOpen && codexPending() && isTrustedAuthUrl(codexAccount?.login?.authUrl, ['auth.openai.com', 'chatgpt.com'])) {
                codexAutoOpen = false;
                window.open(codexAccount.login.authUrl, '_blank', 'noopener,noreferrer');
            }
        } catch (error) {
            codexError = error instanceof Error ? error.message : 'Unable to load Codex.';
        } finally {
            codexBusy = false;
            drawCodexAccount();
            scheduleCodex();
        }
    };

    codexConnect.addEventListener('click', () => {
        codexAutoOpen = true;
        void runCodex('POST', '/v1/codex/login');
    });
    codexDisconnect.addEventListener('click', () => {
        codexAutoOpen = false;
        void runCodex('DELETE', '/v1/codex');
    });
    codexRefresh.addEventListener('click', () => void runCodex('GET', '/v1/codex'));

    // ==================== Initial Load ====================
    const loadSettingsOnly = async () => {
        try {
            latestSettings = await apiRequest('/v1/settings');
            renderSettings();
        } catch (error) {
            setGlobalStatus(error instanceof Error ? error.message : 'Unable to load settings.', true);
        }
    };

    const loadAll = async () => {
        await Promise.all([
            loadSettingsOnly(),
            runClaude('GET', '/v1/claude'),
            runCodex('GET', '/v1/codex'),
        ]);
    };

    void loadAll();
})();
