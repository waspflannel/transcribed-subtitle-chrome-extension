<?php

namespace App\Ai\Providers;

use App\Exceptions\SubtitleProcessingException;
use App\Support\ProviderEndpointUrl;
use Illuminate\Http\Client\PendingRequest;
use Laravel\Ai\Gateway\OpenRouter\OpenRouterGateway;
use Laravel\Ai\Providers\Provider;

class SafeOpenAiCompatibleGateway extends OpenRouterGateway
{
    protected function client(Provider $provider, ?int $timeout = null): PendingRequest
    {
        $baseUrl = $this->baseUrl($provider);
        $resolved = ProviderEndpointUrl::resolveAndValidate($baseUrl);

        if ($resolved === false) {
            throw SubtitleProcessingException::providerUnavailable(
                'Custom endpoint URL failed security validation.',
                ['provider' => 'openai_compatible'],
            );
        }

        $client = parent::client($provider, $timeout)->withoutRedirecting();

        if (is_array($resolved)) {
            $client = $client->withOptions([
                'curl' => [
                    CURLOPT_RESOLVE => ["{$resolved['host']}:{$resolved['port']}:{$resolved['ip']}"],
                ],
            ]);
        }

        return $client;
    }
}
