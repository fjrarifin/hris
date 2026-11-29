<!DOCTYPE html>
<html>

<head>
	<meta charset="UTF-8">
	<title>Slip Gaji</title>
	<style>
		@page {
			size: A5 landscape;
			margin: 5.5mm 7mm 5.5mm 7mm;
		}

		* {
			box-sizing: border-box;
		}

		body {
			font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif;
			font-size: 8.5pt;
			color: #0f172a;
			margin: 0;
			padding: 0;
		}

		table {
			border-collapse: collapse;
			width: 100%;
		}

		.watermark {
			position: fixed;
			top: 32%;
			left: 28%;
			width: 44%;
			opacity: 0.04;
			z-index: 0;
		}

		.slip-wrapper {
			position: relative;
			z-index: 1;
		}

		.card {
			width: 100%;
			border: 0.9pt solid #cbd5e1;
			background: #ffffff;
		}

		.rainbow-bar td {
			height: 3pt;
			padding: 0;
			font-size: 0;
			line-height: 0;
		}

		.header-row td {
			padding: 6.5pt 10pt;
			border-bottom: 0.8pt solid #e2e8f0;
			vertical-align: middle;
			background: #ffffff;
		}

		.brand-title {
			font-size: 10.5pt;
			font-weight: 700;
			color: #1e256e;
			letter-spacing: 0.5pt;
		}

		.brand-sub {
			font-size: 6.5pt;
			color: #64748b;
			margin-top: 1.5pt;
			font-weight: 600;
		}

		.period-pill {
			display: inline-block;
			background: #1e256e;
			color: #ffffff;
			font-size: 7pt;
			font-weight: 700;
			padding: 3pt 8pt;
			border-radius: 3pt;
			letter-spacing: 0.2pt;
		}

		.conf-tag {
			font-size: 5.5pt;
			font-weight: 700;
			letter-spacing: 1.2pt;
			color: #ef4444;
			margin-top: 2.5pt;
			text-transform: uppercase;
		}

		.meta-row > td {
			padding: 5.5pt 10pt;
			border-bottom: 0.8pt solid #e2e8f0;
			background: #f8fafc;
			vertical-align: top;
		}

		.br {
			border-right: 0.8pt solid #cbd5e1;
		}

		.br-soft {
			border-right: 0.8pt solid #e2e8f0;
		}

		.info-tbl td {
			padding: 1.1pt 1.5pt;
			font-size: 6.3pt;
			vertical-align: top;
		}

		.info-lbl {
			color: #64748b;
			width: 52pt;
			white-space: nowrap;
		}

		.info-sep {
			color: #94a3b8;
			width: 6pt;
		}

		.info-val {
			color: #0f172a;
			font-weight: 700;
		}

		.absen-title {
			font-size: 5.8pt;
			font-weight: 700;
			letter-spacing: 0.8pt;
			color: #1e256e;
			text-transform: uppercase;
			margin-bottom: 3pt;
		}

		.absen-tbl td {
			padding: 1.5pt 4pt 1.5pt 0;
			font-size: 6pt;
			vertical-align: middle;
			white-space: nowrap;
		}

		.absen-lbl {
			color: #64748b;
		}

		.absen-val {
			color: #0f172a;
			font-weight: 700;
			text-align: right;
			padding-right: 8pt;
		}

		.sec-earn {
			background: #eff6ff;
			color: #1d4ed8;
			font-size: 6.5pt;
			font-weight: 700;
			letter-spacing: 2pt;
			text-align: center;
			padding: 3.5pt 0;
			border-right: 0.8pt solid #cbd5e1;
			border-bottom: 0.8pt solid #bfdbfe;
		}

		.sec-ded {
			background: #fff1f2;
			color: #be123c;
			font-size: 6.5pt;
			font-weight: 700;
			letter-spacing: 2pt;
			text-align: center;
			padding: 3.5pt 0;
			border-bottom: 0.8pt solid #fecdd3;
		}

		.items-wrap > td {
			padding: 3pt 0;
			vertical-align: top;
			border-bottom: 0.8pt solid #e2e8f0;
		}

		.item-tbl td {
			padding: 1.3pt 9pt;
			font-size: 6.2pt;
			vertical-align: middle;
		}

		.item-name {
			width: 62%;
			color: #1e293b;
		}

		.item-cur {
			width: 8%;
			color: #94a3b8;
			text-align: right;
			padding-right: 2pt;
		}

		.item-amt {
			width: 30%;
			text-align: right;
			font-weight: 600;
			color: #0f172a;
			padding-left: 2pt;
		}

		.ot-badge {
			display: inline-block;
			background: #dbeafe;
			color: #1d4ed8;
			font-size: 5.2pt;
			font-weight: 700;
			padding: 0.6pt 3.5pt;
			border-radius: 2pt;
			margin-left: 2pt;
		}

		.paid-title {
			font-size: 5.8pt;
			font-weight: 700;
			letter-spacing: 1.5pt;
			color: #475569;
			text-align: center;
			padding: 2.5pt 0;
			border-bottom: 0.6pt solid #e2e8f0;
			background: #f8fafc;
			text-transform: uppercase;
		}

		.total-row > td {
			padding: 4.5pt 9pt;
			font-size: 6.8pt;
			font-weight: 700;
			background: #f1f5f9;
			border-bottom: 0.8pt solid #cbd5e1;
		}

		.footer-row > td {
			padding: 6pt 10pt;
			vertical-align: middle;
		}

		.bank-tbl td {
			padding: 1.2pt 1.5pt;
			font-size: 6.2pt;
		}

		.bank-lbl {
			color: #64748b;
			width: 60pt;
			white-space: nowrap;
		}

		.bank-val {
			color: #0f172a;
			font-weight: 700;
		}

		.thp-box {
			background: #1e256e;
			border-left: 3.5pt solid #38bdf8;
			padding: 6pt 10pt;
			color: #ffffff;
		}

		.thp-lbl {
			font-size: 5.5pt;
			font-weight: 700;
			letter-spacing: 1.2pt;
			color: #93c5fd;
			text-transform: uppercase;
		}

		.thp-val {
			font-size: 12.5pt;
			font-weight: 700;
			margin-top: 1.5pt;
			letter-spacing: -0.2pt;
		}

		.thp-rp {
			font-size: 7.5pt;
			font-weight: 600;
			color: #bae6fd;
			margin-right: 3pt;
		}

		.benefit-card {
			margin-top: 5.5pt;
			border: 0.9pt solid #cbd5e1;
			background: #ffffff;
		}

		.benefit-head {
			background: #eef2ff;
			color: #3730a3;
			font-size: 5.8pt;
			font-weight: 700;
			letter-spacing: 1.6pt;
			text-align: center;
			padding: 3pt 0;
			border-bottom: 0.8pt solid #c7d2fe;
		}

		.benefit-tbl td {
			padding: 2pt 9pt;
			font-size: 6pt;
			color: #334155;
		}

		.benefit-amt {
			text-align: right;
			font-weight: 700;
			color: #0f172a;
		}

		.disclaimer {
			margin-top: 5pt;
			font-size: 5.2pt;
			color: #64748b;
			font-style: italic;
			line-height: 1.3;
			text-align: justify;
		}
	</style>
</head>

<body>
	@php
		$logoPath = file_exists(public_path('hompimplay_icon2.png'))
			? public_path('hompimplay_icon2.png')
			: public_path('hompimplay_icon.png');
		$logoBase64 = file_exists($logoPath) ? 'data:image/png;base64,' . base64_encode(file_get_contents($logoPath)) : null;
	@endphp

	@if ($logoBase64)
		<img src="{{ $logoBase64 }}" class="watermark" alt="">
	@endif

	<div class="slip-wrapper">
		<div class="card">
			{{-- ===== RAINBOW ACCENT BAR ===== --}}
			<table>
				<tr class="rainbow-bar">
					<td style="background:#ef4444; width:16.66%;"></td>
					<td style="background:#f59e0b; width:16.66%;"></td>
					<td style="background:#38bdf8; width:16.66%;"></td>
					<td style="background:#ec4899; width:16.66%;"></td>
					<td style="background:#84cc16; width:16.66%;"></td>
					<td style="background:#a855f7; width:16.7%;"></td>
				</tr>
			</table>

			{{-- ===== HEADER ===== --}}
			<table>
				<tr class="header-row">
					<td style="width: 62%;">
						<table>
							<tr>
								@if ($logoBase64)
									<td style="width: 58pt; padding: 0; border: 0; vertical-align: middle;">
										<img src="{{ $logoBase64 }}" style="height: 26pt; display: block;" alt="HomPimPlay">
									</td>
								@endif
								<td style="padding: 0 0 0 {{ $logoBase64 ? '8pt' : '0' }}; border: 0; vertical-align: middle;">
									<div class="brand-title">SLIP GAJI KARYAWAN</div>
									<div class="brand-sub">CV. 3 DETIK &bull; HomPimPlay</div>
								</td>
							</tr>
						</table>
					</td>
					<td style="width: 38%; text-align: right;">
						<div class="period-pill">
							{{ \Carbon\Carbon::parse($payroll->periode_start)->translatedFormat('d F') }}
							&mdash;
							{{ \Carbon\Carbon::parse($payroll->periode_end)->translatedFormat('d F Y') }}
						</div>
						<div class="conf-tag">Dokumen Rahasia</div>
					</td>
				</tr>
			</table>

			{{-- ===== INFO KARYAWAN + RINGKASAN KEHADIRAN ===== --}}
			<table>
				<tr class="meta-row">
					<td class="br-soft" style="width: 42%;">
						<table class="info-tbl">
							<tr>
								<td class="info-lbl">NIK</td>
								<td class="info-sep">:</td>
								<td class="info-val">{{ $payroll->karyawan->nik ?? '-' }}</td>
							</tr>
							<tr>
								<td class="info-lbl">Nama</td>
								<td class="info-sep">:</td>
								<td class="info-val">{{ $payroll->karyawan->nama_karyawan ?? '-' }}</td>
							</tr>
							<tr>
								<td class="info-lbl">Jabatan</td>
								<td class="info-sep">:</td>
								<td class="info-val">{{ $payroll->karyawan->jabatan ?? '-' }}</td>
							</tr>
							<tr>
								<td class="info-lbl">Departemen</td>
								<td class="info-sep">:</td>
								<td class="info-val">{{ $payroll->karyawan->departement ?? '-' }}</td>
							</tr>
							<tr>
								<td class="info-lbl">Unit</td>
								<td class="info-sep">:</td>
								<td class="info-val">{{ $payroll->karyawan->unit ?? '-' }}</td>
							</tr>
						</table>
					</td>
					<td style="width: 58%;">
						<div class="absen-title">Ringkasan Kehadiran</div>
						<table class="absen-tbl">
							<tr>
								<td class="absen-lbl">Kehadiran</td>
								<td class="absen-val">{{ $payroll->hadir ?? 0 }} Hari</td>
								<td class="absen-lbl">Libur</td>
								<td class="absen-val">{{ $payroll->libur ?? 0 }} Hari</td>
								<td class="absen-lbl">PH</td>
								<td class="absen-val">{{ $payroll->ph ?? 0 }} Hari</td>
							</tr>
							<tr>
								<td class="absen-lbl">Izin</td>
								<td class="absen-val">{{ $payroll->izin ?? 0 }} Hari</td>
								<td class="absen-lbl">Sakit (Surat)</td>
								<td class="absen-val">{{ $payroll->sakit_surat ?? 0 }} Hari</td>
								<td class="absen-lbl">Sakit (Tanpa Surat)</td>
								<td class="absen-val">{{ $payroll->sakit_tanpa_surat ?? 0 }} Hari</td>
							</tr>
							<tr>
								<td class="absen-lbl">Cuti Tahunan</td>
								<td class="absen-val">{{ $payroll->cuti_tahunan ?? 0 }} Hari</td>
								<td class="absen-lbl">Cuti Normatif</td>
								<td class="absen-val">{{ $payroll->cuti_normatif ?? 0 }} Hari</td>
								<td class="absen-lbl">Libur Nasional</td>
								<td class="absen-val">{{ $payroll->libur_nasional ?? 0 }} Hari</td>
							</tr>
						</table>
					</td>
				</tr>
			</table>

			{{-- ===== PENDAPATAN & POTONGAN ===== --}}
			<table>
				<tr>
					<td class="sec-earn" style="width: 50%;">PENDAPATAN</td>
					<td class="sec-ded" style="width: 50%;">POTONGAN</td>
				</tr>
				<tr class="items-wrap">
					<td class="br">
						<table class="item-tbl">
							<tr>
								<td class="item-name">Gaji Pokok</td>
								<td class="item-cur">Rp</td>
								<td class="item-amt">{{ ($item = $payroll->getItemByComponentName('Gaji Pokok')) ? number_format($item->amount, 0, ',', '.') : '-' }}</td>
							</tr>
							<tr>
								<td class="item-name">Tunjangan Jabatan</td>
								<td class="item-cur">Rp</td>
								<td class="item-amt">{{ ($item = $payroll->getItemByComponentName('Tunjangan Jabatan')) ? number_format($item->amount, 0, ',', '.') : '-' }}</td>
							</tr>
							<tr>
								<td class="item-name">Tunjangan Tidak Tetap</td>
								<td class="item-cur">Rp</td>
								<td class="item-amt">{{ ($item = $payroll->getItemByComponentName('Tunjangan Tidak Tetap')) ? number_format($item->amount, 0, ',', '.') : '-' }}</td>
							</tr>
							<tr>
								<td class="item-name">
									Lembur
									@if (!empty($overtimeLabel))
										<span class="ot-badge">{{ $overtimeLabel }}</span>
									@endif
								</td>
								<td class="item-cur">Rp</td>
								<td class="item-amt">{{ ($item = $payroll->getItemByComponentName('Lembur')) ? number_format($item->amount, 0, ',', '.') : '-' }}</td>
							</tr>
							<tr>
								<td class="item-name">Kekurangan Bulan Sebelumnya</td>
								<td class="item-cur">Rp</td>
								<td class="item-amt">{{ ($item = $payroll->getItemByComponentName('Kekurangan Bulan Sebelumnya')) ? number_format($item->amount, 0, ',', '.') : '-' }}</td>
							</tr>
							<tr>
								<td class="item-name">Lain-lain</td>
								<td class="item-cur">Rp</td>
								<td class="item-amt">{{ ($item = $payroll->getItemByComponentName('Lain-lain')) ? number_format($item->amount, 0, ',', '.') : '-' }}</td>
							</tr>
							<tr>
								<td class="item-name">Tunjangan BPJS Kesehatan Karyawan</td>
								<td class="item-cur">Rp</td>
								<td class="item-amt">{{ ($item = $payroll->getItemByComponentName('Tunjangan BPJS Kesehatan Karyawan', 'earning')) ? number_format($item->amount, 0, ',', '.') : '-' }}</td>
							</tr>
							<tr>
								<td class="item-name">Tunjangan JHT Karyawan</td>
								<td class="item-cur">Rp</td>
								<td class="item-amt">{{ ($item = $payroll->getItemByComponentName('Tunjangan JHT Karyawan', 'earning')) ? number_format($item->amount, 0, ',', '.') : '-' }}</td>
							</tr>
							<tr>
								<td class="item-name">Tunjangan JP Karyawan</td>
								<td class="item-cur">Rp</td>
								<td class="item-amt">{{ ($item = $payroll->getItemByComponentName('Tunjangan JP Karyawan', 'earning')) ? number_format($item->amount, 0, ',', '.') : '-' }}</td>
							</tr>
							<tr>
								<td class="item-name">PPh 21</td>
								<td class="item-cur">Rp</td>
								<td class="item-amt">{{ ($item = $payroll->getItemByComponentName('PPh 21', 'earning')) ? number_format($item->amount, 0, ',', '.') : '-' }}</td>
							</tr>
						</table>
					</td>
					<td>
						<table class="item-tbl">
							<tr>
								<td class="item-name">Potongan Sakit Tanpa Surat</td>
								<td class="item-cur">Rp</td>
								<td class="item-amt">{{ ($item = $payroll->getItemByComponentName('Potongan Sakit Tanpa Surat', 'deduction')) ? number_format($item->amount, 0, ',', '.') : '-' }}</td>
							</tr>
							<tr>
								<td class="item-name">Potongan Izin</td>
								<td class="item-cur">Rp</td>
								<td class="item-amt">{{ ($item = $payroll->getItemByComponentName('Potongan Izin', 'deduction')) ? number_format($item->amount, 0, ',', '.') : '-' }}</td>
							</tr>
							<tr>
								<td class="item-name">Potongan Kasbon</td>
								<td class="item-cur">Rp</td>
								<td class="item-amt">{{ ($item = $payroll->getItemByComponentName('Potongan Kasbon', 'deduction')) ? number_format($item->amount, 0, ',', '.') : '-' }}</td>
							</tr>
							<tr>
								<td class="item-name">Potongan Lain-lain</td>
								<td class="item-cur">Rp</td>
								<td class="item-amt">{{ ($item = $payroll->getItemByComponentName('Potongan Lain-lain', 'deduction')) ? number_format($item->amount, 0, ',', '.') : '-' }}</td>
							</tr>
							<tr>
								<td class="item-name">Potongan Denda Kehilangan Aset</td>
								<td class="item-cur">Rp</td>
								<td class="item-amt">{{ ($item = $payroll->getItemByComponentName('Potongan Denda Kehilangan Aset', 'deduction')) ? number_format($item->amount, 0, ',', '.') : '-' }}</td>
							</tr>
							<tr>
								<td class="item-name">Kelebihan Gaji</td>
								<td class="item-cur">Rp</td>
								<td class="item-amt">{{ ($item = $payroll->getItemByComponentName('Kelebihan Gaji', 'deduction')) ? number_format($item->amount, 0, ',', '.') : '-' }}</td>
							</tr>
							<tr>
								<td class="item-name">Tunjangan BPJS Kesehatan Karyawan</td>
								<td class="item-cur">Rp</td>
								<td class="item-amt">{{ ($item = $payroll->getItemByComponentName('Tunjangan BPJS Kesehatan Karyawan', 'deduction')) ? number_format($item->amount, 0, ',', '.') : '-' }}</td>
							</tr>
							<tr>
								<td class="item-name">Tunjangan JHT Karyawan</td>
								<td class="item-cur">Rp</td>
								<td class="item-amt">{{ ($item = $payroll->getItemByComponentName('Tunjangan JHT Karyawan', 'deduction')) ? number_format($item->amount, 0, ',', '.') : '-' }}</td>
							</tr>
							<tr>
								<td class="item-name">Tunjangan JP Karyawan</td>
								<td class="item-cur">Rp</td>
								<td class="item-amt">{{ ($item = $payroll->getItemByComponentName('Tunjangan JP Karyawan', 'deduction')) ? number_format($item->amount, 0, ',', '.') : '-' }}</td>
							</tr>
							<tr>
								<td class="item-name">PPh 21</td>
								<td class="item-cur">Rp</td>
								<td class="item-amt">{{ ($item = $payroll->getItemByComponentName('PPh 21', 'deduction')) ? number_format($item->amount, 0, ',', '.') : '-' }}</td>
							</tr>
						</table>
					</td>
				</tr>

				{{-- ===== SUDAH DIBAYARKAN ===== --}}
				@if ($payroll->formatted_items->where('type', 'sudah_dibayarkan')->isNotEmpty() || (isset($payroll->thr) && $payroll->thr > 0))
					<tr>
						<td class="br" style="vertical-align: top; padding: 0; border-bottom: 0.8pt solid #e2e8f0;">
							<div class="paid-title">Sudah Dibayarkan</div>
							<table class="item-tbl" style="margin: 2pt 0;">
								@foreach ($payroll->formatted_items->where('type', 'sudah_dibayarkan') as $item)
									<tr>
										<td class="item-name">{{ $item->component->nama ?? $item->nama_item }}</td>
										<td class="item-cur">Rp</td>
										<td class="item-amt">{{ number_format($item->amount, 0, ',', '.') }}</td>
									</tr>
								@endforeach
								@if ($payroll->formatted_items->where('type', 'sudah_dibayarkan')->isEmpty() && isset($payroll->thr) && $payroll->thr > 0)
									<tr>
										<td class="item-name">THR</td>
										<td class="item-cur">Rp</td>
										<td class="item-amt">{{ number_format($payroll->thr, 0, ',', '.') }}</td>
									</tr>
								@endif
							</table>
						</td>
						<td style="border-bottom: 0.8pt solid #e2e8f0;"></td>
					</tr>
				@endif

				{{-- ===== TOTALS ===== --}}
				<tr class="total-row">
					<td class="br">
						<table>
							<tr>
								<td style="padding:0; width:62%;">Total Pendapatan</td>
								<td style="padding:0; width:8%; text-align:right; color:#64748b;">Rp</td>
								<td style="padding:0; width:30%; text-align:right; color:#1d4ed8;">{{ number_format($payroll->total_pendapatan, 0, ',', '.') }}</td>
							</tr>
						</table>
					</td>
					<td>
						<table>
							<tr>
								<td style="padding:0; width:62%;">Total Potongan</td>
								<td style="padding:0; width:8%; text-align:right; color:#64748b;">Rp</td>
								<td style="padding:0; width:30%; text-align:right; color:#be123c;">{{ $payroll->total_potongan > 0 ? number_format($payroll->total_potongan, 0, ',', '.') : '-' }}</td>
							</tr>
						</table>
					</td>
				</tr>

				{{-- ===== FOOTER ===== --}}
				<tr class="footer-row">
					<td class="br-soft">
						<table class="bank-tbl">
							<tr>
								<td class="bank-lbl">Nama Rekening</td>
								<td style="width:6pt; color:#94a3b8;">:</td>
								<td class="bank-val">{{ $payroll->karyawan->nama_karyawan ?? '-' }}</td>
							</tr>
							<tr>
								<td class="bank-lbl">Bank</td>
								<td style="width:6pt; color:#94a3b8;">:</td>
								<td class="bank-val">{{ $payroll->karyawan->bank ?? '-' }}</td>
							</tr>
							<tr>
								<td class="bank-lbl">No. Rekening</td>
								<td style="width:6pt; color:#94a3b8;">:</td>
								<td class="bank-val">{{ $payroll->karyawan->no_rekening ?? '-' }}</td>
							</tr>
						</table>
					</td>
					<td>
						<div class="thp-box">
							<div class="thp-lbl">Total Dibayarkan (Take Home Pay)</div>
							<div class="thp-val"><span class="thp-rp">Rp</span>{{ number_format($payroll->total_dibayarkan, 0, ',', '.') }}</div>
						</div>
					</td>
				</tr>
			</table>
		</div>

		{{-- ===== BENEFIT LAINNYA (BPJS PERUSAHAAN) ===== --}}
		<div class="benefit-card">
			<table>
				<tr>
					<td colspan="4" class="benefit-head">BENEFIT LAINNYA (KONTRIBUSI PERUSAHAAN)</td>
				</tr>
			</table>
			<table class="benefit-tbl">
				<tr>
					<td style="width:36%;">BPJS Kesehatan Perusahaan</td>
					<td class="benefit-amt" style="width:14%;">Rp {{ ($item = $payroll->getItemByComponentName('Tunjangan BPJS Kesehatan Karyawan', 'employer_contribution')) ? number_format($item->amount, 0, ',', '.') : '-' }}</td>
					<td style="width:36%; border-left:0.8pt solid #e2e8f0;">JKK Perusahaan</td>
					<td class="benefit-amt" style="width:14%;">Rp {{ ($item = $payroll->getItemByComponentName('Tunjangan JKK Karyawan', 'employer_contribution')) ? number_format($item->amount, 0, ',', '.') : '-' }}</td>
				</tr>
				<tr>
					<td>JHT Perusahaan</td>
					<td class="benefit-amt">Rp {{ ($item = $payroll->getItemByComponentName('Tunjangan JHT Karyawan', 'employer_contribution')) ? number_format($item->amount, 0, ',', '.') : '-' }}</td>
					<td style="border-left:0.8pt solid #e2e8f0;">JKM Perusahaan</td>
					<td class="benefit-amt">Rp {{ ($item = $payroll->getItemByComponentName('Tunjangan JKM Karyawan', 'employer_contribution')) ? number_format($item->amount, 0, ',', '.') : '-' }}</td>
				</tr>
				<tr>
					<td>JP Perusahaan</td>
					<td class="benefit-amt">Rp {{ ($item = $payroll->getItemByComponentName('Tunjangan JP Karyawan', 'employer_contribution')) ? number_format($item->amount, 0, ',', '.') : '-' }}</td>
					<td style="border-left:0.8pt solid #e2e8f0;"></td>
					<td></td>
				</tr>
			</table>
		</div>

		<div class="disclaimer">
			HARAP DIPERHATIKAN, ISI PERNYATAAN INI ADALAH RAHASIA KECUALI ANDA DIMINTA UNTUK MENGUNGKAPKANNYA UNTUK
			KEPERLUAN PAJAK, HUKUM, ATAU KEPENTINGAN PEMERINTAH. SETIAP PELANGGARAN ATAS KEWAJIBAN MENJAGA KERAHASIAAN
			INI AKAN DIKENAKAN SANKSI, YANG MUNGKIN BERUPA TINDAKAN KEDISIPLINAN.
		</div>
	</div>
</body>

</html>
