<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Contracts\WhatsAppGatewayInterface;
use App\Http\Controllers\Api\ApiController;
use App\Models\Setting;
use App\Services\WhatsAppGatewayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class PlatformWhatsAppController extends ApiController
{
    public function __construct(
        private readonly WhatsAppGatewayInterface $gatewayDriver,
        private readonly WhatsAppGatewayService $gatewayService,
    ) {}

    /**
     * Get live status and pairing QR code for the Platform Owner's WhatsApp session.
     */
    public function status(): JsonResponse
    {
        $live = $this->gatewayDriver->getSessionStatus('platform');
        $gatewayReachable = (bool) ($live['gateway_reachable'] ?? false);
        $gatewayTelemetry = is_array($live['telemetry'] ?? null) ? $live['telemetry'] : [];

        $phone = Setting::get('platform_whatsapp_phone');
        $connectedAt = Setting::get('platform_whatsapp_connected_at');

        if ($gatewayReachable) {
            $liveStatus = (string) ($live['status'] ?? 'disconnected');
            $qrCode = $live['qr_code'] ?? null;
            if (! empty($live['phone'])) {
                $phone = (string) $live['phone'];
                Setting::set('platform_whatsapp_phone', $phone);
            }
            if (! empty($live['connected_at'])) {
                $connectedAt = (string) $live['connected_at'];
                Setting::set('platform_whatsapp_connected_at', $connectedAt);
            }
            Setting::set('platform_whatsapp_status', $liveStatus);
        } else {
            $liveStatus = (string) Setting::get('platform_whatsapp_status', 'disconnected');
            $qrCode = null;
        }

        $laravelDiagnostics = (array) Cache::get('platform_wa_diagnostics', []);
        $pausedKeys = $this->activePausedKeys();

        return $this->success([
            'status' => $liveStatus,
            'qr_code' => $qrCode,
            'phone' => $phone,
            'connected_at' => $connectedAt,
            'gateway_reachable' => $gatewayReachable,
            'ai_enabled' => Setting::get('platform_whatsapp_ai_enabled', '1') === '1',
            'heartbeat_enabled' => Setting::get('platform_whatsapp_heartbeat_enabled', config('whatsapp.heartbeat.enabled', true) ? '1' : '0') === '1',
            'custom_instructions' => (string) Setting::get('platform_ai_custom_instructions', ''),
            'diagnostics' => [
                'last_inbound_at' => $laravelDiagnostics['last_inbound_at'] ?? ($gatewayTelemetry['lastInboundAt'] ?? null),
                'last_inbound_from' => $laravelDiagnostics['last_inbound_from'] ?? null,
                'last_reply_at' => $laravelDiagnostics['last_reply_at'] ?? ($gatewayTelemetry['lastReplyAt'] ?? null),
                'last_heartbeat_at' => $laravelDiagnostics['last_heartbeat_at'] ?? ($gatewayTelemetry['lastHeartbeatAt'] ?? Setting::get('platform_whatsapp_last_sync_at')),
                'last_outcome' => $laravelDiagnostics['last_outcome'] ?? null,
                'last_error' => $laravelDiagnostics['last_error'] ?? ($gatewayTelemetry['lastWebhookError'] ?? null),
                'gateway_last_webhook_error' => $gatewayTelemetry['lastWebhookError'] ?? null,
                'gateway_last_webhook_status' => $gatewayTelemetry['lastWebhookStatus'] ?? null,
                'paused_chats_count' => count($pausedKeys),
            ],
        ]);
    }

    /**
     * Clear any temporary human-takeover AI pauses so the Platform AI replies to all chats again.
     */
    public function resumeAllPausedChats(): JsonResponse
    {
        $keys = $this->activePausedKeys();
        foreach (array_keys($keys) as $key) {
            Cache::forget($key);
        }
        Cache::forget('platform_wa_paused_keys');

        $currentDiag = (array) Cache::get('platform_wa_diagnostics', []);
        Cache::put('platform_wa_diagnostics', array_merge($currentDiag, [
            'last_outcome' => 'all_chats_resumed',
            'last_error' => null,
        ]), now()->addDays(7));

        return $this->success([
            'resumed_count' => count($keys),
            'message' => 'تمت إعادة تفعيل المجيب الذكي لجميع المحادثات المتوقفة مؤقتاً.',
        ]);
    }

    /**
     * @return array<string, int>
     */
    private function activePausedKeys(): array
    {
        $index = (array) Cache::get('platform_wa_paused_keys', []);
        $nowTs = now()->timestamp;
        $active = [];

        foreach ($index as $key => $expiresAtTs) {
            if ((int) $expiresAtTs > $nowTs && Cache::has((string) $key)) {
                $active[(string) $key] = (int) $expiresAtTs;
            }
        }

        if (count($active) !== count($index)) {
            Cache::put('platform_wa_paused_keys', $active, now()->addHours(24));
        }

        return $active;
    }

    /**
     * Start connection process and generate pairing QR code for the Platform Owner.
     */
    public function connect(): JsonResponse
    {
        $result = $this->gatewayDriver->startSession('platform');

        if (! empty($result['success'])) {
            return $this->success([
                'status' => $result['status'] ?? 'scan_qr',
                'qr_code' => $result['qr_code'] ?? null,
                'phone' => $result['phone'] ?? null,
                'connected_at' => $result['connected_at'] ?? null,
            ]);
        }

        $status = ($result['message'] ?? '') === 'بوابة الواتساب غير متاحة حالياً على السيرفر.' ? 503 : 500;

        return response()->json([
            'success' => false,
            'message' => $result['message'] ?? 'تعذر بدء جلسة واتساب إدارة المنصة.',
        ], $status);
    }

    /**
     * Disconnect Platform Owner WhatsApp session.
     */
    public function disconnect(): JsonResponse
    {
        $this->gatewayDriver->logoutSession('platform');

        Setting::set('platform_whatsapp_status', 'disconnected');
        Setting::set('platform_whatsapp_phone', null);
        Setting::set('platform_whatsapp_connected_at', null);

        return $this->success([
            'status' => 'disconnected',
            'message' => 'تم فصل جلسة واتساب إدارة المنصة بنجاح.',
        ]);
    }

    /**
     * Toggle or update AI Consultant auto-reply setting for the Platform Owner.
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ai_enabled' => ['sometimes', 'boolean'],
            'heartbeat_enabled' => ['sometimes', 'boolean'],
            'custom_instructions' => ['sometimes', 'nullable', 'string', 'max:10000'],
        ]);

        if (array_key_exists('ai_enabled', $validated)) {
            Setting::set('platform_whatsapp_ai_enabled', $validated['ai_enabled'] ? '1' : '0');
        }

        if (array_key_exists('heartbeat_enabled', $validated)) {
            Setting::set('platform_whatsapp_heartbeat_enabled', $validated['heartbeat_enabled'] ? '1' : '0');
        }

        if (array_key_exists('custom_instructions', $validated)) {
            Setting::set('platform_ai_custom_instructions', (string) $validated['custom_instructions']);
        }

        return $this->success([
            'ai_enabled' => Setting::get('platform_whatsapp_ai_enabled', '1') === '1',
            'heartbeat_enabled' => Setting::get('platform_whatsapp_heartbeat_enabled', config('whatsapp.heartbeat.enabled', true) ? '1' : '0') === '1',
            'custom_instructions' => (string) Setting::get('platform_ai_custom_instructions', ''),
            'message' => 'تم حفظ وتحديث إعدادات وتلقين المساعد الذكي بنجاح.',
        ]);
    }

    /**
     * Dispatch an immediate active probe + synchronized self-chat heartbeat for the Platform WhatsApp session.
     */
    public function triggerHeartbeat(): JsonResponse
    {
        $result = $this->gatewayService->sendPlatformHeartbeat(true);

        if (! empty($result['success'])) {
            return $this->success([
                'heartbeat_at' => $result['heartbeat_at'] ?? now()->toIso8601String(),
                'message' => 'تم إرسال نبضة التزامن بنجاح إلى جلسة واتساب المنصة لضمان استمرارية الربط.',
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => $result['error'] ?? 'تعذر إرسال نبضة التزامن؛ تأكد من أن رقم المنصة متصل.',
        ], 422);
    }

    /**
     * Send test message from Platform Owner WhatsApp to verify connection.
     */
    public function sendTest(Request $request): JsonResponse
    {
        $request->validate([
            'phone' => ['required', 'string'],
        ]);

        $phone = trim((string) $request->input('phone'));
        $testMsg = "👑 رسالة تجريبية ناجحة من منصة «تدلّل»!\n\n"
            . "تم ربط رقم واتساب إدارة المنصة بنجاح. المساعد التنفيذي الذكي جاهز الآن لاستقبال أصحاب المطاعم والرد على استفساراتهم باحترافية ✨";

        $result = $this->gatewayService->sendPlatformMessage($phone, $testMsg, true);

        if (! empty($result['success'])) {
            return $this->success([
                'message' => 'تم إرسال الرسالة التجريبية بنجاح من رقم إدارة المنصة.',
                'message_id' => $result['message_id'] ?? null,
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => $result['message'] ?? 'تعذر إرسال الرسالة التجريبية.',
        ], 422);
    }
}
