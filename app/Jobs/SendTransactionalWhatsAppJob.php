<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Restaurant;
use App\Services\WhatsAppGatewayService;

class SendTransactionalWhatsAppJob extends BaseWhatsAppJob
{
    public function __construct(
        int $restaurantId,
        string $phone,
        string $message,
        public readonly bool $allowPlatformFallback = true,
        bool $simulateTyping = false,
    ) {
        parent::__construct($restaurantId, $phone, $message, $simulateTyping);
        $this->onQueue((string) config('whatsapp.queues.transactional', 'wa-transactional'));
    }

    protected function rateLimiterName(): string
    {
        return 'whatsapp-tenant';
    }

    protected function dispatchViaGateway(
        WhatsAppGatewayService $gatewayService,
        Restaurant $restaurant,
        string $resolvedMessage
    ): array {
        if ($this->allowPlatformFallback) {
            return $gatewayService->sendTransactionalWithFallback($restaurant, $this->phone, $resolvedMessage);
        }

        return $gatewayService->sendMessage($restaurant, $this->phone, $resolvedMessage, $this->simulateTyping);
    }
}
