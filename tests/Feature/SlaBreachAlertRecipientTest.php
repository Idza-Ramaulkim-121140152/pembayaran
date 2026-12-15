<?php

namespace Tests\Feature;

use App\Models\Complaint;
use App\Models\Customer;
use App\Models\PayrollMember;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\ComplaintSlaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SlaBreachAlertRecipientTest extends TestCase
{
    use RefreshDatabase;

    public function test_sla_breach_sends_to_configured_settings_recipient_and_not_to_teknisi(): void
    {
        Http::fake([
            '*/send-bulk' => Http::response([
                'success' => true,
                'results' => [
                    ['phone' => '081111111111', 'success' => true],
                ],
            ], 200),
        ]);

        $teknisiPayroll = PayrollMember::create([
            'nama' => 'Teknisi Lapangan',
            'telepon' => '081313038262',
            'gaji_pokok' => 0,
            'is_active' => true,
        ]);

        User::factory()->create([
            'name' => 'Teknisi Lapangan',
            'role' => User::ROLE_TEKNISI,
            'payroll_member_id' => $teknisiPayroll->id,
        ]);

        SiteSetting::set('billing_payment_verification_config', json_encode([
            'notification_recipients' => [
                [
                    'id' => 'rec-1',
                    'name' => 'Admin Pilihan',
                    'phone' => '081111111111',
                    'is_active' => true,
                    'receive_auto_approved' => true,
                    'receive_needs_review' => true,
                ],
            ],
        ]));

        $customer = Customer::create([
            'name' => 'Gunari Toni',
            'phone' => '081299998888',
            'is_active' => true,
        ]);

        Complaint::create([
            'customer_id' => $customer->id,
            'ticket_number' => 'TCK-20261215-000003',
            'subject' => '[Jaga Malam WA] Komplain dari GUNARI TONI',
            'message' => 'Internet mati',
            'category' => 'gangguan',
            'status' => 'pending',
            'priority' => 'high',
            'opened_at' => now()->subHours(5),
            'sla_resolution_due_at' => now()->subMinutes(10),
        ]);

        $summary = app(ComplaintSlaService::class)->watchBreaches();

        $this->assertSame(1, $summary['created']);

        Http::assertSent(function ($request) {
            $recipients = $request->data()['recipients'] ?? [];
            $phones = array_column($recipients, 'phone');

            return in_array('081111111111', $phones, true)
                && !in_array('081313038262', $phones, true);
        });
    }

    public function test_sla_breach_falls_back_to_executive_report_recipients_when_notification_recipients_empty(): void
    {
        Http::fake([
            '*/send-bulk' => Http::response([
                'success' => true,
                'results' => [
                    ['phone' => '082222222222', 'success' => true],
                ],
            ], 200),
        ]);

        $teknisiPayroll = PayrollMember::create([
            'nama' => 'Teknisi 2',
            'telepon' => '081313038262',
            'gaji_pokok' => 0,
            'is_active' => true,
        ]);

        User::factory()->create([
            'name' => 'Teknisi 2',
            'role' => User::ROLE_TEKNISI,
            'payroll_member_id' => $teknisiPayroll->id,
        ]);

        SiteSetting::set('executive_report_recipients', '082222222222');

        $customer = Customer::create([
            'name' => 'Ashari',
            'phone' => '081299997777',
            'is_active' => true,
        ]);

        Complaint::create([
            'customer_id' => $customer->id,
            'ticket_number' => 'TCK-20261215-000005',
            'subject' => '[Jaga Malam WA] Komplain dari Ashari',
            'message' => 'LOS merah',
            'category' => 'gangguan',
            'status' => 'pending',
            'priority' => 'high',
            'opened_at' => now()->subHours(5),
            'sla_resolution_due_at' => now()->subMinutes(10),
        ]);

        $summary = app(ComplaintSlaService::class)->watchBreaches();

        $this->assertSame(1, $summary['created']);

        Http::assertSent(function ($request) {
            $recipients = $request->data()['recipients'] ?? [];
            $phones = array_column($recipients, 'phone');

            return in_array('082222222222', $phones, true)
                && !in_array('081313038262', $phones, true);
        });
    }
}
