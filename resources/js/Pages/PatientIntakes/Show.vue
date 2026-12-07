<script setup>
import { computed, ref, watch } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import { ArrowLeft, Banknote, CalendarClock, Check, ClipboardCheck, Download, FileText } from '@lucide/vue';
import MainLayout from '../../Layouts/MainLayout.vue';

const props = defineProps({
    submission: Object,
    canManage: Boolean,
    patients: { type: Array, default: () => [] },
    services: { type: Array, default: () => [] },
    therapists: { type: Array, default: () => [] },
    appointments: { type: Array, default: () => [] },
    scheduledAssessments: { type: Array, default: () => [] },
    patientAssessments: { type: Array, default: () => [] },
});

const responseGroups = [
    { key: 'mother_data', title: 'Data ibu', fields: [['contact_details', 'Nama, umur, pendidikan, dan WhatsApp ibu'], ['name', 'Nama ibu'], ['phone', 'Nomor telepon / WhatsApp ibu'], ['occupation', 'Pekerjaan ibu']] },
    { key: 'father_data', title: 'Data ayah', fields: [['contact_details', 'Nama, umur, pendidikan, dan WhatsApp ayah'], ['name', 'Nama ayah'], ['phone', 'Nomor telepon / WhatsApp ayah'], ['occupation', 'Pekerjaan ayah']] },
    { key: 'family_context', title: 'Keluarga dan lingkungan', fields: [['address', 'Alamat'], ['siblings', 'Saudara'], ['lives_with_parents', 'Tinggal dengan orang tua'], ['primary_companions', 'Teman aktivitas sehari-hari'], ['family_history', 'Riwayat keluarga'], ['referral_source', 'Sumber informasi/rujukan']] },
    { key: 'development_history', title: 'Perkembangan dan fungsi', fields: [['milestones', 'Catatan tumbuh kembang'], ['daily_language', 'Bahasa sehari-hari'], ['independence_skills', 'Kemandirian'], ['communicates_needs', 'Menyampaikan keinginan'], ['parent_perceived_causes', 'Dugaan orang tua tentang penyebab masalah'], ['concerns_first_noticed', 'Pertama kali masalah disadari'], ['previous_therapies', 'Riwayat terapi sebelumnya'], ['feeding', 'Masalah makan'], ['communication_and_storytelling', 'Komunikasi dan bercerita'], ['speech_clarity', 'Kejelasan bicara'], ['attention_duration', 'Lama fokus'], ['reading_and_writing', 'Membaca dan menulis'], ['understands_simple_instructions', 'Memahami perintah sederhana'], ['tantrums_and_triggers', 'Tantrum dan pemicu'], ['walking', 'Riwayat berjalan'], ['crawling', 'Riwayat merangkak']] },
    { key: 'health_history', title: 'Riwayat pemeriksaan dan kesehatan', fields: [['previous_exam', 'Pernah diperiksa dokter/psikolog'], ['previous_exam_provider', 'Tempat dan pemeriksa'], ['doctor_or_psychologist_diagnosis', 'Diagnosis dokter/psikolog'], ['medical_conditions', 'Riwayat penyakit'], ['allergies', 'Riwayat alergi']] },
];

const hasOtherAnswers = computed(() => Boolean(props.submission.other_answers?.length));

const visibleResponseGroups = computed(() => {
    if (hasOtherAnswers.value) {
        return [];
    }

    return responseGroups
        .map((group) => {
            const groupData = props.submission[group.key] ?? {};
            const knownKeys = new Set(group.fields.map(([key]) => key));
            const activeFields = group.fields.filter(([key]) => {
                if (['name', 'phone', 'address', 'milestones', 'allergies'].includes(key)) {
                    return hasValue(groupData[key]);
                }

                return true;
            });
            const extraFields = Object.keys(groupData)
                .filter((key) => !knownKeys.has(key) && hasValue(groupData[key]))
                .map((key) => [key, key.replace(/_/g, ' ')]);

            return {
                ...group,
                fields: [...activeFields, ...extraFields],
            };
        });
});

const childHeadingName = computed(() => {
    const directName = props.submission.child_data?.child_name
        || props.submission.child_data?.name
        || props.submission.patient?.name;

    if (directName) {
        return directName;
    }

    const fromOtherAnswers = (props.submission.other_answers ?? []).find(
        (entry) => /nama\s*anak/i.test(String(entry.question ?? '')) && hasValue(entry.answer)
    );

    return fromOtherAnswers?.answer || 'Nama anak belum diisi';
});

const statusLabels = {
    pending: 'Menunggu tinjauan',
    verified: 'Terverifikasi',
    needs_review: 'Perlu ditinjau',
};

function hasValue(value) {
    if (value === null || value === undefined || value === '') {
        return false;
    }

    if (Array.isArray(value)) {
        return value.length > 0;
    }

    return true;
}

function formatAnswer(value) {
    if (value === null || value === undefined || value === '') {
        return 'Tidak diisi';
    }

    if (Array.isArray(value)) {
        return value.length ? value.map((item) => String(item)).join(', ') : 'Tidak diisi';
    }

    if (typeof value === 'object') {
        return JSON.stringify(value);
    }

    return String(value);
}

function formatDate(value) {
    if (!value) {
        return 'Waktu tidak tersedia';
    }

    return new Intl.DateTimeFormat('id-ID', {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: 'Asia/Jakarta',
    }).format(new Date(value));
}

const assessmentForm = useForm({
    patient_id: props.submission.patient?.id ?? '',
    scheduled_at: '',
    service_catalog_id: props.services?.[0]?.id ?? '',
    therapist_profile_id: '',
    intake_submission_id: props.submission.id,
});
const scheduleDate = ref('');
const scheduleTime = ref('');

watch(() => props.submission.patient?.id, (newPatientId) => {
    if (newPatientId) {
        assessmentForm.patient_id = newPatientId;
    }
});

const selectedService = computed(() => props.services.find((service) => Number(service.id) === Number(assessmentForm.service_catalog_id)));
const money = (value) => new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(value ?? 0);

const busyTherapistIds = computed(() => {
    if (!assessmentForm.scheduled_at) {
        return new Set();
    }

    const intervalStart = Date.parse(assessmentForm.scheduled_at);
    const intervalEnd = intervalStart + 60 * 60000;

    if (!Number.isFinite(intervalStart)) {
        return new Set();
    }

    const conflictingTherapistIds = new Set();

    (props.appointments || []).forEach((appointment) => {
        if (!appointment.therapist_profile_id || appointment.status === 'cancelled') {
            return;
        }

        const appointmentStart = Date.parse(appointment.starts_at);
        const appointmentEnd = Date.parse(appointment.ends_at);

        if (appointmentStart < intervalEnd && appointmentEnd > intervalStart) {
            conflictingTherapistIds.add(Number(appointment.therapist_profile_id));
        }
    });

    (props.scheduledAssessments || []).forEach((assessment) => {
        if (!assessment.therapist_profile_id) {
            return;
        }

        const assessmentStart = Date.parse(assessment.scheduled_at);
        const assessmentEnd = assessmentStart + 60 * 60000;

        if (assessmentStart < intervalEnd && assessmentEnd > intervalStart) {
            conflictingTherapistIds.add(Number(assessment.therapist_profile_id));
        }
    });

    return conflictingTherapistIds;
});

const isTherapistBusy = (id) => busyTherapistIds.value.has(Number(id));
const selectedTherapistHasConflict = computed(() => isTherapistBusy(assessmentForm.therapist_profile_id));

watch([scheduleDate, scheduleTime], ([date, time]) => {
    assessmentForm.scheduled_at = date && isWibTime(time) ? jakartaDateTimeAsUtcIso(date, time) : '';
    if (assessmentForm.scheduled_at) {
        assessmentForm.clearErrors('scheduled_at');
    }
});

function isWibTime(value) {
    return /^([01]\d|2[0-3]):[0-5]\d$/.test(value);
}

function formatWibTimeInput(value) {
    const digits = String(value).replace(/\D/g, '').slice(0, 4);

    return digits.length > 2 ? `${digits.slice(0, 2)}:${digits.slice(2)}` : digits;
}

function updateScheduleTime(event) {
    scheduleTime.value = formatWibTimeInput(event.target.value);
}

function jakartaDateTimeAsUtcIso(date, time) {
    return new Date(`${date}T${time}:00+07:00`).toISOString();
}

function submitAssessmentSchedule() {
    if (!scheduleDate.value || !isWibTime(scheduleTime.value)) {
        assessmentForm.setError('scheduled_at', 'Isi tanggal dan jam format 24 jam, contoh 14:05 WIB.');
        return;
    }

    if (selectedTherapistHasConflict.value) {
        assessmentForm.setError('therapist_profile_id', 'Terapis ini sudah memiliki jadwal pada waktu tersebut.');
        return;
    }

    assessmentForm.scheduled_at = jakartaDateTimeAsUtcIso(scheduleDate.value, scheduleTime.value);
    assessmentForm.post('/assessments', {
        preserveScroll: true,
        onSuccess: () => {
            scheduleDate.value = '';
            scheduleTime.value = '';
            assessmentForm.therapist_profile_id = '';
            assessmentForm.scheduled_at = '';
        },
    });
}

function assessmentStatusLabel(status) {
    return {
        awaiting_payment: 'Menunggu pembayaran',
        paid: 'Lunas · hasil belum diisi',
        completed: 'Selesai',
        scheduled: 'Terjadwal',
    }[status] ?? status;
}
</script>

<template>
    <MainLayout>
        <div class="space-y-5">
            <header class="flex flex-col justify-between gap-3 sm:flex-row sm:items-end">
                <div>
                    <Link href="/patient-intakes" class="inline-flex min-h-9 items-center gap-2 text-xs font-semibold text-clinic-700 hover:text-clinic-900"><ArrowLeft :size="15" /> Kembali ke daftar intake</Link>
                    <p class="mt-3 text-xs font-bold uppercase tracking-wide text-clinic-600">Respons Google Form</p>
                    <h1 class="mt-1 text-2xl font-bold text-clinic-900">{{ childHeadingName }}</h1>
                    <p class="mt-2 break-all font-mono text-xs text-slate-500">ID respons: {{ submission.response_id }}</p>
                    <p class="mt-1 text-xs text-slate-500">Dikirim {{ formatDate(submission.submitted_at) }} · {{ submission.source }}</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <span class="inline-flex w-fit rounded-full px-3 py-1.5 text-xs font-semibold" :class="submission.verification_status === 'verified' ? 'bg-emerald-50 text-emerald-700' : submission.verification_status === 'needs_review' ? 'bg-amber-50 text-amber-700' : 'bg-slate-100 text-slate-600'">
                        {{ statusLabels[submission.verification_status] ?? submission.verification_status }}
                    </span>
                    <a :href="`/patient-intakes/${submission.id}/pdf`" target="_blank" rel="noopener" class="inline-flex min-h-10 items-center justify-center gap-2 rounded-lg border border-slate-200 bg-white px-3.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">
                        <FileText :size="15" /> Lihat PDF
                    </a>
                    <a :href="`/patient-intakes/${submission.id}/pdf?download=1`" class="inline-flex min-h-10 items-center justify-center gap-2 rounded-lg bg-clinic-700 px-4 text-xs font-semibold text-white hover:bg-clinic-900">
                        <Download :size="15" /> Unduh PDF Rekam Medis
                    </a>
                </div>
            </header>

            <section v-if="submission.patient" class="flex flex-col justify-between gap-3 rounded-xl border border-emerald-200 bg-emerald-50 p-4 sm:flex-row sm:items-center">
                <div>
                    <p class="text-[10px] font-bold uppercase tracking-wide text-emerald-800">Tertaut ke profil pasien</p>
                    <p class="mt-1 text-sm font-semibold text-emerald-950">{{ submission.patient.patient_code }} · {{ submission.patient.name }}</p>
                </div>
                <Link v-if="canManage" :href="`/patients?q=${submission.patient.patient_code}`" class="inline-flex min-h-10 items-center justify-center rounded-lg border border-emerald-300 bg-white px-4 text-xs font-semibold text-emerald-800 hover:bg-emerald-100">Buka data pasien</Link>
            </section>

            <section v-if="hasOtherAnswers" class="overflow-hidden rounded-xl border border-slate-200 bg-white">
                <div class="border-b border-slate-100 px-5 py-4">
                    <h2 class="text-sm font-bold text-clinic-900">Informasi pasien dari Google Form</h2>
                    <p class="mt-1 text-xs text-slate-500">Seluruh jawaban formulir rekam medis pasien yang dikirim melalui Google Form.</p>
                </div>
                <dl class="grid gap-x-6 gap-y-5 px-5 py-5 sm:grid-cols-2">
                    <div v-for="(answer, index) in submission.other_answers" :key="`${answer.question}-${index}`" class="min-w-0">
                        <dt class="text-[11px] font-semibold text-slate-500">{{ answer.question }}</dt>
                        <dd class="mt-1 whitespace-pre-wrap break-words text-sm leading-6 text-slate-800">{{ formatAnswer(answer.answer) }}</dd>
                    </div>
                </dl>
            </section>

            <section v-for="group in visibleResponseGroups" :key="group.key" class="overflow-hidden rounded-xl border border-slate-200 bg-white">
                <div class="border-b border-slate-100 px-5 py-4"><h2 class="text-sm font-bold text-clinic-900">{{ group.title }}</h2></div>
                <dl class="grid gap-x-6 gap-y-5 px-5 py-5 sm:grid-cols-2">
                    <div v-for="[key, label] in group.fields" :key="key" class="min-w-0">
                        <dt class="text-[11px] font-semibold text-slate-500">{{ label }}</dt>
                        <dd class="mt-1 whitespace-pre-wrap break-words text-sm leading-6 text-slate-800">{{ formatAnswer(submission[group.key]?.[key]) }}</dd>
                    </div>
                </dl>
            </section>

            <section class="overflow-hidden rounded-xl border border-slate-200 bg-white">
                <div class="border-b border-slate-100 px-5 py-4">
                    <div class="flex items-center gap-2.5">
                        <span class="grid size-9 place-items-center rounded-lg bg-clinic-50 text-clinic-700"><CalendarClock :size="18" /></span>
                        <div>
                            <h2 class="text-sm font-bold text-clinic-900">Jadwalkan sesi assessment pasien</h2>
                            <p class="mt-0.5 text-xs text-slate-500">Atur jadwal sesi assessment dan terapis pemeriksa langsung dari halaman rekam medis anak ini.</p>
                        </div>
                    </div>
                </div>

                <div class="p-5 sm:p-6">
                    <div v-if="patientAssessments.length" class="mb-6 space-y-2.5">
                        <h3 class="text-xs font-bold uppercase tracking-wide text-slate-500">Jadwal assessment tercatat</h3>
                        <div v-for="item in patientAssessments" :key="item.id" class="flex flex-col justify-between gap-3 rounded-lg border border-slate-200 bg-slate-50 p-3.5 sm:flex-row sm:items-center">
                            <div>
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="text-xs font-bold text-clinic-900">{{ item.sale?.lines?.[0]?.description || 'Layanan Assessment' }}</span>
                                    <span class="rounded-full px-2.5 py-0.5 text-[10px] font-semibold" :class="item.status === 'completed' ? 'bg-emerald-50 text-emerald-700' : item.status === 'paid' ? 'bg-sky-50 text-sky-700' : 'bg-amber-50 text-amber-800'">
                                        {{ assessmentStatusLabel(item.status) }}
                                    </span>
                                </div>
                                <p class="mt-1 text-xs text-slate-600">
                                    Jadwal: <strong>{{ formatDate(item.scheduled_at) }}</strong>
                                    <span v-if="item.therapist?.user?.name"> · Terapis: <strong>{{ item.therapist.user.name }}</strong></span>
                                </p>
                                <p v-if="item.sale" class="mt-0.5 text-[11px] text-slate-500">
                                    Invoice {{ item.sale.invoice_number }} · {{ money(item.sale.grand_total) }}
                                </p>
                            </div>
                            <div class="flex flex-wrap items-center gap-2">
                                <Link v-if="canManage && item.status === 'awaiting_payment' && item.sale" :href="`/sales/${item.sale.id}/receipt`" class="inline-flex min-h-9 items-center gap-1.5 rounded-lg border border-amber-200 bg-white px-3 text-xs font-semibold text-amber-800 hover:bg-amber-50">
                                    <Banknote :size="14" /> Catat pembayaran
                                </Link>
                                <Link v-if="item.status === 'paid'" :href="`/assessments/${item.id}/complete`" class="inline-flex min-h-9 items-center gap-1.5 rounded-lg border border-sky-200 bg-white px-3 text-xs font-semibold text-sky-800 hover:bg-sky-50">
                                    <ClipboardCheck :size="14" /> Isi hasil assessment
                                </Link>
                                <a v-if="['completed', 'scheduled'].includes(item.status)" :href="`/assessments/${item.id}/pdf`" target="_blank" rel="noopener" class="inline-flex min-h-9 items-center gap-1.5 rounded-lg border border-clinic-200 bg-white px-3 text-xs font-semibold text-clinic-800 hover:bg-clinic-50">
                                    <FileText :size="14" /> PDF Hasil
                                </a>
                            </div>
                        </div>
                    </div>

                    <form class="space-y-4" @submit.prevent="submitAssessmentSchedule">
                        <div class="grid gap-4 sm:grid-cols-2">
                            <label class="block text-xs font-semibold text-slate-700">
                                Pasien *
                                <input v-if="submission.patient" :value="`${submission.patient.patient_code} · ${submission.patient.name}`" type="text" readonly class="mt-1.5 min-h-11 w-full rounded-lg border border-slate-200 bg-slate-50 px-3 text-sm font-medium text-slate-700">
                                <select v-else v-model="assessmentForm.patient_id" class="mt-1.5 min-h-11 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm font-normal text-slate-800">
                                    <option value="">Otomatis gunakan data pasien dari form ini ({{ childHeadingName }})</option>
                                    <option v-for="patient in patients" :key="patient.id" :value="patient.id">{{ patient.patient_code }} · {{ patient.name }}</option>
                                </select>
                                <span v-if="assessmentForm.errors.patient_id" class="mt-1 block text-xs text-rose-700">{{ assessmentForm.errors.patient_id }}</span>
                            </label>

                            <label class="block text-xs font-semibold text-slate-700">
                                Layanan assessment *
                                <select v-model="assessmentForm.service_catalog_id" class="mt-1.5 min-h-11 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm font-normal text-slate-800" required>
                                    <option value="">Pilih layanan</option>
                                    <option v-for="service in services" :key="service.id" :value="service.id">{{ service.name }} · {{ money(service.price) }}</option>
                                </select>
                                <span v-if="assessmentForm.errors.service_catalog_id" class="mt-1 block text-xs text-rose-700">{{ assessmentForm.errors.service_catalog_id }}</span>
                            </label>

                            <label class="block text-xs font-semibold text-slate-700 sm:col-span-2">
                                Terapis sesi assessment *
                                <select v-model="assessmentForm.therapist_profile_id" class="mt-1.5 min-h-11 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm font-normal text-slate-800" required :disabled="!therapists.length">
                                    <option value="">Pilih terapis</option>
                                    <option v-for="therapist in therapists" :key="therapist.id" :value="therapist.id" :disabled="isTherapistBusy(therapist.id)">
                                        {{ therapist.user?.name || 'Terapis' }} · {{ therapist.specialty || 'Terapis' }}{{ isTherapistBusy(therapist.id) ? ' (sudah terjadwal)' : '' }}
                                    </option>
                                </select>
                                <span v-if="assessmentForm.errors.therapist_profile_id" class="mt-1 block text-xs text-rose-700">{{ assessmentForm.errors.therapist_profile_id }}</span>
                            </label>

                            <label class="block text-xs font-semibold text-slate-700">
                                Tanggal assessment *
                                <input v-model="scheduleDate" type="date" class="mt-1.5 min-h-11 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm font-normal text-slate-800" required>
                            </label>

                            <label class="block text-xs font-semibold text-slate-700">
                                Jam assessment (WIB, 24 jam) *
                                <input v-model="scheduleTime" type="text" inputmode="numeric" autocomplete="off" maxlength="5" pattern="([01][0-9]|2[0-3]):[0-5][0-9]" placeholder="14:05" title="Gunakan format 24 jam, contoh 14:05" class="mt-1.5 min-h-11 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm font-normal text-slate-800" required @input="updateScheduleTime">
                                <span class="mt-1 block text-[10px] font-normal text-slate-500">Format HH:MM (60 menit per sesi), contoh 14:05.</span>
                            </label>
                            <span v-if="assessmentForm.errors.scheduled_at" role="alert" class="block text-xs text-rose-700 sm:col-span-2">{{ assessmentForm.errors.scheduled_at }}</span>
                        </div>

                        <div v-if="selectedTherapistHasConflict" role="alert" class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">
                            Terapis ini sudah memiliki jadwal terapi atau assessment lain pada waktu tersebut. Silakan pilih waktu atau terapis lain.
                        </div>

                        <div v-if="selectedService" class="rounded-lg border border-clinic-100 bg-clinic-50 px-4 py-3">
                            <p class="text-xs font-bold text-clinic-900">Tagihan assessment</p>
                            <p class="mt-1 text-sm font-semibold text-clinic-800">{{ selectedService.name }} · {{ money(selectedService.price) }}</p>
                            <p v-if="selectedService.description" class="mt-1 text-xs leading-5 text-clinic-700">{{ selectedService.description }}</p>
                        </div>

                        <div class="flex justify-end">
                            <button :disabled="assessmentForm.processing || !services.length || !therapists.length || selectedTherapistHasConflict" class="inline-flex min-h-11 items-center justify-center gap-2 rounded-lg bg-clinic-700 px-5 text-xs font-semibold text-white hover:bg-clinic-900 disabled:cursor-not-allowed disabled:opacity-60">
                                <CalendarClock :size="15" />
                                {{ assessmentForm.processing ? 'Membuat jadwal & tagihan...' : 'Jadwalkan sesi assessment' }}
                            </button>
                        </div>
                    </form>
                </div>
            </section>
        </div>
    </MainLayout>
</template>
