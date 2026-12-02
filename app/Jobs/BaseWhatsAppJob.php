<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Restaurant;
use App\Services\WhatsApp\SpintaxParser;
use App\Services\WhatsApp\WhatsAppGovernanceService;
use App\Services\WhatsAppGatewayService;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

abstract class BaseWhatsAppJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;

    public int $maxExceptions = 3;

    public function __construct(
        public readonly int $restaurantId,
        public readonly string $phone,
        public readonly string $message,
        public readonly bool $simulateTyping = true,
    ) {}

    /**
     * Randomized non-linear exponential backoff schedule (in seconds).
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [
            random_int(15, 30),
            random_int(45, 90),
            random_int(120, 240),
        ];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(2);
    }

    /**
     * Enforce strict tenant-level locking and named rate limiting.
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        $overlapDelay = app()->runningUnitTests() ? 1 : random_int(5, 12);

        return [
            (new WithoutOverlapping("wa_lock_{$this->restaurantId}"))
                ->releaseAfter($overlapDelay)
                ->expireAfter(60),
            new RateLimited($this->rateLimiterName()),
        ];
    }

    abstract protected function rateLimiterName(): string;

    /**
     * Execute the queued WhatsApp message dispatch through governance and gateway checks.
     */
    public function handle(
        WhatsAppGatewayService $gatewayService,
        WhatsAppGovernanceService $governance,
    ): void {
        $restaurant = Restaurant::find($this->restaurantId);
        if (! $restaurant || ! $restaurant->isActive()) {
            return;
        }

        if ($governance->isCircuitOpen($restaurant)) {
            Log::info("WhatsApp job deferred: circuit breaker open for restaurant {$this->restaurantId}");
            $this->release(300);
            return;
        }

        if (! $governance->canSendWithinWarmup($restaurant)) {
            Log::info("WhatsApp job deferred: 7-day warm-up quota reached for restaurant {$this->restaurantId}");
            $this->release(300);
            return;
        }

        $resolvedMessage = SpintaxParser::parse($this->message);

        if (! app()->runningUnitTests() && ! $gatewayService instanceof \Mockery\MockInterface) {
            if (! $gatewayService->isValidWhatsAppRecipient($restaurant, $this->phone)) {
                Log::info("Skipping WhatsApp job for non-WhatsApp recipient ({$this->phone}) in restaurant {$this->restaurantId}");
                return;
            }

            $minJitter = max(1, (int) config('whatsapp.governance.jitter_min_seconds', 3));
            $maxJitter = max($minJitter, (int) config('whatsapp.governance.jitter_max_seconds', 12));
            Sleep::sleep(random_int($minJitter, $maxJitter));
        }

        $result = $this->dispatchViaGateway($gatewayService, $restaurant, $resolvedMessage);

        if (! empty($result['success'])) {
            $this->onDispatchSuccess($restaurant, $result);
            return;
        }

        $errorCode = (string) ($result['error_code'] ?? '');
        if (in_array($errorCode, ['invalid_phone', 'not_on_whatsapp', 'whatsapp_disconnected'], true)) {
            return;
        }

        if ($this->attempts() < $this->tries) {
            $this->release($this->nextDelaySeconds());
        }
    }

    /**
     * @return array{success: bool, message_id?: ?string, error_code?: ?string, message?: ?string, channel?: ?string}
     */
    abstract protected function dispatchViaGateway(
        WhatsAppGatewayService $gatewayService,
        Restaurant $restaurant,
        string $resolvedMessage
    ): array;

    /**
     * @param  array<string, mixed>  $result
     */
    protected function onDispatchSuccess(Restaurant $restaurant, array $result): void
    {
        // Hook for subclasses
    }

    protected function nextDelaySeconds(): int
    {
        $attemptIndex = max(0, $this->attempts() - 1);
        $delays = $this->backoff();

        return $delays[$attemptIndex] ?? random_int(120, 240);
    }
}
