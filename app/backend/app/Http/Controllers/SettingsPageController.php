<?php

namespace App\Http\Controllers;

use Illuminate\View\View;

class SettingsPageController extends Controller
{
    public function show(): View
    {
        return view('settings.index', [
            'pageTitle' => 'Models & API | '.config('marketing.product_name'),
            'metaDescription' => 'Configure audio transcription, text analysis API keys, models, subscriptions, and track retention on your backend.',
            'canonicalUrl' => route('settings'),
        ]);
    }
}
