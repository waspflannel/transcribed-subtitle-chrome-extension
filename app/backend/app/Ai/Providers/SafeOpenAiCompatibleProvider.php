<?php

namespace App\Ai\Providers;

use Laravel\Ai\Contracts\Gateway\TextGateway;
use Laravel\Ai\Providers\OpenRouterProvider;

class SafeOpenAiCompatibleProvider extends OpenRouterProvider
{
    public function textGateway(): TextGateway
    {
        return $this->textGateway ??= new SafeOpenAiCompatibleGateway($this->events);
    }
}
