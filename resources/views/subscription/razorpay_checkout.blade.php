<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Subscription Checkout — ZARA ENTERPRISE</title>
  <style>
    body {
      margin: 0;
      font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
      background: #0f172a;
      color: #0f172a;
      display: flex;
      min-height: 100vh;
      align-items: center;
      justify-content: center;
      padding: 20px;
    }
    .card {
      background: #ffffff;
      border-radius: 14px;
      max-width: 440px;
      width: 100%;
      padding: 28px;
      box-shadow: 0 20px 50px rgba(0, 0, 0, 0.35);
    }
    h1 { margin: 0 0 6px; font-size: 20px; }
    .sub { color: #475569; font-size: 13.5px; margin: 0 0 18px; }
    .row {
      display: flex;
      justify-content: space-between;
      padding: 8px 0;
      border-bottom: 1px solid #e2e8f0;
      font-size: 14px;
    }
    .row strong { color: #0f172a; }
    .banner {
      margin-top: 16px;
      padding: 12px 14px;
      border-radius: 10px;
      font-size: 13.5px;
      line-height: 1.45;
    }
    .ok { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
    .err { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
    .info { background: #eff6ff; color: #1e3a8a; border: 1px solid #bfdbfe; }
    button {
      margin-top: 18px;
      width: 100%;
      border: 0;
      border-radius: 10px;
      padding: 12px 16px;
      background: #0f172a;
      color: #ffffff;
      font-size: 15px;
      font-weight: 600;
      cursor: pointer;
    }
    button:hover { background: #1e293b; }
  </style>
</head>
<body>
  <div class="card">
    <h1>ZARA ENTERPRISE — Subscription Payment</h1>
    <p class="sub">Secure Razorpay Checkout powered by NubiBilling ERP</p>

    @if(isset($payment))
      <div class="row"><span>Plan</span><strong>{{ $payment->plan->name ?? ('Plan #' . $payment->plan_id) }}</strong></div>
      <div class="row"><span>Amount</span><strong>{{ $payment->currency }} {{ number_format($payment->amount_paise / 100, 2) }}</strong></div>
      <div class="row"><span>Payment ID</span><strong>{{ \Illuminate\Support\Str::limit($payment->id, 18) }}</strong></div>
    @endif

    @if($state === 'verified')
      <div class="banner ok">{{ $message }}</div>
    @elseif($state === 'ready')
      @if(!empty($message))
        <div class="banner info">{{ $message }}</div>
      @else
        <div class="banner info">Click below if the Razorpay payment window does not open automatically.</div>
      @endif

      <form id="rzp-complete-form" method="POST" action="{{ $completeUrl }}" style="display:none;">
        @csrf
        <input type="hidden" name="razorpay_payment_id" id="razorpay_payment_id" />
        <input type="hidden" name="razorpay_order_id" id="razorpay_order_id" />
        <input type="hidden" name="razorpay_signature" id="razorpay_signature" />
      </form>

      <button type="button" id="pay-btn">Pay {{ $payment->currency }} {{ number_format($payment->amount_paise / 100, 2) }} with Razorpay</button>

      <script src="https://checkout.razorpay.com/v1/checkout.js"></script>
      <script>
        (function () {
          var options = {
            key: @json($keyId),
            amount: {{ (int) $payment->amount_paise }},
            currency: @json($payment->currency),
            name: 'ZARA ENTERPRISE',
            description: @json($payment->plan->name ?? 'Subscription Plan'),
            order_id: @json($orderId),
            handler: function (response) {
              document.getElementById('razorpay_payment_id').value = response.razorpay_payment_id || '';
              document.getElementById('razorpay_order_id').value = response.razorpay_order_id || '';
              document.getElementById('razorpay_signature').value = response.razorpay_signature || '';
              document.getElementById('rzp-complete-form').submit();
            },
            theme: { color: '#0f172a' }
          };
          function openCheckout() {
            if (typeof Razorpay === 'undefined') return;
            var rzp = new Razorpay(options);
            rzp.open();
          }
          document.getElementById('pay-btn').addEventListener('click', openCheckout);
          window.addEventListener('load', openCheckout);
        })();
      </script>
    @else
      <div class="banner err">{{ $message ?? 'Unable to open checkout.' }}</div>
    @endif
  </div>
</body>
</html>
