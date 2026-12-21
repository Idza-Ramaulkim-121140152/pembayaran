<?php

namespace Tests\Feature;

use App\Models\AiUsageLog;
use App\Models\AreaOutageIncident;
use App\Models\Complaint;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\ExecutiveDailyReportService;
use App\Services\KtpOcrService;
use App\Services\MacAddressScannerService;
use App\Services\OpenRouterService;
use App\Services\WhatsAppNightSupportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OpenRouterAiSuiteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        SiteSetting::set(WhatsAppNightSupportService::SETTING_MODE, 'night_only');
        Cache::flush();
        Http::preventStrayRequests();
    }

    private function configureOpenRouter(string $key = 'sk-or-v1-test-key'): void
    {
        SiteSetting::set('billing_payment_verification_config', json_encode([
            'ai_provider' => 'openrouter',
            'openrouter_api_key' => $key,
            'openrouter_model' => 'google/gemini-2.5-flash',
            'openrouter_chat_model' => 'google/gemini-2.5-flash',
        ]));
    }

    public function test_openrouter_service_logs_usage_and_falls_back_on_error(): void
    {
        $this->configureOpenRouter();

        $attempt = 0;
        Http::fake([
            'https://openrouter.ai/api/v1/chat/completions' => function ($request) use (&$attempt) {
                $attempt++;
                if ($attempt === 1) {
                    return Http::response(['error' => ['message' => 'Rate limited']], 429);
                }

                return Http::response([
                    'choices' => [[
                        'message' => [
                            'content' => json_encode(['ok' => true, 'summary' => 'Fallback berhasil']),
                        ],
                    ]],
                    'usage' => [
                        'prompt_tokens' => 120,
                        'completion_tokens' => 35,
                        'total_tokens' => 155,
                        'cost' => 0.00025,
                    ],
                ], 200);
            },
        ]);

        $service = app(OpenRouterService::class);
        $res = $service->chatJson('Ringkas status', 'test_feature', [
            'models' => ['google/gemini-2.5-flash', 'openai/gpt-4o-mini'],
        ]);

        $this->assertTrue($res['ok']);
        $this->assertSame('openai/gpt-4o-mini', $res['model']);
        $this->assertSame('Fallback berhasil', $res['data']['summary']);

        $this->assertDatabaseCount('ai_usage_logs', 2);
        $this->assertDatabaseHas('ai_usage_logs', [
            'feature' => 'test_feature',
            'model' => 'google/gemini-2.5-flash',
            'status' => 'error',
        ]);
        $this->assertDatabaseHas('ai_usage_logs', [
            'feature' => 'test_feature',
            'model' => 'openai/gpt-4o-mini',
            'status' => 'success',
            'total_tokens' => 155,
        ]);

        $summary = $service->getMonitoringSummary(7);
        $this->assertSame(2, $summary['total_calls']);
        $this->assertSame(1, $summary['success_calls']);
        $this->assertSame(1, $summary['error_calls']);
        $this->assertSame(155, $summary['total_tokens']);
    }

    public function test_mac_scanner_uses_openrouter_vision(): void
    {
        $this->configureOpenRouter();

        Http::fake([
            'https://openrouter.ai/api/v1/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'mac_address' => 'bc-54-51-7a-b2-90',
                            'serial_number' => 'ZTEGC8812345',
                            'device_model' => 'ZTE F609',
                            'raw_text' => 'MAC BC54517AB290 SN ZTEGC8812345',
                            'confidence' => 95,
                        ]),
                    ],
                ]],
                'usage' => ['prompt_tokens' => 200, 'completion_tokens' => 40, 'total_tokens' => 240],
            ], 200),
        ]);

        $file = UploadedFile::fake()->image('modem.jpg', 400, 300);
        $result = app(MacAddressScannerService::class)->analyzePhoto($file);

        $this->assertTrue($result['success']);
        $this->assertSame('BC:54:51:7A:B2:90', $result['mac_address']);
        $this->assertSame('ZTEGC8812345', $result['serial_number']);
        $this->assertSame('ZTE F609', $result['device_model']);
        $this->assertSame('openrouter_vision', $result['source']);
    }

    public function test_ktp_ocr_endpoint_extracts_customer_identity(): void
    {
        $this->configureOpenRouter();

        $admin = User::factory()->create([
            'role' => 'superadmin',
        ]);

        Http::fake([
            'https://openrouter.ai/api/v1/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'nik' => '1801061205950002',
                            'nama' => 'BUDI SANTOSO',
                            'jenis_kelamin' => 'LAKI-LAKI',
                            'alamat' => 'Dusun Sukajaya RT 02 Desa Agom',
                            'confidence' => 96,
                        ]),
                    ],
                ]],
                'usage' => ['prompt_tokens' => 250, 'completion_tokens' => 45, 'total_tokens' => 295],
            ], 200),
        ]);

        $response = $this->actingAs($admin)->postJson('/api/customer-verification/scan-ktp', [
            'photo' => UploadedFile::fake()->image('ktp.jpg', 600, 400),
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('nik', '1801061205950002')
            ->assertJsonPath('nama', 'BUDI SANTOSO')
            ->assertJsonPath('jenis_kelamin', 'male');
    }

    public function test_night_support_informs_isolated_customer_with_invoice_link_without_creating_ticket(): void
    {
        Http::fake([
            '*/send' => Http::response(['success' => true], 200),
        ]);

        $customer = Customer::create([
            'name' => 'Rina Isolir',
            'phone' => '081299990001',
            'area_code' => 'KALTAM',
            'is_active' => true,
            'is_service_isolated' => true,
        ]);

        Invoice::create([
            'customer_id' => $customer->id,
            'amount' => 175000,
            'status' => 'unpaid',
            'invoice_date' => now()->subDays(10)->toDateString(),
            'due_date' => now()->subDays(3)->toDateString(),
            'invoice_link' => 'inv-rina-123',
        ]);

        $nightTime = Carbon::create(2026, 12, 8, 22, 30, 0, 'Asia/Jakarta');
        $result = app(WhatsAppNightSupportService::class)->handleInboundMessage([
            'sender_phone' => '081299990001',
            'message' => 'Malam min, WiFi rumah saya mati tidak bisa internetan',
            'message_id' => 'MSG-ISO-1',
        ], $nightTime);

        $this->assertSame('replied', $result['status']);
        $this->assertSame('isolated', $result['context_reason']);
        $this->assertNull($result['ticket_id']);
        $this->assertDatabaseCount('complaints', 0);

        Http::assertSent(function ($request) {
            $body = $request->data();
            return str_contains($request->url(), '/send')
                && str_contains($body['message'], 'TERISOLIR')
                && str_contains($body['message'], '175.000')
                && str_contains($body['message'], 'inv-rina-123');
        });
    }

    public function test_night_support_informs_active_area_outage_without_creating_duplicate_ticket(): void
    {
        Http::fake([
            '*/send' => Http::response(['success' => true], 200),
        ]);

        Customer::create([
            'name' => 'Dedi Area',
            'phone' => '081299990002',
            'area_code' => 'CINTASARI',
            'is_active' => true,
            'is_service_isolated' => false,
        ]);

        AreaOutageIncident::create([
            'token' => 'outage-cintasari-01',
            'area_code' => 'CINTASARI',
            'total_customers' => 30,
            'active_customers_count' => 5,
            'inactive_customers_count' => 25,
            'status' => 'alerted',
            'incident_type' => 'fiber_cut',
            'incident_notes' => 'Kabel feeder putus, estimasi selesai jam 09:00 WIB',
            'alerted_at' => now()->subMinutes(15),
        ]);

        $nightTime = Carbon::create(2026, 12, 8, 23, 0, 0, 'Asia/Jakarta');
        $result = app(WhatsAppNightSupportService::class)->handleInboundMessage([
            'sender_phone' => '081299990002',
            'message' => 'Min wifi mati total di rumah',
            'message_id' => 'MSG-OUTAGE-1',
        ], $nightTime);

        $this->assertSame('replied', $result['status']);
        $this->assertSame('area_outage', $result['context_reason']);
        $this->assertNull($result['ticket_id']);
        $this->assertDatabaseCount('complaints', 0);

        Http::assertSent(function ($request) {
            $body = $request->data();
            return str_contains($request->url(), '/send')
                && str_contains($body['message'], 'CINTASARI')
                && str_contains($body['message'], 'gangguan jaringan massal');
        });
    }

    public function test_complaint_ai_draft_endpoint_classifies_and_returns_reply(): void
    {
        $this->configureOpenRouter();

        $admin = User::factory()->create(['role' => 'superadmin']);
        $customer = Customer::create([
            'name' => 'Andi Pelanggan',
            'phone' => '081299990003',
            'is_active' => true,
        ]);

        $complaint = Complaint::create([
            'customer_id' => $customer->id,
            'subject' => 'Lampu LOS merah',
            'message' => 'Dari sore lampu LOS modem kedip merah terus',
            'category' => 'gangguan',
            'status' => 'pending',
            'priority' => 'medium',
        ]);

        Http::fake([
            'https://openrouter.ai/api/v1/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'category' => 'gangguan',
                            'topic' => 'LOS_PUTUS',
                            'priority' => 'high',
                            'summary' => 'Indikasi kabel optik putus (LOS merah).',
                            'draft_reply' => 'Halo Kak Andi, laporan lampu LOS merah sudah kami prioritaskan untuk dicek teknisi.',
                        ]),
                    ],
                ]],
                'usage' => ['prompt_tokens' => 110, 'completion_tokens' => 50, 'total_tokens' => 160],
            ], 200),
        ]);

        $response = $this->actingAs($admin)->postJson("/api/complaints/{$complaint->id}/ai-draft");

        $response->assertOk()
            ->assertJsonPath('data.source', 'openrouter')
            ->assertJsonPath('data.topic', 'LOS_PUTUS')
            ->assertJsonPath('data.priority', 'high');
    }

    public function test_executive_daily_report_detects_churn_risk_recurring_outage_and_ai_summary(): void
    {
        $this->configureOpenRouter();

        $riskyCustomer = Customer::create([
            'name' => 'Pelanggan Berisiko',
            'phone' => '081299990004',
            'area_code' => 'LBR',
            'is_active' => true,
            'is_service_isolated' => true,
        ]);

        Invoice::create([
            'customer_id' => $riskyCustomer->id,
            'amount' => 200000,
            'status' => 'unpaid',
            'invoice_date' => now()->subDays(20)->toDateString(),
            'due_date' => now()->subDays(10)->toDateString(),
            'invoice_link' => 'inv-risk-1',
        ]);
        Invoice::create([
            'customer_id' => $riskyCustomer->id,
            'amount' => 200000,
            'status' => 'overdue',
            'invoice_date' => now()->subDays(50)->toDateString(),
            'due_date' => now()->subDays(40)->toDateString(),
            'invoice_link' => 'inv-risk-2',
        ]);

        AreaOutageIncident::create([
            'token' => 'lbr-1',
            'area_code' => 'LBR',
            'status' => 'resolved',
            'alerted_at' => now()->subDays(5),
            'resolved_at' => now()->subDays(5),
        ]);
        AreaOutageIncident::create([
            'token' => 'lbr-2',
            'area_code' => 'LBR',
            'status' => 'resolved',
            'alerted_at' => now()->subDays(1),
            'resolved_at' => now()->subDays(1),
        ]);

        Http::fake([
            'https://openrouter.ai/api/v1/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'summary' => 'Area LBR mengalami gangguan berulang (2x dalam 30 hari) dan terdapat 1 pelanggan berisiko churn yang perlu ditindaklanjuti.',
                        ]),
                    ],
                ]],
                'usage' => ['prompt_tokens' => 180, 'completion_tokens' => 45, 'total_tokens' => 225],
            ], 200),
        ]);

        $reportService = app(ExecutiveDailyReportService::class);
        $data = $reportService->generateReportData(now());
        $message = $reportService->buildMessage($data);

        $this->assertNotEmpty($data['recurring_outage_areas']);
        $this->assertSame('LBR', $data['recurring_outage_areas'][0]['area_code']);
        $this->assertNotEmpty($data['churn_risk_customers']);
        $this->assertSame('Pelanggan Berisiko', $data['churn_risk_customers'][0]['name']);
        $this->assertStringContainsString('ANALISIS & PREDIKSI OPERASIONAL', $message);
        $this->assertStringContainsString('Pelanggan Berisiko', $message);
        $this->assertStringContainsString('Area LBR mengalami gangguan berulang', $message);
    }

    public function test_ai_cs_standby_24h_replies_during_daytime_and_pauses_on_human_handoff(): void
    {
        Http::fake([
            '*/send' => Http::response(['success' => true], 200),
        ]);

        SiteSetting::set('wa_ai_cs_mode', 'standby_24h');
        SiteSetting::set('wa_night_support_enabled', '1');
        config()->set('services.wa_night_support_webhook.secret', 'secret-test');

        $customer = Customer::create([
            'name' => 'Sari Siang',
            'phone' => '081277778888',
            'is_active' => true,
            'is_service_isolated' => false,
        ]);

        // 1. Jam 14:30 WIB -> mode standby_24h tetap membalas
        $daytime = Carbon::create(2026, 12, 10, 14, 30, 0, 'Asia/Jakarta');
        $service = app(WhatsAppNightSupportService::class);
        $replyRes = $service->handleInboundMessage([
            'sender_phone' => '081277778888',
            'message' => 'Siang min, wifi lemot nih',
            'message_id' => 'DAY-1',
        ], $daytime);

        $this->assertSame('replied', $replyRes['status']);
        $this->assertSame('standby_24h', $replyRes['mode']);
        $this->assertTrue($replyRes['send_success']);

        // 2. Admin membalas manual (event human_reply dari WA Gateway)
        $this->postJson('/api/whatsapp/webhooks/night-support', [
            'event' => 'human_reply',
            'sender_phone' => '081277778888',
            'message_id' => 'HUMAN-1',
        ], ['X-Webhook-Secret' => 'secret-test'])->assertOk();

        // 3. Pesan lanjutan dari nomor lain/sama langsung dijeda karena human handoff aktif
        $pausedRes = $service->handleInboundMessage([
            'sender_phone' => '081277778888',
            'message' => 'Sudah saya restart min',
            'message_id' => 'DAY-2',
        ], $daytime->copy()->addMinutes(5));

        $this->assertSame('ignored_human_handoff', $pausedRes['status']);
    }

    public function test_admin_can_configure_and_test_ai_cs_via_api(): void
    {
        Http::fake([
            '*/status' => Http::response(['ready' => true], 200),
            '*/send' => Http::response(['success' => true], 200),
        ]);

        $admin = User::factory()->create(['role' => 'superadmin']);

        $this->actingAs($admin)
            ->putJson('/api/whatsapp/ai-cs/config', [
                'mode' => 'standby_24h',
                'start_hour' => 21,
                'end_hour' => 8,
                'cooldown_minutes' => 15,
                'human_handoff_minutes' => 45,
            ])
            ->assertOk()
            ->assertJsonPath('data.mode', 'standby_24h');

        $this->actingAs($admin)
            ->getJson('/api/whatsapp/ai-cs/config')
            ->assertOk()
            ->assertJsonPath('data.config.mode', 'standby_24h')
            ->assertJsonPath('data.runtime.active_now', true);

        $this->actingAs($admin)
            ->postJson('/api/whatsapp/ai-cs/test', [
                'phone' => '081233334444',
                'message' => 'Halo min mau tanya paket wifi',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'replied')
            ->assertJsonPath('data.send_success', true);
    }
}
