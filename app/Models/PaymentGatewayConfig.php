<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentGatewayConfig extends Model
{
    public const PROVIDER_PAYTM = 'PAYTM';

    public const PROVIDER_RAZORPAY = 'RAZORPAY';

    public const MODE_SANDBOX = 'SANDBOX';

    public const MODE_PRODUCTION = 'PRODUCTION';

    protected $table = 'payment_gateway_configs';

    protected $fillable = [
        'provider',
        'display_name',
        'is_enabled',
        'priority',
        'mode',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'priority' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
