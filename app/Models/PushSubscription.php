<?php

namespace App\Models;

use NotificationChannels\WebPush\PushSubscription as BaseSubscription;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * PushSubscription — Stores VAPID Web Push subscription data.
 * Each subscription is bound to an authenticated user.
 */
class PushSubscription extends BaseSubscription
{
    protected $table = 'push_subscriptions';

    public function getPublicKeyAttribute(): string
    {
        return $this->p256dh_key;
    }

    protected $fillable = [
        'user_id', 'endpoint', 'p256dh_key', 'auth_token',
        'content_encoding', 'browser_info', 'revoked_at',
    ];

    protected function casts(): array
    {
        return [
            'browser_info' => 'array',
            'revoked_at'   => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeActive($query)
    {
        return $query->whereNull('revoked_at');
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function revoke(): void
    {
        $this->update(['revoked_at' => now()]);
    }
}
