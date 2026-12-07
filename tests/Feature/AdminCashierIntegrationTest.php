<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\Patient;
use App\Models\Sale;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminCashierIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_front_office_can_access_all_cashier_and_finance_routes(): void
    {
        $admin = $this->userWithRole('front_office');
        $this->actingAs($admin);

        $this->get('/bills')->assertOk();
        $this->get('/sales/create')->assertOk();
        $this->get('/payment-history')->assertOk();
        $this->get('/finance/records')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Finance/Records')
                ->where('canManagePayroll', false)
                ->where('payrolls', null)
                ->where('payrollSummary', null)
                ->where('therapists', [])
            );
    }

    public function test_owner_can_access_finance_records_with_payroll_management(): void
    {
        $owner = $this->userWithRole('owner');
        $this->actingAs($owner);

        $this->get('/finance/records')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Finance/Records')
                ->where('canManagePayroll', true)
            );
    }

    public function test_admin_front_office_sees_finance_metrics_on_dashboard(): void
    {
        $admin = $this->userWithRole('front_office');
        $this->actingAs($admin);

        $this->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('canSeeFinance', true)
                ->has('stats.todayRevenue'));
    }

    public function test_admin_front_office_can_record_a_clinic_expense(): void
    {
        Storage::fake('local');
        $admin = $this->userWithRole('front_office');
        $this->actingAs($admin);

        $response = $this->post('/finance/expenses', [
            'name' => 'Beli Alat Tulis Kantor',
            'amount' => 150000,
            'expense_date' => now()->toDateString(),
            'proof' => UploadedFile::fake()->image('nota.jpg'),
        ]);

        $response->assertRedirect('/finance/records');
        $this->assertDatabaseHas('clinic_expenses', [
            'name' => 'Beli Alat Tulis Kantor',
            'amount' => 150000,
            'created_by' => $admin->id,
        ]);
    }

    public function test_admin_front_office_can_create_a_sale_via_pos(): void
    {
        $admin = $this->userWithRole('front_office');
        $this->actingAs($admin);

        $patient = Patient::create([
            'patient_code' => 'KL-2026-999',
            'name' => 'Pasien Tes Kasir',
            'is_active' => true,
        ]);

        $productId = DB::table('products')->insertGetId([
            'sku' => 'PRD-001',
            'name' => 'Buku Panduan Terapi',
            'price' => 50000,
            'stock_quantity' => 10,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->post('/sales', [
            'patient_id' => $patient->id,
            'items' => [
                [
                    'line_type' => 'product',
                    'item_id' => $productId,
                    'quantity' => 1,
                ],
            ],
            'discount_type' => 'fixed',
            'discount_value' => 0,
            'payment_method' => 'cash',
        ]);

        $response->assertRedirect('/sales/1/receipt');
        $this->assertDatabaseHas('sales', [
            'patient_id' => $patient->id,
            'status' => 'paid',
            'cashier_id' => $admin->id,
            'grand_total' => 50000,
        ]);
        $this->assertDatabaseHas('payments', [
            'method' => 'cash',
            'amount' => 50000,
            'received_by' => $admin->id,
        ]);
    }

    public function test_cashier_can_checkout_assessment_and_evaluation_services_as_retail_sessions(): void
    {
        $this->seed(DatabaseSeeder::class);

        $cashier = $this->userWithRole('finance');
        $this->actingAs($cashier);

        $patient = Patient::create([
            'patient_code' => 'KL-2026-998',
            'name' => 'Pasien Assessment Kasir',
            'is_active' => true,
        ]);

        $assessmentService = DB::table('service_catalog')
            ->where('code', 'ASSESSMENT-AWAL')
            ->firstOrFail();
        $evaluationService = DB::table('service_catalog')
            ->where('code', 'EVALUASI-24-SESI')
            ->firstOrFail();

        $this->get('/sales/create')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Sales/Create')
                ->where('services', fn ($services): bool => collect($services)->contains(
                    fn ($service): bool => $service['code'] === 'ASSESSMENT-AWAL' && (int) $service['price'] === 300000
                ) && collect($services)->contains(
                    fn ($service): bool => $service['code'] === 'EVALUASI-24-SESI' && (int) $service['price'] === 250000
                )));

        $response = $this->post('/sales', [
            'patient_id' => $patient->id,
            'items' => [
                [
                    'line_type' => 'session',
                    'item_id' => $assessmentService->id,
                    'quantity' => 1,
                ],
                [
                    'line_type' => 'session',
                    'item_id' => $evaluationService->id,
                    'quantity' => 1,
                ],
            ],
            'discount_type' => 'fixed',
            'discount_value' => 0,
            'payment_method' => 'cash',
        ]);

        $sale = Sale::query()->where('patient_id', $patient->id)->latest('id')->firstOrFail();

        $response->assertRedirect("/sales/{$sale->id}/receipt");
        $this->assertDatabaseHas('sales', [
            'id' => $sale->id,
            'patient_id' => $patient->id,
            'status' => 'paid',
            'subtotal' => 550000,
            'grand_total' => 550000,
        ]);
        $this->assertDatabaseHas('sale_lines', [
            'sale_id' => $sale->id,
            'line_type' => 'session',
            'service_catalog_id' => $assessmentService->id,
            'description' => 'Assessment & Konsultasi',
            'unit_price' => 300000,
            'line_total' => 300000,
        ]);
        $this->assertDatabaseHas('sale_lines', [
            'sale_id' => $sale->id,
            'line_type' => 'session',
            'service_catalog_id' => $evaluationService->id,
            'description' => 'Evaluasi',
            'unit_price' => 250000,
            'line_total' => 250000,
        ]);
    }

    public function test_cashier_payment_proof_photo_is_saved_and_can_be_viewed_again(): void
    {
        Storage::fake('local');
        $cashier = $this->userWithRole('finance');
        $this->actingAs($cashier);

        $patient = Patient::create([
            'patient_code' => 'KL-2026-997',
            'name' => 'Pasien Bukti Foto',
            'is_active' => true,
        ]);

        $productId = DB::table('products')->insertGetId([
            'sku' => 'PRD-PROOF-01',
            'name' => 'Kartu Terapi',
            'price' => 75000,
            'stock_quantity' => 5,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->post('/sales', [
            'patient_id' => $patient->id,
            'items' => [
                [
                    'line_type' => 'product',
                    'item_id' => $productId,
                    'quantity' => 1,
                ],
            ],
            'discount_type' => 'fixed',
            'discount_value' => 0,
            'payment_method' => 'qris',
            'payment_proof' => UploadedFile::fake()->image('bukti-bayar.jpg'),
        ]);

        $sale = Sale::query()->where('patient_id', $patient->id)->with('payment')->firstOrFail();
        $response->assertRedirect("/sales/{$sale->id}/receipt");

        $this->assertNotNull($sale->payment);
        $this->assertTrue($sale->payment->has_proof);
        $this->assertSame("/payments/{$sale->payment->id}/proof", $sale->payment->proof_url);
        Storage::disk('local')->assertExists($sale->payment->getRawOriginal('proof_path'));

        $this->get($sale->payment->proof_url)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');
    }

    public function test_paying_assessment_together_with_other_items_at_cashier_settles_pending_assessment_bill(): void
    {
        $this->seed(DatabaseSeeder::class);

        $cashier = $this->userWithRole('finance');
        $this->actingAs($cashier);

        $patient = Patient::create([
            'patient_code' => 'KL-2026-996',
            'name' => 'Pasien Tagihan Assessment Gabung',
            'is_active' => true,
        ]);

        $assessmentService = DB::table('service_catalog')
            ->where('code', 'ASSESSMENT-AWAL')
            ->firstOrFail();

        $pendingSale = Sale::create([
            'invoice_number' => 'INV-PENDING-ASSESS-01',
            'patient_id' => $patient->id,
            'status' => 'pending',
            'subtotal' => 300000,
            'discount_total' => 0,
            'grand_total' => 300000,
            'paid_at' => null,
        ]);
        $pendingSale->lines()->create([
            'line_type' => 'assessment',
            'service_catalog_id' => $assessmentService->id,
            'description' => $assessmentService->name,
            'quantity' => 1,
            'unit_price' => 300000,
            'line_total' => 300000,
        ]);

        $assessment = Assessment::create([
            'patient_id' => $patient->id,
            'sale_id' => $pendingSale->id,
            'scheduled_at' => now()->addDay(),
            'status' => 'awaiting_payment',
        ]);

        $productId = DB::table('products')->insertGetId([
            'sku' => 'PRD-GABUNG-01',
            'name' => 'Buku Latihan Wicara',
            'price' => 50000,
            'stock_quantity' => 10,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->post('/sales', [
            'patient_id' => $patient->id,
            'items' => [
                [
                    'line_type' => 'session',
                    'item_id' => $assessmentService->id,
                    'quantity' => 1,
                ],
                [
                    'line_type' => 'product',
                    'item_id' => $productId,
                    'quantity' => 1,
                ],
            ],
            'discount_type' => 'fixed',
            'discount_value' => 0,
            'payment_method' => 'cash',
        ]);

        $response->assertRedirect("/sales/{$pendingSale->id}/receipt");

        // Tagihan pending tadi sekarang harus sudah berstatus paid (tidak lagi muncul di daftar Tagihan belum dibayar)
        $this->assertDatabaseHas('sales', [
            'id' => $pendingSale->id,
            'patient_id' => $patient->id,
            'status' => 'paid',
            'subtotal' => 350000,
            'grand_total' => 350000,
        ]);
        $this->assertDatabaseMissing('sales', [
            'patient_id' => $patient->id,
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('assessments', [
            'id' => $assessment->id,
            'status' => 'paid',
        ]);
    }

    public function test_bills_page_automatically_clears_legacy_pending_assessment_when_patient_already_paid_assessment_at_pos(): void
    {
        $this->seed(DatabaseSeeder::class);

        $cashier = $this->userWithRole('finance');
        $this->actingAs($cashier);

        $patient = Patient::create([
            'patient_code' => 'KL-2026-995',
            'name' => 'Pasien Tagihan Lama',
            'is_active' => true,
        ]);

        $assessmentService = DB::table('service_catalog')
            ->where('code', 'ASSESSMENT-AWAL')
            ->firstOrFail();

        $pendingSale = Sale::create([
            'invoice_number' => 'INV-OLD-PENDING-01',
            'patient_id' => $patient->id,
            'status' => 'pending',
            'subtotal' => 300000,
            'discount_total' => 0,
            'grand_total' => 300000,
            'paid_at' => null,
        ]);
        $pendingSale->lines()->create([
            'line_type' => 'assessment',
            'service_catalog_id' => $assessmentService->id,
            'description' => $assessmentService->name,
            'quantity' => 1,
            'unit_price' => 300000,
            'line_total' => 300000,
        ]);

        $assessment = Assessment::create([
            'patient_id' => $patient->id,
            'sale_id' => $pendingSale->id,
            'scheduled_at' => now()->addDay(),
            'status' => 'scheduled',
        ]);

        // Simulasikan transaksi kasir yang sudah telanjur terbuat terpisah sebelum kode baru dipasang
        $paidSale = Sale::create([
            'invoice_number' => 'INV-POS-PAID-01',
            'patient_id' => $patient->id,
            'cashier_id' => $cashier->id,
            'status' => 'paid',
            'subtotal' => 300000,
            'discount_total' => 0,
            'grand_total' => 300000,
            'paid_at' => now(),
        ]);
        $paidSale->lines()->create([
            'line_type' => 'session',
            'service_catalog_id' => $assessmentService->id,
            'description' => $assessmentService->name,
            'quantity' => 1,
            'unit_price' => 300000,
            'line_total' => 300000,
        ]);

        $this->get('/bills?type=assessment')
            ->assertOk();

        $this->assertDatabaseHas('sales', [
            'id' => $pendingSale->id,
            'status' => 'cancelled',
        ]);
        $this->assertDatabaseHas('sales', [
            'patient_id' => $patient->id,
            'status' => 'paid',
        ]);
        $this->assertDatabaseMissing('sales', [
            'patient_id' => $patient->id,
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('assessments', [
            'id' => $assessment->id,
            'sale_id' => $paidSale->id,
            'status' => 'paid',
        ]);
    }

    public function test_admin_front_office_cannot_manage_payroll_reserved_for_owner(): void
    {
        $admin = $this->userWithRole('front_office');
        $this->actingAs($admin);

        $response = $this->post('/finance/payroll', [
            'therapist_profile_id' => 1,
            'payroll_period' => '2026-11',
            'amount' => 2000000,
            'payment_date' => now()->toDateString(),
        ]);

        $response->assertForbidden();
    }

    public function test_clear_cache_route_requires_owner_post_and_clears_cache_successfully(): void
    {
        $this->get('/bersihkan-cache')->assertMethodNotAllowed();
        $this->post('/bersihkan-cache')->assertRedirect('/login');

        $admin = $this->userWithRole('front_office');
        $this->actingAs($admin)->post('/bersihkan-cache')->assertForbidden();

        $owner = $this->userWithRole('owner');
        $response = $this->actingAs($owner)->post('/bersihkan-cache');
        $response->assertOk();
        $this->assertStringContainsString('Cache Laravel berhasil dibersihkan!', $response->getContent());
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $roleRecord = Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        $user->assignRole($roleRecord);

        return $user;
    }
}
