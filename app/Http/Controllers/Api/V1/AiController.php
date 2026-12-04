<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Http\Controllers\Controller;
use App\Services\Integrations\AiAssistant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /ai/assistant — answers from the company's configured AI provider using only
 * tenant-scoped server-side context (see AiAssistant). Rate limited per user.
 */
class AiController extends Controller
{
    public function ask(Request $request): JsonResponse
    {
        $data = $request->validate([
            'message' => 'required|string|max:4000',
            'history' => 'nullable|array|max:12',
            'history.*.role' => 'required_with:history|in:user,assistant',
            'history.*.content' => 'required_with:history|string|max:2000',
        ]);

        $answer = (new AiAssistant(new ApiContext($request->user())))->ask($data['message'], $data['history'] ?? []);

        return response()->json($answer + ['ok' => true]);
    }
}
