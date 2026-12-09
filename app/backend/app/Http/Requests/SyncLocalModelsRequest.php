<?php

namespace App\Http\Requests;

use App\Services\Transcription\CohereLanguageSupport;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SyncLocalModelsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'cohereSelected' => ['required', 'boolean'],
            'cohereModel' => ['sometimes', 'nullable', 'string', Rule::in(CohereLanguageSupport::MODELS)],
            'localFastTranslatorSelected' => ['required', 'boolean'],
            'localHyTranslatorSelected' => ['sometimes', 'boolean'],
        ];
    }
}
