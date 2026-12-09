@extends('layouts.site')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/site/settings.css') }}?v={{ filemtime(public_path('css/site/settings.css')) }}">
@endpush

@push('scripts')
    <script defer src="{{ asset('js/settings-page.js') }}?v={{ filemtime(public_path('js/settings-page.js')) }}"></script>
@endpush

@section('content')
    <section class="settings-shell" data-settings-app>
        <header class="settings-hero">
            <p class="eyebrow">Instance configuration</p>
            <h1>Models &amp; API keys</h1>
            <p class="settings-lead">Configure audio transcription, text analysis providers, subscriptions, and storage on this backend. The extension picks up changes automatically.</p>
            <p class="settings-status-banner" role="status" aria-live="polite" data-global-status></p>
        </header>

        <div class="settings-grid">
            <!-- ========================= AUDIO TRANSCRIPTION ========================= -->
            <section class="settings-card" aria-labelledby="heading-transcription">
                <div class="settings-card-head">
                    <p class="eyebrow">Audio transcription</p>
                    <h2 id="heading-transcription">Speech-to-text providers</h2>
                    <p class="settings-copy">Add API keys or local endpoints here, then switch transcribers anytime from the extension Watch tab.</p>
                </div>

                <div class="provider-stack" data-transcription-providers></div>

                <details class="settings-row-disclosure" data-transcription-engine>
                    <summary class="settings-row-summary">
                        <span class="settings-row-key">
                            <b>Default transcription</b>
                            <small data-transcription-summary>Loading…</small>
                        </span>
                        <span class="settings-badge" data-transcription-badge>—</span>
                    </summary>
                    <div class="settings-row-body">
                        <div class="seg-group" role="group" aria-label="Default transcription">
                            <button type="button" class="seg-btn" data-transcription-choice="elevenlabs" aria-pressed="false">ElevenLabs</button>
                            <button type="button" class="seg-btn" data-transcription-choice="whisper_compatible" aria-pressed="false">Whisper</button>
                            <button type="button" class="seg-btn" data-transcription-choice="cohere_local" aria-pressed="false">Cohere 2 (Local)</button>
                        </div>
                        <div class="seg-group" role="group" aria-label="Cohere model" data-cohere-model-group hidden>
                            <button type="button" class="seg-btn" data-cohere-model="cohere-transcribe-2.0-nano" aria-pressed="false">2.0 Nano (Fast)</button>
                            <button type="button" class="seg-btn" data-cohere-model="cohere-transcribe-2.0" aria-pressed="false">2.0 (2B)</button>
                        </div>
                        <p class="settings-microcopy" data-cohere-status></p>
                    </div>
                </details>

                <details class="settings-row-disclosure add-disclosure" data-add-transcription-disclosure>
                    <summary class="settings-row-summary">
                        <span class="settings-add-title">+ Add API key</span>
                    </summary>
                    <form class="settings-form" data-add-transcription-form>
                        <label class="settings-field">
                            <span>Provider</span>
                            <select name="provider"></select>
                        </label>
                        <div class="settings-form-group" data-add-tx-endpoint-wrap hidden>
                            <label class="settings-field">
                                <span>Name</span>
                                <input type="text" name="label" maxlength="60" autocomplete="off" spellcheck="false" placeholder="OpenAI Whisper">
                            </label>
                            <label class="settings-field">
                                <span>Base URL</span>
                                <input type="url" name="baseUrl" maxlength="512" autocomplete="off" spellcheck="false" placeholder="http://127.0.0.1:8080/v1">
                            </label>
                            <label class="settings-field">
                                <span>desired-model-slug</span>
                                <input type="text" name="model" maxlength="128" autocomplete="off" spellcheck="false" placeholder="whisper-1">
                            </label>
                        </div>
                        <label class="settings-field">
                            <span>API key</span>
                            <input type="password" name="apiKey" autocomplete="new-password" maxlength="4096" required placeholder="Paste API key">
                        </label>
                        <div class="settings-actions">
                            <button type="submit" class="btn-solid">Add provider</button>
                        </div>
                    </form>
                </details>
            </section>

            <!-- ============================ TEXT ANALYSIS ============================ -->
            <section class="settings-card" aria-labelledby="heading-analysis">
                <div class="settings-card-head">
                    <p class="eyebrow">Text analysis</p>
                    <h2 id="heading-analysis">Translation, tokenization &amp; readings</h2>
                    <p class="settings-copy">Configure your API providers and subscriptions here, then assign them to Initial analysis or Refinement in the Watch tab.</p>
                </div>

                <div class="provider-stack" data-configured-providers></div>

                <div class="settings-static-row" data-local-fast-translator-row hidden>
                    <span class="settings-row-key">
                        <b>Local fast model</b>
                        <small data-local-fast-translator-summary></small>
                    </span>
                    <span class="settings-badge" data-local-fast-translator-badge>—</span>
                </div>

                <div class="settings-static-row" data-local-hy-translator-row hidden>
                    <span class="settings-row-key">
                        <b>Local Hy-MT3 model</b>
                        <small data-local-hy-translator-summary></small>
                    </span>
                    <span class="settings-badge" data-local-hy-translator-badge>—</span>
                </div>

                <details class="settings-row-disclosure add-disclosure" data-add-provider-disclosure>
                    <summary class="settings-row-summary">
                        <span class="settings-add-title">+ Add API key</span>
                    </summary>
                    <form class="settings-form" data-add-provider-form>
                        <label class="settings-field">
                            <span>Provider</span>
                            <select name="provider"></select>
                        </label>
                        <div class="settings-form-group" data-add-endpoint-wrap hidden>
                            <label class="settings-field">
                                <span>Name</span>
                                <input type="text" name="label" maxlength="60" autocomplete="off" spellcheck="false" placeholder="Local LLM">
                            </label>
                            <label class="settings-field">
                                <span>Base URL</span>
                                <input type="url" name="baseUrl" maxlength="512" autocomplete="off" spellcheck="false" placeholder="http://127.0.0.1:1234/v1">
                            </label>
                        </div>
                        <label class="settings-field" data-add-model-wrap>
                            <span>desired-model-slug</span>
                            <input type="text" name="model" maxlength="128" autocomplete="off" spellcheck="false">
                        </label>
                        <label class="settings-field">
                            <span>API key</span>
                            <input type="password" name="apiKey" autocomplete="new-password" maxlength="4096" required placeholder="Paste API key">
                        </label>
                        <div class="settings-actions">
                            <button type="submit" class="btn-solid">Add provider</button>
                        </div>
                    </form>
                </details>

                <div class="settings-subsection">
                    <p class="eyebrow">Subscriptions</p>

                    <details class="settings-row-disclosure" data-claude-account>
                        <summary class="settings-row-summary">
                            <span class="settings-row-key">
                                <b>Claude subscription</b>
                                <small>Claude sign-in</small>
                            </span>
                            <span class="settings-badge" data-claude-badge>—</span>
                        </summary>
                        <div class="settings-row-body">
                            <p class="settings-copy">Sign in with your Claude subscription to use Claude for text analysis.</p>
                            <p class="settings-status-line" role="status" aria-live="polite" data-claude-status></p>
                            <p class="settings-microcopy" data-claude-cli-missing hidden>Install Claude Code CLI 2.1.280 or newer on the backend.</p>
                            <form class="settings-form" data-claude-authorization hidden>
                                <p class="settings-copy">Sign in on the Claude page, copy the code it shows, and paste it here.</p>
                                <div class="settings-actions">
                                    <a class="btn-outline" data-claude-auth-link target="_blank" rel="noopener noreferrer">Open Claude sign-in</a>
                                </div>
                                <label class="settings-field">
                                    <span>Sign-in code</span>
                                    <input type="text" name="claudeCode" autocomplete="off" spellcheck="false" maxlength="4096" required>
                                </label>
                                <div class="settings-actions">
                                    <button type="submit" class="btn-solid">Submit code</button>
                                </div>
                            </form>
                            <div class="settings-actions">
                                <button type="button" class="btn-solid" data-claude-connect disabled>Sign in with Claude</button>
                                <button type="button" class="btn-danger" data-claude-disconnect hidden>Disconnect Claude</button>
                                <button type="button" class="btn-outline" data-claude-refresh>Refresh</button>
                            </div>
                            <details class="settings-subdisclosure" data-claude-token-disclosure>
                                <summary>Use setup token instead</summary>
                                <form class="settings-form" data-provider-form="claude">
                                    <label class="settings-field" for="claudeKey">
                                        <span>Subscription token</span>
                                        <input id="claudeKey" type="password" name="claudeKey" autocomplete="new-password" maxlength="4096">
                                    </label>
                                    <div class="settings-actions">
                                        <button type="submit" class="btn-solid">Save token</button>
                                        <button type="button" class="btn-danger" data-provider-remove="claude" hidden>Remove token</button>
                                    </div>
                                </form>
                            </details>
                        </div>
                    </details>

                    <details class="settings-row-disclosure" data-codex-account>
                        <summary class="settings-row-summary">
                            <span class="settings-row-key">
                                <b>Codex</b>
                                <small>ChatGPT sign-in</small>
                            </span>
                            <span class="settings-badge" data-codex-badge>—</span>
                        </summary>
                        <div class="settings-row-body">
                            <p class="settings-copy">Sign in with ChatGPT to use Codex for text analysis.</p>
                            <p class="settings-status-line" role="status" aria-live="polite" data-codex-status></p>
                            <div class="settings-form-group" data-codex-authorization hidden>
                                <p class="settings-copy">Finish signing in in the browser tab, then return here. If no tab opened, use the link below.</p>
                                <div class="settings-actions">
                                    <a class="btn-outline" data-codex-auth-link target="_blank" rel="noopener noreferrer">Open ChatGPT sign-in</a>
                                </div>
                            </div>
                            <div class="settings-actions">
                                <button type="button" class="btn-solid" data-codex-connect disabled>Sign in with Codex</button>
                                <button type="button" class="btn-danger" data-codex-disconnect hidden>Disconnect Codex</button>
                                <button type="button" class="btn-outline" data-codex-refresh>Refresh</button>
                            </div>
                        </div>
                    </details>
                </div>

                <p class="settings-footnote">Keys are encrypted and stored only on your backend. Provider usage is billed directly to your keys.</p>
            </section>

            <!-- ============================== STORAGE ================================ -->
            <section class="settings-card settings-card-wide" aria-labelledby="heading-storage">
                <div class="settings-card-head">
                    <p class="eyebrow">Storage</p>
                    <h2 id="heading-storage">Saved track retention</h2>
                    <p class="settings-copy">Delete saved tracks automatically after a number of days from their generation date. Leave blank to keep tracks forever.</p>
                </div>
                <form class="settings-retention-form" data-retention-form>
                    <label class="settings-field settings-field-inline">
                        <span>Retention days</span>
                        <input type="number" min="1" max="36500" step="1" name="retentionDays" placeholder="∞">
                    </label>
                    <button type="submit" class="btn-solid">Save</button>
                    <span class="settings-status-line" role="status" aria-live="polite" data-retention-status></span>
                </form>
            </section>
        </div>
    </section>
@endsection
