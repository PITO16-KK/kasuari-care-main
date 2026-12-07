<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\Assessment;
use App\Models\ParentContact;
use App\Models\Patient;
use App\Models\PatientIntakeSubmission;
use App\Models\Sale;
use App\Models\TherapistProfile;
use App\Models\TherapyType;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AssessmentController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $assessments = Assessment::whereHas('patient')
            ->when(
                ! $user->hasAnyRole(['owner', 'front_office']),
                fn (Builder $query) => $this->scopeTherapistAssessments($query, $user),
            )
            ->with([
                'patient:id,patient_code,name',
                'patient.therapists:id,user_id,specialty',
                'patient.therapists.user:id,name',
                'therapist.user:id,name',
                'sale:id,invoice_number,status,subtotal,discount_total,grand_total,paid_at',
                'sale.payment',
                'sale.lines',
            ])
            ->withCount('appointments')
            ->latest()
            ->paginate(20)
            ->withQueryString();
        $serviceIds = $assessments->getCollection()
            ->flatMap(fn (Assessment $assessment) => $assessment->sale?->lines->pluck('service_catalog_id') ?? [])
            ->filter()
            ->unique();
        $serviceNames = DB::table('service_catalog')
            ->whereIn('id', $serviceIds)
            ->pluck('name', 'id');
        $therapyTypes = TherapyType::query()
            ->get(['id', 'name'])
            ->keyBy('id');

        $assessments->getCollection()->each(function (Assessment $assessment) use ($serviceNames, $therapyTypes): void {
            $assessment->service_name = $serviceNames->get($assessment->sale?->lines->first()?->service_catalog_id);
            if ($assessment->patient) {
                $assessment->patient->setAttribute(
                    'recommended_therapists',
                    $this->recommendedTherapists($assessment->patient, $therapyTypes),
                );
                $assessment->patient->unsetRelation('therapists');
            }
        });

        return Inertia::render('Assessments/Index', [
            'assessments' => $assessments,
        ]);
    }

    public function create(Request $request): Response
    {
        $user = $request->user();
        $canManageAll = $user->hasAnyRole(['owner', 'front_office']);
        $validated = $request->validate([
            'patient_id' => ['nullable', 'integer', Rule::exists('patients', 'id')->where('is_active', true)],
        ]);

        if (! $canManageAll && isset($validated['patient_id'])) {
            $selectedPatient = Patient::query()->findOrFail((int) $validated['patient_id']);
            abort_unless($selectedPatient->isAccessibleBy($user), 403);
        }

        $appointments = Appointment::query()
            ->where('status', '!=', 'cancelled')
            ->where('starts_at', '>=', now()->startOfDay())
            ->when(
                ! $canManageAll,
                fn (Builder $query) => $query->whereHas('therapist', fn (Builder $q) => $q->where('user_id', $user->id))
            )
            ->get(['id', 'therapist_profile_id', 'starts_at', 'ends_at']);
        $scheduledAssessments = Assessment::query()
            ->whereIn('status', ['awaiting_payment', 'paid', 'scheduled'])
            ->where('scheduled_at', '>=', now()->startOfDay())
            ->when(
                ! $canManageAll,
                fn (Builder $query) => $query->whereHas('therapist', fn (Builder $q) => $q->where('user_id', $user->id))
            )
            ->get(['id', 'therapist_profile_id', 'scheduled_at']);

        return Inertia::render('Assessments/Create', [
            'patients' => Patient::where('is_active', true)
                ->accessibleBy($user)
                ->orderBy('name')
                ->get(['id', 'patient_code', 'name']),
            'initialPatientId' => isset($validated['patient_id']) ? (int) $validated['patient_id'] : null,
            'services' => DB::table('service_catalog')
                ->where('is_active', true)
                ->where('service_type', 'assessment')
                ->orderBy('name')
                ->get(['id', 'name', 'price', 'description']),
            'therapists' => TherapistProfile::with('user:id,name')
                ->when(! $canManageAll, fn (Builder $query) => $query->where('user_id', $user->id))
                ->orderBy('id')
                ->get(['id', 'user_id', 'specialty']),
            'appointments' => $appointments,
            'scheduledAssessments' => $scheduledAssessments,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $canManageAll = $user->hasAnyRole(['owner', 'front_office']);
        $data = $request->validate([
            'patient_id' => ['nullable', 'required_without:intake_submission_id', Rule::exists('patients', 'id')->where('is_active', true)],
            'scheduled_at' => ['required', 'date', 'after_or_equal:now'],
            'therapist_profile_id' => ['required', 'exists:therapist_profiles,id'],
            'service_catalog_id' => [
                'required',
                Rule::exists('service_catalog', 'id')->where(fn ($query) => $query
                    ->where('is_active', true)
                    ->where('service_type', 'assessment')),
            ],
            'intake_submission_id' => ['nullable', 'integer', 'exists:patient_intake_submissions,id'],
        ]);
        $startsAt = Carbon::parse($data['scheduled_at']);
        $endsAt = $startsAt->copy()->addMinutes(Assessment::SCHEDULE_DURATION_MINUTES);

        $assessment = DB::transaction(function () use ($data, $request, $startsAt, $endsAt, $user, $canManageAll): Assessment {
            $patient = $this->resolveOrCreatePatientForAssessment($data, $request);
            $therapistProfile = TherapistProfile::query()->whereKey($data['therapist_profile_id'])->lockForUpdate()->firstOrFail();

            if (! $canManageAll) {
                abort_unless($patient->isAccessibleBy($user) && $therapistProfile->user_id === $user->id, 403);
            }

            $this->ensureTherapistAvailability((int) $data['therapist_profile_id'], $startsAt, $endsAt);

            $service = DB::table('service_catalog')
                ->where('id', $data['service_catalog_id'])
                ->where('is_active', true)
                ->where('service_type', 'assessment')
                ->lockForUpdate()
                ->first();

            abort_if($service === null, 404);

            $price = (int) $service->price;
            if ($price < 1) {
                throw ValidationException::withMessages(['service_catalog_id' => 'Harga layanan assessment harus lebih dari nol.']);
            }

            $assessment = Assessment::create([
                'patient_id' => $patient->id,
                'therapist_profile_id' => $data['therapist_profile_id'],
                'scheduled_at' => $startsAt,
                'created_by' => $request->user()->id,
                'status' => 'awaiting_payment',
            ]);
            $sale = Sale::create([
                'invoice_number' => 'INV-'.now()->format('Ymd').'-'.Str::upper(Str::random(6)),
                'patient_id' => $patient->id,
                'cashier_id' => null,
                'status' => 'pending',
                'subtotal' => $price,
                'discount_total' => 0,
                'grand_total' => $price,
                'paid_at' => null,
            ]);
            $sale->lines()->create([
                'line_type' => 'assessment',
                'service_catalog_id' => $service->id,
                'description' => $service->name,
                'quantity' => 1,
                'unit_price' => $price,
                'line_total' => $price,
            ]);

            $assessment->update(['sale_id' => $sale->id]);

            if (! empty($data['intake_submission_id'])) {
                DB::table('patient_intake_submissions')
                    ->where('id', $data['intake_submission_id'])
                    ->whereNull('patient_id')
                    ->update([
                        'patient_id' => $patient->id,
                        'verification_status' => 'verified',
                        'updated_at' => now(),
                    ]);
            }

            return $assessment;
        });

        if (! empty($data['intake_submission_id'])) {
            return redirect()->route('patient-intakes.show', $data['intake_submission_id'])
                ->with('success', "Jadwal assessment berhasil dibuat dengan invoice {$assessment->sale->invoice_number}. Hasil dapat diisi setelah pembayaran.");
        }

        return redirect()->route('assessments.index')
            ->with('success', "Jadwal assessment dibuat dengan invoice {$assessment->sale->invoice_number}. Hasil dapat diisi setelah pembayaran.");
    }

    public function reschedule(Request $request, Assessment $assessment): RedirectResponse
    {
        $data = $request->validate([
            'scheduled_at' => ['required', 'date', 'after_or_equal:now'],
            'therapist_profile_id' => ['required', 'exists:therapist_profiles,id'],
        ]);
        $startsAt = Carbon::parse($data['scheduled_at']);
        $endsAt = $startsAt->copy()->addMinutes(Assessment::SCHEDULE_DURATION_MINUTES);

        DB::transaction(function () use ($assessment, $data, $startsAt, $endsAt): void {
            $lockedAssessment = Assessment::query()->whereKey($assessment->id)->lockForUpdate()->firstOrFail();

            if (! in_array($lockedAssessment->status, ['awaiting_payment', 'paid', 'scheduled'], true)) {
                throw ValidationException::withMessages([
                    'scheduled_at' => 'Assessment yang sudah selesai tidak dapat dijadwalkan ulang.',
                ]);
            }

            TherapistProfile::query()->whereKey($data['therapist_profile_id'])->lockForUpdate()->firstOrFail();
            $this->ensureTherapistAvailability(
                (int) $data['therapist_profile_id'],
                $startsAt,
                $endsAt,
                $lockedAssessment->id,
            );

            $lockedAssessment->update([
                'scheduled_at' => $startsAt,
                'therapist_profile_id' => $data['therapist_profile_id'],
            ]);
        });

        return redirect()->route('scheduling.index')->with('success', 'Jadwal assessment berhasil diperbarui.');
    }

    public function confirmAttendance(Request $request, Assessment $assessment): RedirectResponse
    {
        $data = $request->validate([
            'attendance_status' => ['present', 'nullable', Rule::in(['present', 'absent'])],
        ]);
        $attendanceStatus = $data['attendance_status'] ?? null;

        DB::transaction(function () use ($assessment, $attendanceStatus): void {
            $lockedAssessment = Assessment::query()->whereKey($assessment->id)->lockForUpdate()->firstOrFail();
            $clinicNow = Carbon::now('Asia/Jakarta');
            $assessmentStartsAt = $lockedAssessment->scheduled_at?->copy()->setTimezone('Asia/Jakarta');

            if ($clinicNow->hour < 18
                || $assessmentStartsAt === null
                || ! $assessmentStartsAt->isSameDay($clinicNow)
                || $assessmentStartsAt->greaterThan($clinicNow)) {
                throw ValidationException::withMessages([
                    'attendance_status' => 'Konfirmasi kehadiran tersedia mulai pukul 18.00 WIB untuk jadwal yang sudah berlangsung hari ini.',
                ]);
            }

            if (! in_array($lockedAssessment->status, ['awaiting_payment', 'paid', 'scheduled'], true)) {
                throw ValidationException::withMessages([
                    'attendance_status' => 'Assessment ini sudah selesai atau jadwalnya tidak lagi aktif.',
                ]);
            }

            $lockedAssessment->update(['attendance_status' => $attendanceStatus]);
        });

        return back()->with('success', match ($attendanceStatus) {
            'present' => 'Kehadiran assessment berhasil dikonfirmasi.',
            'absent' => 'Pasien ditandai tidak hadir pada jadwal assessment.',
            default => 'Konfirmasi kehadiran assessment dibatalkan.',
        });
    }

    public function complete(Request $request, Assessment $assessment): Response
    {
        $this->authorizeTherapistAccess($request->user(), $assessment);

        $assessment->load([
            'patient:id,patient_code,name',
            'sale:id,invoice_number,status,grand_total,paid_at',
            'recommendations',
        ]);

        abort_unless($assessment->status === 'paid' && $assessment->sale?->status === 'paid', 403);

        $therapyTypes = TherapyType::query()
            ->where('is_active', true)
            ->whereIn('code', ['OT', 'TW', 'FT'])
            ->orderBy('name')
            ->get(['id', 'code', 'name']);
        $therapistAssignments = DB::table('patient_therapists')
            ->join('therapy_types', 'therapy_types.id', '=', 'patient_therapists.therapy_type_id')
            ->where('patient_therapists.patient_id', $assessment->patient_id)
            ->where('therapy_types.is_active', true)
            ->whereIn('therapy_types.code', ['OT', 'TW', 'FT'])
            ->pluck('patient_therapists.therapist_profile_id', 'therapy_types.code')
            ->map(fn (int $id): int => $id)
            ->all();
        $therapists = TherapistProfile::query()
            ->with('user:id,name')
            ->orderBy('id')
            ->get(['id', 'user_id', 'specialty'])
            ->map(fn (TherapistProfile $therapist): array => [
                'id' => (int) $therapist->id,
                'name' => $therapist->user?->name,
                'specialty' => $therapist->specialty,
            ]);

        return Inertia::render('Assessments/Complete', [
            'assessment' => $assessment,
            'therapyTypes' => $therapyTypes,
            'therapistAssignments' => $therapistAssignments,
            'therapists' => $therapists,
        ]);
    }

    public function update(Request $request, Assessment $assessment): RedirectResponse
    {
        $this->authorizeTherapistAccess($request->user(), $assessment);

        $data = $request->validate([
            'chief_complaint' => ['required', 'string', 'max:3000'],
            'development_history' => ['nullable', 'array'],
            'development_history.*' => ['nullable', 'string', 'max:2000'],
            'learning_behavior' => ['nullable', 'array'],
            'learning_behavior.*' => ['nullable', 'string', 'max:2000'],
            'summary' => ['nullable', 'string', 'max:5000'],
            'referral_notes' => ['nullable', 'string', 'max:3000'],
            'recommendations' => ['nullable', 'array'],
            'recommendations.*.therapy_type_id' => ['required', Rule::exists('therapy_types', 'id')->where('is_active', true)],
            'recommendations.*.sessions_per_week' => ['required', 'integer', 'min:1', 'max:7'],
            'therapist_assignments' => ['nullable', 'array:OT,TW,FT'],
            'therapist_assignments.*' => ['nullable', 'integer', 'exists:therapist_profiles,id'],
        ]);
        $therapistAssignments = $data['therapist_assignments'] ?? [];
        $this->validateDistinctTherapistAssignments($therapistAssignments);

        DB::transaction(function () use ($assessment, $data, $therapistAssignments): void {
            $lockedAssessment = Assessment::query()
                ->with('sale')
                ->whereKey($assessment->id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless($lockedAssessment->status === 'paid' && $lockedAssessment->sale?->status === 'paid', 403);
            $patient = Patient::query()->whereKey($lockedAssessment->patient_id)->lockForUpdate()->firstOrFail();
            $therapistIds = collect($therapistAssignments)->filter()->map(fn (mixed $id): int => (int) $id)->unique()->sort()->values();

            if ($therapistIds->isNotEmpty()) {
                TherapistProfile::query()->whereKey($therapistIds)->orderBy('id')->lockForUpdate()->get();
            }

            $lockedAssessment->update([
                ...collect($data)->only([
                    'chief_complaint', 'development_history', 'learning_behavior', 'summary', 'referral_notes',
                ])->all(),
                'status' => 'completed',
                'completed_at' => now(),
            ]);
            $patient->syncTherapistAssignments($therapistAssignments);

            if (array_key_exists('recommendations', $data)) {
                $lockedAssessment->recommendations()->delete();

                foreach ($data['recommendations'] ?? [] as $recommendation) {
                    $lockedAssessment->recommendations()->create($recommendation);
                }
            }
        });

        return redirect()->route('assessments.index')
            ->with('success', 'Hasil assessment berhasil dikirim.')
            ->with('assessmentPdfUrl', route('assessments.pdf', $assessment));
    }

    /** @param array<string, int|string|null> $assignments */
    private function validateDistinctTherapistAssignments(array $assignments): void
    {
        $selectedIds = collect($assignments)->filter()->map(fn (mixed $id): int => (int) $id);

        if ($selectedIds->count() !== $selectedIds->unique()->count()) {
            throw ValidationException::withMessages([
                'therapist_assignments' => 'Terapis okupasi dan wicara harus berbeda.',
            ]);
        }
    }

    public function pdf(Request $request, Assessment $assessment): \Illuminate\Http\Response
    {
        $this->authorizeTherapistAccess($request->user(), $assessment);
        abort_unless(in_array($assessment->status, ['scheduled', 'completed'], true), 403);

        $assessment->load(['patient.parents', 'patient.therapists.user']);
        $therapyTypes = TherapyType::query()
            ->get(['id', 'name'])
            ->keyBy('id');
        $assessment->patient->setAttribute(
            'recommended_therapists',
            $this->recommendedTherapists($assessment->patient, $therapyTypes),
        );
        $assessment->patient->unsetRelation('therapists');

        $pdf = Pdf::loadView('pdf.assessment', compact('assessment'))->setPaper('a4');
        $pdf->render();

        $dompdf = $pdf->getDomPDF();
        $font = $dompdf->getFontMetrics()->getFont('Helvetica', 'normal');
        $dompdf->getCanvas()->page_text(468, 817, 'Halaman {PAGE_NUM} dari {PAGE_COUNT}', $font, 8, [0.45, 0.51, 0.57]);

        return $pdf->stream("assessment-{$assessment->patient->patient_code}.pdf");
    }

    /** @return list<array{therapy_name: string|null, therapist_name: string|null}> */
    private function recommendedTherapists(Patient $patient, Collection $therapyTypes): array
    {
        return $patient->therapists
            ->map(function (TherapistProfile $therapist) use ($therapyTypes): array {
                return [
                    'therapy_name' => $therapyTypes->get((int) $therapist->pivot->therapy_type_id)?->name,
                    'therapist_name' => $therapist->user?->name,
                ];
            })
            ->filter(fn (array $assignment): bool => $assignment['therapy_name'] !== null)
            ->values()
            ->all();
    }

    private function ensureTherapistAvailability(
        int $therapistProfileId,
        Carbon $startsAt,
        Carbon $endsAt,
        ?int $ignoreAssessmentId = null,
    ): void {
        $appointmentConflict = Appointment::query()
            ->where('therapist_profile_id', $therapistProfileId)
            ->where('status', '!=', 'cancelled')
            ->where('starts_at', '<', $endsAt)
            ->where('ends_at', '>', $startsAt)
            ->exists();
        $assessmentConflict = Assessment::query()
            ->where('therapist_profile_id', $therapistProfileId)
            ->whereIn('status', ['awaiting_payment', 'paid', 'scheduled'])
            ->where('scheduled_at', '<', $endsAt)
            ->where('scheduled_at', '>', $startsAt->copy()->subMinutes(Assessment::SCHEDULE_DURATION_MINUTES))
            ->when($ignoreAssessmentId !== null, fn ($query) => $query->whereKeyNot($ignoreAssessmentId))
            ->exists();

        if ($appointmentConflict || $assessmentConflict) {
            throw ValidationException::withMessages([
                'therapist_profile_id' => 'Jadwal bentrok: terapis ini sudah menangani anak lain pada waktu tersebut. Silakan pilih waktu atau terapis lain.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveOrCreatePatientForAssessment(array $data, Request $request): Patient
    {
        if (! empty($data['patient_id'])) {
            return Patient::query()->whereKey($data['patient_id'])->lockForUpdate()->firstOrFail();
        }

        $submission = PatientIntakeSubmission::query()
            ->whereKey($data['intake_submission_id'])
            ->lockForUpdate()
            ->firstOrFail();

        if ($submission->patient_id !== null) {
            return Patient::query()->whereKey($submission->patient_id)->lockForUpdate()->firstOrFail();
        }

        $childName = data_get($submission->child_data, 'child_name')
            ?? data_get($submission->child_data, 'name');

        if (blank($childName)) {
            foreach ($submission->other_answers ?? [] as $entry) {
                $question = (string) ($entry['question'] ?? '');
                $answer = trim((string) ($entry['answer'] ?? ''));

                if ($answer !== '' && preg_match('/nama\s*anak/i', $question)) {
                    $childName = $answer;
                    break;
                }
            }
        }

        $childName = filled($childName) ? trim((string) $childName) : 'Pasien Baru';

        $existingPatient = Patient::query()
            ->where('is_active', true)
            ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($childName)])
            ->lockForUpdate()
            ->first();

        if ($existingPatient !== null) {
            return $existingPatient;
        }

        $rawBirthDate = data_get($submission->child_data, 'birth_date');
        $birthDate = is_string($rawBirthDate) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawBirthDate)
            ? $rawBirthDate
            : null;
        $address = data_get($submission->child_data, 'current_address')
            ?? data_get($submission->family_context, 'address');

        $motherContact = (string) (data_get($submission->mother_data, 'contact_details') ?? data_get($submission->mother_data, 'name') ?? '');
        $fatherContact = (string) (data_get($submission->father_data, 'contact_details') ?? data_get($submission->father_data, 'name') ?? '');
        $allContactText = $motherContact.' '.$fatherContact.' '.json_encode($submission->other_answers ?? []);

        $primaryWhatsapp = data_get($submission->mother_data, 'phone') ?? data_get($submission->father_data, 'phone');
        if (blank($primaryWhatsapp) && preg_match('/(?:08|\+628|628)\d{8,13}/', $allContactText, $phoneMatch)) {
            $primaryWhatsapp = preg_replace('/\D/', '', $phoneMatch[0]);
            if (str_starts_with((string) $primaryWhatsapp, '628')) {
                $primaryWhatsapp = '0'.substr((string) $primaryWhatsapp, 2);
            }
        }

        $patient = Patient::query()->create([
            'patient_code' => Patient::nextCode(),
            'name' => $childName,
            'birth_date' => $birthDate,
            'address' => is_string($address) ? $address : null,
            'primary_whatsapp' => is_string($primaryWhatsapp) ? $primaryWhatsapp : null,
            'created_by' => $request->user()->id,
        ]);

        $primaryAssigned = false;
        foreach (['mother' => $motherContact, 'father' => $fatherContact] as $relation => $contactText) {
            $trimmed = trim($contactText);
            if ($trimmed === '') {
                continue;
            }
            $parentName = trim(explode(',', $trimmed)[0]);
            if ($parentName === '') {
                continue;
            }
            $parent = ParentContact::query()->create([
                'name' => Str::limit($parentName, 160, ''),
                'whatsapp' => is_string($primaryWhatsapp) ? $primaryWhatsapp : null,
            ]);
            $patient->parents()->attach($parent->id, [
                'relation' => $relation,
                'is_primary_contact' => ! $primaryAssigned,
            ]);
            $primaryAssigned = true;
        }

        return $patient;
    }

    /**
     * @param  Builder<Assessment>  $query
     * @return Builder<Assessment>
     */
    private function scopeTherapistAssessments(Builder $query, User $user): Builder
    {
        return $query->where(function (Builder $assessmentQuery) use ($user): void {
            $assessmentQuery
                ->whereHas('therapist', fn (Builder $therapistQuery) => $therapistQuery->where('user_id', $user->id))
                ->orWhereHas('patient', fn (Builder $patientQuery) => $patientQuery->accessibleBy($user));
        });
    }

    private function authorizeTherapistAccess(User $user, Assessment $assessment): void
    {
        if ($user->hasAnyRole(['owner', 'front_office'])) {
            return;
        }

        $assessment->loadMissing(['therapist', 'patient']);

        $isAssignedTherapist = $assessment->therapist?->user_id === $user->id
            || ($assessment->patient !== null && $assessment->patient->isAccessibleBy($user));

        abort_unless($isAssignedTherapist, 403);
    }
}
