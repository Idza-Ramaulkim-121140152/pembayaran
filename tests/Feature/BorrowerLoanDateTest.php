<?php

namespace Tests\Feature;

use App\Models\Borrower;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BorrowerLoanDateTest extends TestCase
{
    use RefreshDatabase;

    public function test_manual_loan_date_does_not_shift_back_one_day(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_SUPERADMIN]);
        $borrower = Borrower::create([
            'name' => 'Amat',
            'is_active' => true,
        ]);

        $createRes = $this->actingAs($admin)->postJson('/api/borrower-loans', [
            'borrower_id' => $borrower->id,
            'amount' => 500000,
            'occurred_at' => '2026-12-16',
            'notes' => 'Pinjaman tanggal 16',
        ]);

        $createRes->assertStatus(201);
        $this->assertStringStartsWith('2026-12-16', (string) $createRes->json('data.occurred_at'));

        $listRes = $this->actingAs($admin)->getJson('/api/borrower-loans');
        $listRes->assertOk();

        $eventDate = (string) ($listRes->json('history.0.event_date') ?? '');
        $this->assertStringStartsWith('2026-12-16', $eventDate);
    }
}
