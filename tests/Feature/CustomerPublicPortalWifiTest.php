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

    public function test_public_portal_does_not_show_disruption_when_router_is_not_linked_to_acs(): void
    {
        config(['services.genieacs.api_url' => 'http://genie.test']);

        $customer = Customer::create([
            'name' => 'Marlina',
            'phone' => '081234567891',
            'pppoe_username' => 'KALTAM-marlina',
            'is_active' => true,
        ]);

        $token = app(GenieAcsService::class)->generateCustomerPortalToken($customer);

        Http::fake([
            'http://genie.test/devices*' => Http::response([], 200),
        ]);

        $this->getJson("/api/public/portal/{$token}")
            ->assertOk()
            ->assertJsonPath('wifi.has_router', false)
            ->assertJsonPath('disruption.is_disrupted', false);
    }

    public function test_verification_welcome_message_uses_genieacs_portal_link_instead_of_customer_login(): void
    {
        $customer = Customer::create([
            'name' => 'Desi',
            'phone' => '6285783365752',
            'pppoe_username' => 'KALTAMKBS-desi672',
            'due_date' => '2027-01-10',
            'is_active' => true,
        ]);

        $token = app(GenieAcsService::class)->generateCustomerPortalToken($customer);
        $portalUrl = rtrim((string) config('app.url'), '/') . '/portal-pelanggan/' . $token;

        $msg = app(\App\Services\BillingMessageTemplateService::class)->buildVerificationWelcomeMessage(
            $customer,
            $portalUrl
        );

        $this->assertStringContainsString('/portal-pelanggan/' . $token, $msg);
        $this->assertStringNotContainsString('/customer/login', $msg);
        $this->assertStringNotContainsString('Password awal:', $msg);
    }

    public function test_genieacs_summary_deduplicates_duplicate_customer_pppoe_rows(): void
    {
        config(['services.genieacs.api_url' => 'http://genie.test']);
        \Illuminate\Support\Facades\Cache::flush();

        Customer::create([
            'name' => 'ABDUL ROHMAN',
            'phone' => '6283177140781',
            'pppoe_username' => 'KALTAMKBU-abdul998',
            'is_active' => false,
        ]);
        Customer::create([
            'name' => 'ABDUL ROHMAN',
            'phone' => '6283177140781',
            'pppoe_username' => 'KALTAMKBU-abdul998',
            'is_active' => true,
        ]);

        Http::fake([
            'http://genie.test/devices*' => Http::response([
                [
                    '_id' => 'device-abdul-1',
                    '_lastInform' => now()->subMinutes(2)->toIso8601String(),
                    'DeviceID' => [
                        'SerialNumber' => ['_value' => 'DF77-2601017599'],
                        'ProductClass' => ['_value' => 'ONT Router'],
                    ],
                    'VirtualParameters' => [
                        'pppoeUsername' => ['_value' => 'KALTAMKBU-abdul998'],
                    ],
                ],
            ], 200),
        ]);

        $summary = app(GenieAcsService::class)->getAllDevicesSummary(true);
        $matchingRows = collect($summary['devices'])
            ->filter(fn ($d) => ($d['pppoe_username'] ?? null) === 'KALTAMKBU-abdul998')
            ->values();

        $this->assertCount(1, $matchingRows);
        $this->assertTrue((bool) $matchingRows[0]['customer']['is_active']);
    }
}
