<?php

namespace App\Services;

use App\Enums\SessionStatus;
use App\Models\Restaurant;
use App\Models\TableSession;
use App\Support\MoneyCalculator;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

final class MiniCoffeeSessionFeeService
{
    public function startBilling(TableSession $session, Restaurant $restaurant): void
    {
        if ($session->billing_started_at || ! $restaurant->isMiniCoffee() || $session->table?->isTakeaway()) {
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

    /**
     * Estimate live fees for an active session without closing it.
     *
     * @return array{elapsed_minutes: int, seat_fee_amount: string, hourly_fee_amount: string, session_fee_total: string}
     */
    public function estimateCurrentFees(TableSession $session, ?int $occupiedSeats = null): array
    {
        $seats = max(1, $occupiedSeats ?? (int) ($session->occupied_seats ?: 1));
        $end = $session->closed_at ?? now();
        $elapsedMinutes = $session->billing_started_at
            ? max(0, (int) $session->billing_started_at->diffInMinutes($end))
            : 0;

        $seatAmount = $session->billing_started_at
            ? MoneyCalculator::multiply((string) $session->seat_fee_rate, $seats)
            : '0.00';
        $hourlyAmount = $session->billing_started_at
            ? BigDecimal::of((string) $session->hourly_fee_rate)
                ->multipliedBy($elapsedMinutes)
                ->dividedBy(60, 2, RoundingMode::HalfUp)
                ->__toString()
            : '0.00';

        return [
            'elapsed_minutes' => $elapsedMinutes,
            'seat_fee_amount' => $seatAmount,
            'hourly_fee_amount' => $hourlyAmount,
            'session_fee_total' => MoneyCalculator::add($seatAmount, $hourlyAmount),
        ];
    }

    public function close(TableSession $session, int $occupiedSeats, bool $settled): TableSession
    {
        if (! $session->isActive()) {
            return $session;
        }

        $closedAt = now();
        $fees = $this->estimateCurrentFees($session, $occupiedSeats);

        $session->update([
            'status' => SessionStatus::Closed,
            'occupied_seats' => $occupiedSeats,
            'session_duration_minutes' => $fees['elapsed_minutes'],
            'seat_fee_amount' => $fees['seat_fee_amount'],
            'hourly_fee_amount' => $fees['hourly_fee_amount'],
            'session_fee_total' => $fees['session_fee_total'],
            'closed_at' => $closedAt,
            'settled_at' => $settled ? $closedAt : null,
        ]);

        return $session->refresh();
    }
}
