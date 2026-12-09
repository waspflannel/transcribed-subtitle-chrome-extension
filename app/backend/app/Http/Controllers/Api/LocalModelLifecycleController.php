<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SyncLocalModelsRequest;
use App\Services\LocalModelLifecycleService;
use Illuminate\Http\JsonResponse;

class LocalModelLifecycleController extends Controller
{
    public function sync(
        SyncLocalModelsRequest $request,
        LocalModelLifecycleService $lifecycle,
    ): JsonResponse {
        $validated = $request->validated();

        return response()->json($lifecycle->sync(
            cohereSelected: (bool) $validated['cohereSelected'],
            cohereModel: is_string($validated['cohereModel'] ?? null) ? $validated['cohereModel'] : null,
            localFastTranslatorSelected: (bool) $validated['localFastTranslatorSelected'],
            localHyTranslatorSelected: (bool) ($validated['localHyTranslatorSelected'] ?? false),
        ));
    }
}
