<?php

namespace App\Services\Subscription\Gateway;

use App\Exceptions\SubscriptionException;
use App\Models\AuditLog;
use App\Models\PaymentGatewayConfig;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Manages payment gateway priority, SuperUser enable/disable controls,
 * and adapter resolution without exposing secret credentials.
 */
class GatewayRegistryService
{
    public function __construct(
        private readonly PaytmGatewayAdapter $paytm,
        private readonly RazorpayGatewayAdapter $razorpay,
    ) {}

    public function adapterFor(string $provider): PaymentGatewayInterface
    {
        $normalized = strtoupper(trim($provider));
        $bindingKey = 'subscription.gateway.'.$normalized;
        if (app()->bound($bindingKey)) {
            $bound = app($bindingKey);
            if ($bound instanceof PaymentGatewayInterface) {
                return $bound;
            }
        }

        return match ($normalized) {
            PaymentGatewayConfig::PROVIDER_PAYTM => $this->paytm,
            PaymentGatewayConfig::PROVIDER_RAZORPAY => $this->razorpay,
            default => throw new SubscriptionException("Unsupported payment gateway '{$provider}'.", 'UNSUPPORTED_GATEWAY', 422),
        };
    }

    /**
     * Return sanitized operational gateway configurations ordered by priority.
     *
     * @return list<array<string, mixed>>
     */
    public function listGateways(): array
    {
        $configs = $this->loadMergedConfigs();
        $enabledProviders = $this->orderedEnabledProviders();
        $currentPrimary = $enabledProviders[0] ?? null;
        $result = [];

        foreach ($configs as $cfg) {
            $adapter = $this->adapterFor($cfg['provider']);
            $result[] = [
                'provider' => $cfg['provider'],
                'display_name' => $cfg['display_name'],
                'is_enabled' => (bool) $cfg['is_enabled'] && $adapter->isConfigured() && $adapter->isIntegrationReady(),
                'configured_enabled' => (bool) $cfg['is_enabled'],
                'priority' => (int) $cfg['priority'],
                'mode' => (string) $cfg['mode'],
                'credentials_configured' => $adapter->isConfigured(),
                'is_integration_ready' => $adapter->isIntegrationReady(),
                'readiness_reason' => $adapter->readinessReason(),
                'is_primary' => $currentPrimary !== null && $cfg['provider'] === $currentPrimary,
                'updated_by' => $cfg['updated_by'],
                'updated_at' => $cfg['updated_at'],
            ];
        }

        return $result;
    }

    /**
     * Ordered list of enabled AND integration-ready gateway provider codes.
     * Paytm is priority 1 when enabled and integration-ready; otherwise the next
     * enabled & ready provider (Razorpay) becomes primary automatically.
     *
     * @return list<string>
     */
    public function orderedEnabledProviders(): array
    {
        $enabled = [];
        foreach ($this->loadMergedConfigs() as $cfg) {
            $adapter = $this->adapterFor($cfg['provider']);
            if ($cfg['is_enabled'] && $adapter->isConfigured() && $adapter->isIntegrationReady()) {
                $enabled[] = $cfg['provider'];
            }
        }

        return $enabled;
    }

    /**
     * Independently enable/disable a payment gateway or adjust its operational mode/priority.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function updateGatewayConfig(
        string $provider,
        array $attributes,
        string $adminActorId,
        ?string $reason = null,
    ): array {
        $normalized = strtoupper(trim($provider));
        $adapter = $this->adapterFor($normalized);

        if (! Schema::hasTable('payment_gateway_configs')) {
            throw new SubscriptionException(
                'Payment gateway configuration table is not initialized.',
                'GATEWAY_CONFIG_TABLE_MISSING',
                500
            );
        }

        return DB::transaction(function () use ($normalized, $adapter, $attributes, $adminActorId, $reason): array {
            $defaults = $this->defaultDefinitions()[$normalized];

            $row = PaymentGatewayConfig::query()
                ->where('provider', $normalized)
                ->lockForUpdate()
                ->first();

            $previous = $row ? [
                'is_enabled' => (bool) $row->is_enabled,
                'priority' => (int) $row->priority,
                'mode' => (string) $row->mode,
            ] : $defaults;

            if (! $row) {
                $row = new PaymentGatewayConfig([
                    'provider' => $normalized,
                    'display_name' => $defaults['display_name'],
                    'is_enabled' => $defaults['is_enabled'],
                    'priority' => $defaults['priority'],
                    'mode' => $defaults['mode'],
                ]);
            }

            if (array_key_exists('is_enabled', $attributes)) {
                $requestedEnabled = (bool) $attributes['is_enabled'];
                if ($requestedEnabled && (! $adapter->isConfigured() || ! $adapter->isIntegrationReady())) {
                    throw new SubscriptionException(
                        "Gateway '{$normalized}' cannot be enabled because it is not integration-ready: ".($adapter->readinessReason() ?? 'required credentials or protocol verification missing.'),
                        'GATEWAY_INTEGRATION_NOT_READY',
                        422
                    );
                }
                $row->is_enabled = $requestedEnabled;
            }
            if (array_key_exists('priority', $attributes)) {
                $row->priority = max(1, (int) $attributes['priority']);
            }
            if (array_key_exists('mode', $attributes)) {
                $mode = strtoupper(trim((string) $attributes['mode']));
                if (! in_array($mode, [PaymentGatewayConfig::MODE_SANDBOX, PaymentGatewayConfig::MODE_PRODUCTION], true)) {
                    throw new SubscriptionException('Gateway mode must be SANDBOX or PRODUCTION.', 'INVALID_GATEWAY_MODE', 422);
                }
                $row->mode = $mode;
            }
            if (array_key_exists('display_name', $attributes) && trim((string) $attributes['display_name']) !== '') {
                $row->display_name = trim((string) $attributes['display_name']);
            }

            $row->updated_by = $adminActorId;
            $row->save();

            if (Schema::hasTable('audit_logs')) {
                AuditLog::create([
                    'id' => (string) Str::uuid(),
                    'super_admin_id' => $adminActorId,
                    'module' => 'subscription_payment_gateways',
                    'record_id' => $normalized,
                    'action' => 'PAYMENT_GATEWAY_CONFIG_UPDATED',
                    'previous_values' => $previous,
                    'updated_values' => [
                        'is_enabled' => (bool) $row->is_enabled,
                        'priority' => (int) $row->priority,
                        'mode' => (string) $row->mode,
                        'reason' => $reason,
                    ],
                    'status' => 'active',
                    'is_deleted' => false,
                ]);
            }

            return [
                'provider' => $row->provider,
                'display_name' => $row->display_name,
                'is_enabled' => (bool) $row->is_enabled && $adapter->isConfigured() && $adapter->isIntegrationReady(),
                'priority' => (int) $row->priority,
                'mode' => (string) $row->mode,
                'credentials_configured' => $adapter->isConfigured(),
                'is_integration_ready' => $adapter->isIntegrationReady(),
                'readiness_reason' => $adapter->readinessReason(),
                'updated_by' => $row->updated_by,
                'updated_at' => $row->updated_at?->toIso8601String(),
            ];
        }, 3);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadMergedConfigs(): array
    {
        $definitions = $this->defaultDefinitions();

        if (Schema::hasTable('payment_gateway_configs')) {
            $rows = PaymentGatewayConfig::query()->get()->keyBy('provider');
            foreach ($definitions as $provider => &$def) {
                if (isset($rows[$provider])) {
                    $row = $rows[$provider];
                    $def['display_name'] = (string) $row->display_name;
                    $def['is_enabled'] = (bool) $row->is_enabled;
                    $def['priority'] = (int) $row->priority;
                    $def['mode'] = (string) $row->mode;
                    $def['updated_by'] = $row->updated_by;
                    $def['updated_at'] = $row->updated_at?->toIso8601String();
                }
            }
            unset($def);
        }

        $list = array_values($definitions);
        usort($list, fn (array $a, array $b): int => [$a['priority'], $a['provider']] <=> [$b['priority'], $b['provider']]);

        return $list;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function defaultDefinitions(): array
    {
        $paytmCfg = (array) config('subscription.gateways.paytm', []);
        $rzpCfg = (array) config('subscription.gateways.razorpay', []);

        return [
            PaymentGatewayConfig::PROVIDER_PAYTM => [
                'provider' => PaymentGatewayConfig::PROVIDER_PAYTM,
                'display_name' => (string) ($paytmCfg['display_name'] ?? 'Paytm'),
                'is_enabled' => (bool) ($paytmCfg['enabled'] ?? false),
                'priority' => (int) ($paytmCfg['priority'] ?? 1),
                'mode' => strtoupper((string) ($paytmCfg['mode'] ?? 'SANDBOX')),
                'updated_by' => null,
                'updated_at' => null,
            ],
            PaymentGatewayConfig::PROVIDER_RAZORPAY => [
                'provider' => PaymentGatewayConfig::PROVIDER_RAZORPAY,
                'display_name' => (string) ($rzpCfg['display_name'] ?? 'Razorpay'),
                'is_enabled' => (bool) ($rzpCfg['enabled'] ?? true),
                'priority' => (int) ($rzpCfg['priority'] ?? 2),
                'mode' => strtoupper((string) ($rzpCfg['mode'] ?? 'SANDBOX')),
                'updated_by' => null,
                'updated_at' => null,
            ],
        ];
    }
}
