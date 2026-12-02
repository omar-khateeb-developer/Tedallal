<?php

declare(strict_types=1);

namespace App\Services\WhatsApp;

use App\Contracts\WhatsAppGatewayInterface;
use App\Models\Restaurant;
use App\Services\WhatsApp\Drivers\OfficialCloudApiDriver;
use App\Services\WhatsApp\Drivers\QrGatewayDriver;
use Illuminate\Support\Manager;

class WhatsAppManager extends Manager
{
    public function getDefaultDriver(): string
    {
        return (string) $this->config->get('whatsapp.driver', 'qr');
    }

    /**
     * Resolve the active driver strategy configured for a specific tenant restaurant.
     */
    public function forRestaurant(Restaurant $restaurant): WhatsAppGatewayInterface
    {
        $driverName = $restaurant->resolveWhatsappDriver();

        if ($driverName === 'cloud_api') {
            $tenantConfig = is_array($restaurant->whatsapp_cloud_config) ? $restaurant->whatsapp_cloud_config : [];
            if (! empty($tenantConfig['phone_number_id']) || ! empty($tenantConfig['access_token'])) {
                return $this->buildCloudApiDriver($tenantConfig);
            }
        }

        /** @var WhatsAppGatewayInterface $driver */
        $driver = $this->driver($driverName);

        return $driver;
    }

    public function createQrDriver(): WhatsAppGatewayInterface
    {
        $baseUrl = rtrim((string) $this->config->get('whatsapp.drivers.qr.gateway_url', $this->config->get('whatsapp.gateway_url', 'http://127.0.0.1:8082')), '/');
        $secret = (string) $this->config->get('whatsapp.gateway_secret', '');
        $timeout = (int) $this->config->get('whatsapp.drivers.qr.timeout', $this->config->get('whatsapp.timeout', 15));

        return new QrGatewayDriver($baseUrl, $secret, $timeout);
    }

    public function createCloudApiDriver(): WhatsAppGatewayInterface
    {
        return $this->buildCloudApiDriver([]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function buildCloudApiDriver(array $overrides): OfficialCloudApiDriver
    {
        $cfg = (array) $this->config->get('whatsapp.drivers.cloud_api', []);

        return new OfficialCloudApiDriver(
            baseUrl: (string) ($overrides['base_url'] ?? $cfg['base_url'] ?? 'https://graph.facebook.com'),
            version: (string) ($overrides['version'] ?? $cfg['version'] ?? 'v21.0'),
            phoneNumberId: isset($overrides['phone_number_id']) ? (string) $overrides['phone_number_id'] : ($cfg['phone_number_id'] ?? null),
            accessToken: isset($overrides['access_token']) ? (string) $overrides['access_token'] : ($cfg['access_token'] ?? null),
            timeout: (int) ($overrides['timeout'] ?? $cfg['timeout'] ?? 15),
        );
    }
}
