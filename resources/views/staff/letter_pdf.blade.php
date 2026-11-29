<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>{{ $typeLabel }} - {{ $letter->letter_number }}</title>
    <style>
        body {
            font-family: DejaVu Sans, Arial, sans-serif;
            font-size: 11.5px;
            color: #1f2937;
            line-height: 1.6;
            margin: 28px 36px;
        }
        .header {
            border-bottom: 2px solid #0f172a;
            padding-bottom: 12px;
            margin-bottom: 22px;
        }
        .company {
            font-size: 16px;
            font-weight: bold;
            letter-spacing: 0.4px;
            color: #0f172a;
        }
        .company-sub {
            font-size: 10px;
            color: #475569;
            margin-top: 2px;
        }
        .title-block {
            text-align: center;
            margin-bottom: 22px;
        }
        .title {
            font-size: 14px;
            font-weight: bold;
            text-transform: uppercase;
            text-decoration: underline;
            margin: 0;
        }
        .letter-no {
            font-size: 11px;
            color: #475569;
            margin-top: 4px;
        }
        table.info {
            width: 100%;
            border-collapse: collapse;
            margin: 14px 0 18px 0;
        }
        table.info td {
            padding: 5px 4px;
            vertical-align: top;
        }
        table.info td.label {
            width: 34%;
            color: #475569;
        }
        table.info td.sep {
            width: 4%;
        }
        table.info td.value {
            font-weight: bold;
            color: #0f172a;
        }
        .paragraph {
            text-align: justify;
            margin-bottom: 12px;
        }
        .signature {
            margin-top: 34px;
            width: 46%;
            margin-left: auto;
            text-align: left;
        }
        .signature-box {
            margin-top: 10px;
            margin-bottom: 10px;
            padding: 8px 10px;
            border: 1px dashed #94a3b8;
            background: #f8fafc;
            font-size: 9.5px;
            color: #334155;
        }
        .footer {
            margin-top: 36px;
            padding-top: 10px;
            border-top: 1px solid #e2e8f0;
            font-size: 9.5px;
            color: #64748b;
        }
        .code {
            font-family: DejaVu Sans Mono, monospace;
            font-weight: bold;
            color: #0f172a;
        }
    </style>
</head>
<body>
    <div class="header">
        <div class="company">{{ strtoupper($companyName) }}</div>
        <div class="company-sub">Human Resources Department · Dokumen Resmi Diterbitkan Secara Elektronik</div>
    </div>

    <div class="title-block">
        <p class="title">{{ $typeLabel }}</p>
        <div class="letter-no">Nomor: {{ $letter->letter_number }}</div>
    </div>

    @if ($letter->recipient_name)
        <p class="paragraph">Kepada Yth.<br><strong>{{ $letter->recipient_name }}</strong></p>
    @endif

    <p class="paragraph">
        Yang bertanda tangan di bawah ini, Human Resources Department <strong>{{ $companyName }}</strong>, dengan ini menerangkan bahwa:
    </p>

    <table class="info">
        <tr>
            <td class="label">Nama Lengkap</td>
            <td class="sep">:</td>
            <td class="value">{{ $employee->nama_karyawan }}</td>
        </tr>
        <tr>
            <td class="label">Nomor Induk Karyawan (NIK)</td>
            <td class="sep">:</td>
            <td class="value">{{ $employee->nik }}</td>
        </tr>
        <tr>
            <td class="label">Jabatan / Posisi</td>
            <td class="sep">:</td>
            <td class="value">{{ $employee->jabatan ?: ($employee->posisi ?: '-') }}</td>
        </tr>
        <tr>
            <td class="label">Departemen / Divisi</td>
            <td class="sep">:</td>
            <td class="value">{{ $employee->departement ?: ($employee->divisi ?: '-') }}</td>
        </tr>
        <tr>
            <td class="label">Tanggal Bergabung</td>
            <td class="sep">:</td>
            <td class="value">{{ $employee->join_date ? $employee->join_date->translatedFormat('d F Y') : '-' }}</td>
        </tr>
        <tr>
            <td class="label">Status Karyawan</td>
            <td class="sep">:</td>
            <td class="value">{{ $employee->status_karyawan ?: 'Aktif' }}</td>
        </tr>
    </table>

    <p class="paragraph">
        Adalah benar karyawan yang tercatat aktif bekerja di <strong>{{ $companyName }}</strong> terhitung sejak tanggal bergabung tersebut di atas hingga surat keterangan ini diterbitkan.
    </p>

    <p class="paragraph">
        Surat keterangan ini dibuat atas permintaan yang bersangkutan untuk keperluan:
        <strong>{{ $letter->purpose }}</strong>.
    </p>

    <p class="paragraph">
        Demikian surat keterangan ini dibuat dengan sebenar-benarnya agar dapat dipergunakan sebagaimana mestinya.
    </p>

    <div class="signature">
        <div>Diterbitkan pada {{ $letter->issued_at->translatedFormat('d F Y') }}</div>
        <div><strong>Human Resources Department</strong></div>
        <div class="signature-box">
            Ditandatangani secara elektronik oleh Sistem HRIS {{ $companyName }}.<br>
            Kode Verifikasi: <span class="code">{{ $letter->verification_code }}</span>
        </div>
        <div><strong>{{ $companyName }}</strong></div>
    </div>

    <div class="footer">
        Keaslian dokumen ini dapat diverifikasi secara online menggunakan kode <span class="code">{{ $letter->verification_code }}</span>
        melalui tautan verifikasi resmi: {{ $verifyUrl }}
    </div>
</body>
</html>
