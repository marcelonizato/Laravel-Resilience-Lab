<?php

namespace App\Http\Controllers;

use App\Webhooks\ReceiveWebhook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Accepts signed provider webhooks without an authenticated user session.
 */
class WebhookController extends Controller
{
    /**
     * Store one delivery in the inbox before acknowledging it.
     */
    public function __invoke(Request $request, string $provider, ReceiveWebhook $receive): JsonResponse
    {
        $accepted = $receive->accept(
            $provider,
            $request->getContent(),
            $request->headers->get('X-Webhook-Timestamp'),
            $request->headers->get('X-Webhook-Signature'),
        );

        return response()->json($accepted->body, $accepted->status);
    }
}
