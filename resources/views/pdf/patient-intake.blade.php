<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 18mm 18mm 22mm; }
        body { margin: 0; color: #111111; font-family: "DejaVu Sans", sans-serif; font-size: 10pt; line-height: 1.48; text-align: left; }
        .kop-surat { width: 100%; border-bottom: 3px double #111111; padding-bottom: 10px; margin-bottom: 12px; }
        .kop-surat td { vertical-align: middle; }
        .kop-logo { width: 75px; text-align: left; }
        .kop-logo img { width: 68px; height: auto; }
        .kop-text { text-align: center; padding-right: 68px; }
        .kop-title { font-size: 14pt; font-weight: bold; color: #111111; letter-spacing: 0.5px; }
        .kop-meta { font-size: 8pt; color: #333333; margin-top: 4px; line-height: 1.35; }
        .watermark { position: fixed; top: 32%; left: 10%; width: 80%; text-align: center; opacity: 0.08; z-index: -1000; }
        .watermark img { width: 380px; height: auto; }
        h1 { margin: 12px 0 3px; color: #111111; font-size: 18pt; line-height: 1.2; }
        .intro { margin: 0 0 12px; color: #444444; font-size: 9pt; }
        .patient-card { margin: 0 0 14px; padding: 11px 13px; border: 1px solid #d1d5db; border-left: 4px solid #111111; background: #f9fafb; }
        .eyebrow { margin-bottom: 3px; color: #444444; font-size: 8pt; font-weight: bold; letter-spacing: .6px; }
        .patient-name { color: #111111; font-size: 15pt; font-weight: bold; }
        .details { width: 100%; margin-top: 8px; border-collapse: collapse; table-layout: fixed; }
        .details td { width: 50%; padding: 6px 8px 4px 0; border-top: 1px solid #e5e7eb; vertical-align: top; }
        .detail-label { display: block; margin-bottom: 2px; color: #555555; font-size: 8pt; }
        .detail-value { color: #111111; font-size: 9pt; font-weight: bold; }
        h2 { margin: 14px 0 6px; padding-bottom: 4px; border-bottom: 1px solid #e5e7eb; color: #111111; font-size: 11.5pt; line-height: 1.25; }
        .entry { margin: 0 0 7px; padding: 7px 9px; border: 1px solid #e5e7eb; background: #ffffff; page-break-inside: avoid; }
        .entry-label { margin: 0 0 3px; color: #475569; font-size: 8.5pt; font-weight: bold; }
        .entry-copy { margin: 0; color: #111111; font-size: 9.5pt; line-height: 1.48; }
        .footer-note { margin-top: 18px; padding-top: 8px; border-top: 1px dashed #cbd5e1; color: #64748b; font-size: 8pt; text-align: right; }
    </style>
</head>
<body>
    <div class="watermark">
        <img src="{{ public_path('logo-klinik.png') }}" alt="Watermark">
    </div>

    <table class="kop-surat">
        <tr>
            <td class="kop-logo">
                <img src="{{ public_path('logo-klinik.png') }}" alt="Logo Klinik">
            </td>
            <td class="kop-text">
                <div class="kop-title">RUMAH TERAPI ANAK KASUARI CARE</div>
                <div class="kop-meta">
                    {{ config('clinic.address') }}<br>
                    Telp/WhatsApp: {{ config('clinic.phone') }} &bull; Email: {{ config('clinic.email') }}
                </div>
            </td>
        </tr>
    </table>

    <h1>Form Rekam Medis Pasien</h1>
    <p class="intro">Dokumen informasi rekam medis awal pasien dari formulir pendaftaran Google Form.</p>

    <div class="patient-card">
        <div class="eyebrow">INFORMASI FORM REKAM MEDIS</div>
        <div class="patient-name">{{ $childName }}</div>
        <table class="details">
            <tr>
                <td>
                    <span class="detail-label">Kode &amp; Profil Pasien</span>
                    <span class="detail-value">{{ $submission->patient ? $submission->patient->patient_code.' · '.$submission->patient->name : 'Belum ditautkan ke profil pasien' }}</span>
                </td>
                <td>
                    <span class="detail-label">Waktu Pengiriman Form</span>
                    <span class="detail-value">{{ $submission->submitted_at ? $submission->submitted_at->copy()->setTimezone('Asia/Jakarta')->format('d/m/Y H:i').' WIB' : 'Waktu tidak tersedia' }}</span>
                </td>
            </tr>
            <tr>
                <td>
                    <span class="detail-label">ID Respons</span>
                    <span class="detail-value">{{ $submission->response_id }}</span>
                </td>
                <td>
                    <span class="detail-label">Status Verifikasi</span>
                    <span class="detail-value">{{ ['pending' => 'Menunggu tinjauan', 'verified' => 'Terverifikasi', 'needs_review' => 'Perlu ditinjau'][$submission->verification_status] ?? $submission->verification_status }}</span>
                </td>
            </tr>
        </table>
    </div>

    @foreach ($sections as $section)
        <h2>{{ $section['title'] }}</h2>
        @foreach ($section['items'] as $item)
            <div class="entry">
                <p class="entry-label">{{ $item['label'] }}</p>
                <p class="entry-copy">{!! nl2br(e($item['value'])) !!}</p>
            </div>
        @endforeach
    @endforeach

    <div class="footer-note">
        Dicetak pada {{ now('Asia/Jakarta')->format('d/m/Y H:i') }} WIB &bull; Rumah Terapi Anak Kasuari Care
    </div>
</body>
</html>
