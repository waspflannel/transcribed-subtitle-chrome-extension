<?php

namespace App\Http\Requests;

use App\Services\InstanceSettings;
use App\Services\Transcription\CohereLanguageSupport;
use App\Support\ProviderEndpointUrl;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateInstanceSettingsRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $allProviders = InstanceSettings::allProviderIds();
        $customModelProviders = InstanceSettings::customModelProviders();
        $customEndpointProviders = InstanceSettings::customEndpointProviders();

        $rules = [
            'providers' => ['sometimes', 'array:'.implode(',', $allProviders)],
            'transcriptionProvider' => ['sometimes', 'string', Rule::in(InstanceSettings::TRANSCRIPTION_PROVIDERS)],
            'cohereModel' => ['sometimes', 'string', Rule::in(CohereLanguageSupport::MODELS)],
            'retentionDays' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:36500'],
        ];
        foreach ($allProviders as $provider) {
            $supportsEndpoint = in_array($provider, $customEndpointProviders, true);
            $supportsModel = in_array($provider, $customModelProviders, true);
            $allowedFields = $supportsEndpoint ? 'apiKey,model,baseUrl,label' : ($supportsModel ? 'apiKey,model' : 'apiKey');
            $rules['providers.'.$provider] = ['sometimes', 'array:'.$allowedFields];
            $rules['providers.'.$provider.'.apiKey'] = ['sometimes', 'nullable', 'string', 'max:4096', 'regex:/^[^\x00-\x1F\x7F]*$/'];
            if ($supportsModel) {
                $rules['providers.'.$provider.'.model'] = [
                    'sometimes',
                    'nullable',
                    'string',
                    'max:128',
                    'regex:/\A[A-Za-z0-9][A-Za-z0-9._\/:-]{0,127}\z/D',
                    function (string $attribute, mixed $value, Closure $fail): void {
                        if (is_string($value) && str_contains($value, '..')) {
                            $fail('Invalid model identifier.');
                        }
                    },
                ];
            }
            if ($supportsEndpoint) {
                $rules['providers.'.$provider.'.baseUrl'] = [
                    'sometimes',
                    'nullable',
                    'string',
                    'max:512',
                    function (string $attribute, mixed $value, Closure $fail): void {
                        if (is_string($value) && ! ProviderEndpointUrl::isValid($value)) {
                            $fail('Use an https:// URL or a local http://127.0.0.1 / http://localhost URL.');
                        }
                    },
                ];
                $rules['providers.'.$provider.'.label'] = [
                    'sometimes',
                    'nullable',
                    'string',
                    'max:60',
                    'regex:/^[^\x00-\x1F\x7F]*$/',
                ];
            }
        }

        return $rules;
    }

    protected function prepareForValidation(): void
    {
        // Preserve the distinction after Laravel converts empty strings to null.
        $original = json_decode($this->getContent(), true);
        $providers = $this->input('providers');
        if (! is_array($providers)) {
            return;
        }
        $customModelProviders = InstanceSettings::customModelProviders();
        $customEndpointProviders = InstanceSettings::customEndpointProviders();
        foreach ($providers as $provider => &$fields) {
            if (! is_array($fields)) {
                continue;
            }
            $key = $original['providers'][$provider]['apiKey'] ?? null;
            if (is_string($key)) {
                // Keys never contain whitespace; terminal line wraps add it when long tokens are copied.
                $key = preg_replace('/\s+/u', '', $key);
                if ($key === '') {
                    unset($fields['apiKey']);
                } else {
                    $fields['apiKey'] = $key;
                }
            }
            if (in_array($provider, $customModelProviders, true) && array_key_exists('model', $fields)) {
                $rawModel = $original['providers'][$provider]['model'] ?? null;
                if (is_string($rawModel)) {
                    $trimmed = trim($rawModel);
                    $fields['model'] = $trimmed === '' ? null : $trimmed;
                }
            }
            if (in_array($provider, $customEndpointProviders, true)) {
                foreach (['baseUrl', 'label'] as $field) {
                    if (! array_key_exists($field, $fields)) {
                        continue;
                    }
                    $raw = $original['providers'][$provider][$field] ?? null;
                    if (is_string($raw)) {
                        $trimmed = trim($raw);
                        $fields[$field] = $trimmed === '' ? null : $trimmed;
                    }
                }
            }
        }
        $this->merge(['providers' => $providers]);
    }
}
