<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Services\Subscription\Gateway\SubscriptionGatewayOrchestrator;
use App\Services\Subscription\SubscriptionNotificationService;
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
        $rawBody = (string) $request->getContent();
        if ($rawBody === ''
            && str_contains(strtolower((string) $request->header('content-type', '')), 'application/x-www-form-urlencoded')
            && $request->request->all() !== []) {
            $rawBody = http_build_query($request->request->all(), '', '&', PHP_QUERY_RFC3986);
        }

        $result = $this->orchestrator->handleWebhook(
            provider: $gateway,
            rawBody: $rawBody,
            headers: $request->headers->all(),
        );

        if (($result['processed'] ?? false)
            && ! ($result['idempotent_replay'] ?? false)
            && isset($result['subscription'])
            && $result['subscription'] !== null) {
            try {
                app(SubscriptionNotificationService::class)->notifySubscriptionActivated(
                    $result['subscription'],
                    'Online payment confirmed'
                );
            } catch (\Throwable) {
                // Non-critical notification failure must never reject webhook acknowledgment.
            }
        }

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
