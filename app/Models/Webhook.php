<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Webhook extends Model
{
    protected $hidden = ['secret'];

    public function latestDelivery()
    {
        return $this->hasOne(WebhookDelivery::class)->latestOfMany();
    }

    protected $fillable = [
        'url',
        'events',
        'secret',
        'is_active',
    ];

    protected $casts = [
        'events' => 'array',
        'is_active' => 'boolean',
    ];
}
