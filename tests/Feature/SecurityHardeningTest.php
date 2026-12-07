<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\Patient;
use App\Models\PatientIntakeSubmission;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\TherapistProfile;
use App\Models\TherapyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_responses_include_security_headers_and_hide_php_banner(): void
    {
        $response = $this->get('/login');

        $response->assertOk();
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $response->assertHeaderMissing('X-Powered-By');

        $csp = (string) $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("default-src 'self'", $csp);
        $this->assertStringContainsString("frame-ancestors 'self'", $csp);
        $this->assertStringContainsString("object-src 'none'", $csp);
    }

    public function test_public_maintenance_scripts_are_removed_and_user_guide_requires_authentication(): void
    {
        foreach ([
            'diagnostik-dan-perbaiki.php',
            'pasang-database.php',
            'bersihkan-cache.php',
            'panduan-penggunaan.html',
        ] as $filename) {
            $this->assertFileDoesNotExist(public_path($filename));
        }

        $this->get('/panduan-penggunaan')->assertRedirect('/login');

        $staff = $this->userWithRole('front_office');
        $guideResponse = $this->actingAs($staff)->get('/panduan-penggunaan');
        $guideResponse->assertOk();

        $guideContent = file_get_contents(resource_path('views/panduan-penggunaan.html'));
        $this->assertNotFalse($guideContent);
        $this->assertStringNotContainsString('rumahterapi.test', $guideContent);
        $this->assertStringNotContainsString("val: 'password'", $guideContent);
    }

    public function test_legacy_google_form_registration_webhook_fails_closed_and_requires_header_token(): void
    {
        config(['services.google_forms.token' => null]);

        $this->postJson('/api/integrations/google-form/pendaftaran', [
            'child_name' => 'Anak Uji',
        ])->assertStatus(503);

        $strongToken = str_repeat('a', 32);
        config(['services.google_forms.token' => $strongToken]);

        // Rejects token passed via URL query string or mismatched header
        $this->postJson('/api/integrations/google-form/pendaftaran?token='.$strongToken, [
            'child_name' => 'Anak Uji',
        ])->assertUnauthorized();

        $this->postJson('/api/integrations/google-form/pendaftaran', [
            'child_name' => 'Anak Uji',
        ], ['X-Webhook-Token' => 'wrong-token'])->assertUnauthorized();

        $this->postJson('/api/integrations/google-form/pendaftaran', [
            'child_name' => 'Anak Valid Webhook',
            'answers' => [
                'Nama Lengkap Anak' => 'Anak Valid Webhook',
                'Nama Ibu' => 'Ibu Uji, 30 tahun, 081234567890',
            ],
        ], ['X-Webhook-Token' => $strongToken])
            ->assertCreated()
            ->assertJsonPath('status', 'success');

        $this->assertDatabaseHas('public_registrations', [
            'child_name' => 'Anak Valid Webhook',
        ]);
    }

    public function test_therapist_cannot_access_other_therapists_linked_intake_or_clinic_wide_lists(): void
    {
        $therapistA = $this->userWithRole('therapist');
        $therapistB = $this->userWithRole('therapist');
        $profileA = TherapistProfile::create(['user_id' => $therapistA->id]);
        TherapistProfile::create(['user_id' => $therapistB->id]);
        $therapy = TherapyType::create(['code' => 'TW', 'name' => 'Terapi Wicara']);

        $patientA = Patient::create(['patient_code' => 'KL-2026-801', 'name' => 'Pasien Khusus A', 'is_active' => true]);
        $patientA->therapists()->attach($profileA->id, ['therapy_type_id' => $therapy->id]);

        $linkedSubmission = PatientIntakeSubmission::factory()->create([
            'response_id' => 'intake-linked-a',
            'patient_id' => $patientA->id,
            'child_data' => ['child_name' => 'Pasien Khusus A'],
        ]);
        $unlinkedSubmission = PatientIntakeSubmission::factory()->create([
            'response_id' => 'intake-unlinked',
            'patient_id' => null,
            'child_data' => ['child_name' => 'Pasien Belum Ditautkan'],
        ]);

        // Therapist B cannot access Therapist A's linked intake submission or its PDF
        $this->actingAs($therapistB)->get(route('patient-intakes.show', $linkedSubmission))->assertForbidden();
        $this->actingAs($therapistB)->get(route('patient-intakes.pdf', $linkedSubmission))->assertForbidden();

        // Therapist B index only shows unlinked submission, not Therapist A's linked submission
        $this->actingAs($therapistB)->get(route('patient-intakes.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('submissions.total', 1)
                ->where('submissions.data.0.response_id', 'intake-unlinked'));

        // Therapist A can view linked submission, but receives no clinic-wide patient/schedule lists
        $this->actingAs($therapistA)->get(route('patient-intakes.show', $linkedSubmission))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('canManage', false)
                ->where('patients', [])
                ->where('appointments', [])
                ->where('scheduledAssessments', []));

        // Unlinked intake remains visible to therapist
        $this->actingAs($therapistB)->get(route('patient-intakes.show', $unlinkedSubmission))->assertOk();
    }

    public function test_therapist_cannot_access_or_complete_another_therapists_assessment(): void
    {
        $therapistA = $this->userWithRole('therapist');
        $therapistB = $this->userWithRole('therapist');
        $profileA = TherapistProfile::create(['user_id' => $therapistA->id]);
        TherapistProfile::create(['user_id' => $therapistB->id]);

        $patientA = Patient::create(['patient_code' => 'KL-2026-802', 'name' => 'Pasien Assessment A', 'is_active' => true]);
        $sale = Sale::create([
            'invoice_number' => 'INV-SEC-ASSESS-1',
            'patient_id' => $patientA->id,
            'status' => 'paid',
            'subtotal' => 300000,
            'discount_total' => 0,
            'grand_total' => 300000,
            'paid_at' => now(),
        ]);
        $assessmentA = Assessment::create([
            'patient_id' => $patientA->id,
            'therapist_profile_id' => $profileA->id,
            'sale_id' => $sale->id,
            'status' => 'paid',
            'scheduled_at' => now()->addHour(),
        ]);

        // Therapist B cannot open create form preselected with unassigned patient, nor view/complete/PDF Assessment A
        $this->actingAs($therapistB)->get('/assessments/create?patient_id='.$patientA->id)->assertForbidden();
        $this->actingAs($therapistB)->get(route('assessments.complete', $assessmentA))->assertForbidden();
        $this->actingAs($therapistB)->put(route('assessments.update', $assessmentA), [
            'chief_complaint' => 'Akses tidak sah',
        ])->assertForbidden();
        $this->actingAs($therapistB)->get(route('assessments.pdf', $assessmentA))->assertForbidden();

        $this->actingAs($therapistB)->get(route('assessments.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('assessments.data', 0));

        // Therapist A can view their own assessment in index and complete page
        $this->actingAs($therapistA)->get(route('assessments.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('assessments.data', 1));
        $this->actingAs($therapistA)->get(route('assessments.complete', $assessmentA))->assertOk();
    }

    public function test_auth_events_are_recorded_in_audit_logs_and_weak_therapist_passwords_are_rejected(): void
    {
        $user = User::factory()->create([
            'email' => 'audit-user@example.test',
            'password' => Hash::make('StrongPass123'),
            'is_active' => true,
        ]);

        $this->post('/login', [
            'email' => 'audit-user@example.test',
            'password' => 'WrongPass123',
        ])->assertSessionHasErrors('email');

        $this->assertDatabaseHas('audit_logs', [
            'event' => 'auth.failed',
            'actor_id' => null,
        ]);

        $this->post('/login', [
            'email' => 'audit-user@example.test',
            'password' => 'StrongPass123',
        ])->assertRedirect('/dashboard');

        $this->assertDatabaseHas('audit_logs', [
            'event' => 'auth.login',
            'actor_id' => $user->id,
        ]);

        $this->actingAs($user)->post('/logout')->assertRedirect('/login');

        $this->assertDatabaseHas('audit_logs', [
            'event' => 'auth.logout',
            'actor_id' => $user->id,
        ]);

        $owner = $this->userWithRole('owner');
        $this->actingAs($owner)->post('/therapists', [
            'name' => 'Terapis Lemah',
            'email' => 'lemah@example.test',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertSessionHasErrors('password');
    }

    public function test_csv_exports_neutralize_formula_and_tab_prefixes(): void
    {
        $cashier = $this->userWithRole('finance');
        $patient = Patient::create(['patient_code' => 'KL-2026-803', 'name' => '=HYPERLINK("http://evil.test","x")', 'is_active' => true]);
        $sale = Sale::create([
            'invoice_number' => 'INV-CSV-SEC-1',
            'patient_id' => $patient->id,
            'cashier_id' => $cashier->id,
            'status' => 'paid',
            'subtotal' => 100000,
            'discount_total' => 0,
            'grand_total' => 100000,
            'paid_at' => now(),
        ]);
        Payment::create([
            'sale_id' => $sale->id,
            'method' => 'cash',
            'amount' => 100000,
            'reference_number' => "\t=1+1",
            'received_by' => $cashier->id,
            'received_at' => now(),
        ]);

        $today = now('Asia/Jakarta')->toDateString();
        $response = $this->actingAs($cashier)->get("/payment-history/export?period=daily&date={$today}");
        $response->assertOk();

        $csv = $response->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString("'\t=1+1", $csv);
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $roleRecord = Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        $user->assignRole($roleRecord);

        return $user;
    }
}
