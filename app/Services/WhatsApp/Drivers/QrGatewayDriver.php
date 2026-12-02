<?php

declare(strict_types=1);

namespace App\Services\WhatsApp\Drivers;

use App\Contracts\WhatsAppGatewayInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class QrGatewayDriver implements WhatsAppGatewayInterface
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $secret,
        private readonly int $timeout = 15,
    ) {}

    public function isAvailable(): bool
    {
        try {
            $response = Http::timeout(3)->get("{$this->baseUrl}/health");
            return $response->successful() && ($response->json('status') === 'UP');
        } catch (\Throwable $e) {
            Log::debug('WhatsApp QR gateway health check failed: ' . $e->getMessage());
            return false;
        }
    }

    public function getSessionStatus(string $sessionId): array
    {
        try {
            $response = Http::connectTimeout(2)->timeout(min($this->timeout, 5))
                ->withHeaders(['X-Gateway-Secret' => $this->secret])
                ->get("{$this->baseUrl}/api/session/{$sessionId}/status");

            if ($response->successful()) {
                $data = (array) $response->json();

                return [
                    'status' => (string) ($data['status'] ?? 'disconnected'),
                    'qr_code' => $data['qr_code'] ?? null,
                    'phone' => $data['phone'] ?? null,
                    'connected_at' => $data['connected_at'] ?? null,
                    'gateway_reachable' => true,
                    'telemetry' => is_array($data['telemetry'] ?? null) ? $data['telemetry'] : [],
                ];
            }
        } catch (\Throwable $e) {
            Log::warning("Failed to fetch WhatsApp QR status for session {$sessionId}: {$e->getMessage()}");
        }

        return [
            'status' => 'disconnected',
            'qr_code' => null,
            'phone' => null,
            'connected_at' => null,
            'gateway_reachable' => false,
        ];
    }

    public function getQrCode(string $sessionId): ?string
    {
        $status = $this->getSessionStatus($sessionId);
        if (! empty($status['qr_code'])) {
            return (string) $status['qr_code'];
        }

        $started = $this->startSession($sessionId);
        return ! empty($started['qr_code']) ? (string) $started['qr_code'] : null;
    }

    public function startSession(string $sessionId): array
    {
        try {
            $response = Http::timeout($this->timeout)
                ->withHeaders(['X-Gateway-Secret' => $this->secret])
                ->post("{$this->baseUrl}/api/session/{$sessionId}/start");

            if ($response->successful()) {
                $data = (array) $response->json();

                return [
                    'success' => true,
                    'status' => (string) ($data['status'] ?? 'scan_qr'),
                    'qr_code' => $data['qr_code'] ?? null,
                    'phone' => $data['phone'] ?? null,
                    'connected_at' => $data['connected_at'] ?? null,
                ];
            }

            return [
                'success' => false,
                'message' => (string) ($response->json('message') ?? 'تعذر بدء جلسة الواتساب'),
            ];
        } catch (\Throwable $e) {
            Log::error("Failed to start WhatsApp QR session {$sessionId}: {$e->getMessage()}");

            return [
                'success' => false,
                'message' => 'بوابة الواتساب غير متاحة حالياً على السيرفر.',
            ];
        }
    }

    public function logoutSession(string $sessionId): array
    {
        try {
            Http::timeout($this->timeout)
                ->withHeaders(['X-Gateway-Secret' => $this->secret])
                ->post("{$this->baseUrl}/api/session/{$sessionId}/logout");
        } catch (\Throwable $e) {
            Log::warning("Error sending logout request to QR gateway for session {$sessionId}: {$e->getMessage()}");
        }

        return ['success' => true];
    }

    public function sendPresence(string $sessionId, string $phone, string $presence = 'composing', ?int $durationMs = null): bool
    {
        try {
            $response = Http::connectTimeout(2)->timeout(min($this->timeout, 8))
                ->withHeaders(['X-Gateway-Secret' => $this->secret])
                ->post("{$this->baseUrl}/api/session/{$sessionId}/presence", [
                    'phone' => $phone,
                    'presence' => $presence,
                    'duration_ms' => $durationMs ?? 0,
                ]);

            return $response->successful() && ! empty($response->json('success'));
        } catch (\Throwable $e) {
            Log::debug("WhatsApp presence simulation warning for session {$sessionId}: {$e->getMessage()}");
            return false;
        }
    }

    public function checkNumberExists(string $sessionId, string $phone): array
    {
        try {
            $response = Http::connectTimeout(2)->timeout(min($this->timeout, 7))
                ->withHeaders(['X-Gateway-Secret' => $this->secret])
                ->post("{$this->baseUrl}/api/session/{$sessionId}/check-number", [
                    'phone' => $phone,
                ]);

            if ($response->successful()) {
                return [
                    'exists' => (bool) $response->json('exists', false),
                    'jid' => $response->json('jid'),
                    'uncertain' => false,
                ];
            }
        } catch (\Throwable $e) {
            Log::debug("WhatsApp number check skipped for session {$sessionId}: {$e->getMessage()}");
        }

        return [
            'exists' => true,
            'jid' => null,
            'uncertain' => true,
        ];
    }

    public function sendMessage(string $sessionId, string $phone, string $message, array $options = []): array
    {
        $payload = [
            'phone' => $phone,
            'text' => $message,
            'simulate_typing' => (bool) ($options['simulate_typing'] ?? true),
        ];

        if ($sessionId === 'platform') {
            $payload['session_id'] = 'platform';
        } elseif (ctype_digit($sessionId)) {
            $payload['restaurant_id'] = (int) $sessionId;
        } else {
            $payload['session_id'] = $sessionId;
        }

        try {
            $response = Http::connectTimeout(3)->timeout($this->timeout)
                ->withHeaders(['X-Gateway-Secret' => $this->secret])
                ->post("{$this->baseUrl}/api/messages/send", $payload);

            if ($response->successful()) {
                return [
                    'success' => true,
                    'message_id' => $response->json('message_id'),
                ];
            }

            $errorCode = $response->json('error_code');
            $errMsg = (string) ($response->json('message') ?? 'تعذر إرسال الرسالة عبر الواتساب');

            if ($response->status() === 400 || $errorCode === 'session_not_connected') {
                $errorCode = 'session_not_connected';
            }

            return [
                'success' => false,
                'error_code' => $errorCode ?: 'send_failed',
                'message' => $errMsg,
            ];
        } catch (\Throwable $e) {
            Log::error("Exception in WhatsApp QR send for session {$sessionId}: {$e->getMessage()}");

            return [
                'success' => false,
                'error_code' => 'gateway_unreachable',
                'message' => $sessionId === 'platform'
                    ? 'خطأ في الاتصال ببوابة الواتساب للمنصة.'
                    : 'خطأ في الاتصال ببوابة الواتساب.',
            ];
        }
    }

    public function sendHeartbeat(string $sessionId, bool $sendSyncMessage = true): array
    {
        try {
            $response = Http::connectTimeout(3)->timeout($this->timeout)
                ->withHeaders(['X-Gateway-Secret' => $this->secret])
                ->post("{$this->baseUrl}/api/session/{$sessionId}/heartbeat", [
                    'send_sync_message' => $sendSyncMessage,
                ]);

            $data = is_array($response->json()) ? $response->json() : [];

            if ($response->successful() && ! empty($data['success'])) {
                return [
                    'success' => true,
                    'status' => (string) ($data['status'] ?? 'connected'),
                    'sync_message_sent' => (bool) ($data['sync_message_sent'] ?? false),
                    'heartbeat_at' => (string) ($data['heartbeat_at'] ?? now()->toIso8601String()),
                ];
            }

            return [
                'success' => false,
                'status' => (string) ($data['status'] ?? 'disconnected'),
                'error' => (string) ($data['message'] ?? $data['error'] ?? "HTTP {$response->status()}"),
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'status' => 'unreachable',
                'error' => $e->getMessage(),
            ];
        }
    }
}
