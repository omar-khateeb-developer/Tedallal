<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\PromoCode;
use App\Models\Restaurant;
use App\Services\WhatsAppGatewayService;

class SendMarketingWhatsAppJob extends BaseWhatsAppJob
{
    public function __construct(
        int $restaurantId,
        string $phone,
        string $message,
        public readonly ?int $promoCodeId = null,
        public readonly bool $markExpiringReminded = false,
        bool $simulateTyping = true,
    ) {
        parent::__construct($restaurantId, $phone, $message, $simulateTyping);
        $this->onQueue((string) config('whatsapp.queues.marketing', 'wa-marketing'));
    }

    protected function rateLimiterName(): string
    {
        return 'whatsapp-marketing';
    }

    protected function dispatchViaGateway(
        WhatsAppGatewayService $gatewayService,
        Restaurant $restaurant,
        string $resolvedMessage
    ): array {
        return $gatewayService->sendMessage($restaurant, $this->phone, $resolvedMessage, $this->simulateTyping);
    }

    protected function onDispatchSuccess(Restaurant $restaurant, array $result): void
    {
        if ($this->markExpiringReminded && $this->promoCodeId !== null) {
            PromoCode::withoutGlobalScopes()
                ->where('restaurant_id', $restaurant->id)
                ->where('id', $this->promoCodeId)
                ->update(['is_expiring_reminded' => true]);
        }
    }
}
