@extends('layouts.site')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/site/guide.css') }}?v={{ filemtime(public_path('css/site/guide.css')) }}">
@endpush

@section('content')
    <header class="page-hero guide-hero" id="guide-top">
        <p class="eyebrow">{{ __('The user guide') }}</p>
        <h1>{!! strtr(e(__('How To :slot1:Use.:slot2:')), [':slot1:' => '<span class="hl">', ':slot2:' => '</span>']) !!}</h1>
        <p>{{ __('From your first install to your next favorite song. Find the steps for every tool in the extension.') }}</p>
        <p><a class="button button-accent" href="{{ route('settings') }}">{{ __('Configure Models & API') }}</a></p>
    </header>

    <div class="section guide-layout">
        <aside class="guide-sidebar">
            <details class="guide-contents" open>
                <summary>{{ __('In this guide') }}</summary>
                <nav aria-label="{{ __('Guide contents') }}">
                    <p class="eyebrow">{{ __('Get started') }}</p>
                    <a href="#how-to-install">{{ __('How to install') }}</a>
                    <a href="#generate-subtitles">{{ __('Generate subtitles') }}</a>
                    <a href="#transcript">{{ __('Read the transcript') }}</a>
                    <p class="eyebrow">{{ __('Make corrections') }}</p>
                    <a href="#replace-lyrics">{{ __('Replace full lyrics & Known Lyrics') }}</a>
                    <a href="#fix-a-word">{{ __('Fix a single word') }}</a>
                    <p class="eyebrow">{{ __('Study your way') }}</p>
                    <a href="#word-cards">{{ __('Explore word cards') }}</a>
                    <a href="#study-tools">{{ __('Display & study tools') }}</a>
                    <a href="#keyboard-shortcuts">{{ __('Keyboard shortcuts') }}</a>
                    <p class="eyebrow">{{ __('Manage & get help') }}</p>
                    <a href="#saved-generations">{{ __('Saved generations & history') }}</a>
                    <a href="#setup">{{ __('Set up your instance') }}</a>
                    <a href="#troubleshooting">{{ __('Troubleshooting') }}</a>
                </nav>
            </details>
        </aside>

        <article class="guide-copy" aria-label="{{ __('Extension instructions') }}">
            <section id="how-to-install" aria-labelledby="install-title">
                <p class="eyebrow">{{ __('01 / Get started') }}</p>
                <h2 id="install-title">{{ __('How to install') }}</h2>
                <p>{{ __('Use desktop Chrome. The extension works with public YouTube videos and Shorts; existing captions are not required.') }}</p>

                <h3>{{ __('Windows desktop download') }}</h3>
                <p>{{ __('Extract the Transcribe download and open Transcribe.exe. Select Install all requirements, then Start backend. Complete any Docker Desktop prompts and wait until the panel says Ready.') }}</p>
                <p>{{ __('The desktop download includes an extension folder. In the manual steps below, choose that folder inside your extracted Transcribe download.') }}</p>

                <h3 id="chrome-web-store">{{ __('From the Chrome Web Store') }}</h3>
                @if (config('marketing.chrome_extension_url'))
                    <p>{!! strtr(e(__(':slot1:Open Chrome Web Store :slot2:↗:slot3::slot4:')), [':slot1:' => '<a class="button button-accent" href="'.e(config('marketing.chrome_extension_url')).'">', ':slot2:' => '<span aria-hidden="true">', ':slot3:' => '</span>', ':slot4:' => '</a>']) !!}</p>
                @else
                    <p>{{ __('The Chrome Web Store link is not available here yet. If you have been given an extension ZIP, use the manual steps below.') }}</p>
                @endif
                <ol>
                    <li>{{ __('Open the extension’s Chrome Web Store listing in Chrome.') }}</li>
                    <li>{!! strtr(e(__('Select :slot1:Add to Chrome:slot2:, review the permissions, and confirm with :slot3:Add extension:slot4:.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>', ':slot3:' => '<strong>', ':slot4:' => '</strong>']) !!}</li>
                    <li>{!! strtr(e(__('Open Chrome’s :slot1:Extensions:slot2: menu (the puzzle icon) and pin the extension so it stays in your toolbar.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>']) !!}</li>
                </ol>

                <h3 id="manual-install">{{ __('From a downloaded ZIP') }}</h3>
                <ol>
                    <li>{{ __('Download the extension ZIP provided to you and extract it into a folder you will keep on your computer.') }}</li>
                    <li>{!! strtr(e(__('Type :slot1: into Chrome’s address bar and press Enter.')), [':slot1:' => '<code>chrome://extensions</code>']) !!}</li>
                    <li>{!! strtr(e(__('Turn on :slot1:Developer mode:slot2: in the upper-right corner.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>']) !!}</li>
                    <li>{!! strtr(e(__('Select :slot1:Load unpacked:slot2: and choose the extracted folder containing :slot3:. Choose the folder, not the ZIP file.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>', ':slot3:' => '<code>manifest.json</code>']) !!}</li>
                    <li>{!! strtr(e(__('Check that the extension is enabled. Open Chrome’s :slot1:Extensions:slot2: menu and pin it to your toolbar.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>']) !!}</li>
                </ol>
                <p>{!! strtr(e(__('For a manual update, extract the new package into that same folder, then select the extension’s reload button on :slot1:. Refresh your open YouTube pages afterward.')), [':slot1:' => '<code>chrome://extensions</code>']) !!}</p>

                <x-guide-screenshot
                    image="manual-install.png" :width="640" :height="114" :wide="true"
                    title="{{ __('Load the extracted extension') }}"
                    alt="{{ __('Chrome Extensions toolbar with Developer mode on and the Load unpacked button visible.') }}"
                    :steps="[
                        ['x' => 487, 'y' => 9, 'w' => 147, 'h' => 39, 'cx' => 628, 'cy' => 54, 'text' => __('Turn on Developer mode. Chrome then shows the manual installation buttons.')],
                        ['x' => 21, 'y' => 63, 'w' => 130, 'h' => 41, 'cx' => 164, 'cy' => 83, 'text' => __('Select Load unpacked, then choose the extracted folder containing manifest.json.')],
                    ]"
                />

                <h3>{{ __('Connect your instance') }}</h3>
                <ol>
                    <li>{{ __('Open a public YouTube video or Short and select the extension’s toolbar icon. Its side panel opens beside the page.') }}</li>
                    <li>{!! strtr(e(__('Open :slot1:Models & API:slot2: on your backend (or select :slot3:Settings → Open provider settings:slot4: in the panel) and configure your transcription and analysis providers. See the instance setup steps below.')), [':slot1:' => '<a href="'.e(route('settings')).'">', ':slot2:' => '</a>', ':slot3:' => '<strong>', ':slot4:' => '</strong>']) !!}</li>
                    <li>{!! strtr(e(__('Return to :slot1:Watch:slot2:, choose your languages, analysis, and transcription options, then generate subtitles.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>']) !!}</li>
                </ol>
            </section>

            <section id="generate-subtitles" aria-labelledby="generate-title">
                <p class="eyebrow">{{ __('02 / Watch') }}</p>
                <h2 id="generate-title">{{ __('Generate subtitles') }}</h2>
                <ol>
                    <li>{!! strtr(e(__('Open your video and the extension’s :slot1:Watch:slot2: tab. Check that the video at the top of the panel is the one you want.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>']) !!}</li>
                    <li>{!! strtr(e(__('Select :slot1:Languages:slot2:. Choose the :slot3:Video language:slot4:, or keep :slot5:Auto detect:slot6: when you are unsure. Choose your :slot7:Translation language:slot8: separately. Video language resets to Auto detect when you open a new video or reopen the panel.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>', ':slot3:' => '<strong>', ':slot4:' => '</strong>', ':slot5:' => '<strong>', ':slot6:' => '</strong>', ':slot7:' => '<strong>', ':slot8:' => '</strong>']) !!}</li>
                    <li>{!! strtr(e(__('Beside :slot1:Show:slot2:, toggle :slot3:Translation:slot4: and, if wanted, :slot5:Romanization:slot6: (a reading in Latin letters, where available).')), [':slot1:' => '<strong>', ':slot2:' => '</strong>', ':slot3:' => '<strong>', ':slot4:' => '</strong>', ':slot5:' => '<strong>', ':slot6:' => '</strong>']) !!}</li>
                    <li>{!! strtr(e(__('Select :slot1:Analysis:slot2: to pick your analysis pipeline. Choose an :slot3:Initial analysis:slot4: provider (such as the :slot5:Local fast model:slot6: for immediate captions or a configured API provider) and optionally enable :slot7:Refine in background:slot8: to upgrade translations, readings, and tokens with a stronger model or subscription.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>', ':slot3:' => '<strong>', ':slot4:' => '</strong>', ':slot5:' => '<strong>', ':slot6:' => '</strong>', ':slot7:' => '<strong>', ':slot8:' => '</strong>']) !!}</li>
                    <li>{!! strtr(e(__('Select :slot1:Transcription:slot2: to choose your speech-to-text engine for this video: :slot3:Cohere 2 (Local):slot4: (:slot5:2.0 Nano:slot6: or :slot7:2.0:slot8:), :slot9:ElevenLabs:slot10:, or a :slot11:Whisper:slot12:-compatible endpoint.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>', ':slot3:' => '<strong>', ':slot4:' => '</strong>', ':slot5:' => '<strong>', ':slot6:' => '</strong>', ':slot7:' => '<strong>', ':slot8:' => '</strong>', ':slot9:' => '<strong>', ':slot10:' => '</strong>', ':slot11:' => '<strong>', ':slot12:' => '</strong>']) !!}</li>
                    <li>{!! strtr(e(__('Select :slot1:Generate subtitles:slot2: to start. Progress updates live as audio is transcribed and analyzed, and subtitles appear on the video as each batch finishes. You can close the side panel while generation continues.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>']) !!}</li>
                </ol>
                <p>{!! strtr(e(__('Editing and interactive word cards become available once the track is complete. When using local Cohere, enable :slot1:Settings → Preloading → Speculative preload:slot2: to pre-download audio and warm up the first chunk in the background.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>']) !!}</p>
                <aside class="guide-note">{{ __('Cancellation stops remaining work where possible. Provider requests already sent can still finish and incur provider charges.') }}</aside>
                <p>{!! strtr(e(__('To try different languages, layers, analysis models, or transcribers on a video with a completed track, open :slot1:More tools (⋯) → Generate again:slot2: (or :slot3:Generate new track:slot4: in the Saved tracks menu). Changing next-generation settings does not change an existing saved track.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>', ':slot3:' => '<strong>', ':slot4:' => '</strong>']) !!}</p>
            </section>

            <section id="transcript" aria-labelledby="transcript-title">
                <p class="eyebrow">{{ __('03 / Watch') }}</p>
                <h2 id="transcript-title">{{ __('Read the transcript') }}</h2>
                <p>{{ __('After generation, Watch shows a timed transcript beside the video. The current line is highlighted as the video plays, and the list stays stationary so your reading position does not jump.') }}</p>
                <ul>
                    <li>{!! strtr(e(__('Select the :slot1:Search:slot2: icon in the toolbar to filter lines by source text, romanization, or translation.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>']) !!}</li>
                    <li>{!! strtr(e(__('Click a line (or press :slot1:Enter:slot2: on a focused line) to seek the video to that point.')), [':slot1:' => '<kbd>', ':slot2:' => '</kbd>']) !!}</li>
                    <li>{!! strtr(e(__('Hover or focus a line to reveal :slot1:Replay:slot2:, :slot3:Copy:slot4:, and :slot5:Fix a word:slot6: actions.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>', ':slot3:' => '<strong>', ':slot4:' => '</strong>', ':slot5:' => '<strong>', ':slot6:' => '</strong>']) !!}</li>
                    <li>{!! strtr(e(__('Open :slot1:More tools (⋯):slot2: for :slot3:Lyric correction:slot4:, :slot5:Known Lyrics:slot6:, :slot7:Generate again:slot8:, and :slot9:Delete this track:slot10:. Use the :slot11:Back:slot12: button to return to the transcript.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>', ':slot3:' => '<strong>', ':slot4:' => '</strong>', ':slot5:' => '<strong>', ':slot6:' => '</strong>', ':slot7:' => '<strong>', ':slot8:' => '</strong>', ':slot9:' => '<strong>', ':slot10:' => '</strong>', ':slot11:' => '<strong>', ':slot12:' => '</strong>']) !!}</li>
                </ul>
                <p>{{ __('Translations and pronunciation readings depend on the layers available in that generation. Choosing the same video and translation language does not produce a second-language translation.') }}</p>
            </section>

            <section id="replace-lyrics" aria-labelledby="lyrics-title">
                <p class="eyebrow">{{ __('04 / Make corrections') }}</p>
                <h2 id="lyrics-title">{{ __('Replace full lyrics & Known Lyrics') }}</h2>
                <p>{{ __('Use this when you have the complete lyrics for a song and want to replace its generated transcript. Start with a completed generation.') }}</p>
                <ol>
                    <li>{!! strtr(e(__('In :slot1:Watch:slot2:, choose the track from the :slot3:Saved tracks:slot4: button at the top left of the transcript, then open :slot5:More tools (⋯) → Lyric correction:slot6:.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>', ':slot3:' => '<strong>', ':slot4:' => '</strong>', ':slot5:' => '<strong>', ':slot6:' => '</strong>']) !!}</li>
                    <li>{!! strtr(e(__('Paste the complete lyrics for this exact version of the song, in order, or select :slot1:Known Lyrics:slot2: to load a saved song. Include every repeated verse and chorus. Remove section tags such as :slot3:, :slot4:, and :slot5:; paste only the words that are sung.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>', ':slot3:' => '<code>[Verse]</code>', ':slot4:' => '<code>[Chorus]</code>', ':slot5:' => '<code>[Bridge]</code>']) !!}</li>
                    <li>{!! strtr(e(__('Optionally open the :slot1:AI:slot2: row to choose another provider, model, or Fast mode for this replacement. By default it uses the generation’s saved AI settings.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>']) !!}</li>
                    <li>{!! strtr(e(__('Keep the text within the displayed 25,000-character limit. Choose :slot1:Continue:slot2: and review the full-track replacement notice.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>']) !!}</li>
                    <li>{!! strtr(e(__('Select :slot1:Replace entire track:slot2: to confirm. Your existing subtitles stay active while replacement runs; choose :slot3:View progress:slot4: for the stages or :slot5:Cancel replacement:slot6: while it is running.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>', ':slot3:' => '<strong>', ':slot4:' => '</strong>', ':slot5:' => '<strong>', ':slot6:' => '</strong>']) !!}</li>
                    <li>{{ __('When replacement finishes, play several lines to check the wording and timing. Translations, enabled pronunciation readings, and word data are rebuilt with the corrected text.') }}</li>
                </ol>
                <aside class="guide-note">{!! strtr(e(__(':slot1:This replaces the entire track.:slot2: It fits your lyrics to existing timing; it does not fetch lyrics, merge a partial verse, or create new timing from the audio. Keep a copy of text you need to preserve: a completed replacement has no undo.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>']) !!}</aside>

                <h3>{{ __('Known Lyrics') }}</h3>
                <p>{!! strtr(e(__('Open :slot1:More tools (⋯) → Known Lyrics:slot2: (or select :slot3:Known Lyrics:slot4: inside Lyric correction) to save song titles and lyrics locally in this browser. Saved entries include :slot5:Use in correction:slot6:, :slot7:Copy:slot8:, and :slot9:Delete:slot10: with a brief Undo option. Entries stay in your browser profile and are not synced to the backend.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>', ':slot3:' => '<strong>', ':slot4:' => '</strong>', ':slot5:' => '<strong>', ':slot6:' => '</strong>', ':slot7:' => '<strong>', ':slot8:' => '</strong>', ':slot9:' => '<strong>', ':slot10:' => '</strong>']) !!}</p>
            </section>

            <section id="fix-a-word" aria-labelledby="word-fix-title">
                <p class="eyebrow">{{ __('05 / Make corrections') }}</p>
                <h2 id="word-fix-title">{{ __('Fix a single word') }}</h2>
                <p>{{ __('For a small mistake, edit one word in a completed transcript instead of replacing the full lyrics.') }}</p>
                <ol>
                    <li>{!! strtr(e(__('Find the line in :slot1:Watch:slot2:, using transcript search if needed.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>']) !!}</li>
                    <li>{!! strtr(e(__('Hover or focus that line, select :slot1:Fix a word:slot2: (the pencil icon), then select the word you want to correct.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>']) !!}</li>
                    <li>{!! strtr(e(__('Enter the replacement in :slot1:Correct word:slot2: and choose :slot3:Save correction:slot4:. Use :slot5:Cancel:slot6: to discard an unsaved edit.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>', ':slot3:' => '<strong>', ':slot4:' => '</strong>', ':slot5:' => '<strong>', ':slot6:' => '</strong>']) !!}</li>
                    <li>{!! strtr(e(__('Wait for the update, then check the line. Select :slot1:Done:slot2: (the checkmark icon) to leave word selection.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>']) !!}</li>
                </ol>
                <p>{{ __('The correction keeps the line’s timing and refreshes its translation, enabled pronunciation readings, and word cards. Wait for generation or a lyrics replacement to finish before making another correction.') }}</p>
            </section>

            <section id="word-cards" aria-labelledby="cards-title">
                <p class="eyebrow">{{ __('06 / Learn in context') }}</p>
                <h2 id="cards-title">{{ __('Explore word cards') }}</h2>
                <ol>
                    <li>{{ __('Play a completed track and move over a word in the subtitles on the video to preview the available word information.') }}</li>
                    <li>{{ __('Click the word to pin its detail card. Word cards load on demand, so new details may take a moment the first time you request them.') }}</li>
                    <li>{{ __('Read the meaning, pronunciation, and usage information available for that word in its sentence. Click another word to explore it.') }}</li>
                </ol>
                <p>{!! strtr(e(__('In :slot1:Settings → Study:slot2:, enable :slot3:Pause video on word hover:slot4: if you want time to read. Word cards explain the current video’s words; saved vocabulary and spaced-repetition review are not currently available.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>', ':slot3:' => '<strong>', ':slot4:' => '</strong>']) !!}</p>
            </section>

            <section id="study-tools" aria-labelledby="study-title">
                <p class="eyebrow">{{ __('07 / Study') }}</p>
                <h2 id="study-title">{{ __('Display & study tools') }}</h2>

                <h3>{{ __('Practice listening before reading') }}</h3>
                <p>{!! strtr(e(__('In the study bar above the :slot1:Watch:slot2: transcript, toggle the :slot3:Blur:slot4: chips for :slot5:Words:slot6:, :slot7:Romaji:slot8:, or :slot9:Translation:slot10:. Hover or focus the part you want to reveal when you need a hint. Source-word reveals include that word’s reading when available; the full reading and translation can be revealed separately.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>', ':slot3:' => '<strong>', ':slot4:' => '</strong>', ':slot5:' => '<strong>', ':slot6:' => '</strong>', ':slot7:' => '<strong>', ':slot8:' => '</strong>', ':slot9:' => '<strong>', ':slot10:' => '</strong>']) !!}</p>
                <p>{!! strtr(e(__('In :slot1:Settings → Study:slot2:, enable :slot3:Pause video on word hover:slot4: to pause while inspecting a word. These are display preferences; they do not start another generation.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>', ':slot3:' => '<strong>', ':slot4:' => '</strong>']) !!}</p>

                <h3>{{ __('Adjust timing') }}</h3>
                <p>{!! strtr(e(__('If the subtitles appear too early or late, select the :slot1:Timing:slot2: chip in the Watch study bar and adjust the slider or seconds field. The range is −10 to +10 seconds in 0.1-second steps. Use :slot3:Reset:slot4: to return to zero. This changes playback display timing, not the words or the stored cue timings.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>', ':slot3:' => '<strong>', ':slot4:' => '</strong>']) !!}</p>

                <h3>{{ __('Place and style the subtitles') }}</h3>
                <p>{!! strtr(e(__('Open :slot1:Settings → Captions on the video:slot2:. Use :slot3:Show overlay:slot4: to show or hide the subtitles on the video. Choose :slot5:Bottom:slot6:, :slot7:Top:slot8:, or :slot9:Compact:slot10: under Position, then adjust :slot11:Caption size:slot12:, :slot13:Density:slot14:, :slot15:High contrast:slot16:, and :slot17:Word gloss:slot18:.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>', ':slot3:' => '<strong>', ':slot4:' => '</strong>', ':slot5:' => '<strong>', ':slot6:' => '</strong>', ':slot7:' => '<strong>', ':slot8:' => '</strong>', ':slot9:' => '<strong>', ':slot10:' => '</strong>', ':slot11:' => '<strong>', ':slot12:' => '</strong>', ':slot13:' => '<strong>', ':slot14:' => '</strong>', ':slot15:' => '<strong>', ':slot16:' => '</strong>', ':slot17:' => '<strong>', ':slot18:' => '</strong>']) !!}</p>
                <p>{!! strtr(e(__('To move subtitles freely, uncheck :slot1:Attach subtitles to video:slot2: and drag the :slot3:Move subtitles:slot4: handle. You can also focus the handle and use the arrow keys; hold Shift for larger steps. Check attachment again to return to the selected position. The free position lasts while the overlay is open.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>', ':slot3:' => '<strong>', ':slot4:' => '</strong>']) !!}</p>

                <h3>{{ __('Interface language & reset') }}</h3>
                <p>{!! strtr(e(__('Open :slot1:Settings → Language:slot2: to choose the panel’s :slot3:Interface language:slot4: or change your default :slot5:Language defaults:slot6:.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>', ':slot3:' => '<strong>', ':slot4:' => '</strong>', ':slot5:' => '<strong>', ':slot6:' => '</strong>']) !!}</p>
                <p>{!! strtr(e(__('Under :slot1:Settings → This device:slot2:, :slot3:Clear local state:slot4: resets browser settings, remembered tracks, and Known Lyrics. It does not delete saved generations or provider keys from your instance.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>', ':slot3:' => '<strong>', ':slot4:' => '</strong>']) !!}</p>
            </section>

            <section id="keyboard-shortcuts" aria-labelledby="shortcuts-title">
                <p class="eyebrow">{{ __('08 / Keep watching') }}</p>
                <h2 id="shortcuts-title">{{ __('Keyboard shortcuts') }}</h2>
                <p>{!! strtr(e(__('Enable :slot1:Settings → Study → Shortcuts enabled:slot2:. Use these while the YouTube page has focus. Shortcuts do not run while you are typing in an input or editing text. On Mac, Alt is the Option key.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>']) !!}</p>
                <table class="guide-shortcuts">
                    <caption>{{ __('Shortcuts for the current video') }}</caption>
                    <thead><tr><th scope="col">{{ __('Shortcut') }}</th><th scope="col">{{ __('Action') }}</th></tr></thead>
                    <tbody>
                        <tr><td>{!! strtr(e(__(':slot1:Alt:slot2: + :slot3:Shift:slot4: + :slot5:R:slot6:')), [':slot1:' => '<kbd>', ':slot2:' => '</kbd>', ':slot3:' => '<kbd>', ':slot4:' => '</kbd>', ':slot5:' => '<kbd>', ':slot6:' => '</kbd>']) !!}</td><td>{{ __('Replay the current line') }}</td></tr>
                        <tr><td>{!! strtr(e(__(':slot1:Alt:slot2: + :slot3:Shift:slot4: + :slot5:←:slot6:')), [':slot1:' => '<kbd>', ':slot2:' => '</kbd>', ':slot3:' => '<kbd>', ':slot4:' => '</kbd>', ':slot5:' => '<kbd>', ':slot6:' => '</kbd>']) !!}</td><td>{{ __('Jump to the previous line') }}</td></tr>
                        <tr><td>{!! strtr(e(__(':slot1:Alt:slot2: + :slot3:Shift:slot4: + :slot5:→:slot6:')), [':slot1:' => '<kbd>', ':slot2:' => '</kbd>', ':slot3:' => '<kbd>', ':slot4:' => '</kbd>', ':slot5:' => '<kbd>', ':slot6:' => '</kbd>']) !!}</td><td>{{ __('Jump to the next line') }}</td></tr>
                        <tr><td>{!! strtr(e(__(':slot1:Alt:slot2: + :slot3:Shift:slot4: + :slot5:T:slot6:')), [':slot1:' => '<kbd>', ':slot2:' => '</kbd>', ':slot3:' => '<kbd>', ':slot4:' => '</kbd>', ':slot5:' => '<kbd>', ':slot6:' => '</kbd>']) !!}</td><td>{{ __('Show or hide translation') }}</td></tr>
                        <tr><td>{!! strtr(e(__(':slot1:Alt:slot2: + :slot3:Shift:slot4: + :slot5:B:slot6:')), [':slot1:' => '<kbd>', ':slot2:' => '</kbd>', ':slot3:' => '<kbd>', ':slot4:' => '</kbd>', ':slot5:' => '<kbd>', ':slot6:' => '</kbd>']) !!}</td><td>{{ __('Blur or reveal source words') }}</td></tr>
                        <tr><td>{!! strtr(e(__(':slot1:Alt:slot2: + :slot3:Shift:slot4: + :slot5:A:slot6:')), [':slot1:' => '<kbd>', ':slot2:' => '</kbd>', ':slot3:' => '<kbd>', ':slot4:' => '</kbd>', ':slot5:' => '<kbd>', ':slot6:' => '</kbd>']) !!}</td><td>{{ __('Toggle pause on word hover') }}</td></tr>
                        <tr><td>{!! strtr(e(__(':slot1:Alt:slot2: + :slot3:Shift:slot4: + :slot5:X:slot6:')), [':slot1:' => '<kbd>', ':slot2:' => '</kbd>', ':slot3:' => '<kbd>', ':slot4:' => '</kbd>', ':slot5:' => '<kbd>', ':slot6:' => '</kbd>']) !!}</td><td>{{ __('Focus the side-panel transcript') }}</td></tr>
                        <tr><td>{!! strtr(e(__(':slot1:Alt:slot2: + :slot3:Shift:slot4: + :slot5:C:slot6:')), [':slot1:' => '<kbd>', ':slot2:' => '</kbd>', ':slot3:' => '<kbd>', ':slot4:' => '</kbd>', ':slot5:' => '<kbd>', ':slot6:' => '</kbd>']) !!}</td><td>{{ __('Copy the current line') }}</td></tr>
                    </tbody>
                </table>
            </section>

            <section id="saved-generations" aria-labelledby="saved-title">
                <p class="eyebrow">{{ __('09 / Come back to a video') }}</p>
                <h2 id="saved-title">{{ __('Saved generations & history') }}</h2>
                <p>{!! strtr(e(__('Use the :slot1:Saved tracks:slot2: button at the top left of the transcript to switch between completed tracks for the current video. The language pair and model help identify each one. Switching updates the transcript and video subtitles without generating again.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>']) !!}</p>
                <ul>
                    <li>{!! strtr(e(__(':slot1:Refresh saved generations:slot2: checks for the latest available tracks. Switching and deletion wait while generation or a lyrics change is active.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>']) !!}</li>
                    <li>{!! strtr(e(__('Delete a track in one click from the :slot1:Saved tracks:slot2: menu, :slot3:More tools (⋯) → Delete this track:slot4:, or the :slot5:History:slot6: tab. A brief :slot7:Undo:slot8: toast appears in the bottom dock before deletion commits.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>', ':slot3:' => '<strong>', ':slot4:' => '</strong>', ':slot5:' => '<strong>', ':slot6:' => '</strong>', ':slot7:' => '<strong>', ':slot8:' => '</strong>']) !!}</li>
                    <li>{!! strtr(e(__('The :slot1:History:slot2: tab lists your latest 25 jobs, grouped into Videos and Shorts. Use :slot3:Open video:slot4: to return to YouTube, :slot5:Cancel:slot6: for running jobs, or :slot7:Select:slot8: to bulk-delete completed tracks.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>', ':slot3:' => '<strong>', ':slot4:' => '</strong>', ':slot5:' => '<strong>', ':slot6:' => '</strong>', ':slot7:' => '<strong>', ':slot8:' => '</strong>']) !!}</li>
                    <li>{{ __('For a failed job, open the video, review Watch settings, and choose Generate subtitles. The failed job’s options are not automatically restored.') }}</li>
                </ul>
                <p>{{ __('Saved generations stay on your instance until you delete them or their configured retention period expires. If a deleted track is still visible on an open YouTube page, refresh the page.') }}</p>
            </section>

            <section id="setup" aria-labelledby="setup-title">
                <p class="eyebrow">{{ __('10 / Your computer or server') }}</p>
                <h2 id="setup-title">{{ __('Set up your instance') }}</h2>
                <ol>
                    <li>{{ __('Start the backend using the Windows desktop app or follow the source repository’s setup instructions to run Laravel, PostgreSQL, Redis, and subtitle workers (plus optional local Cohere ASR or local fast translation sidecars).') }}</li>
                    <li>{!! strtr(e(__('Build the extension with your backend address as described in the source repository. :slot1:Settings → Backend address:slot2: shows the configured URL. Use localhost for your computer or HTTPS for a private server.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>']) !!}</li>
                    <li>{!! strtr(e(__('Open :slot1:Models & API:slot2: on your backend (or select :slot3:Settings → Open provider settings:slot4: in the extension) to configure transcription and analysis providers.')), [':slot1:' => '<a href="'.e(route('settings')).'">', ':slot2:' => '</a>', ':slot3:' => '<strong>', ':slot4:' => '</strong>']) !!}
                        <ul>
                            <li>{!! strtr(e(__(':slot1:Audio transcription:slot2: — pick :slot3:Cohere 2 (Local):slot4:, add an :slot5:ElevenLabs:slot6: key, or add an OpenAI :slot7:Whisper:slot8: / local Whisper-compatible endpoint.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>', ':slot3:' => '<strong>', ':slot4:' => '</strong>', ':slot5:' => '<strong>', ':slot6:' => '</strong>', ':slot7:' => '<strong>', ':slot8:' => '</strong>']) !!}</li>
                            <li>{!! strtr(e(__(':slot1:Text analysis:slot2: — add API keys for :slot3:OpenAI:slot4:, :slot5:Claude API:slot6:, :slot7:Google Gemini:slot8:, :slot9:OpenRouter:slot10:, :slot11:Cerebras:slot12:, :slot13:Groq:slot14:, :slot15:DeepSeek:slot16:, :slot17:Mistral:slot18:, :slot19:xAI:slot20:, or a :slot21:Custom (OpenAI-compatible):slot22: server; sign in with a :slot23:Claude subscription:slot24: or :slot25:Codex:slot26:; or run the :slot27:Local fast model:slot28:.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>', ':slot3:' => '<strong>', ':slot4:' => '</strong>', ':slot5:' => '<strong>', ':slot6:' => '</strong>', ':slot7:' => '<strong>', ':slot8:' => '</strong>', ':slot9:' => '<strong>', ':slot10:' => '</strong>', ':slot11:' => '<strong>', ':slot12:' => '</strong>', ':slot13:' => '<strong>', ':slot14:' => '</strong>', ':slot15:' => '<strong>', ':slot16:' => '</strong>', ':slot17:' => '<strong>', ':slot18:' => '</strong>', ':slot19:' => '<strong>', ':slot20:' => '</strong>', ':slot21:' => '<strong>', ':slot22:' => '</strong>', ':slot23:' => '<strong>', ':slot24:' => '</strong>', ':slot25:' => '<strong>', ':slot26:' => '</strong>', ':slot27:' => '<strong>', ':slot28:' => '</strong>']) !!}</li>
                        </ul>
                    </li>
                    <li>{!! strtr(e(__('Under :slot1:Saved track retention:slot2: on the same page, choose how long to keep saved tracks. Leave retention blank to keep them until you delete them. A number applies to existing and future tracks from their original generation date.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>']) !!}</li>
                </ol>
                <p>{{ __('Provider keys are encrypted on your instance. Key inputs clear after saving; leaving a key blank keeps the existing key, and Remove deletes it. Local loopback endpoints can omit an API key.') }}</p>
                <p>{{ __('Everyone who can reach your instance shares its provider keys and saved generations. Keep it on your computer or a trusted private network.') }}</p>
            </section>

            <section id="troubleshooting" aria-labelledby="help-title">
                <p class="eyebrow">{{ __('11 / Get help') }}</p>
                <h2 id="help-title">{{ __('Troubleshooting') }}</h2>
                <dl class="guide-help">
                    <div><dt>{{ __('The panel says “No video here”') }}</dt><dd>{{ __('Switch to a public YouTube video or Short in the same window. After installing or updating, refresh the page and reopen the panel.') }}</dd></div>
                    <div><dt>{{ __('I cannot start generation') }}</dt><dd>{!! strtr(e(__('Open :slot1:Models & API:slot2: to verify your transcription engine and analysis providers, then select :slot3:Refresh:slot4: in extension Settings. Make sure the backend workers are running.')), [':slot1:' => '<a href="'.e(route('settings')).'">', ':slot2:' => '</a>', ':slot3:' => '<strong>', ':slot4:' => '</strong>']) !!}</dd></div>
                    <div><dt>{{ __('Local Cohere or fast model shows offline') }}</dt><dd>{{ __('Start the local Cohere ASR sidecar or local fast translation server on your backend machine, or switch to a cloud provider in Watch → Transcription or Watch → Analysis. Local Cohere supports 14 native languages; choose ElevenLabs or Whisper for other languages.') }}</dd></div>
                    <div><dt>{{ __('I cannot see subtitles') }}</dt><dd>{!! strtr(e(__('Check :slot1:Settings → Captions on the video → Show overlay:slot2:, play a part of the video with speech, and confirm the selected track in the :slot3:Saved tracks:slot4: menu. Use :slot5:Refresh saved generations:slot6: if needed.')), [':slot1:' => '<strong>', ':slot2:' => '</strong>', ':slot3:' => '<strong>', ':slot4:' => '</strong>', ':slot5:' => '<strong>', ':slot6:' => '</strong>']) !!}</dd></div>
                    <div><dt>{{ __('Something failed or looks broken') }}</dt><dd>{{ __('Include the job ID, error code and steps to reproduce when reporting an issue. Do not share provider keys or private transcripts.') }}</dd></div>
                </dl>
            </section>
            <a class="text-link strong-link" href="#guide-top">{!! strtr(e(__('Back to the top :slot1:↑:slot2:')), [':slot1:' => '<span aria-hidden="true">', ':slot2:' => '</span>']) !!}</a>
        </article>
    </div>
@endsection
