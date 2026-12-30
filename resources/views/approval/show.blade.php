@extends('layouts.public')

@section('title', 'Persetujuan Pengajuan')

@section('content')
<section class="card">
    <header class="card-header">
        <p class="eyebrow">Persetujuan Atasan</p>
        <h1>Tinjau {{ $type === 'recruitment' ? 'Pengajuan Rekrutmen (Manpower)' : ($type === 'selfie_attendance' ? 'Absensi Selfie Karyawan' : 'Pengajuan ' . strtoupper($type)) }}</h1>
        <p class="header-text">Berikan keputusan sebelum link kedaluwarsa.</p>
    </header>
    <div class="card-body">
        <div class="employee">
            <p class="label">{{ $type === 'recruitment' ? 'Diajukan Oleh' : 'Karyawan' }}</p>
            <p class="value">
                @if($type === 'selfie_attendance')
                    {{ $request->karyawan?->nama_karyawan ?: ($request->user?->name ?: $request->karyawan_nik) }}
                    <span style="display:block; margin-top:2px; font-size:13px; font-weight:500; color:#64748b;">
                        {{ $request->karyawan_nik }} · {{ $request->karyawan?->jabatan ?: ($request->karyawan?->posisi_title ?: ($request->karyawan?->posisi ?: 'Karyawan')) }} · {{ $request->karyawan?->departement ?: ($request->karyawan?->divisi ?: '-') }}
                    </span>
                @elseif($type === 'recruitment')
                    @php
                        $requesterPos = trim(implode(' ', array_filter([
                            $request->requester?->posisi_level,
                            $request->requester?->posisi_title ?: $request->requester?->jabatan,
                        ])));
                        $requesterOrg = trim(implode(' / ', array_filter([
                            $request->requester?->departement,
                            $request->requester?->unit,
                        ])));
                        $requesterMeta = implode(' · ', array_filter([$requesterPos, $requesterOrg]));
                    @endphp
                    {{ $request->requester?->nama_karyawan ?: ($request->user?->name ?: $request->requester_nik) }}
                    @if($requesterMeta !== '')
                        <span style="display:block; margin-top:2px; font-size:13px; font-weight:500; color:#64748b;">
                            {{ $requesterMeta }}
                        </span>
                    @endif
                @else
                    {{ $request->requester?->nama_karyawan ?: ($request->user?->name ?: $request->requester_nik) }}
                @endif
            </p>
        </div>
        <div class="details">
            @if($type === 'leave')
                <div class="detail"><p class="label">Jenis Cuti</p><p class="value">{{ \App\Models\LeaveRequest::LEAVE_TYPES[$request->leave_type] ?? $request->leave_type }}</p></div>
                <div class="detail"><p class="label">Periode</p><p class="value">{{ \Carbon\Carbon::parse($request->start_date)->isoFormat('D MMM YYYY') }} - {{ \Carbon\Carbon::parse($request->end_date)->isoFormat('D MMM YYYY') }}</p></div>
                @if($request->reason)<div class="detail"><p class="label">Keterangan</p><div class="value-multiline">{{ trim($request->reason) }}</div></div>@endif
            @elseif($type === 'ph')
                <div class="detail"><p class="label">Hari Libur</p><p class="value">{{ $request->holiday->name }} - {{ \Carbon\Carbon::parse($request->holiday->holiday_date)->isoFormat('D MMM YYYY') }}</p></div>
                <div class="detail"><p class="label">Tanggal Pengganti</p><p class="value">{{ \Carbon\Carbon::parse($request->claim_date)->isoFormat('D MMM YYYY') }}</p></div>
            @elseif($type === 'permission')
                <div class="detail"><p class="label">Jenis</p><p class="value">{{ $request->type === 'sakit' ? 'Sakit' : 'Izin Tidak Masuk' }}</p></div>
                <div class="detail"><p class="label">Tanggal</p><p class="value">{{ \Carbon\Carbon::parse($request->date)->isoFormat('D MMM YYYY') }}</p></div>
                @if($request->reason)<div class="detail"><p class="label">Alasan</p><div class="value-multiline">{{ trim($request->reason) }}</div></div>@endif
            @elseif($type === 'overtime')
                <div class="detail"><p class="label">Tanggal Lembur</p><p class="value">{{ \Carbon\Carbon::parse($request->date)->isoFormat('D MMM YYYY') }}</p></div>
                <div class="detail"><p class="label">Jam Lembur</p><p class="value">{{ $request->start_time }} - {{ $request->end_time }}</p></div>
                @if($request->reason)<div class="detail"><p class="label">Pekerjaan / Alasan</p><div class="value-multiline">{{ trim($request->reason) }}</div></div>@endif
            @elseif($type === 'extra_off')
                <div class="detail"><p class="label">Tanggal Extra Off</p><p class="value">{{ \Carbon\Carbon::parse($request->claim_date)->isoFormat('D MMM YYYY') }}</p></div>
                @if($request->notes)<div class="detail"><p class="label">Keterangan</p><div class="value-multiline">{{ trim($request->notes) }}</div></div>@endif
            @elseif($type === 'recruitment')
                @php
                    $approvalStepLabel = match ($request->approval_step) {
                        'supervisor' => 'Atasan Langsung',
                        'manager' => 'Manager Departemen',
                        'gm' => 'General Manager (GM)',
                        'hrbp' => 'Manager HRBP',
                        default => strtoupper((string) $request->approval_step),
                    };
                @endphp
                <div class="detail-row">
                    <div class="detail"><p class="label">Posisi (Title)</p><p class="value">{{ $request->title }}</p></div>
                    <div class="detail"><p class="label">Level</p><p class="value">{{ $request->position_level ?: '-' }}</p></div>
                </div>
                <div class="detail-row">
                    <div class="detail"><p class="label">Departemen</p><p class="value">{{ $request->department ?: '-' }}</p></div>
                    <div class="detail"><p class="label">Unit</p><p class="value">{{ $request->unit ?: '-' }}</p></div>
                </div>
                <div class="detail-row">
                    <div class="detail"><p class="label">Jumlah Dibutuhkan</p><p class="value">{{ $request->quantity }} Orang</p></div>
                    <div class="detail"><p class="label">Status Kerja &amp; Jenis</p><p class="value">{{ strtoupper($request->employment_status ?: 'PKWT') }} · {{ $request->hiring_type === 'replacement' ? 'Replacement' : 'New Hiring' }}</p></div>
                </div>
                @if($request->hiring_type === 'replacement')
                    <div class="detail"><p class="label">Menggantikan</p><p class="value">{{ $request->replaced_employee_name }} ({{ $request->replaced_employee_position }})</p></div>
                @endif
                @if($request->direct_report_name)
                    <div class="detail-row">
                        <div class="detail"><p class="label">Direct Report</p><p class="value">{{ $request->direct_report_name }}</p></div>
                        <div class="detail"><p class="label">Tanggal Pengajuan</p><p class="value">{{ \Carbon\Carbon::parse($request->request_date ?: $request->created_at)->isoFormat('D MMM YYYY') }}</p></div>
                    </div>
                @else
                    <div class="detail"><p class="label">Tanggal Pengajuan</p><p class="value">{{ \Carbon\Carbon::parse($request->request_date ?: $request->created_at)->isoFormat('D MMM YYYY') }}</p></div>
                @endif
                @if(is_array($request->subordinates) && count($request->subordinates) > 0)
                    @php
                        $subNames = array_map(fn($s) => is_array($s) ? ($s['nama_karyawan'] ?? $s['nama'] ?? '') : (string)$s, $request->subordinates);
                    @endphp
                    <div class="detail"><p class="label">Subordinate</p><p class="value">{{ implode(', ', array_filter($subNames)) }}</p></div>
                @endif
                <div class="detail">
                    <p class="label">Tahap Persetujuan</p>
                    <span class="step-badge">{{ $approvalStepLabel }}</span>
                </div>
                @if($request->description)
                    <div class="detail">
                        <p class="label">Alasan Kebutuhan</p>
                        <div class="value-multiline">{{ trim($request->description) }}</div>
                    </div>
                @endif
                @if($request->jobdesc)
                    <div class="detail">
                        <p class="label">Jobdesc (Deskripsi Pekerjaan)</p>
                        <div class="value-multiline">{{ trim($request->jobdesc) }}</div>
                    </div>
                @endif
                @if($request->job_requirement)
                    <div class="detail">
                        <p class="label">Job Requirement (Kualifikasi)</p>
                        <div class="value-multiline">{{ trim($request->job_requirement) }}</div>
                    </div>
                @endif
            @elseif($type === 'selfie_attendance')
                @php
                    $isPulang = strtolower((string) $request->attendance_type) === 'pulang';
                    $typeLabel = $isPulang ? 'Absen Pulang (Selfie)' : 'Absen Masuk (Selfie)';
                    $latStr = number_format((float) $request->latitude, 7, '.', '');
                    $lngStr = number_format((float) $request->longitude, 7, '.', '');
                    $mapsUrl = "https://www.google.com/maps?q={$latStr},{$lngStr}";
                    $embedUrl = "https://maps.google.com/maps?q={$latStr},{$lngStr}&hl=id&z=18&output=embed";
                    $distanceLabel = $request->distance_meters !== null
                        ? ($request->distance_meters >= 1000
                            ? number_format($request->distance_meters / 1000, 2, ',', '.') . ' km dari kantor'
                            : number_format($request->distance_meters, 0, ',', '.') . ' m dari kantor')
                        : '-';
                @endphp
                <div class="detail" style="text-align:center;">
                    <p class="label" style="text-align:left; margin-bottom:10px;">Foto Selfie Absensi</p>
                    <img
                        src="{{ route('approval.photo', $request->approval_token) }}"
                        alt="Foto Selfie Karyawan"
                        style="width:100%; max-width:340px; max-height:420px; object-fit:cover; border-radius:14px; border:1px solid #cbd5e1; background:#0f172a;"
                    />
                </div>
                <div class="detail">
                    <p class="label">Tipe &amp; Waktu Absen</p>
                    <p class="value">{{ $typeLabel }} · {{ $request->scan_date?->locale('id')->translatedFormat('l, d M Y H:i:s') }} WIB</p>
                    @if($request->approval_code)
                        <p style="margin:4px 0 0; font-size:12px; color:#64748b;">Kode: <strong>{{ $request->approval_code }}</strong></p>
                    @endif
                </div>
                <div class="detail" style="border-color:#bfdbfe; background:#eff6ff;">
                    <p class="label" style="color:#1d4ed8;">Catatan / Lokasi Kunjungan</p>
                    <p class="value" style="font-weight:600; white-space:pre-line;">{{ $request->visit_note ?: '-' }}</p>
                </div>
                <div class="detail">
                    <p class="label">Lokasi Akurat GPS</p>
                    @if($request->location_address)
                        <p class="value" style="margin-bottom:6px;">{{ $request->location_address }}</p>
                    @endif
                    <p style="margin:0 0 8px; font-size:12px; color:#475569;">
                        Koordinat: <strong style="font-family:monospace;">{{ $latStr }}, {{ $lngStr }}</strong> · Jarak: <strong>{{ $distanceLabel }}</strong>
                    </p>
                    <div style="overflow:hidden; border-radius:12px; border:1px solid #cbd5e1; margin-bottom:10px;">
                        <iframe
                            src="{{ $embedUrl }}"
                            title="Peta Lokasi Absensi Selfie"
                            style="display:block; width:100%; height:230px; border:0;"
                            loading="lazy"
                            referrerpolicy="no-referrer-when-downgrade"
                        ></iframe>
                    </div>
                    <a
                        href="{{ $mapsUrl }}"
                        target="_blank"
                        rel="noopener noreferrer"
                        style="display:inline-block; padding:8px 14px; border-radius:10px; background:#0f4c81; color:#fff; font-size:12px; font-weight:700; text-decoration:none;"
                    >
                        Buka Pin Lokasi di Google Maps ↗
                    </a>
                </div>
            @endif
        </div>
        <div class="notice">
            @if($type === 'selfie_attendance')
                Jika <strong>Disetujui</strong>, jam absen asli karyawan otomatis masuk ke rekap absensi. Jika <strong>Ditolak</strong>, absensi ini tidak akan dimasukkan ke rekap absensi.
            @else
                Keputusan bersifat final. Pastikan data pengajuan sudah benar sebelum melanjutkan.
            @endif
        </div>
        @if($type === 'selfie_attendance')
            <div style="margin-bottom:14px;">
                <label for="reject-reason-input" class="label" style="display:block; margin-bottom:6px;">Alasan Penolakan (opsional jika ditolak)</label>
                <textarea
                    id="reject-reason-input"
                    rows="2"
                    placeholder="Contoh: Lokasi tidak sesuai area kunjungan canvassing..."
                    style="width:100%; padding:10px 12px; border:1px solid #cbd5e1; border-radius:12px; font-family:inherit; font-size:13px;"
                    oninput="document.getElementById('reject-reason-hidden').value = this.value"
                ></textarea>
            </div>
        @endif
        <div class="actions">
            <form method="POST" action="{{ route('approval.reject', $request->approval_token) }}" onsubmit="return confirm('Tolak pengajuan ini?')">
                @csrf
                @if($type === 'selfie_attendance')
                    <input type="hidden" name="reason" id="reject-reason-hidden" value="">
                @endif
                <button class="button reject" type="submit">Tolak</button>
            </form>
            <form method="POST" action="{{ route('approval.approve', $request->approval_token) }}" onsubmit="return confirm('Setujui pengajuan ini?')">@csrf<button class="button approve" type="submit">Setujui</button></form>
        </div>
    </div>
    <footer class="card-footer">Link ini berlaku selama {{ config('services.public_approval.expires_hours', 72) }} jam dan hanya dapat digunakan satu kali.</footer>
</section>
@endsection
