@php
    $tgl = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->locale('id')->translatedFormat('d F Y') : '-';
    $inap = $resume->type === \App\Models\MedicalResume::TYPE_INPATIENT;
    $c = $d['clinic'];
    $p = $d['patient'];
    $v = $d['visit'];
    $teks = fn ($label, $value) => $value
        ? '<div class="sec"><h2>' . e($label) . '</h2><p>' . nl2br(e($value)) . '</p></div>' : '';
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<style>
    @page { margin: 14mm 16mm 18mm; }
    * { box-sizing: border-box; }
    body { font-family: "DejaVu Sans", sans-serif; font-size: 9pt; line-height: 1.2; color: #111827; margin: 0; }
    table { width: 100%; border-collapse: collapse; }
    td, th { vertical-align: top; text-align: left; }
    .head { border-bottom: 1.5pt solid #1d4ed8; padding-bottom: 6pt; }
    .head img { max-height: 44pt; max-width: 80pt; }
    .head .n { font-size: 14pt; font-weight: bold; }
    .muted { color: #4b5563; font-size: 8pt; }
    h1 { font-size: 13pt; text-align: center; margin: 10pt 0 0; letter-spacing: .5pt; }
    .no { text-align: center; margin: 0 0 8pt; }
    .id { background: #f3f6fb; }
    .id td { padding: 2pt 6pt; }
    .id .l { width: 15%; color: #4b5563; }
    .id .r { width: 37%; font-weight: bold; }
    .sec { margin-top: 6pt; }
    h2 { font-size: 9pt; color: #1d4ed8; margin: 0 0 2pt; }
    p { margin: 0; }
    .grid th { background: #eef2f9; font-size: 8pt; padding: 2.5pt 5pt; border: .5pt solid #d1d9e6; }
    .grid td { padding: 2.5pt 5pt; border: .5pt solid #d1d9e6; }
    .alert { border: .8pt solid #dc2626; color: #991b1b; padding: 3pt 6pt; margin-top: 7pt; }
    .sign { margin-top: 14pt; page-break-inside: avoid; }
    .sign .img { height: 52pt; }
    .sign .img img { max-height: 52pt; max-width: 150pt; }
    .foot { position: fixed; bottom: -11mm; left: 0; right: 0; font-size: 7pt; color: #6b7280; border-top: .5pt solid #d1d9e6; padding-top: 3pt; }
</style>
</head>
<body>
<div class="foot">{{ $resume->resume_number }}{{ $resume->version > 1 ? ' versi ' . $resume->version : '' }} · {{ $c['name'] }} · Dokumen rahasia, hanya untuk pasien dan pihak yang berwenang.</div>

<table class="head"><tr>
    @if ($logo)<td style="width: 90pt"><img src="{{ $logo }}" alt=""></td>@endif
    <td>
        <div class="n">{{ $c['name'] }}</div>
        <div class="muted">
            {{ $c['address'] }}
            @if ($c['phone'] || $c['email'])<br>{{ implode(' · ', array_filter([$c['phone'] ? 'Telp ' . $c['phone'] : null, $c['email']])) }}@endif
            @if ($c['license_number'])<br>Izin klinik: {{ $c['license_number'] }}@endif
        </div>
    </td>
</tr></table>

<h1>RESUME MEDIS {{ $inap ? 'RAWAT INAP' : 'RAWAT JALAN' }}</h1>
<p class="no muted">No. {{ $resume->resume_number }}@if ($resume->version > 1) · Versi {{ $resume->version }} (menggantikan versi sebelumnya)@endif</p>

<table class="id">
    <tr><td class="l">Nama</td><td class="r">{{ $p['name'] }}</td><td class="l">{{ $inap ? 'Masuk' : 'Tanggal' }}</td><td class="r">{{ $tgl($v['date']) }}</td></tr>
    <tr><td class="l">No. RM</td><td class="r">{{ $p['medical_record_number'] }}</td><td class="l">{{ $inap ? 'Pulang' : 'Kunjungan' }}</td><td class="r">{{ $inap ? $tgl($v['end_date'] ?? null) : $v['number'] }}</td></tr>
    <tr><td class="l">Tanggal lahir</td><td class="r">{{ $tgl($p['birth_date']) }}</td><td class="l">{{ $inap ? 'Ruang' : 'Poli' }}</td><td class="r">{{ $v['unit'] ?: '-' }}{{ $v['online'] ? ' (konsultasi online)' : '' }}</td></tr>
    <tr><td class="l">Jenis kelamin</td><td class="r">{{ $p['gender'] }}</td><td class="l">Dokter</td><td class="r">{{ $v['doctor'] ?: $resume->doctor_name }}</td></tr>
    @if ($p['address'])<tr><td class="l">Alamat</td><td colspan="3">{{ $p['address'] }}</td></tr>@endif
</table>

@if ($d['allergies'])<div class="{{ preg_match('/^(tidak( ada)?|nihil|-+|none|no)\.?$/i', $d['allergies']) ? 'sec' : 'alert' }}"><b>Alergi:</b> {{ $d['allergies'] }}</div>@endif

{!! $teks($inap ? 'Alasan dirawat dan riwayat penyakit' : 'Keluhan dan riwayat penyakit', $d['anamnesis']) !!}

@if ($d['vitals'])
<div class="sec"><h2>{{ $inap ? 'Tanda vital terakhir' : 'Tanda vital' }}</h2>
<p>{{ collect($d['vitals'])->map(fn ($x) => $x['label'] . ' ' . $x['value'])->implode(' · ') }}</p></div>
@endif

{!! $teks('Hasil pemeriksaan', $d['findings']) !!}

@if ($d['results'])
<div class="sec"><h2>Pemeriksaan penunjang</h2>
<table class="grid"><tr><th>Pemeriksaan</th><th>Hasil</th><th>Rujukan</th></tr>
@foreach ($d['results'] as $r)<tr><td>{{ $r['name'] }}</td><td>{{ $r['value'] }}</td><td>{{ $r['reference'] ?: '-' }}</td></tr>@endforeach
</table></div>
@endif

@if ($d['diagnoses'])
<div class="sec"><h2>Diagnosis</h2>
@foreach ($d['diagnoses'] as $x)<p>{{ $x['primary'] ? 'Utama' : 'Sekunder' }}: <b>{!! nl2br(e($x['name'])) !!}</b>{{ $x['code'] ? " ({$x['code']})" : '' }}</p>@endforeach
</div>
@endif

{!! $teks($inap ? 'Ringkasan perawatan' : 'Penanganan', $d['treatment']) !!}

@if ($d['procedures'])
<div class="sec"><h2>Tindakan</h2>
<p>{{ collect($d['procedures'])->map(fn ($x) => $x['name'] . ($x['quantity'] > 1 ? " ({$x['quantity']}x)" : ''))->implode('; ') }}</p></div>
@endif

@if ($d['medicines'])
<div class="sec"><h2>{{ $inap ? 'Obat selama perawatan' : 'Obat' }}</h2>
<table class="grid"><tr><th style="width: 38%">Nama obat</th><th style="width: 12%">Jumlah</th>@unless ($inap)<th>Aturan pakai</th>@endunless</tr>
@foreach ($d['medicines'] as $m)<tr><td>{{ $m['name'] }}</td><td>{{ $m['quantity'] }}</td>@unless ($inap)<td>{{ $m['usage'] ?: '-' }}</td>@endunless</tr>@endforeach
</table></div>
@endif

{!! $teks('Kondisi saat pulang', $d['condition']) !!}
{!! $teks('Anjuran', $d['advice']) !!}
@if ($d['follow_up_date']){!! $teks('Kontrol kembali', $tgl($d['follow_up_date'])) !!}@endif

<table class="sign"><tr>
    <td style="width: 70pt"><img src="{{ $qr }}" style="width: 62pt; height: 62pt" alt=""></td>
    <td style="width: 45%" class="muted">Pindai QR untuk memeriksa keaslian dokumen ini.<br><br>Ditandatangani secara elektronik pada<br>{{ $resume->signed_at->locale('id')->translatedFormat('d F Y, H:i T') }}</td>
    <td style="text-align: center">
        <div>Dokter pemeriksa,</div>
        <div class="img"><img src="data:image/jpeg;base64,{{ $resume->signature_image }}" alt=""></div>
        <div><b>{{ $resume->doctor_name }}</b></div>
        <div class="muted">SIP {{ $resume->sip_number }}</div>
    </td>
</tr></table>
</body>
</html>
