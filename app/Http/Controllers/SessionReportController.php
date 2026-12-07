<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\Assessment;
use App\Models\Sale;
use App\Models\SessionReport;
use App\Models\TherapistProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SessionReportController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $isOwnerOnly = $user->hasRole('owner') && ! $user->hasRole('therapist');
        $canEditReport = ! $isOwnerOnly;
        $filters = $this->filters($request);
        $appointmentModels = $this->filteredAppointments($filters, $user)
            ->whereHas('patient')
            ->with([
                'patient:id,patient_code,name',
                'therapyType:id,code,name',
                'therapist.user:id,name',
                'room:id,name',
                'assessment:id,patient_id,scheduled_at',
                'report.editedBy:id,name',
                'sale.lines',
            ])
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->get();

        foreach ($appointmentModels as $appointment) {
            $appointment->setAttribute('is_assessment', false);
            $appointment->can_submit_report = (! $canEditReport || $appointment->report?->status === 'submitted')
                ? false
                : ($this->findReportQuotaEntitlement($appointment) !== null
                    || ($appointment->sale?->status === 'paid'
                        && $appointment->sale->lines->contains('line_type', 'session')));

            if ($appointment->report !== null) {
                $appointment->report->makeHidden('photo_path');

                if ($appointment->report->photo_path !== null) {
                    $photoUrl = route('sessions.report.photo', $appointment, false);
                    $photoVersion = hash('sha256', $appointment->report->photo_path);

                    $appointment->report->setAttribute('photo_url', "{$photoUrl}?v={$photoVersion}");
                }
            }
        }

        $assessmentEntries = $this->filteredAssessments($filters, $user)
            ->with([
                'patient:id,patient_code,name',
                'therapist.user:id,name',
                'sale.lines:id,sale_id,description',
            ])
            ->orderByDesc('scheduled_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Assessment $assessment): array => $this->transformAssessmentToSessionEntry($assessment, $canEditReport));

        $mergedEntries = $appointmentModels
            ->map(fn (Appointment $appointment): array => $appointment->toArray())
            ->concat($assessmentEntries);

        if ($filters['sort'] === 'therapist') {
            $mergedEntries = $mergedEntries->sortBy([
                fn (array $a, array $b): int => strcasecmp((string) ($a['therapist']['user']['name'] ?? ''), (string) ($b['therapist']['user']['name'] ?? '')),
                fn (array $a, array $b): int => (strtotime((string) ($b['starts_at'] ?? '')) ?: 0) <=> (strtotime((string) ($a['starts_at'] ?? '')) ?: 0),
            ])->values();
        } elseif ($filters['sort'] === 'patient') {
            $mergedEntries = $mergedEntries->sortBy([
                fn (array $a, array $b): int => strcasecmp((string) ($a['patient']['name'] ?? ''), (string) ($b['patient']['name'] ?? '')),
                fn (array $a, array $b): int => (strtotime((string) ($b['starts_at'] ?? '')) ?: 0) <=> (strtotime((string) ($a['starts_at'] ?? '')) ?: 0),
            ])->values();
        } else {
            $mergedEntries = $mergedEntries->sortByDesc(
                fn (array $entry): int => strtotime((string) ($entry['starts_at'] ?? '')) ?: 0
            )->values();
        }

        $perPage = 25;
        $currentPage = max(1, $request->integer('page', 1));
        $appointments = new LengthAwarePaginator(
            $mergedEntries->forPage($currentPage, $perPage)->values(),
            $mergedEntries->count(),
            $perPage,
            $currentPage,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        $therapists = [];
        if ($user->hasRole('owner')) {
            [$periodStartsAt, $periodEndsAt] = $this->periodRange($filters);
            $appointmentStats = Appointment::query()
                ->where('starts_at', '>=', $periodStartsAt)
                ->where('starts_at', '<', $periodEndsAt)
                ->where('starts_at', '<=', now())
                ->whereIn('status', ['scheduled', 'confirmed', 'in_progress', 'completed'])
                ->whereHas('patient')
                ->whereHas('report', fn (Builder $reportQuery) => $reportQuery->where('status', 'submitted'))
                ->get(['therapist_profile_id', 'patient_id']);
            $assessmentStats = $this->filteredAssessments(
                [...$filters, 'therapist_id' => ''],
                $user
            )->get(['therapist_profile_id', 'patient_id']);
            $combinedStats = $appointmentStats->concat($assessmentStats)->groupBy('therapist_profile_id');

            $therapists = TherapistProfile::query()
                ->whereHas('user')
                ->with('user:id,name')
                ->get(['id', 'user_id', 'specialty'])
                ->sortBy('user.name')
                ->values()
                ->map(function (TherapistProfile $therapist) use ($combinedStats): array {
                    $items = $combinedStats->get($therapist->id, collect());

                    return [
                        'id' => (int) $therapist->id,
                        'user_id' => (int) $therapist->user_id,
                        'specialty' => $therapist->specialty,
                        'user' => [
                            'id' => (int) $therapist->user->id,
                            'name' => $therapist->user->name,
                        ],
                        'reports_count' => $items->count(),
                        'patients_count' => $items->pluck('patient_id')->unique()->count(),
                    ];
                });
        }

        return Inertia::render('Sessions/Index', [
            'filters' => $filters,
            'appointments' => $appointments,
            'therapists' => $therapists,
            'canFilterTherapist' => $user->hasRole('owner'),
            'canEditReport' => $canEditReport,
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $filters = $this->filters($request);
        $appointments = $this->filteredAppointments($filters, $request->user())
            ->whereHas('report', fn (Builder $query) => $query->where('status', 'submitted'))
            ->with([
                'patient:id,patient_code,name',
                'therapyType:id,name',
                'therapist.user:id,name',
                'room:id,name',
                'report.editedBy:id,name',
            ])
            ->orderByDesc('starts_at')
            ->orderByDesc('id');
        $reference = $filters['period'] === 'monthly'
            ? str_replace('-', '', $filters['month'])
            : str_replace('-', '', $filters['date']);
        $therapistReference = $filters['therapist_id'] !== '' ? '-terapis-'.$filters['therapist_id'] : '';
        $filename = "laporan-sesi-{$filters['period']}-{$reference}{$therapistReference}.csv";

        return response()->streamDownload(function () use ($appointments, $filters, $request): void {
            $output = fopen('php://output', 'w');

            if ($output === false) {
                return;
            }

            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, ['Tanggal sesi (WIB)', 'Kode pasien', 'Nama pasien', 'Jenis terapi', 'Terapis ditugaskan', 'Ruangan', 'Aktivitas sesi', 'Catatan orang tua', 'Latihan di rumah', 'Laporan dikirim (WIB)', 'Laporan diedit (WIB)', 'Diedit oleh'], escape: '');

            $appointments->chunk(500, function (EloquentCollection $appointmentBatch) use ($output): void {
                foreach ($appointmentBatch as $appointment) {
                    $report = $appointment->report;

                    fputcsv($output, [
                        $appointment->starts_at->copy()->setTimezone('Asia/Jakarta')->format('d-m-Y H:i').' WIB',
                        $this->spreadsheetSafeText($appointment->patient->patient_code),
                        $this->spreadsheetSafeText($appointment->patient->name),
                        $this->spreadsheetSafeText($appointment->therapyType->name),
                        $this->spreadsheetSafeText($appointment->therapist?->user?->name ?? 'Belum ditentukan'),
                        $this->spreadsheetSafeText($appointment->room?->name ?? 'Belum ditentukan'),
                        $this->spreadsheetSafeText($report->activities),
                        $this->spreadsheetSafeText($report->parent_notes),
                        $this->spreadsheetSafeText($report->homework),
                        $report->submitted_at?->copy()->setTimezone('Asia/Jakarta')->format('d-m-Y H:i').' WIB',
                        $report->edited_at
                            ? $report->edited_at->copy()->setTimezone('Asia/Jakarta')->format('d-m-Y H:i').' WIB'
                            : '',
                        $this->spreadsheetSafeText($report->editedBy?->name),
                    ], escape: '');
                }
            });

            $assessments = $this->filteredAssessments($filters, $request->user())
                ->with([
                    'patient:id,patient_code,name',
                    'therapist.user:id,name',
                    'sale.lines:id,sale_id,description',
                ])
                ->orderByDesc('scheduled_at')
                ->get();

            foreach ($assessments as $assessment) {
                $startsAt = $assessment->scheduled_at ?? $assessment->completed_at ?? $assessment->created_at;
                $serviceName = $assessment->sale?->lines->first()?->description ?? 'Assessment & Konsultasi';

                fputcsv($output, [
                    $startsAt?->copy()->setTimezone('Asia/Jakarta')->format('d-m-Y H:i').' WIB',
                    $this->spreadsheetSafeText($assessment->patient?->patient_code),
                    $this->spreadsheetSafeText($assessment->patient?->name),
                    $this->spreadsheetSafeText($serviceName),
                    $this->spreadsheetSafeText($assessment->therapist?->user?->name ?? 'Belum ditentukan'),
                    'Sesi Assessment',
                    $this->spreadsheetSafeText($assessment->summary ?: 'Sesi assessment'),
                    $this->spreadsheetSafeText($assessment->chief_complaint),
                    $this->spreadsheetSafeText($assessment->referral_notes),
                    ($assessment->completed_at ?? $startsAt)?->copy()->setTimezone('Asia/Jakarta')->format('d-m-Y H:i').' WIB',
                    '',
                    '',
                ], escape: '');
            }

            fclose($output);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function store(Request $request, Appointment $appointment): RedirectResponse
    {
        abort_if($request->user()->hasRole('owner') && ! $request->user()->hasRole('therapist'), 403);

        $data = $request->validate([
            'activities' => ['nullable', 'string', 'max:5000'],
            'parent_notes' => ['nullable', 'string', 'max:3000'],
            'homework' => ['nullable', 'string', 'max:3000'],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'scores' => ['nullable', 'array'],
            'scores.*.iep_goal_id' => ['required', 'exists:iep_goals,id'],
            'scores.*.score' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);

        $newPhotoPath = null;
        $previousPhotoPath = null;

        try {
            DB::transaction(function () use ($request, $appointment, $data, &$newPhotoPath, &$previousPhotoPath): void {
                $lockedAppointment = Appointment::whereKey($appointment->id)->lockForUpdate()->firstOrFail();
                if ($lockedAppointment->status === 'cancelled') {
                    throw ValidationException::withMessages(['activities' => 'Sesi yang dibatalkan tidak dapat dilaporkan.']);
                }

                if ($lockedAppointment->starts_at->isFuture()) {
                    throw ValidationException::withMessages(['activities' => 'Laporan hanya dapat dikirim setelah waktu sesi dimulai.']);
                }

                if ($request->user()->hasRole('therapist')
                    && ! $request->user()->hasRole('owner')
                    && $lockedAppointment->therapist()->value('user_id') !== $request->user()->id) {
                    abort(403);
                }

                if (SessionReport::where('appointment_id', $lockedAppointment->id)->where('status', 'submitted')->exists()) {
                    throw ValidationException::withMessages(['activities' => 'Laporan sesi ini sudah pernah dikirim.']);
                }

                $reportEntitlement = $this->findReportQuotaEntitlement($lockedAppointment, true);
                $hasPaidSessionInvoice = Sale::query()
                    ->where('appointment_id', $lockedAppointment->id)
                    ->where('status', 'paid')
                    ->whereHas('lines', fn (Builder $query) => $query->where('line_type', 'session'))
                    ->exists();

                if ($hasPaidSessionInvoice) {
                    $reportEntitlement = null;
                }

                if ($reportEntitlement === null && ! $hasPaidSessionInvoice) {
                    $hasPendingInvoice = Sale::query()
                        ->where('appointment_id', $lockedAppointment->id)
                        ->where('status', 'pending')
                        ->exists();

                    $message = $hasPendingInvoice
                        ? 'Selesaikan pembayaran tagihan sesi terapi ini sebelum mengirim laporan.'
                        : 'Tidak tersedia slot kuota paket untuk sesi ini. Laporan hanya dapat dikirim sesuai jumlah sesi yang dibeli.';

                    throw ValidationException::withMessages(['activities' => $message]);
                }

                $previousPhotoPath = SessionReport::query()
                    ->where('appointment_id', $lockedAppointment->id)
                    ->value('photo_path');

                if ($request->hasFile('photo')) {
                    $storedPhotoPath = $request->file('photo')->store('session-reports', 'local');

                    if ($storedPhotoPath === false) {
                        throw new \RuntimeException('Foto laporan sesi tidak dapat disimpan.');
                    }

                    $newPhotoPath = $storedPhotoPath;
                }

                $reportData = [
                    'therapist_user_id' => $request->user()->id,
                    'status' => 'submitted',
                    'activities' => $data['activities'] ?? null,
                    'parent_notes' => $data['parent_notes'] ?? null,
                    'homework' => $data['homework'] ?? null,
                    'submitted_at' => now(),
                ];

                if ($newPhotoPath !== null) {
                    $reportData['photo_path'] = $newPhotoPath;
                }

                $report = SessionReport::updateOrCreate(
                    ['appointment_id' => $lockedAppointment->id],
                    $reportData,
                );

                foreach ($data['scores'] ?? [] as $score) {
                    $report->scores()->updateOrCreate(
                        ['iep_goal_id' => $score['iep_goal_id']],
                        ['score' => $score['score']],
                    );
                }

                if ($reportEntitlement !== null) {
                    if ($reportEntitlement['type'] === 'duration') {
                        DB::table('duration_package_entitlements')->where('id', $reportEntitlement['id'])->decrement('remaining_sessions');
                        DB::table('duration_package_ledger')->insert([
                            'duration_package_entitlement_id' => $reportEntitlement['id'],
                            'appointment_id' => $lockedAppointment->id,
                            'quantity_delta' => -1,
                            'reason' => 'session_completed',
                            'created_by' => $request->user()->id,
                            'created_at' => now(),
                        ]);
                    } else {
                        DB::table('package_entitlements')->where('id', $reportEntitlement['id'])->decrement('remaining_sessions');
                        DB::table('package_ledger')->insert([
                            'package_entitlement_id' => $reportEntitlement['id'],
                            'appointment_id' => $lockedAppointment->id,
                            'quantity_delta' => -1,
                            'reason' => 'session_completed',
                            'created_by' => $request->user()->id,
                            'created_at' => now(),
                        ]);
                    }

                    $this->markPackageCompletedIfExhausted($reportEntitlement['patient_package_id']);
                }

                $lockedAppointment->update(['status' => 'completed', 'attendance_status' => 'present']);
            });
        } catch (\Throwable $exception) {
            if ($newPhotoPath !== null) {
                Storage::disk('local')->delete($newPhotoPath);
            }

            throw $exception;
        }

        if ($newPhotoPath !== null && $previousPhotoPath !== null) {
            Storage::disk('local')->delete($previousPhotoPath);
        }

        return back()->with('success', 'Laporan sesi berhasil disimpan.');
    }

    public function update(Request $request, Appointment $appointment): RedirectResponse
    {
        abort_if($request->user()->hasRole('owner') && ! $request->user()->hasRole('therapist'), 403);

        $data = $request->validate([
            'activities' => ['nullable', 'string', 'max:5000'],
            'parent_notes' => ['nullable', 'string', 'max:3000'],
            'homework' => ['nullable', 'string', 'max:3000'],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'remove_photo' => ['nullable', 'boolean'],
        ]);

        $newPhotoPath = null;
        $previousPhotoPath = null;
        $removePhoto = (bool) ($data['remove_photo'] ?? false);

        try {
            DB::transaction(function () use ($request, $appointment, $data, $removePhoto, &$newPhotoPath, &$previousPhotoPath): void {
                $lockedAppointment = Appointment::query()->whereKey($appointment->id)->lockForUpdate()->firstOrFail();

                if ($lockedAppointment->status === 'cancelled') {
                    throw ValidationException::withMessages(['activities' => 'Sesi yang dibatalkan tidak dapat diedit.']);
                }

                if ($request->user()->hasRole('therapist')
                    && ! $request->user()->hasRole('owner')
                    && $lockedAppointment->therapist()->value('user_id') !== $request->user()->id) {
                    abort(403);
                }

                $report = SessionReport::query()
                    ->where('appointment_id', $lockedAppointment->id)
                    ->where('status', 'submitted')
                    ->lockForUpdate()
                    ->firstOrFail();
                $previousPhotoPath = $report->photo_path;

                if ($request->hasFile('photo')) {
                    $storedPhotoPath = $request->file('photo')->store('session-reports', 'local');

                    if ($storedPhotoPath === false) {
                        throw new \RuntimeException('Foto laporan sesi tidak dapat disimpan.');
                    }

                    $newPhotoPath = $storedPhotoPath;
                }

                $before = [
                    'activities' => $report->activities,
                    'parent_notes' => $report->parent_notes,
                    'homework' => $report->homework,
                    'has_photo' => $report->photo_path !== null,
                ];

                $reportData = [
                    'activities' => $data['activities'] ?? null,
                    'parent_notes' => $data['parent_notes'] ?? null,
                    'homework' => $data['homework'] ?? null,
                    'edited_at' => now(),
                    'edited_by_user_id' => $request->user()->id,
                ];

                if ($newPhotoPath !== null) {
                    $reportData['photo_path'] = $newPhotoPath;
                } elseif ($removePhoto) {
                    $reportData['photo_path'] = null;
                }

                $report->update($reportData);

                DB::table('audit_logs')->insert([
                    'actor_id' => $request->user()->id,
                    'event' => 'session_report.updated',
                    'entity_type' => SessionReport::class,
                    'entity_id' => $report->id,
                    'before' => json_encode($before, JSON_THROW_ON_ERROR),
                    'after' => json_encode([
                        'activities' => $report->activities,
                        'parent_notes' => $report->parent_notes,
                        'homework' => $report->homework,
                        'has_photo' => $report->photo_path !== null,
                    ], JSON_THROW_ON_ERROR),
                    'ip_address' => $request->ip(),
                    'created_at' => now(),
                ]);
            });
        } catch (\Throwable $exception) {
            if ($newPhotoPath !== null) {
                Storage::disk('local')->delete($newPhotoPath);
            }

            throw $exception;
        }

        if (($newPhotoPath !== null || $removePhoto) && $previousPhotoPath !== null) {
            Storage::disk('local')->delete($previousPhotoPath);
        }

        return back()->with('success', 'Perubahan laporan sesi berhasil disimpan.');
    }

    public function storeAssessmentReport(Request $request, Assessment $assessment): RedirectResponse
    {
        return $this->saveAssessmentReport($request, $assessment, 'Laporan sesi assessment berhasil disimpan.');
    }

    public function updateAssessmentReport(Request $request, Assessment $assessment): RedirectResponse
    {
        return $this->saveAssessmentReport($request, $assessment, 'Perubahan laporan sesi assessment berhasil disimpan.');
    }

    private function saveAssessmentReport(Request $request, Assessment $assessment, string $message): RedirectResponse
    {
        abort_if($request->user()->hasRole('owner') && ! $request->user()->hasRole('therapist'), 403);

        $data = $request->validate([
            'activities' => ['nullable', 'string', 'max:5000'],
            'parent_notes' => ['nullable', 'string', 'max:3000'],
            'homework' => ['nullable', 'string', 'max:3000'],
        ]);

        DB::transaction(function () use ($request, $assessment, $data): void {
            $lockedAssessment = Assessment::query()->whereKey($assessment->id)->lockForUpdate()->firstOrFail();

            if ($request->user()->hasRole('therapist')
                && ! $request->user()->hasRole('owner')
                && $lockedAssessment->therapist()->value('user_id') !== $request->user()->id) {
                abort(403);
            }

            $lockedAssessment->update([
                'summary' => $data['activities'] ?? null,
                'chief_complaint' => $data['parent_notes'] ?? null,
                'referral_notes' => $data['homework'] ?? null,
                'status' => 'completed',
                'attendance_status' => 'present',
                'completed_at' => $lockedAssessment->completed_at ?? now(),
            ]);
        });

        return back()->with('success', $message);
    }

    public function photo(Request $request, Appointment $appointment): BinaryFileResponse
    {
        $report = $appointment->report()->where('status', 'submitted')->firstOrFail();

        if ($request->user()->hasRole('therapist')
            && ! $request->user()->hasRole('owner')
            && $appointment->therapist()->value('user_id') !== $request->user()->id) {
            abort(403);
        }

        abort_unless(
            $report->photo_path !== null && Storage::disk('local')->exists($report->photo_path),
            404,
        );

        $photoDisk = Storage::disk('local');

        while (ob_get_level() > 0 && ob_get_length() > 0) {
            ob_clean();
        }

        $response = response()->file($photoDisk->path($report->photo_path), [
            'Content-Type' => $photoDisk->mimeType($report->photo_path),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);

        $response->setPrivate();
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }

    /**
     * @return array{type: 'duration'|'legacy', id: int, patient_package_id: int}|null
     */
    private function findReportQuotaEntitlement(Appointment $appointment, bool $lockForUpdate = false): ?array
    {
        $durationMinutes = (int) round($appointment->starts_at->diffInMinutes($appointment->ends_at));
        $durationEntitlements = DB::table('duration_package_entitlements')
            ->join('patient_packages', 'patient_packages.id', '=', 'duration_package_entitlements.patient_package_id')
            ->where('patient_packages.patient_id', $appointment->patient_id)
            ->where('patient_packages.status', 'active')
            ->where('patient_packages.starts_at', '<=', $appointment->starts_at)
            ->where('patient_packages.expires_at', '>=', $appointment->starts_at)
            ->where('duration_package_entitlements.duration_minutes', $durationMinutes)
            ->where('duration_package_entitlements.remaining_sessions', '>', 0)
            ->orderByDesc('patient_packages.starts_at')
            ->select([
                'duration_package_entitlements.id',
                'duration_package_entitlements.remaining_sessions',
                'patient_packages.id as patient_package_id',
                'patient_packages.starts_at as package_starts_at',
                'patient_packages.expires_at as package_expires_at',
            ])
            ->when($lockForUpdate, fn ($query) => $query->lockForUpdate())
            ->get();

        foreach ($durationEntitlements as $entitlement) {
            if ($this->appointmentPositionInPackage($appointment, $entitlement->package_starts_at, $entitlement->package_expires_at, $durationMinutes, null) <= (int) $entitlement->remaining_sessions) {
                return [
                    'type' => 'duration',
                    'id' => (int) $entitlement->id,
                    'patient_package_id' => (int) $entitlement->patient_package_id,
                ];
            }
        }

        if ($durationEntitlements->isNotEmpty()) {
            return null;
        }

        $legacyEntitlements = DB::table('package_entitlements')
            ->join('patient_packages', 'patient_packages.id', '=', 'package_entitlements.patient_package_id')
            ->where('patient_packages.patient_id', $appointment->patient_id)
            ->where('patient_packages.status', 'active')
            ->where('patient_packages.starts_at', '<=', $appointment->starts_at)
            ->where('patient_packages.expires_at', '>=', $appointment->starts_at)
            ->where('package_entitlements.therapy_type_id', $appointment->therapy_type_id)
            ->where('package_entitlements.remaining_sessions', '>', 0)
            ->orderByDesc('patient_packages.starts_at')
            ->select([
                'package_entitlements.id',
                'package_entitlements.remaining_sessions',
                'patient_packages.id as patient_package_id',
                'patient_packages.starts_at as package_starts_at',
                'patient_packages.expires_at as package_expires_at',
            ])
            ->when($lockForUpdate, fn ($query) => $query->lockForUpdate())
            ->get();

        foreach ($legacyEntitlements as $entitlement) {
            if ($this->appointmentPositionInPackage($appointment, $entitlement->package_starts_at, $entitlement->package_expires_at, null, (int) $appointment->therapy_type_id) <= (int) $entitlement->remaining_sessions) {
                return [
                    'type' => 'legacy',
                    'id' => (int) $entitlement->id,
                    'patient_package_id' => (int) $entitlement->patient_package_id,
                ];
            }
        }

        return null;
    }

    /**
     * @return array{period: string, date: string, month: string, therapist_id: int|string, sort: string}
     */
    private function filters(Request $request): array
    {
        $validated = $request->validate([
            'period' => ['nullable', 'in:daily,weekly,monthly'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'month' => ['nullable', 'date_format:Y-m'],
            'therapist_id' => ['nullable', 'integer', 'exists:therapist_profiles,id'],
            'sort' => ['nullable', 'in:latest,therapist,patient'],
        ]);

        return [
            'period' => $validated['period'] ?? 'monthly',
            'date' => $validated['date'] ?? now('Asia/Jakarta')->toDateString(),
            'month' => $validated['month'] ?? now('Asia/Jakarta')->format('Y-m'),
            'therapist_id' => $validated['therapist_id'] ?? '',
            'sort' => $validated['sort'] ?? 'latest',
        ];
    }

    /**
     * @param  array{period: string, date: string, month: string, therapist_id: int|string, sort?: string}  $filters
     * @return Builder<Appointment>
     */
    private function filteredAppointments(array $filters, User $user): Builder
    {
        [$startsAt, $endsAt] = $this->periodRange($filters);
        $isOwnerOnly = $user->hasRole('owner') && ! $user->hasRole('therapist');

        return Appointment::query()
            ->where('starts_at', '>=', $startsAt)
            ->where('starts_at', '<', $endsAt)
            ->where(function (Builder $query): void {
                $query->where('starts_at', '<=', now())
                    ->orWhere('attendance_status', 'present')
                    ->orWhere('status', 'completed');
            })
            ->whereIn('status', ['scheduled', 'confirmed', 'in_progress', 'completed'])
            ->when($isOwnerOnly, function (Builder $query): void {
                $query->whereHas('report', fn (Builder $reportQuery) => $reportQuery->where('status', 'submitted'));
            })
            ->when($user->hasRole('therapist') && ! $user->hasRole('owner'), function (Builder $query) use ($user): void {
                $query->whereHas('therapist', fn (Builder $therapistQuery) => $therapistQuery->where('user_id', $user->id));
            })
            ->when($user->hasRole('owner') && $filters['therapist_id'] !== '', fn (Builder $query) => $query->where('therapist_profile_id', $filters['therapist_id']));
    }

    /**
     * @param  array{period: string, date: string, month: string, therapist_id: int|string, sort?: string}  $filters
     * @return Builder<Assessment>
     */
    private function filteredAssessments(array $filters, User $user): Builder
    {
        [$startsAt, $endsAt] = $this->periodRange($filters);

        return Assessment::query()
            ->whereHas('patient')
            ->whereNotNull('therapist_profile_id')
            ->whereIn('status', ['awaiting_payment', 'paid', 'scheduled', 'completed'])
            ->where(function (Builder $query): void {
                $query->whereNull('attendance_status')
                    ->orWhere('attendance_status', '!=', 'absent');
            })
            ->where(function (Builder $query) use ($startsAt, $endsAt): void {
                $query->where(function (Builder $scheduledQuery) use ($startsAt, $endsAt): void {
                    $scheduledQuery->where('scheduled_at', '>=', $startsAt)
                        ->where('scheduled_at', '<', $endsAt);
                })->orWhere(function (Builder $completedQuery) use ($startsAt, $endsAt): void {
                    $completedQuery->where('completed_at', '>=', $startsAt)
                        ->where('completed_at', '<', $endsAt);
                })->orWhere(function (Builder $fallbackQuery) use ($startsAt, $endsAt): void {
                    $fallbackQuery->whereNull('scheduled_at')
                        ->whereNull('completed_at')
                        ->where('created_at', '>=', $startsAt)
                        ->where('created_at', '<', $endsAt);
                });
            })
            ->when($user->hasRole('therapist') && ! $user->hasRole('owner'), function (Builder $query) use ($user): void {
                $query->whereHas('therapist', fn (Builder $therapistQuery) => $therapistQuery->where('user_id', $user->id));
            })
            ->when($user->hasRole('owner') && $filters['therapist_id'] !== '', fn (Builder $query) => $query->where('therapist_profile_id', $filters['therapist_id']));
    }

    /**
     * @return array<string, mixed>
     */
    private function transformAssessmentToSessionEntry(Assessment $assessment, bool $canEditReport): array
    {
        $startsAt = $assessment->scheduled_at ?? $assessment->completed_at ?? $assessment->created_at;
        $hasWrittenReport = filled($assessment->summary) || filled($assessment->chief_complaint) || filled($assessment->referral_notes);
        $isCompletedOrPresent = $assessment->status === 'completed' || $assessment->attendance_status === 'present';
        $serviceName = $assessment->sale?->lines->first()?->description ?? 'Assessment & Konsultasi';

        return [
            'id' => 'assessment-'.$assessment->id,
            'assessment_id' => $assessment->id,
            'is_assessment' => true,
            'patient_id' => $assessment->patient_id,
            'therapist_profile_id' => $assessment->therapist_profile_id,
            'starts_at' => $startsAt?->toIso8601String(),
            'status' => $assessment->status,
            'attendance_status' => $assessment->attendance_status,
            'patient' => $assessment->patient ? [
                'id' => $assessment->patient->id,
                'patient_code' => $assessment->patient->patient_code,
                'name' => $assessment->patient->name,
            ] : null,
            'therapy_type' => [
                'id' => 0,
                'code' => 'ASM',
                'name' => $serviceName,
            ],
            'therapist' => $assessment->therapist ? [
                'id' => $assessment->therapist->id,
                'user_id' => $assessment->therapist->user_id,
                'user' => $assessment->therapist->user ? [
                    'id' => $assessment->therapist->user->id,
                    'name' => $assessment->therapist->user->name,
                ] : null,
            ] : null,
            'room' => [
                'id' => 0,
                'name' => 'Sesi Assessment',
            ],
            'assessment' => in_array($assessment->status, ['scheduled', 'completed'], true) && $hasWrittenReport ? [
                'id' => $assessment->id,
                'patient_id' => $assessment->patient_id,
                'scheduled_at' => $assessment->scheduled_at?->toIso8601String(),
            ] : null,
            'can_submit_report' => $canEditReport && ! $hasWrittenReport,
            'report' => $hasWrittenReport ? [
                'status' => 'submitted',
                'activities' => $assessment->summary ?: $assessment->chief_complaint,
                'parent_notes' => $assessment->summary ? $assessment->chief_complaint : null,
                'homework' => $assessment->referral_notes,
                'submitted_at' => ($assessment->completed_at ?? $assessment->updated_at)?->toIso8601String(),
                'edited_at' => null,
                'edited_by' => null,
                'photo_url' => null,
            ] : ($isCompletedOrPresent && ! $canEditReport ? [
                'status' => 'submitted',
                'activities' => 'Sesi assessment telah dilaksanakan bersama terapis.',
                'parent_notes' => null,
                'homework' => null,
                'submitted_at' => ($assessment->completed_at ?? $assessment->updated_at ?? $startsAt)?->toIso8601String(),
                'edited_at' => null,
                'edited_by' => null,
                'photo_url' => null,
            ] : null),
        ];
    }

    /**
     * @param  array{period: string, date: string, month: string, therapist_id: int|string}  $filters
     * @return array{0: Carbon, 1: Carbon}
     */
    private function periodRange(array $filters): array
    {
        $startsAt = match ($filters['period']) {
            'weekly' => Carbon::parse($filters['date'], 'Asia/Jakarta')->startOfWeek(Carbon::MONDAY)->startOfDay(),
            'monthly' => Carbon::parse($filters['month'].'-01', 'Asia/Jakarta')->startOfMonth(),
            default => Carbon::parse($filters['date'], 'Asia/Jakarta')->startOfDay(),
        };
        $endsAt = match ($filters['period']) {
            'weekly' => $startsAt->copy()->addWeek(),
            'monthly' => $startsAt->copy()->addMonth(),
            default => $startsAt->copy()->addDay(),
        };

        return [$startsAt->copy()->utc(), $endsAt->copy()->utc()];
    }

    private function spreadsheetSafeText(?string $value): string
    {
        $value ??= '';

        return preg_match('/^(?:[\t\r]|\s*[=+\-@])/u', $value) === 1 ? "'{$value}" : $value;
    }

    private function appointmentPositionInPackage(
        Appointment $appointment,
        string $packageStartsAt,
        string $packageExpiresAt,
        ?int $durationMinutes,
        ?int $therapyTypeId,
    ): int {
        $appointments = Appointment::query()
            ->where('patient_id', $appointment->patient_id)
            ->whereIn('status', ['scheduled', 'confirmed', 'in_progress', 'completed'])
            ->where('starts_at', '>=', $packageStartsAt)
            ->where('starts_at', '<=', $packageExpiresAt)
            ->where(function (Builder $query) use ($appointment): void {
                $query->where('starts_at', '<', $appointment->starts_at)
                    ->orWhere(function (Builder $sameStartQuery) use ($appointment): void {
                        $sameStartQuery->where('starts_at', $appointment->starts_at)
                            ->where('id', '<=', $appointment->id);
                    });
            })
            ->whereDoesntHave('report', fn (Builder $query) => $query->where('status', 'submitted'))
            ->get(['id', 'therapy_type_id', 'starts_at', 'ends_at']);

        $matchingAppointments = $appointments->filter(function (Appointment $candidate) use ($durationMinutes, $therapyTypeId): bool {
            if ($durationMinutes !== null) {
                return (int) round($candidate->starts_at->diffInMinutes($candidate->ends_at)) === $durationMinutes;
            }

            return (int) $candidate->therapy_type_id === $therapyTypeId;
        });
        $currentAppointmentIsIncluded = $matchingAppointments->contains(fn (Appointment $candidate): bool => $candidate->id === $appointment->id);

        return $matchingAppointments->count() + ($currentAppointmentIsIncluded ? 0 : 1);
    }

    private function markPackageCompletedIfExhausted(int $patientPackageId): void
    {
        $remainingSessions = (int) DB::table('duration_package_entitlements')
            ->where('patient_package_id', $patientPackageId)
            ->sum('remaining_sessions');
        $remainingSessions += (int) DB::table('package_entitlements')
            ->where('patient_package_id', $patientPackageId)
            ->sum('remaining_sessions');

        if ($remainingSessions === 0) {
            DB::table('patient_packages')
                ->where('id', $patientPackageId)
                ->where('status', 'active')
                ->update(['status' => 'completed', 'updated_at' => now()]);
        }
    }
}
