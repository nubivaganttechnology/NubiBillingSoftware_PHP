<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Services\Subscription\Gateway\SubscriptionGatewayOrchestrator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Handles signed server-to-server payment gateway webhooks (Paytm & Razorpay).
 */
class PaymentWebhookController extends Controller
{
    public function __construct(
        private readonly SubscriptionGatewayOrchestrator $orchestrator,
    ) {}

    public function handle(Request $request, string $gateway): JsonResponse
    {
        $result = $this->orchestrator->handleWebhook(
            provider: $gateway,
            rawBody: (string) $request->getContent(),
            headers: $request->headers->all(),
        );

        return ApiResponse::success([
            'processed' => (bool) ($result['processed'] ?? false),
            'idempotent_replay' => (bool) ($result['idempotent_replay'] ?? false),
            'payment_id' => isset($result['payment']) ? (string) $result['payment']->id : null,
            'payment_status' => isset($result['payment']) ? (string) $result['payment']->status : null,
            'subscription_id' => isset($result['subscription']) && $result['subscription'] !== null
                ? (string) $result['subscription']->id
                : null,
        ], 'Webhook handled.');
    }
}
