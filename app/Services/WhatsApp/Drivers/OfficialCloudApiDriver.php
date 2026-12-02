<?php

declare(strict_types=1);

namespace App\Services\WhatsApp\Drivers;

use App\Contracts\WhatsAppGatewayInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OfficialCloudApiDriver implements WhatsAppGatewayInterface
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $version,
        private readonly ?string $phoneNumberId,
        private readonly ?string $accessToken,
        private readonly int $timeout = 15,
    ) {}

    public function isAvailable(): bool
    {
        return ! empty($this->phoneNumberId) && ! empty($this->accessToken);
    }

    public function getSessionStatus(string $sessionId): array
    {
        $configured = $this->isAvailable();

        return [
            'status' => $configured ? 'connected' : 'disconnected',
            'qr_code' => null,
            'phone' => $this->phoneNumberId,
            'connected_at' => null,
            'gateway_reachable' => $configured,
        ];
    }

    public function getQrCode(string $sessionId): ?string
    {
        // Meta Cloud API does not use QR pairing
        return null;
    }

    public function startSession(string $sessionId): array
    {
        return $this->getSessionStatus($sessionId) + [
            'success' => $this->isAvailable(),
            'message' => $this->isAvailable()
                ? 'تم تفعيل قناة WhatsApp Cloud API الرسمية.'
                : 'بيانات الربط السحابي (Phone Number ID / Access Token) غير مكتملة.',
        ];
    }

    public function logoutSession(string $sessionId): array
    {
        return ['success' => true];
    }

    public function sendPresence(string $sessionId, string $phone, string $presence = 'composing', ?int $durationMs = null): bool
    {
        // Meta Cloud API manages delivery natively without composing presence stanzas
        return true;
    }

    public function checkNumberExists(string $sessionId, string $phone): array
    {
        return [
            'exists' => true,
            'jid' => "{$phone}@s.whatsapp.net",
            'uncertain' => true,
        ];
    }

    public function sendMessage(string $sessionId, string $phone, string $message, array $options = []): array
    {
        if (! $this->isAvailable()) {
            return [
                'success' => false,
                'error_code' => 'session_not_connected',
                'message' => 'إعدادات WhatsApp Cloud API غير مهيأة لهذا الحساب.',
            ];
        }

        $endpoint = rtrim($this->baseUrl, '/') . '/' . trim($this->version, '/') . "/{$this->phoneNumberId}/messages";

        try {
            $response = Http::connectTimeout(3)->timeout($this->timeout)
                ->withToken((string) $this->accessToken)
                ->post($endpoint, [
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    'to' => $phone,
                    'type' => 'text',
                    'text' => [
                        'preview_url' => true,
                        'body' => $message,
                    ],
                ]);

            if ($response->successful()) {
                return [
                    'success' => true,
                    'message_id' => $response->json('messages.0.id'),
                ];
            }

            $errMsg = (string) ($response->json('error.message') ?? 'Cloud API send failed');
            Log::warning("WhatsApp Cloud API send failed for session {$sessionId}: {$errMsg}", [
                'status' => $response->status(),
            ]);

            return [
                'success' => false,
                'error_code' => 'cloud_api_failed',
                'message' => $errMsg,
            ];
        } catch (\Throwable $e) {
            Log::error("Exception in WhatsApp Cloud API send for session {$sessionId}: {$e->getMessage()}");

            return [
                'success' => false,
                'error_code' => 'gateway_unreachable',
                'message' => 'تعذر الاتصال بخدمة Meta WhatsApp Cloud API.',
            ];
        }
    }

    public function sendHeartbeat(string $sessionId, bool $sendSyncMessage = true): array
    {
        return [
            'success' => $this->isAvailable(),
            'status' => $this->isAvailable() ? 'connected' : 'disconnected',
            'sync_message_sent' => false,
            'heartbeat_at' => now()->toIso8601String(),
        ];
    }
}
