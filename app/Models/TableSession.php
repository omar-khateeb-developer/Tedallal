<?php

namespace App\Models;

use App\Enums\SessionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TableSession extends Model
{
    protected $fillable = [
        'table_id',
        'session_token',
        'status',
        'started_at',
        'billing_started_at',
        'occupied_seats',
        'seat_fee_rate',
        'hourly_fee_rate',
        'session_duration_minutes',
        'seat_fee_amount',
        'hourly_fee_amount',
        'session_fee_total',
        'closed_at',
        'settled_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => SessionStatus::class,
            'started_at' => 'datetime',
            'billing_started_at' => 'datetime',
            'occupied_seats' => 'integer',
            'session_duration_minutes' => 'integer',
            'seat_fee_rate' => 'decimal:2',
            'hourly_fee_rate' => 'decimal:2',
            'seat_fee_amount' => 'decimal:2',
            'hourly_fee_amount' => 'decimal:2',
            'session_fee_total' => 'decimal:2',
            'closed_at' => 'datetime',
            'settled_at' => 'datetime',
        ];
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(RestaurantTable::class, 'table_id')->withoutGlobalScopes();
    }

    public function cartItems(): HasMany
    {
        return $this->hasMany(CartItem::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function isActive(): bool
    {
        return $this->status === SessionStatus::Active;
    }

    public function close(): void
    {
        $this->update([
            'status' => SessionStatus::Closed,
            'closed_at' => now(),
        ]);
    }
}
