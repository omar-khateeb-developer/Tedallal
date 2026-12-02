<?php

declare(strict_types=1);

namespace App\Contracts;

interface WhatsAppGatewayInterface
{
    /**
     * Send a WhatsApp message to a normalized international phone number.
     *
     * @param  array<string, mixed>  $options
     * @return array{success: bool, message_id?: ?string, error_code?: ?string, message?: string}
     */
    public function sendMessage(string $sessionId, string $phone, string $message, array $options = []): array;

    /**
     * Trigger human typing / presence indicator for the target recipient.
     */
    public function sendPresence(string $sessionId, string $phone, string $presence = 'composing', ?int $durationMs = null): bool;

    /**
     * Verify whether a recipient phone number is registered on WhatsApp.
     *
     * @return array{exists: bool, jid?: ?string, uncertain?: bool}
     */
    public function checkNumberExists(string $sessionId, string $phone): array;

    /**
     * Retrieve current live session status and metadata.
     *
     * @return array{status: string, qr_code: ?string, phone: ?string, connected_at: ?string, gateway_reachable: bool, telemetry?: array<string, mixed>}
     */
    public function getSessionStatus(string $sessionId): array;

    /**
     * Retrieve a fresh or pending QR data URL for pairing, if applicable for the driver.
     */
    public function getQrCode(string $sessionId): ?string;

    /**
     * Check whether the underlying gateway transport is reachable.
     */
    public function isAvailable(): bool;

    /**
     * Start / initialize a gateway session (e.g. generate pairing QR).
     *
     * @return array{success: bool, status?: string, qr_code?: ?string, phone?: ?string, connected_at?: ?string, message?: string}
     */
    public function startSession(string $sessionId): array;

    /**
     * Terminate and unlink the gateway session.
     *
     * @return array{success: bool}
     */
    public function logoutSession(string $sessionId): array;

    /**
     * Dispatch a live probe and optional synchronized keep-alive heartbeat.
     *
     * @return array{success: bool, status?: string, sync_message_sent?: bool, heartbeat_at?: ?string, error?: string}
     */
    public function sendHeartbeat(string $sessionId, bool $sendSyncMessage = true): array;
}
