<?php

namespace App\\Services;

use App\\Enums\\SessionStatus;
use App\\Models\\Restaurant;
use App\\Models\\TableSession;
use App\\Support\\MoneyCalculator;
use Brick\\Math\\BigDecimal;
use Brick\\Math\\RoundingMode;

final class MiniCoffeeSessionFeeService
{
    public function startBilling(TableSession $session, Restaurant $restaurant): void
    {
        if ($session->billing_started_at || ! $restaurant->isMiniCoffee()) {
            return;
        }

        $settings = $restaurant->miniCoffeeSessionFeeSettings();

        $session->forceFill([
            'billing_started_at' => now(),
            'seat_fee_rate' => $settings['seat_fee'],
            'hourly_fee_rate' => $settings['hourly_fee'],
            'occupied_seats' => max(1, (int) $session->occupied_seats),
        ])->save();
    }

    public function close(TableSession $session, int $occupiedSeats, bool $settled): TableSession
    {
        if (! $session->isActive()) {
            return $session;
        }

        $closedAt = now();
        $durationMinutes = $session->billing_started_at
            ? max(0, (int) $session->billing_started_at->diffInMinutes($closedAt))
            : 0;

        $seatAmount = $session->billing_started_at
            ? MoneyCalculator::multiply((string) $session->seat_fee_rate, $occupiedSeats)
            : '0.00';
        $hourlyAmount = $session->billing_started_at
            ? BigDecimal::of((string) $session->hourly_fee_rate)
                ->multipliedBy($durationMinutes)
                ->dividedBy(60, 2, RoundingMode::HalfUp)
                ->__toString()
            : '0.00';

        $session->update([
            'status' => SessionStatus::Closed,
            'occupied_seats' => $occupiedSeats,
            'session_duration_minutes' => $durationMinutes,
            'seat_fee_amount' => $seatAmount,
            'hourly_fee_amount' => $hourlyAmount,
            'session_fee_total' => MoneyCalculator::add($seatAmount, $hourlyAmount),
            'closed_at' => $closedAt,
            'settled_at' => $settled ? $closedAt : null,
        ]);

        return $session->refresh();
    }
}
