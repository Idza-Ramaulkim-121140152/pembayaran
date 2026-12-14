<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Services\GenieAcsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CustomerPublicPortalWifiTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_portal_shows_wifi_password_and_allows_self_service_update(): void
    {
        config(['services.genieacs.api_url' => 'http://genie.test']);

        $customer = Customer::create([
            'name' => 'Eka Nurhayani',
            'phone' => '081234567890',
            'pppoe_username' => 'KALTAM-eka01',
            'is_active' => true,
        ]);

        $token = app(GenieAcsService::class)->generateCustomerPortalToken($customer);

        $device = [
            '_id' => 'device-eka-1',
            '_lastInform' => now()->toIso8601String(),
            'DeviceID' => [
                'ProductClass' => ['_value' => 'F609'],
                'SerialNumber' => ['_value' => '12345AC46D1AFBEF9'],
            ],
            'VirtualParameters' => [
                'pppoeUsername' => ['_value' => 'KALTAM-eka01'],
            ],
            'InternetGatewayDevice' => [
                'LANDevice' => [
                    '1' => [
                        'WLANConfiguration' => [
                            '1' => [
                                'Enable' => ['_value' => true, '_writable' => true],
                                'SSID' => ['_value' => 'Rahma', '_writable' => true],
                                'BeaconType' => ['_value' => '11i', '_writable' => true],
                                'IEEE11iAuthenticationMode' => ['_value' => 'PSKAuthentication', '_writable' => true],
                                'IEEE11iEncryptionModes' => ['_value' => 'AESEncryption', '_writable' => true],
                                'KeyPassphrase' => ['_value' => '02112019', '_writable' => true],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        Http::fake([
            'http://genie.test/devices/*/tasks*' => Http::response(['status' => 'ok'], 200),
            'http://genie.test/devices*' => Http::response([$device], 200),
        ]);

        // 1. Portal show returns readable WiFi password
        $this->getJson("/api/public/portal/{$token}")
            ->assertOk()
            ->assertJsonPath('wifi.ssid', 'Rahma')
            ->assertJsonPath('wifi.password', '02112019');

        // 2. Self-service update WiFi password & SSID succeeds
        $this->postJson("/api/public/portal/{$token}/wifi", [
            'ssid' => 'Rahma Baru',
            'password' => 'SandiBaru88',
        ])
            ->assertOk()
            ->assertJsonPath('data.ssid', 'Rahma Baru')
            ->assertJsonPath('data.password', 'SandiBaru88');

        // 3. Cached password reflects new password immediately
        $this->getJson("/api/public/portal/{$token}")
            ->assertOk()
            ->assertJsonPath('wifi.password', 'SandiBaru88');
    }
}
