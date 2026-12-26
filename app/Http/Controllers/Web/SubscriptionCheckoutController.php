<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionAuditLog;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentAttempt;
use App\Services\Subscription\Gateway\SubscriptionGatewayOrchestrator;
use App\Services\Subscription\SubscriptionNotificationService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

class SubscriptionCheckoutController extends Controller
{
    public function __construct(
        private readonly SubscriptionGatewayOrchestrator $orchestrator,
    ) {}

    public function show(Request $request, string $paymentId): View
    {
        $payment = SubscriptionPayment::query()
            ->with(['plan', 'business', 'attempts'])
            ->find($paymentId);

        if (! $payment) {
            return view('subscription.razorpay_checkout', [
                'state' => 'not_found',
                'message' => 'This subscription checkout session was not found.',
            ]);
        }

        return $this->renderPaymentView($payment);
    }

    public function complete(Request $request, string $paymentId): View
    {
        $payment = SubscriptionPayment::query()
            ->with(['plan', 'business', 'attempts'])
            ->find($paymentId);

        if (! $payment) {
            return view('subscription.razorpay_checkout', [
                'state' => 'not_found',
                'message' => 'This subscription checkout session was not found.',
            ]);
        }

        if (strtoupper((string) $payment->status) === SubscriptionPayment::STATUS_VERIFIED) {
            return $this->renderPaymentView($payment);
        }

        $validated = $request->validate([
            'razorpay_payment_id' => ['required', 'string', 'max:120'],
            'razorpay_order_id' => ['required', 'string', 'max:120'],
            'razorpay_signature' => ['required', 'string', 'max:256'],
        ]);

        $attempt = $this->resolveRazorpayAttempt($payment);
        $keySecret = trim((string) config('subscription.gateways.razorpay.key_secret', ''));

        if (! $attempt || $attempt->external_order_id === null || $keySecret === '') {
            return view('subscription.razorpay_checkout', [
                'state' => 'error',
                'payment' => $payment,
                'message' => 'Razorpay gateway configuration or order reference is unavailable.',
            ]);
        }

        if (! hash_equals((string) $attempt->external_order_id, (string) $validated['razorpay_order_id'])) {
            return view('subscription.razorpay_checkout', [
                'state' => 'error',
                'payment' => $payment,
                'message' => 'Order reference mismatch. Please return to the app and retry.',
            ]);
        }

        $expectedSig = hash_hmac(
            'sha256',
            $validated['razorpay_order_id'].'|'.$validated['razorpay_payment_id'],
            $keySecret
        );

        if (! hash_equals($expectedSig, strtolower(trim((string) $validated['razorpay_signature'])))) {
            return view('subscription.razorpay_checkout', [
                'state' => 'error',
                'payment' => $payment,
                'message' => 'Invalid Razorpay payment signature.',
            ]);
        }

        $reconciled = $this->orchestrator->reconcilePayment(
            businessId: (string) $payment->business_id,
            paymentId: (string) $payment->id,
            actorType: SubscriptionAuditLog::ACTOR_OWNER,
            actorId: $payment->created_by_user_id ? (string) $payment->created_by_user_id : 'razorpay_checkout',
        );

        /** @var SubscriptionPayment $updated */
        $updated = $reconciled['payment'];
        $updated->load(['plan', 'business', 'attempts', 'subscription']);

        if (($reconciled['reconciled'] ?? false) && $updated->subscription !== null) {
            try {
                app(SubscriptionNotificationService::class)->notifySubscriptionActivated(
                    $updated->subscription,
                    'Online payment verified'
                );
            } catch (\Throwable) {
            }
        }

        return $this->renderPaymentView(
            $updated,
            extraMessage: strtoupper((string) $updated->status) === SubscriptionPayment::STATUS_INITIATED
                ? 'Payment received and awaiting capture confirmation. Return to the app and click "Verify Payment".'
                : null,
        );
    }

    private function renderPaymentView(SubscriptionPayment $payment, ?string $extraMessage = null): View
    {
        $status = strtoupper((string) $payment->status);

        if ($status === SubscriptionPayment::STATUS_VERIFIED) {
            return view('subscription.razorpay_checkout', [
                'state' => 'verified',
                'payment' => $payment,
                'message' => 'Payment verified! You may close this browser tab and return to the app.',
            ]);
        }

        if ($status !== SubscriptionPayment::STATUS_INITIATED) {
            return view('subscription.razorpay_checkout', [
                'state' => 'terminal',
                'payment' => $payment,
                'message' => $payment->failure_reason ?: "This payment is in '{$status}' status and cannot be completed.",
            ]);
        }

        $attempt = $this->resolveRazorpayAttempt($payment);
        $keyId = trim((string) config('subscription.gateways.razorpay.key_id', ''));

        if (! $attempt || $attempt->external_order_id === null || $keyId === '') {
            return view('subscription.razorpay_checkout', [
                'state' => 'error',
                'payment' => $payment,
                'message' => 'Razorpay checkout is not configured on the server.',
            ]);
        }

        return view('subscription.razorpay_checkout', [
            'state' => 'ready',
            'payment' => $payment,
            'orderId' => (string) $attempt->external_order_id,
            'keyId' => $keyId,
            'completeUrl' => URL::temporarySignedRoute(
                'subscription.checkout.complete',
                now()->addHours(2),
                ['paymentId' => (string) $payment->id]
            ),
            'message' => $extraMessage,
        ]);
    }

    private function resolveRazorpayAttempt(SubscriptionPayment $payment): ?SubscriptionPaymentAttempt
    {
        return $payment->attempts
            ->sortByDesc('attempt_number')
            ->first(fn (SubscriptionPaymentAttempt $a): bool => strtoupper((string) $a->gateway_provider) === 'RAZORPAY'
                && $a->external_order_id !== null
                && trim((string) $a->external_order_id) !== '');
    }
}
