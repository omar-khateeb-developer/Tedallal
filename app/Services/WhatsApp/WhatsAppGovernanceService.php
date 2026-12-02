<?php

declare(strict_types=1);

namespace App\Services\WhatsApp;

use App\Enums\UserRole;
use App\Mail\WhatsAppCircuitBreakerTripped;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class WhatsAppGovernanceService
{
    public function getWarmupDay(Restaurant $restaurant): int
    {
        if (! $restaurant->whatsapp_connected_at) {
            return 1;
        }

        $connectedAt = Carbon::parse($restaurant->whatsapp_connected_at);
        $days = (int) floor(max(0, $connectedAt->diffInHours(now())) / 24) + 1;

        return max(1, $days);
    }

    public function getDailyQuotaLimit(Restaurant $restaurant): int
    {
        $day = $this->getWarmupDay($restaurant);
        /** @var array<int|string, int> $quotas */
        $quotas = (array) config('whatsapp.governance.warmup_quotas', [
            1 => 50,
            2 => 100,
            3 => 150,
            4 => 250,
            5 => 400,
            6 => 600,
            7 => 1000,
        ]);

        if (isset($quotas[$day])) {
            return (int) $quotas[$day];
        }

        $maxDay = max(array_map('intval', array_keys($quotas)));

        return (int) ($quotas[$maxDay] ?? 1000);
    }

    public function getDailySentCount(Restaurant $restaurant): int
    {
        return (int) Cache::get($this->dailyQuotaKey($restaurant->id), 0);
    }

    public function canSendWithinWarmup(Restaurant $restaurant): bool
    {
        return $this->getDailySentCount($restaurant) < $this->getDailyQuotaLimit($restaurant);
    }

    public function remainingDailyQuota(Restaurant $restaurant): int
    {
        return max(0, $this->getDailyQuotaLimit($restaurant) - $this->getDailySentCount($restaurant));
    }

    public function incrementDailySent(Restaurant $restaurant): int
    {
        $key = $this->dailyQuotaKey($restaurant->id);
        if (! Cache::has($key)) {
            Cache::put($key, 0, now()->endOfDay());
        }

        return (int) Cache::increment($key);
    }

    public function isCircuitOpen(Restaurant $restaurant): bool
    {
        return Cache::has($this->circuitOpenKey($restaurant->id));
    }

    public function getConsecutiveFailures(Restaurant $restaurant): int
    {
        return (int) Cache::get($this->failureCountKey($restaurant->id), 0);
    }

    /**
     * @return array{tripped: bool, reason?: string, tripped_at?: string, resumes_at?: string, failures?: int}|null
     */
    public function getTenantAlert(Restaurant $restaurant): ?array
    {
        $alert = Cache::get($this->alertKey($restaurant->id));

        return is_array($alert) ? $alert : null;
    }

    public function recordSuccess(Restaurant $restaurant): void
    {
        Cache::forget($this->failureCountKey($restaurant->id));
        Cache::forget($this->circuitOpenKey($restaurant->id));
        Cache::forget($this->alertKey($restaurant->id));
        $this->incrementDailySent($restaurant);
    }

    /**
     * Record a consecutive gateway failure and trip the 15-minute circuit breaker on threshold.
     * Returns true if this failure tripped the circuit breaker.
     */
    public function recordFailure(Restaurant $restaurant, string $reason, ?string $errorCode = null): bool
    {
        // Recipient-level issues (invalid/unregistered number) do not reflect gateway failure
        if (in_array($errorCode, ['invalid_phone', 'not_on_whatsapp'], true)) {
            return false;
        }

        $threshold = max(1, (int) config('whatsapp.governance.circuit_breaker_threshold', 3));
        $ttlMinutes = max(1, (int) config('whatsapp.governance.circuit_breaker_ttl_minutes', 15));

        $failKey = $this->failureCountKey($restaurant->id);
        $failures = (int) Cache::get($failKey, 0) + 1;
        Cache::put($failKey, $failures, now()->addHours(2));

        if ($failures < $threshold) {
            return false;
        }

        $alreadyOpen = $this->isCircuitOpen($restaurant);
        $resumesAt = now()->addMinutes($ttlMinutes);

        Cache::put($this->circuitOpenKey($restaurant->id), true, $resumesAt);
        Cache::put($this->alertKey($restaurant->id), [
            'tripped' => true,
            'reason' => $reason,
            'failures' => $failures,
            'tripped_at' => now()->toIso8601String(),
            'resumes_at' => $resumesAt->toIso8601String(),
        ], $resumesAt);

        if (! $alreadyOpen) {
            Log::warning("WhatsApp circuit breaker tripped for restaurant {$restaurant->id} after {$failures} consecutive failures", [
                'reason' => $reason,
                'resumes_at' => $resumesAt->toIso8601String(),
            ]);
            $this->notifyOwner($restaurant, $reason, $ttlMinutes);
        }

        return true;
    }

    private function notifyOwner(Restaurant $restaurant, string $reason, int $pauseMinutes): void
    {
        try {
            $ownerEmails = User::query()
                ->where('restaurant_id', $restaurant->id)
                ->whereHas('roles', fn ($q) => $q->where('name', UserRole::Admin->value))
                ->whereNotNull('email')
                ->pluck('email')
                ->filter()
                ->unique()
                ->values();

            if ($ownerEmails->isEmpty()) {
                $ownerEmails = User::query()
                    ->where('restaurant_id', $restaurant->id)
                    ->whereNotNull('email')
                    ->limit(1)
                    ->pluck('email');
            }

            foreach ($ownerEmails as $email) {
                Mail::to($email)->send(new WhatsAppCircuitBreakerTripped($restaurant, $reason, $pauseMinutes));
            }
        } catch (\Throwable $e) {
            Log::warning("Failed sending WhatsApp circuit breaker alert email for restaurant {$restaurant->id}: {$e->getMessage()}");
        }
    }

    private function dailyQuotaKey(int $restaurantId): string
    {
        return "wa_daily_sent:{$restaurantId}:" . now()->format('Y-m-d');
    }

    private function failureCountKey(int $restaurantId): string
    {
        return "wa_cb_failures:{$restaurantId}";
    }

    private function circuitOpenKey(int $restaurantId): string
    {
        return "wa_cb_open:{$restaurantId}";
    }

    private function alertKey(int $restaurantId): string
    {
        return "wa_tenant_alert:{$restaurantId}";
    }
}
