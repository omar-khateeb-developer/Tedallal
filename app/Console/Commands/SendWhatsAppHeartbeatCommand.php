<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Services\WhatsAppGatewayService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class SendWhatsAppHeartbeatCommand extends Command
{
    protected $signature = 'tedallal:whatsapp-heartbeat
        {--sync : Force dispatching a synchronized self-chat WhatsApp keep-alive message}
        {--force : Run sync even if automatic platform heartbeats are disabled in settings}';

    protected $description = 'Verify Platform WhatsApp session liveness and dispatch anti-ban synchronized keep-alive heartbeats';

    public function handle(WhatsAppGatewayService $gatewayService): int
    {
        $prevStatus = (string) Setting::get('platform_whatsapp_status', 'disconnected');
        $live = $gatewayService->getPlatformSessionStatus();

        if (empty($live['gateway_reachable'])) {
            Log::warning('Platform WhatsApp heartbeat check: gateway unreachable');
            $diag = (array) Cache::get('platform_wa_diagnostics', []);
            Cache::put('platform_wa_diagnostics', array_merge($diag, [
                'last_error' => 'بوابة الواتساب غير متاحة أثناء فحص النبضة التلقائي.',
            ]), now()->addDays(7));
            $this->warn('WhatsApp gateway unreachable.');
            return self::SUCCESS;
        }

        $status = (string) ($live['status'] ?? 'disconnected');
        if ($status !== 'connected') {
            if ($prevStatus === 'connected') {
                Log::warning('Platform WhatsApp session dropped from connected state', [
                    'new_status' => $status,
                ]);
                $diag = (array) Cache::get('platform_wa_diagnostics', []);
                Cache::put('platform_wa_diagnostics', array_merge($diag, [
                    'last_error' => "انقطع اتصال واتساب المنصة ({$status}) — يرجى التحقق أو إعادة مسح QR.",
                ]), now()->addDays(7));
            }
            $this->info("Platform WhatsApp status is '{$status}'; skipping sync heartbeat.");
            return self::SUCCESS;
        }

        $settingEnabled = Setting::get('platform_whatsapp_heartbeat_enabled', config('whatsapp.heartbeat.enabled', true) ? '1' : '0') === '1';
        $forceSync = (bool) $this->option('sync') || (bool) $this->option('force');

        $shouldSendSyncMessage = (bool) $this->option('sync');
        if (! $shouldSendSyncMessage && ($settingEnabled || $this->option('force'))) {
            $intervalHours = max(1, (int) config('whatsapp.heartbeat.interval_hours', 12));
            $lastSyncRaw = Setting::get('platform_whatsapp_last_sync_at');

            if (empty($lastSyncRaw)) {
                $shouldSendSyncMessage = true;
            } else {
                try {
                    $shouldSendSyncMessage = Carbon::parse((string) $lastSyncRaw)->lte(now()->subHours($intervalHours));
                } catch (\Throwable) {
                    $shouldSendSyncMessage = true;
                }
            }
        }

        if (! $settingEnabled && ! $forceSync) {
            $result = $gatewayService->sendPlatformHeartbeat(false);
            $this->info('Presence probe dispatched (auto sync messages paused in settings): ' . ($result['success'] ? 'OK' : ($result['error'] ?? 'failed')));
            return self::SUCCESS;
        }

        $result = $gatewayService->sendPlatformHeartbeat($shouldSendSyncMessage);
        if (! empty($result['success'])) {
            $mode = ! empty($result['sync_message_sent']) ? 'sync message + probe' : 'live probe';
            $this->info("Platform WhatsApp heartbeat OK ({$mode}).");
        } else {
            $this->warn('Platform WhatsApp heartbeat warning: ' . ($result['error'] ?? 'unknown error'));
        }

        return self::SUCCESS;
    }
}
