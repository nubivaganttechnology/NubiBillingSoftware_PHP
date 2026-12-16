<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Business extends FirestoreModel
{
    protected $table = 'businesses';

    public function businessSubtype(): BelongsTo
    {
        return $this->belongsTo(BusinessSubtypeMaster::class, 'business_sub_type_id', 'id');
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(BusinessSubscription::class, 'business_id', 'id')->orderBy('queue_sequence');
    }

    public function activeSubscription(): HasOne
    {
        return $this->hasOne(BusinessSubscription::class, 'active_business_id', 'id');
    }

    public function featureEntitlements(): HasMany
    {
        return $this->hasMany(BusinessFeatureEntitlement::class, 'business_id', 'id');
    }

    public function limitOverrides(): HasMany
    {
        return $this->hasMany(BusinessLimitOverride::class, 'business_id', 'id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SubscriptionPayment::class, 'business_id', 'id');
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(SubscriptionAuditLog::class, 'business_id', 'id')->orderBy('id');
    }

    public function licenseTokens(): HasMany
    {
        return $this->hasMany(BusinessLicenseToken::class, 'business_id', 'id');
    }
}
