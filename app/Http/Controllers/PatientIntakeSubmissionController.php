<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\Assessment;
use App\Models\ParentContact;
use App\Models\Patient;
use App\Models\PatientIntakeSubmission;
use App\Models\TherapistProfile;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PatientIntakeSubmissionController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $status = $request->string('status')->value();
        $allowedStatuses = ['pending', 'verified', 'needs_review'];

        if (! in_array($status, $allowedStatuses, true)) {
            $status = 'all';
        }

        $baseQuery = $this->visibleSubmissionsQuery($user);

        $submissions = (clone $baseQuery)
            ->with('patient:id,patient_code,name')
            ->when($status !== 'all', fn (Builder $query) => $query->where('verification_status', $status))
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->paginate(20, [
                'id', 'response_id', 'submitted_at', 'child_data', 'other_answers', 'verification_status', 'patient_id',
            ])
            ->withQueryString()
            ->through(fn (PatientIntakeSubmission $submission): array => [
                'id' => $submission->id,
                'response_id' => $submission->response_id,
                'submitted_at' => $submission->submitted_at?->toIso8601String(),
                'child_name' => $this->resolveChildName($submission),
                'verification_status' => $submission->verification_status,
                'patient' => $submission->patient ? [
                    'id' => $submission->patient->id,
                    'patient_code' => $submission->patient->patient_code,
                    'name' => $submission->patient->name,
                ] : null,
            ]);

        return Inertia::render('PatientIntakes/Index', [
            'submissions' => $submissions,
            'filters' => ['status' => $status],
            'counts' => [
                'pending' => (clone $baseQuery)->where('verification_status', 'pending')->count(),
                'verified' => (clone $baseQuery)->where('verification_status', 'verified')->count(),
                'needs_review' => (clone $baseQuery)->where('verification_status', 'needs_review')->count(),
            ],
        ]);
    }

    public function show(Request $request, PatientIntakeSubmission $submission): Response
    {
        $user = $request->user();
        $submission->load('patient:id,patient_code,name');
        $this->authorizeIntakeAccess($user, $submission);
        $canManage = $user->hasAnyRole(['owner', 'front_office']);

        $appointments = $canManage
            ? Appointment::query()
                ->where('status', '!=', 'cancelled')
                ->where('starts_at', '>=', now()->startOfDay())
                ->get(['id', 'therapist_profile_id', 'starts_at', 'ends_at'])
            : collect();
        $scheduledAssessments = $canManage
            ? Assessment::query()
                ->whereIn('status', ['awaiting_payment', 'paid', 'scheduled'])
                ->where('scheduled_at', '>=', now()->startOfDay())
                ->get(['id', 'therapist_profile_id', 'scheduled_at'])
            : collect();
        $patientAssessments = $submission->patient_id !== null
            ? Assessment::query()
                ->where('patient_id', $submission->patient_id)
                ->when(
                    ! $canManage,
                    fn (Builder $query) => $query->whereHas('therapist', fn (Builder $q) => $q->where('user_id', $user->id))
                )
                ->with([
                    'therapist.user:id,name',
                    'sale:id,invoice_number,status,grand_total,paid_at',
                    'sale.lines:id,sale_id,description',
                ])
                ->latest('scheduled_at')
                ->latest('id')
                ->get(['id', 'patient_id', 'therapist_profile_id', 'sale_id', 'scheduled_at', 'status', 'completed_at'])
            : collect();

        return Inertia::render('PatientIntakes/Show', [
            'submission' => $submission,
            'canManage' => $canManage,
            'patients' => $canManage
                ? Patient::query()->where('is_active', true)->orderBy('name')->get(['id', 'patient_code', 'name'])
                : [],
            'services' => $canManage
                ? DB::table('service_catalog')
                    ->where('is_active', true)
                    ->where('service_type', 'assessment')
                    ->orderBy('name')
                    ->get(['id', 'name', 'price', 'description'])
                : [],
            'therapists' => $canManage
                ? TherapistProfile::query()
                    ->with('user:id,name')
                    ->whereHas('user', fn (Builder $query) => $query->where('is_active', true))
                    ->orderBy('id')
                    ->get(['id', 'user_id', 'specialty'])
                : [],
            'appointments' => $appointments,
            'scheduledAssessments' => $scheduledAssessments,
            'patientAssessments' => $patientAssessments,
        ]);
    }

    public function pdf(Request $request, PatientIntakeSubmission $submission): \Illuminate\Http\Response
    {
        $submission->load('patient:id,patient_code,name');
        $this->authorizeIntakeAccess($request->user(), $submission);
        $childName = $this->resolveChildName($submission) ?? 'Pasien';
        $sections = $this->buildPdfSections($submission);

        $pdf = Pdf::loadView('pdf.patient-intake', [
            'submission' => $submission,
            'childName' => $childName,
            'sections' => $sections,
        ])->setPaper('a4');
        $pdf->render();

        $dompdf = $pdf->getDomPDF();
        $font = $dompdf->getFontMetrics()->getFont('Helvetica', 'normal');
        $dompdf->getCanvas()->page_text(468, 817, 'Halaman {PAGE_NUM} dari {PAGE_COUNT}', $font, 8, [0.45, 0.51, 0.57]);

        $slug = Str::slug($childName) ?: (string) $submission->id;
        $codePrefix = $submission->patient?->patient_code ? "{$submission->patient->patient_code}-" : '';
        $filename = "rekam-medis-{$codePrefix}{$slug}.pdf";

        if ($request->boolean('download')) {
            return $pdf->download($filename);
        }

        return $pdf->stream($filename);
    }

    public function updateVerificationStatus(Request $request, PatientIntakeSubmission $submission): RedirectResponse
    {
        $data = $request->validate([
            'verification_status' => ['required', Rule::in(['pending', 'verified', 'needs_review'])],
        ]);

        $submission->update($data);

        return back()->with('success', 'Status verifikasi form berhasil diperbarui.');
    }

    public function linkPatient(Request $request, PatientIntakeSubmission $submission): RedirectResponse
    {
        $data = $request->validate([
            'patient_code' => ['required', 'string', 'exists:patients,patient_code'],
        ]);
        $patient = Patient::query()->where('patient_code', $data['patient_code'])->firstOrFail();

        DB::transaction(function () use ($submission, $patient): void {
            $lockedSubmission = PatientIntakeSubmission::query()
                ->whereKey($submission->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedSubmission->patient_id !== null && $lockedSubmission->patient_id !== $patient->id) {
                throw ValidationException::withMessages([
                    'patient_code' => 'Form ini sudah ditautkan ke pasien lain.',
                ]);
            }

            $lockedSubmission->update([
                'patient_id' => $patient->id,
                'verification_status' => 'verified',
            ]);
        });

        return back()->with('success', "Form berhasil ditautkan ke pasien {$patient->patient_code}.");
    }

    public function createPatient(Request $request, PatientIntakeSubmission $submission): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'birth_date' => ['nullable', 'date', 'before_or_equal:today'],
            'address' => ['nullable', 'string', 'max:2000'],
            'father_name' => ['nullable', 'string', 'max:160'],
            'father_whatsapp' => ['nullable', 'string', 'max:30'],
            'mother_name' => ['nullable', 'string', 'max:160'],
            'mother_whatsapp' => ['nullable', 'string', 'max:30'],
        ]);

        $patient = DB::transaction(function () use ($request, $submission, $data): Patient {
            $lockedSubmission = PatientIntakeSubmission::query()
                ->whereKey($submission->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedSubmission->patient_id !== null) {
                throw ValidationException::withMessages([
                    'patient_id' => 'Form ini sudah ditautkan ke pasien.',
                ]);
            }

            $primaryWhatsapp = $data['mother_whatsapp'] ?? $data['father_whatsapp'] ?? null;
            $patient = Patient::query()->create([
                'patient_code' => Patient::nextCode(),
                'name' => $data['name'],
                'birth_date' => $data['birth_date'] ?? null,
                'address' => $data['address'] ?? null,
                'primary_whatsapp' => $primaryWhatsapp,
                'created_by' => $request->user()->id,
            ]);

            $primaryContactAssigned = false;

            foreach (['mother', 'father'] as $relation) {
                $parentName = $data["{$relation}_name"] ?? null;

                if (blank($parentName)) {
                    continue;
                }

                $parent = ParentContact::query()->create([
                    'name' => $parentName,
                    'whatsapp' => $data["{$relation}_whatsapp"] ?? null,
                ]);
                $patient->parents()->attach($parent->id, [
                    'relation' => $relation,
                    'is_primary_contact' => ! $primaryContactAssigned,
                ]);
                $primaryContactAssigned = true;
            }

            $lockedSubmission->update([
                'patient_id' => $patient->id,
                'verification_status' => 'verified',
            ]);

            return $patient;
        });

        return redirect()->route('patient-intakes.show', $submission)
            ->with('success', "Profil pasien {$patient->patient_code} berhasil dibuat dan ditautkan.");
    }

    private function resolveChildName(PatientIntakeSubmission $submission): ?string
    {
        $name = data_get($submission->child_data, 'child_name')
            ?? data_get($submission->child_data, 'name')
            ?? $submission->patient?->name;

        if (filled($name)) {
            return (string) $name;
        }

        foreach ($submission->other_answers ?? [] as $entry) {
            $question = (string) ($entry['question'] ?? '');
            $answer = trim((string) ($entry['answer'] ?? ''));

            if ($answer !== '' && preg_match('/nama\s*anak/i', $question)) {
                return $answer;
            }
        }

        return null;
    }

    /**
     * @return list<array{title: string, items: list<array{label: string, value: string}>}>
     */
    private function buildPdfSections(PatientIntakeSubmission $submission): array
    {
        if (! empty($submission->other_answers)) {
            $items = [];

            foreach ($submission->other_answers as $entry) {
                $question = trim((string) ($entry['question'] ?? ''));

                if ($question === '') {
                    continue;
                }

                $items[] = [
                    'label' => $question,
                    'value' => $this->formatIntakeValue($entry['answer'] ?? null),
                ];
            }

            if ($items !== []) {
                return [[
                    'title' => 'Informasi Pasien dari Google Form',
                    'items' => $items,
                ]];
            }
        }

        $groupDefinitions = [
            ['key' => 'mother_data', 'title' => 'Data Ibu', 'fields' => [['contact_details', 'Nama, umur, pendidikan, dan WhatsApp ibu'], ['name', 'Nama ibu'], ['phone', 'Nomor telepon / WhatsApp ibu'], ['occupation', 'Pekerjaan ibu']]],
            ['key' => 'father_data', 'title' => 'Data Ayah', 'fields' => [['contact_details', 'Nama, umur, pendidikan, dan WhatsApp ayah'], ['name', 'Nama ayah'], ['phone', 'Nomor telepon / WhatsApp ayah'], ['occupation', 'Pekerjaan ayah']]],
            ['key' => 'family_context', 'title' => 'Keluarga dan Lingkungan', 'fields' => [['address', 'Alamat'], ['siblings', 'Saudara'], ['lives_with_parents', 'Tinggal dengan orang tua'], ['primary_companions', 'Teman aktivitas sehari-hari'], ['family_history', 'Riwayat keluarga'], ['referral_source', 'Sumber informasi/rujukan']]],
            ['key' => 'development_history', 'title' => 'Perkembangan dan Fungsi', 'fields' => [['milestones', 'Catatan tumbuh kembang'], ['daily_language', 'Bahasa sehari-hari'], ['independence_skills', 'Kemandirian'], ['communicates_needs', 'Menyampaikan keinginan'], ['parent_perceived_causes', 'Dugaan orang tua tentang penyebab masalah'], ['concerns_first_noticed', 'Pertama kali masalah disadari'], ['previous_therapies', 'Riwayat terapi sebelumnya'], ['feeding', 'Masalah makan'], ['communication_and_storytelling', 'Komunikasi dan bercerita'], ['speech_clarity', 'Kejelasan bicara'], ['attention_duration', 'Lama fokus'], ['reading_and_writing', 'Membaca dan menulis'], ['understands_simple_instructions', 'Memahami perintah sederhana'], ['tantrums_and_triggers', 'Tantrum dan pemicu'], ['walking', 'Riwayat berjalan'], ['crawling', 'Riwayat merangkak']]],
            ['key' => 'health_history', 'title' => 'Riwayat Pemeriksaan dan Kesehatan', 'fields' => [['previous_exam', 'Pernah diperiksa dokter/psikolog'], ['previous_exam_provider', 'Tempat dan pemeriksa'], ['doctor_or_psychologist_diagnosis', 'Diagnosis dokter/psikolog'], ['medical_conditions', 'Riwayat penyakit'], ['allergies', 'Riwayat alergi']]],
        ];

        $optionalLegacyKeys = ['name', 'phone', 'address', 'milestones', 'allergies'];
        $sections = [];

        foreach ($groupDefinitions as $group) {
            $groupData = is_array($submission->{$group['key']}) ? $submission->{$group['key']} : [];
            $knownKeys = collect($group['fields'])->pluck(0)->all();
            $items = [];

            foreach ($group['fields'] as [$key, $label]) {
                $rawValue = $groupData[$key] ?? null;

                if (in_array($key, $optionalLegacyKeys, true) && blank($rawValue)) {
                    continue;
                }

                $items[] = [
                    'label' => $label,
                    'value' => $this->formatIntakeValue($rawValue),
                ];
            }

            foreach ($groupData as $key => $rawValue) {
                if (! in_array($key, $knownKeys, true) && filled($rawValue)) {
                    $items[] = [
                        'label' => str_replace('_', ' ', (string) $key),
                        'value' => $this->formatIntakeValue($rawValue),
                    ];
                }
            }

            $sections[] = [
                'title' => $group['title'],
                'items' => $items,
            ];
        }

        return $sections;
    }

    private function formatIntakeValue(mixed $value): string
    {
        if ($value === null || $value === '') {
            return 'Tidak diisi';
        }

        if (is_array($value)) {
            $filtered = array_filter(array_map('strval', $value), fn (string $item): bool => trim($item) !== '');

            return $filtered !== [] ? implode(', ', $filtered) : 'Tidak diisi';
        }

        return (string) $value;
    }

    /**
     * @return Builder<PatientIntakeSubmission>
     */
    private function visibleSubmissionsQuery(User $user): Builder
    {
        if ($user->hasAnyRole(['owner', 'front_office'])) {
            return PatientIntakeSubmission::query();
        }

        return PatientIntakeSubmission::query()->where(function (Builder $query) use ($user): void {
            $query->whereNull('patient_id')
                ->orWhereHas('patient', fn (Builder $patientQuery) => $patientQuery->accessibleBy($user));
        });
    }

    private function authorizeIntakeAccess(User $user, PatientIntakeSubmission $submission): void
    {
        if ($user->hasAnyRole(['owner', 'front_office']) || $submission->patient_id === null) {
            return;
        }

        abort_unless($submission->patient !== null && $submission->patient->isAccessibleBy($user), 403);
    }
}
