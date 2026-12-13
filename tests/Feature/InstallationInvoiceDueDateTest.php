<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Invoice;
use App\Services\CustomerIsolationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InstallationInvoiceDueDateTest extends TestCase
{
    use RefreshDatabase;

    public function test_paying_installation_invoice_does_not_extend_customer_due_date(): void
    {
        $customer = Customer::create([
            'name' => 'Desi Setia Ningsih',
            'phone' => '6285783365752',
            'due_date' => '2027-01-10',
            'is_active' => true,
            'is_service_isolated' => false,
        ]);

        $installationInvoice = Invoice::create([
            'customer_id' => $customer->id,
            'invoice_link' => 'inv_inst_qqlm9emq3w',
            'invoice_date' => '2026-12-11',
            'due_date' => '2026-12-12',
            'amount' => 250000,
            'status' => 'paid',
        ]);

        $this->assertTrue($installationInvoice->isInstallationInvoice());

        $result = app(CustomerIsolationService::class)->unisolateCustomer(
            $customer,
            Carbon::parse('2026-12-11 16:36:00', 'Asia/Jakarta'),
            $installationInvoice
        );

        $customer->refresh();
        $this->assertSame('2027-01-10', $customer->due_date->toDateString());
        $this->assertSame('2027-01-10', Carbon::parse($result['new_due_date'])->toDateString());
    }

    public function test_paying_monthly_invoice_still_extends_customer_due_date_by_30_days(): void
    {
        $customer = Customer::create([
            'name' => 'Budi Bulanan',
            'phone' => '6281234567890',
            'due_date' => '2027-01-10',
            'is_active' => true,
            'is_service_isolated' => false,
        ]);

        $monthlyInvoice = Invoice::create([
            'customer_id' => $customer->id,
            'invoice_link' => 'inv_monthly_abc123',
            'invoice_date' => '2027-01-01',
            'due_date' => '2027-01-10',
            'amount' => 250000,
            'status' => 'paid',
        ]);

        $this->assertFalse($monthlyInvoice->isInstallationInvoice());

        $result = app(CustomerIsolationService::class)->unisolateCustomer(
            $customer,
            Carbon::parse('2027-01-05 10:00:00', 'Asia/Jakarta'),
            $monthlyInvoice
        );

        $customer->refresh();
        $this->assertSame('2027-02-09', $customer->due_date->toDateString());
        $this->assertSame('2027-02-09', Carbon::parse($result['new_due_date'])->toDateString());
    }
}
