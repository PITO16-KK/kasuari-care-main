<?php

namespace App\Http\Controllers;

use App\Models\PatientIntakeSubmission;
use App\Models\PublicRegistration;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class GoogleFormRegistrationController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $configuredToken = config('services.google_forms.token');

        if (! is_string($configuredToken) || strlen($configuredToken) < 32) {
            return response()->json(['status' => 'error', 'message' => 'Webhook authentication is not configured.'], 503);
        }

        if (strlen($request->getContent()) > 262144) {
            return response()->json(['status' => 'error', 'message' => 'Request payload is too large.'], 413);
        }

        $receivedToken = $request->header('X-Webhook-Token') ?? $request->bearerToken();

        if (! is_string($receivedToken) || ! hash_equals($configuredToken, $receivedToken)) {
            return response()->json(['status' => 'error', 'message' => 'Token webhook tidak valid.'], 401);
        }

        $validated = $request->validate([
            'child_name' => ['nullable', 'string', 'max:160'],
            'birth_date' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:2000'],
            'email' => ['nullable', 'email', 'max:180'],
            'response_id' => ['nullable', 'string', 'max:255'],
            'submitted_at' => ['nullable', 'string', 'max:64'],
            'answers' => ['nullable', 'array', 'max:150'],
            'responses' => ['nullable', 'array', 'max:150'],
        ]);

        $payload = $request->all();
        $answers = $validated['answers'] ?? $validated['responses'] ?? $payload;

        $findAnswer = function (array $patterns) use ($answers): ?string {
            foreach ($answers as $question => $answer) {
                if (! is_string($question) || empty($answer)) {
                    continue;
                }
                foreach ($patterns as $pattern) {
                    if (preg_match($pattern, $question)) {
                        return is_array($answer) ? implode(', ', $answer) : trim((string) $answer);
                    }
                }
            }

            return null;
        };

        // Extract Child info
        $childName = Str::limit($findAnswer(['/nama\s*anak/i']) ?? $validated['child_name'] ?? 'Anak (Tanpa Nama)', 160, '');
        $rawBirthDate = $findAnswer(['/tanggal\s*lahir/i']) ?? $validated['birth_date'] ?? null;
        $birthDate = null;
        if ($rawBirthDate) {
            try {
                $birthDate = Carbon::parse($rawBirthDate)->format('Y-m-d');
            } catch (\Throwable) {
                $birthDate = null;
            }
        }

        $address = $findAnswer(['/alamat/i', '/tempat\s*tinggal/i']) ?? $validated['address'] ?? null;
        if ($address !== null) {
            $address = Str::limit($address, 2000, '');
        }

        // Extract Parent info
        $motherInfo = $findAnswer(['/nama\s*ibu/i']);
        $fatherInfo = $findAnswer(['/nama\s*ayah/i']);

        $parentName = 'Orang Tua / Wali';
        $parentRelation = 'guardian';

        if ($motherInfo) {
            $parts = explode(',', $motherInfo);
            $parentName = trim($parts[0]);
            $parentRelation = 'mother';
        } elseif ($fatherInfo) {
            $parts = explode(',', $fatherInfo);
            $parentName = trim($parts[0]);
            $parentRelation = 'father';
        }

        // Extract WhatsApp
        $whatsapp = null;
        $allText = ($motherInfo ?? '').' '.($fatherInfo ?? '').' '.json_encode($answers);
        if (preg_match('/(?:08|\+628|628)\d{8,13}/', $allText, $phoneMatch)) {
            $whatsapp = preg_replace('/\D/', '', $phoneMatch[0]);
            if (str_starts_with($whatsapp, '628')) {
                $whatsapp = '0'.substr($whatsapp, 2);
            }
        }

        // Extract Complaints & Summary
        $complaintParts = [];
        $diagnosis = $findAnswer(['/diagnosis/i']);
        if ($diagnosis) {
            $complaintParts[] = "Diagnosis: {$diagnosis}";
        }
        $speech = $findAnswer(['/kejelasan\s*bicara/i', '/masalah\s*komunikasi/i']);
        if ($speech) {
            $complaintParts[] = "Bicara/Komunikasi: {$speech}";
        }
        $perceived = $findAnswer(['/penyebab\s*masalah/i']);
        if ($perceived) {
            $complaintParts[] = "Keluhan orang tua: {$perceived}";
        }

        $complaint = $complaintParts !== []
            ? implode(' | ', $complaintParts)
            : 'Pendaftaran mandiri melalui Google Form Rekam Medis Anak';

        $submittedAt = now();
        if (! empty($validated['submitted_at'])) {
            try {
                $submittedAt = Carbon::parse($validated['submitted_at']);
            } catch (\Throwable) {
                $submittedAt = now();
            }
        }

        // 1. Save directly into public_registrations table (Pendaftaran Masuk)
        $registration = PublicRegistration::create([
            'child_name' => $childName,
            'birth_date' => $birthDate,
            'gender' => null,
            'parent_name' => Str::limit($parentName, 160, ''),
            'parent_relation' => $parentRelation,
            'whatsapp' => Str::limit($whatsapp ?? '-', 30, ''),
            'email' => $validated['email'] ?? null,
            'address' => $address,
            'complaint' => Str::limit($complaint, 3000, ''),
            'status' => 'new',
            'submitted_at' => $submittedAt,
        ]);

        // 2. Also save into patient_intake_submissions table (Form Intake Rekam Medis Detail)
        $intake = null;
        try {
            $otherAnswers = [];
            foreach ($answers as $q => $a) {
                if (is_string($q)) {
                    $otherAnswers[] = [
                        'question' => Str::limit($q, 500, ''),
                        'answer' => Str::limit(is_array($a) ? implode(', ', $a) : (string) $a, 20000, ''),
                    ];
                }
            }

            $intake = PatientIntakeSubmission::create([
                'source' => 'google_forms',
                'response_id' => $validated['response_id'] ?? ('GFORM-'.now()->timestamp.'-'.random_int(100, 999)),
                'submitted_at' => $submittedAt,
                'verification_status' => 'pending',
                'child_data' => [
                    'child_name' => $childName,
                    'birth_date' => $birthDate,
                    'current_address' => $address,
                ],
                'father_data' => [
                    'contact_details' => $fatherInfo,
                    'occupation' => $findAnswer(['/pekerjaan\s*ayah/i']),
                ],
                'mother_data' => [
                    'contact_details' => $motherInfo,
                    'occupation' => $findAnswer(['/pekerjaan\s*ibu/i']),
                ],
                'other_answers' => $otherAnswers,
            ]);
        } catch (\Throwable $exception) {
            Log::warning('Failed to mirror legacy Google Form registration into intake submission.', [
                'registration_id' => $registration->id,
                'error' => $exception->getMessage(),
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Data pendaftaran dari Google Form berhasil diterima dan masuk ke sistem Kasuari Care.',
            'registration_id' => $registration->id,
            'intake_id' => $intake?->id,
        ], 201);
    }
}
