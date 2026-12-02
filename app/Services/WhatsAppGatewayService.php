<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\WhatsAppGatewayInterface;
use App\Jobs\SendMarketingWhatsAppJob;
use App\Jobs\SendTransactionalWhatsAppJob;
use App\Models\Restaurant;
use App\Models\RestaurantCustomer;
use App\Models\Setting;
use App\Services\WhatsApp\SpintaxParser;
use App\Services\WhatsApp\WhatsAppGovernanceService;
use App\Services\WhatsApp\WhatsAppManager;
use App\Support\PhoneNormalizer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class WhatsAppGatewayService
{
    private readonly WhatsAppManager $manager;

    private readonly WhatsAppGovernanceService $governance;

    public function __construct(
        ?WhatsAppManager $manager = null,
        ?WhatsAppGovernanceService $governance = null,
    ) {
        $this->manager = $manager ?? app(WhatsAppManager::class);
        $this->governance = $governance ?? app(WhatsAppGovernanceService::class);
    }

    public function governance(): WhatsAppGovernanceService
    {
        return $this->governance;
    }

    /**
     * Check if the default WhatsApp microservice is reachable and healthy.
     */
    public function isAvailable(): bool
    {
        return $this->defaultDriver()->isAvailable();
    }

    /**
     * Get the live status and QR code (if scanning) for the restaurant's session.
     *
     * @return array{status: string, qr_code: ?string, phone: ?string, connected_at: ?string, gateway_reachable?: bool}
     */
    public function getSessionStatus(Restaurant $restaurant): array
    {
        $driver = $this->manager->forRestaurant($restaurant);
        $data = $driver->getSessionStatus((string) $restaurant->id);

        if (! empty($data['gateway_reachable'])) {
            $this->syncLocalState($restaurant, $data);

            return [
                'status' => $data['status'] ?? 'disconnected',
                'qr_code' => $data['qr_code'] ?? null,
                'phone' => $data['phone'] ?? null,
                'connected_at' => $data['connected_at'] ?? null,
                'gateway_reachable' => true,
            ];
        }

        return [
            'status' => $restaurant->whatsapp_status ?: 'disconnected',
            'qr_code' => null,
            'phone' => $restaurant->whatsapp_phone,
            'connected_at' => $restaurant->whatsapp_connected_at?->toIso8601String(),
            'gateway_reachable' => false,
        ];
    }

    /**
     * Get and synchronize the live status of the Platform Owner's official WhatsApp session.
     *
     * @return array{status: string, qr_code: ?string, phone: ?string, connected_at: ?string, gateway_reachable: bool}
     */
    public function getPlatformSessionStatus(): array
    {
        $data = $this->defaultDriver()->getSessionStatus('platform');

        if (! empty($data['gateway_reachable'])) {
            $status = (string) ($data['status'] ?? 'disconnected');
            Setting::set('platform_whatsapp_status', $status);

            if ($status === 'connected') {
                if (! empty($data['phone'])) {
                    Setting::set('platform_whatsapp_phone', (string) $data['phone']);
                }
                if (! empty($data['connected_at'])) {
                    Setting::set('platform_whatsapp_connected_at', (string) $data['connected_at']);
                }
            } elseif ($status === 'disconnected') {
                Setting::set('platform_whatsapp_phone', null);
                Setting::set('platform_whatsapp_connected_at', null);
            }

            return [
                'status' => $status,
                'qr_code' => $data['qr_code'] ?? null,
                'phone' => $data['phone'] ?? Setting::get('platform_whatsapp_phone'),
                'connected_at' => $data['connected_at'] ?? Setting::get('platform_whatsapp_connected_at'),
                'gateway_reachable' => true,
            ];
        }

        return [
            'status' => (string) Setting::get('platform_whatsapp_status', 'disconnected'),
            'qr_code' => null,
            'phone' => Setting::get('platform_whatsapp_phone'),
            'connected_at' => Setting::get('platform_whatsapp_connected_at'),
            'gateway_reachable' => false,
        ];
    }

    /**
     * Dispatch an active probe and optional synchronized self-chat keep-alive heartbeat
     * for the Platform Owner WhatsApp session.
     *
     * @return array{success: bool, status?: string, sync_message_sent?: bool, heartbeat_at?: ?string, error?: string}
     */
    public function sendPlatformHeartbeat(bool $sendSyncMessage = true): array
    {
        $result = $this->defaultDriver()->sendHeartbeat('platform', $sendSyncMessage);

        if (! empty($result['success'])) {
            $heartbeatAt = (string) ($result['heartbeat_at'] ?? now()->toIso8601String());
            if (! empty($result['sync_message_sent'])) {
                Setting::set('platform_whatsapp_last_sync_at', $heartbeatAt);
            }

            $diag = (array) Cache::get('platform_wa_diagnostics', []);
            Cache::put('platform_wa_diagnostics', array_merge($diag, [
                'last_heartbeat_at' => $heartbeatAt,
                'last_error' => null,
            ]), now()->addDays(7));
        }

        return $result;
    }

    /**
     * Request the gateway to start the session and generate a QR code.
     */
    public function startSession(Restaurant $restaurant): array
    {
        $result = $this->manager->forRestaurant($restaurant)->startSession((string) $restaurant->id);

        if (! empty($result['success'])) {
            $this->syncLocalState($restaurant, $result);
        }

        return $result;
    }

    /**
     * Disconnect and logout the WhatsApp session.
     */
    public function logoutSession(Restaurant $restaurant): array
    {
        $this->manager->forRestaurant($restaurant)->logoutSession((string) $restaurant->id);

        $restaurant->update([
            'whatsapp_status' => 'disconnected',
            'whatsapp_phone' => null,
            'whatsapp_connected_at' => null,
        ]);

        return ['success' => true];
    }

    /**
     * Compute human-like typing delay proportional to character length (~45ms/char, clamped 1200..4000ms).
     */
    public function calculatePresenceDurationMs(string $message): int
    {
        $perChar = (int) config('whatsapp.governance.presence_ms_per_char', 45);
        $minMs = (int) config('whatsapp.governance.presence_min_ms', 1200);
        $maxMs = (int) config('whatsapp.governance.presence_max_ms', 4000);

        return max($minMs, min($maxMs, mb_strlen($message, 'UTF-8') * $perChar));
    }

    /**
     * Validate recipient via cached DB/Cache state or gateway onWhatsApp lookup prior to queuing.
     */
    public function isValidWhatsAppRecipient(Restaurant $restaurant, string $phone): bool
    {
        $digits = PhoneNormalizer::toWhatsAppDigits($phone);
        if ($digits === '') {
            return false;
        }

        $cached = $this->getCachedRecipientValidity($restaurant, $digits, $phone);
        if ($cached !== null) {
            return $cached;
        }

        $lookup = $this->manager->forRestaurant($restaurant)->checkNumberExists((string) $restaurant->id, $digits);

        if (! empty($lookup['uncertain'])) {
            return true;
        }

        $exists = (bool) ($lookup['exists'] ?? false);
        $this->cacheRecipientValidity($restaurant, $digits, $phone, $exists);

        return $exists;
    }

    /**
     * Queue a high-priority transactional message onto the wa-transactional Redis/database queue.
     */
    public function dispatchTransactional(
        Restaurant $restaurant,
        string $phone,
        string $message,
        bool $allowPlatformFallback = true,
        bool $simulateTyping = false,
    ): void {
        SendTransactionalWhatsAppJob::dispatch(
            $restaurant->id,
            $phone,
            $message,
            $allowPlatformFallback,
            $simulateTyping,
        );
    }

    /**
     * Validate recipient and queue a throttled marketing message onto the wa-marketing queue.
     */
    public function dispatchMarketing(
        Restaurant $restaurant,
        string $phone,
        string $message,
        ?int $promoCodeId = null,
        bool $markExpiringReminded = false,
        bool $simulateTyping = true,
    ): bool {
        if (! $this->isValidWhatsAppRecipient($restaurant, $phone)) {
            Log::info("Marketing dispatch skipped: recipient {$phone} is not registered on WhatsApp for restaurant {$restaurant->id}");
            return false;
        }

        SendMarketingWhatsAppJob::dispatch(
            $restaurant->id,
            $phone,
            $message,
            $promoCodeId,
            $markExpiringReminded,
            $simulateTyping,
        );

        return true;
    }

    /**
     * Send a background text message to a customer's WhatsApp number via the restaurant's active driver.
     *
     * @return array{success: bool, message_id?: ?string, error_code?: ?string, message?: string}
     */
    public function sendMessage(
        Restaurant $restaurant,
        string $phone,
        string $message,
        bool $simulateTyping = true
    ): array {
        $normalizedPhone = PhoneNormalizer::toWhatsAppDigits($phone);
        if ($normalizedPhone === '') {
            return [
                'success' => false,
                'error_code' => 'invalid_phone',
                'message' => 'رقم الهاتف غير صالح للإرسال عبر واتساب.',
            ];
        }

        if ($this->governance->isCircuitOpen($restaurant)) {
            return [
                'success' => false,
                'error_code' => 'circuit_open',
                'message' => 'تم إيقاف الإرسال مؤقتاً بواسطة قاطع الحماية بعد تعثرات متكررة.',
            ];
        }

        if (! $this->governance->canSendWithinWarmup($restaurant)) {
            return [
                'success' => false,
                'error_code' => 'warmup_quota_exceeded',
                'message' => 'تم بلوغ الحد اليومي الآمن للإرسال التدريجي لهذه الجلسة.',
            ];
        }

        if ($this->getCachedRecipientValidity($restaurant, $normalizedPhone, $phone) === false) {
            return [
                'success' => false,
                'error_code' => 'not_on_whatsapp',
                'message' => 'رقم الهاتف المدخل غير مسجل على واتساب',
            ];
        }

        // Self-heal stale local DB state by consulting live gateway if local says disconnected
        if (! $restaurant->isWhatsappConnected()) {
            $live = $this->getSessionStatus($restaurant);
            $liveStatus = $live['status'] ?? 'disconnected';
            if (! in_array($liveStatus, ['connected', 'connecting'], true)) {
                return [
                    'success' => false,
                    'error_code' => $live['gateway_reachable'] ? 'session_not_connected' : 'gateway_unreachable',
                    'message' => 'رقم واتساب المطعم غير متصل بالخدمة.',
                ];
            }
        }

        $resolvedMessage = SpintaxParser::parse($message);
        $driver = $this->manager->forRestaurant($restaurant);

        $presenceSimulated = false;
        if ($simulateTyping && ! app()->runningUnitTests()) {
            $durationMs = $this->calculatePresenceDurationMs($resolvedMessage);
            $presenceSimulated = $driver->sendPresence((string) $restaurant->id, $normalizedPhone, 'composing', $durationMs);
        }

        $result = $driver->sendMessage((string) $restaurant->id, $normalizedPhone, $resolvedMessage, [
            'simulate_typing' => $simulateTyping && ! $presenceSimulated,
        ]);

        if (! empty($result['success'])) {
            $this->governance->recordSuccess($restaurant);
            $this->cacheRecipientValidity($restaurant, $normalizedPhone, $phone, true);

            return $result;
        }

        $errorCode = (string) ($result['error_code'] ?? 'send_failed');
        $errMsg = (string) ($result['message'] ?? 'تعذر إرسال الرسالة عبر الواتساب');

        if ($errorCode === 'not_on_whatsapp') {
            $this->cacheRecipientValidity($restaurant, $normalizedPhone, $phone, false);
        }

        if ($errorCode === 'session_not_connected' && $restaurant->whatsapp_status === 'connected') {
            $restaurant->update(['whatsapp_status' => 'disconnected']);
        }

        $this->governance->recordFailure($restaurant, $errMsg, $errorCode);

        Log::warning("WhatsApp send failed for restaurant {$restaurant->id}: {$errMsg}", [
            'error_code' => $errorCode,
        ]);

        return [
            'success' => false,
            'error_code' => $errorCode,
            'message' => $errMsg,
        ];
    }

    /**
     * Send an administrative / fallback transactional WhatsApp message from the Platform Owner's official session.
     *
     * @return array{success: bool, message_id?: ?string, error_code?: ?string, message?: string}
     */
    public function sendPlatformMessage(string $phone, string $message, bool $simulateTyping = true): array
    {
        $normalizedPhone = PhoneNormalizer::toWhatsAppDigits($phone);
        if ($normalizedPhone === '') {
            return [
                'success' => false,
                'error_code' => 'invalid_phone',
                'message' => 'رقم الهاتف غير صالح للإرسال عبر واتساب.',
            ];
        }

        $resolvedMessage = SpintaxParser::parse($message);
        $driver = $this->defaultDriver();

        $presenceSimulated = false;
        if ($simulateTyping && ! app()->runningUnitTests()) {
            $durationMs = $this->calculatePresenceDurationMs($resolvedMessage);
            $presenceSimulated = $driver->sendPresence('platform', $normalizedPhone, 'composing', $durationMs);
        }

        $result = $driver->sendMessage('platform', $normalizedPhone, $resolvedMessage, [
            'simulate_typing' => $simulateTyping && ! $presenceSimulated,
        ]);

        if (! empty($result['success'])) {
            return $result;
        }

        $errorCode = (string) ($result['error_code'] ?? 'send_failed');
        $errMsg = (string) ($result['message'] ?? 'تعذر إرسال رسالة منصة تدلّل عبر الواتساب');

        if ($errorCode === 'session_not_connected') {
            Setting::set('platform_whatsapp_status', 'disconnected');
        }

        Log::warning("Platform WhatsApp send failed to {$normalizedPhone}: {$errMsg}", [
            'error_code' => $errorCode,
        ]);

        return [
            'success' => false,
            'error_code' => $errorCode,
            'message' => $errMsg,
        ];
    }

    /**
     * Send high-priority transactional messages cleanly:
     * 1) Tries the restaurant's own WhatsApp session first.
     * 2) Automatically falls back to the Platform Owner's official WhatsApp session if needed.
     *
     * @return array{success: bool, channel: ?string, message_id?: ?string, error_code?: ?string, message?: ?string}
     */
    public function sendTransactionalWithFallback(Restaurant $restaurant, string $phone, string $message): array
    {
        $normalizedPhone = PhoneNormalizer::toWhatsAppDigits($phone);
        if ($normalizedPhone === '') {
            return [
                'success' => false,
                'channel' => null,
                'error_code' => 'invalid_phone',
                'message' => 'رقم الهاتف غير صالح للإرسال عبر واتساب.',
            ];
        }

        // Tier 1: Try the restaurant's own active driver session
        $restaurantRes = $this->sendMessage($restaurant, $normalizedPhone, $message, false);
        if (! empty($restaurantRes['success'])) {
            return [
                'success' => true,
                'channel' => 'restaurant',
                'message_id' => $restaurantRes['message_id'] ?? null,
                'error_code' => null,
                'message' => null,
            ];
        }

        if (($restaurantRes['error_code'] ?? null) === 'not_on_whatsapp') {
            return [
                'success' => false,
                'channel' => null,
                'error_code' => 'not_on_whatsapp',
                'message' => $restaurantRes['message'] ?? 'الرقم المدخل غير مسجل في تطبيق واتساب.',
            ];
        }

        if (($restaurantRes['error_code'] ?? null) === 'gateway_unreachable') {
            Log::warning("Transactional WhatsApp aborted: gateway unreachable for restaurant {$restaurant->id}");
            return [
                'success' => false,
                'channel' => null,
                'error_code' => 'gateway_unreachable',
                'message' => 'خدمة بوابة الواتساب غير متاحة حالياً.',
            ];
        }

        // Tier 2: Automatic fallback to Platform Owner's official WhatsApp session
        $platformLive = $this->getPlatformSessionStatus();
        $platformStatus = $platformLive['status'] ?? 'disconnected';

        if (in_array($platformStatus, ['connected', 'connecting'], true)) {
            $platformRes = $this->sendPlatformMessage($normalizedPhone, $message, false);
            if (! empty($platformRes['success'])) {
                Log::info("Transactional WhatsApp delivered via platform fallback for restaurant {$restaurant->id}");
                return [
                    'success' => true,
                    'channel' => 'platform',
                    'message_id' => $platformRes['message_id'] ?? null,
                    'error_code' => null,
                    'message' => null,
                ];
            }

            if (($platformRes['error_code'] ?? null) === 'not_on_whatsapp') {
                return [
                    'success' => false,
                    'channel' => null,
                    'error_code' => 'not_on_whatsapp',
                    'message' => $platformRes['message'] ?? 'الرقم المدخل غير مسجل في تطبيق واتساب.',
                ];
            }
        }

        Log::warning("Transactional WhatsApp failed on both restaurant ({$restaurant->id}) and platform channels", [
            'restaurant_status' => $restaurant->whatsapp_status,
            'restaurant_error' => $restaurantRes['error_code'] ?? null,
            'platform_status' => $platformStatus,
        ]);

        return [
            'success' => false,
            'channel' => null,
            'error_code' => 'whatsapp_disconnected',
            'message' => 'جلسات الواتساب غير متصلة حالياً لإرسال رمز التحقق.',
        ];
    }

    private function defaultDriver(): WhatsAppGatewayInterface
    {
        /** @var WhatsAppGatewayInterface $driver */
        $driver = $this->manager->driver();

        return $driver;
    }

    private function getCachedRecipientValidity(Restaurant $restaurant, string $digits, string $rawPhone): ?bool
    {
        $cacheKey = $this->recipientCacheKey($restaurant->id, $digits);
        if (Cache::has($cacheKey)) {
            return (bool) Cache::get($cacheKey);
        }

        $localPhone = PhoneNormalizer::toStorageFormat($rawPhone);
        $customer = RestaurantCustomer::withoutGlobalScopes()
            ->where('restaurant_id', $restaurant->id)
            ->where(function ($q) use ($digits, $rawPhone, $localPhone) {
                $q->where('phone', $digits)->orWhere('phone', $rawPhone);
                if ($localPhone !== '') {
                    $q->orWhere('phone', $localPhone);
                }
            })
            ->whereNotNull('is_valid_whatsapp')
            ->first(['is_valid_whatsapp', 'whatsapp_checked_at']);

        if ($customer && $customer->whatsapp_checked_at && $customer->whatsapp_checked_at->gt(now()->subHours((int) config('whatsapp.governance.number_validation_cache_hours', 168)))) {
            $valid = (bool) $customer->is_valid_whatsapp;
            Cache::put($cacheKey, $valid, now()->addHours((int) config('whatsapp.governance.number_validation_cache_hours', 168)));

            return $valid;
        }

        return null;
    }

    private function cacheRecipientValidity(Restaurant $restaurant, string $digits, string $rawPhone, bool $isValid): void
    {
        $ttlHours = max(1, (int) config('whatsapp.governance.number_validation_cache_hours', 168));
        Cache::put($this->recipientCacheKey($restaurant->id, $digits), $isValid, now()->addHours($ttlHours));

        $localPhone = PhoneNormalizer::toStorageFormat($rawPhone);
        RestaurantCustomer::withoutGlobalScopes()
            ->where('restaurant_id', $restaurant->id)
            ->where(function ($q) use ($digits, $rawPhone, $localPhone) {
                $q->where('phone', $digits)->orWhere('phone', $rawPhone);
                if ($localPhone !== '') {
                    $q->orWhere('phone', $localPhone);
                }
            })
            ->update([
                'is_valid_whatsapp' => $isValid,
                'whatsapp_checked_at' => now(),
            ]);
    }

    private function recipientCacheKey(int $restaurantId, string $digits): string
    {
        return "wa_number_valid:{$restaurantId}:{$digits}";
    }

    /**
     * Synchronize local restaurant record with gateway session state.
     *
     * @param  array<string, mixed>  $data
     */
    private function syncLocalState(Restaurant $restaurant, array $data): void
    {
        $status = $data['status'] ?? null;
        if (! $status) {
            return;
        }

        $updates = [];
        if ($status === 'connected') {
            Cache::forget("restaurant_whatsapp_otp_alert_{$restaurant->id}");
            if ($restaurant->whatsapp_status !== 'connected') {
                $updates['whatsapp_status'] = 'connected';
                $updates['whatsapp_phone'] = $data['phone'] ?? $restaurant->whatsapp_phone;
                $updates['whatsapp_connected_at'] = now();
            }
        } elseif ($status === 'disconnected') {
            if ($restaurant->whatsapp_status !== 'disconnected') {
                $updates['whatsapp_status'] = 'disconnected';
                $updates['whatsapp_phone'] = null;
                $updates['whatsapp_connected_at'] = null;
            }
        } else {
            if ($restaurant->whatsapp_status !== $status) {
                $updates['whatsapp_status'] = $status;
            }
        }

        if (! empty($updates)) {
            $restaurant->update($updates);
        }
    }
}
