<?php

namespace Database\Seeders;

use App\Models\EmployeeCsatIndicator;
use App\Models\EmployeeCsatProfile;
use App\Models\EmployeeCsatResponse;
use App\Models\EmployeeCsatTarget;
use App\Models\Karyawan;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class EmployeeCsatDemoSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();
        $currentMonth = $now->format('Y-m');

        // 1. Seed berbagai macam jenis indikator (tag cepat)
        $indicatorsData = [
            [
                'code' => 'keramahan',
                'label' => 'Keramahan & Sikap',
                'description' => 'Senyum, salam, kesopanan, dan kenyamanan interaksi.',
                'sort_order' => 1,
            ],
            [
                'code' => 'kecepatan',
                'label' => 'Kecepatan & Ketanggapan',
                'description' => 'Cepat merespons permintaan dan tidak membuat menunggu lama.',
                'sort_order' => 2,
            ],
            [
                'code' => 'informasi',
                'label' => 'Kejelasan Informasi',
                'description' => 'Penjelasan aturan, promo, atau arahan mudah dipahami.',
                'sort_order' => 3,
            ],
            [
                'code' => 'kerapian',
                'label' => 'Kerapian & Profesionalisme',
                'description' => 'Penampilan rapi, sigap, dan sikap profesional saat bertugas.',
                'sort_order' => 4,
            ],
            [
                'code' => 'perhatian',
                'label' => 'Kepedulian & Kesabaran',
                'description' => 'Sabar menghadapi pengunjung dan ramah terhadap anak/keluarga.',
                'sort_order' => 5,
            ],
            [
                'code' => 'solusi',
                'label' => 'Penyelesaian Masalah',
                'description' => 'Membantu menyelesaikan kendala pengunjung dengan tuntas.',
                'sort_order' => 6,
            ],
            [
                'code' => 'keselamatan',
                'label' => 'Perhatian Keselamatan Anak',
                'description' => 'Memastikan pengamanan wahana dan keselamatan pengunjung terjaga.',
                'sort_order' => 7,
            ],
            [
                'code' => 'inisiatif',
                'label' => 'Inisiatif & Proaktif',
                'description' => 'Sigap menawarkan bantuan sebelum diminta.',
                'sort_order' => 8,
            ],
            [
                'code' => 'antrean',
                'label' => 'Pengelolaan Antrean',
                'description' => 'Mengatur antrean dengan tertib, adil, dan komunikatif.',
                'sort_order' => 9,
            ],
            [
                'code' => 'kebersihan',
                'label' => 'Kebersihan Area Layanan',
                'description' => 'Menjaga area tugas tetap bersih, rapi, dan nyaman.',
                'sort_order' => 10,
            ],
        ];

        foreach ($indicatorsData as $ind) {
            EmployeeCsatIndicator::query()->updateOrCreate(
                ['code' => $ind['code']],
                [
                    'label' => $ind['label'],
                    'description' => $ind['description'],
                    'sort_order' => $ind['sort_order'],
                    'is_active' => true,
                ]
            );
        }

        $allIndicatorCodes = array_column($indicatorsData, 'code');

        // 2. Bersihkan data respon dummy seeder sebelumnya (respon real tetap aman!)
        EmployeeCsatResponse::query()
            ->where('device_hash', 'like', 'seed_demo_%')
            ->delete();

        // 3. Ambil seluruh karyawan aktif
        $employees = Karyawan::query()
            ->where(function ($q): void {
                $q->whereNull('status_karyawan')
                    ->orWhereRaw("UPPER(TRIM(status_karyawan)) NOT IN ('RESIGN', 'NONAKTIF', 'NON-AKTIF')");
            })
            ->orderBy('nama_karyawan')
            ->get(['nik', 'nama_karyawan', 'jabatan', 'departement', 'divisi']);

        if ($employees->isEmpty()) {
            $this->command?->warn('Tidak ada karyawan aktif di m_karyawan untuk di-seed.');

            return;
        }

        $hrActorId = User::query()->whereIn('level', [0, 1, 2])->value('id');

        $customerNames = [
            'Ibu Rina', 'Pak Andi', 'Ibu Sinta', 'Pak Hendra', 'Kak Nabila',
            'Ibu Dewi', 'Pak Budi', 'Kak Fira', 'Ibu Maya', 'Pak Rizki',
            'Ibu Laras', 'Pak Agung', 'Kak Tasya', 'Ibu Wulan', 'Pak Dimas',
            'Ibu Nadia', 'Pak Fajar', 'Kak Citra', 'Ibu Putri', 'Pak Bayu',
            null, null, null,
        ];

        $positiveComments = [
            'Pelayanannya ramah banget, anak-anak jadi senang main di sini!',
            'Sangat sabar membantu anak saya yang pertama kali coba wahana.',
            'Cepat, informatif, dan selalu senyum melayani pengunjung.',
            'Penjelasan aturan bermainnya jelas dan sopan sekali.',
            'Karyawannya sigap, area sekitar juga terjaga bersih dan aman.',
            'Antrean tertib banget berkat arahan staf yang komunikatif.',
            'Terima kasih sudah bantu cari barang anak saya yang tertinggal!',
            'Sangat profesional dan perhatian sama keselamatan anak-anak.',
            'Recommended! Pelayanan di HomPim Play makin bagus.',
            null, null,
        ];

        $neutralComments = [
            'Pelayanan cukup baik, cuma saat jam ramai antrean agak panjang.',
            'Sudah ramah, mungkin bisa lebih cepat saat transaksi di loket.',
            'Cukup membantu, informasi promo bisa dijelaskan lebih detail lagi.',
            'Standar baik, semoga terus ditingkatkan di akhir pekan.',
            null, null,
        ];

        $negativeComments = [
            'Antrean cukup lama dan kurang ada informasi estimasi waktu tunggu.',
            'Staf terlihat kurang senyum saat menjelaskan aturan wahana.',
            'Respon terhadap keluhan agak lambat ketika area sedang ramai.',
            'Kurang jelas memberikan arahan untuk pengunjung baru.',
            'Mohon lebih sigap membantu orang tua yang membawa anak kecil.',
        ];

        $followUpSolutions = [
            'Sudah dilakukan coaching singkat bersama atasan terkait hospitality saat peak hour.',
            'Pelanggan sudah dihubungi via WA untuk permohonan maaf dan evaluasi layanan.',
            'Sudah dibahas pada briefing pagi tim operasional.',
        ];

        $rowsBuffer = [];
        $totalInserted = 0;
        $achievedEmployees = 0;
        $underEmployees = 0;

        foreach ($employees as $idx => $emp) {
            // Pastikan semua karyawan aktif punya QR statis
            $profile = EmployeeCsatProfile::ensureForNik($emp->nik);
            $profile->is_active = true;

            // Variasikan profil performa & target bulanan agar dashboard terlihat kaya & realistis
            $bucket = $idx % 10;
            if ($bucket <= 2) {
                // Top performer (30%): target 25–30, tercapai/surplus
                $monthlyTarget = $bucket === 0 ? 30 : 25;
                $validTargetCount = $monthlyTarget + (($idx % 5));
                $archetype = 'top';
            } elseif ($bucket <= 6) {
                // Solid performer (40%): target 30–50, sebagian masih kurang
                $monthlyTarget = $bucket % 2 === 0 ? 50 : 30;
                $validTargetCount = max(8, (int) round($monthlyTarget * (0.45 + (($idx % 4) * 0.12))));
                $archetype = 'solid';
            } elseif ($bucket <= 8) {
                // Needs coaching (20%): target 20–30, banyak catatan keluhan & kurang target
                $monthlyTarget = 25;
                $validTargetCount = max(6, (int) round($monthlyTarget * 0.48));
                $archetype = 'coaching';
            } else {
                // Tanpa target bulanan (10%): tetap punya QR & beberapa review
                $monthlyTarget = 0;
                $validTargetCount = 6 + ($idx % 5);
                $archetype = 'solid';
            }

            $profile->monthly_target = $monthlyTarget;
            $profile->save();

            // Generate respon valid pada bulan berjalan (supaya saldo target bulan ini akurat)
            $monthStart = $now->copy()->startOfMonth();
            $daysElapsed = max(1, (int) $monthStart->diffInDays($now));

            for ($i = 0; $i < $validTargetCount; $i++) {
                $dayOffset = ($i * 3 + $idx) % ($daysElapsed + 1);
                $day = $monthStart->copy()->addDays($dayOffset);
                if ($day->gt($now)) {
                    $day = $now->copy();
                }

                $hour = 9 + (($i + $idx) % 8); // 09:00 - 16:00 (dalam rentang shift 08:00 - 17:00)
                $minute = ($i * 7 + $idx * 3) % 60;
                $submittedAt = $day->copy()->setTime($hour, $minute, ($i * 11) % 60);
                if ($submittedAt->gt($now)) {
                    $submittedAt = $now->copy()->subMinutes(5 + ($i % 40));
                }

                [$csat, $nps] = $this->pickScorePair($archetype, $i + $idx);
                $npsCat = EmployeeCsatResponse::resolveNpsCategory($nps);
                $pickedIndicators = $this->pickIndicators($allIndicatorCodes, $csat, $i + $idx);
                $comment = $this->pickComment($csat, $positiveComments, $neutralComments, $negativeComments, $i + $idx);

                $isCritical = $csat <= 2 || $nps <= 6;
                $followUpStatus = 'none';
                $followUpNotes = null;
                $followedUpBy = null;
                $followedUpAt = null;

                if ($isCritical) {
                    $fuPick = ($i + $idx) % 3;
                    if ($fuPick === 0) {
                        $followUpStatus = 'open';
                    } elseif ($fuPick === 1) {
                        $followUpStatus = 'contacted';
                        $followUpNotes = $followUpSolutions[$idx % count($followUpSolutions)];
                        $followedUpBy = $hrActorId;
                        $followedUpAt = $submittedAt->copy()->addHours(2)->format('Y-m-d H:i:s');
                    } else {
                        $followUpStatus = 'resolved';
                        $followUpNotes = $followUpSolutions[($idx + 1) % count($followUpSolutions)];
                        $followedUpBy = $hrActorId;
                        $followedUpAt = $submittedAt->copy()->addHours(4)->format('Y-m-d H:i:s');
                    }
                }

                $customerName = $customerNames[($i + $idx) % count($customerNames)];
                $customerPhone = $customerName !== null && (($i + $idx) % 2 === 0)
                    ? '0813'.str_pad((string) (10000000 + (($idx * 97 + $i * 31) % 89999999)), 8, '0', STR_PAD_LEFT)
                    : null;

                $rowsBuffer[] = [
                    'profile_id' => $profile->id,
                    'employee_nik' => $emp->nik,
                    'csat_score' => $csat,
                    'nps_score' => $nps,
                    'nps_category' => $npsCat,
                    'indicator_codes' => json_encode($pickedIndicators),
                    'comment' => $comment,
                    'customer_name' => $customerName,
                    'customer_phone' => $customerPhone,
                    'submitted_at' => $submittedAt->format('Y-m-d H:i:s'),
                    'attendance_date' => $submittedAt->toDateString(),
                    'attendance_scan_in' => '08:00:00',
                    'attendance_scan_out' => $submittedAt->isToday() ? null : '17:00:00',
                    'attendance_status' => EmployeeCsatResponse::ATTENDANCE_WITHIN_SHIFT,
                    'validity_status' => EmployeeCsatResponse::VALIDITY_VALID,
                    'is_counted' => true,
                    'audit_flags' => json_encode([]),
                    'audit_note' => null,
                    'audited_by' => null,
                    'audited_at' => null,
                    'ip_address' => '10.20.10.'.(100 + (($i + $idx) % 120)),
                    'device_hash' => 'seed_demo_'.substr(md5($emp->nik.'-v-'.$i), 0, 48),
                    'submit_duration_ms' => 4500 + (($i * 733) % 14000),
                    'follow_up_status' => $followUpStatus,
                    'follow_up_notes' => $followUpNotes,
                    'followed_up_by' => $followedUpBy,
                    'followed_up_at' => $followedUpAt,
                    'created_at' => $submittedAt->format('Y-m-d H:i:s'),
                    'updated_at' => $submittedAt->format('Y-m-d H:i:s'),
                ];
            }

            // Tambahkan 2–3 contoh respon audit (di luar jam kerja / anomali) per karyawan
            $auditSamples = 2 + ($idx % 2);
            for ($a = 0; $a < $auditSamples; $a++) {
                $dayOffset = ($a * 4 + $idx) % ($daysElapsed + 1);
                $day = $monthStart->copy()->addDays($dayOffset);
                if ($day->gt($now)) {
                    $day = $now->copy();
                }

                $scenario = ($idx + $a) % 4;
                if ($scenario === 0) {
                    // Sebelum jam masuk
                    $subAt = $day->copy()->setTime(7, 25 + ($a * 7), 0);
                    $scanIn = '08:00:00';
                    $scanOut = '17:00:00';
                    $attStatus = EmployeeCsatResponse::ATTENDANCE_BEFORE_CHECKIN;
                    $valStatus = EmployeeCsatResponse::VALIDITY_EXCLUDED_ATTENDANCE;
                    $flags = ['BEFORE_CHECKIN'];
                } elseif ($scenario === 1) {
                    // Setelah jam pulang
                    $subAt = $day->copy()->setTime(17, 15 + ($a * 11), 0);
                    $scanIn = '08:00:00';
                    $scanOut = '17:00:00';
                    $attStatus = EmployeeCsatResponse::ATTENDANCE_AFTER_CHECKOUT;
                    $valStatus = EmployeeCsatResponse::VALIDITY_EXCLUDED_ATTENDANCE;
                    $flags = ['AFTER_CHECKOUT'];
                } elseif ($scenario === 2) {
                    // Belum scan masuk
                    $subAt = $day->copy()->setTime(13, 10 + ($a * 5), 0);
                    $scanIn = null;
                    $scanOut = null;
                    $attStatus = EmployeeCsatResponse::ATTENDANCE_NO_CHECKIN;
                    $valStatus = EmployeeCsatResponse::VALIDITY_EXCLUDED_ATTENDANCE;
                    $flags = ['NO_CHECKIN'];
                } else {
                    // Anomali perangkat duplikat / sesi HRIS
                    $subAt = $day->copy()->setTime(14, 5 + ($a * 9), 0);
                    $scanIn = '08:00:00';
                    $scanOut = '17:00:00';
                    $attStatus = EmployeeCsatResponse::ATTENDANCE_WITHIN_SHIFT;
                    $valStatus = EmployeeCsatResponse::VALIDITY_EXCLUDED_SUSPECT;
                    $flags = $a % 2 === 0 ? ['DUPLICATE_DEVICE_SAME_DAY'] : ['HRIS_SESSION_DETECTED'];
                }

                if ($subAt->gt($now)) {
                    $subAt = $now->copy()->subDay()->setTime((int) $subAt->hour, (int) $subAt->minute, 0);
                }

                $rowsBuffer[] = [
                    'profile_id' => $profile->id,
                    'employee_nik' => $emp->nik,
                    'csat_score' => 5,
                    'nps_score' => 10,
                    'nps_category' => 'promoter',
                    'indicator_codes' => json_encode($this->pickIndicators($allIndicatorCodes, 5, $idx + $a + 99)),
                    'comment' => 'Pelayanan sangat baik!',
                    'customer_name' => null,
                    'customer_phone' => null,
                    'submitted_at' => $subAt->format('Y-m-d H:i:s'),
                    'attendance_date' => $subAt->toDateString(),
                    'attendance_scan_in' => $scanIn,
                    'attendance_scan_out' => $scanOut,
                    'attendance_status' => $attStatus,
                    'validity_status' => $valStatus,
                    'is_counted' => false,
                    'audit_flags' => json_encode($flags),
                    'audit_note' => null,
                    'audited_by' => null,
                    'audited_at' => null,
                    'ip_address' => '10.20.10.'.(200 + ($idx % 40)),
                    'device_hash' => 'seed_demo_audit_'.substr(md5($emp->nik.'-a-'.$a), 0, 42),
                    'submit_duration_ms' => 2100 + ($a * 400),
                    'follow_up_status' => 'none',
                    'follow_up_notes' => null,
                    'followed_up_by' => null,
                    'followed_up_at' => null,
                    'created_at' => $subAt->format('Y-m-d H:i:s'),
                    'updated_at' => $subAt->format('Y-m-d H:i:s'),
                ];
            }

            // Sinkronkan status tracking target bulan berjalan
            if ($monthlyTarget > 0) {
                $isAchieved = $validTargetCount >= $monthlyTarget;
                if ($isAchieved) {
                    $achievedEmployees++;
                } else {
                    $underEmployees++;
                }

                EmployeeCsatTarget::query()->updateOrCreate(
                    ['employee_nik' => $emp->nik, 'period_month' => $currentMonth],
                    [
                        'target_count' => null,
                        'achieved_notified_at' => $isAchieved ? $now->copy()->subDays(1) : null,
                        'last_reminded_at' => $isAchieved ? null : $now->copy()->previous(Carbon::FRIDAY)->setTime(8, 30),
                        'reminder_count' => $isAchieved ? 0 : 1,
                        'updated_by' => $hrActorId,
                    ]
                );
            }

            if (count($rowsBuffer) >= 500) {
                DB::table('employee_csat_responses')->insert($rowsBuffer);
                $totalInserted += count($rowsBuffer);
                $rowsBuffer = [];
            }
        }

        if ($rowsBuffer !== []) {
            DB::table('employee_csat_responses')->insert($rowsBuffer);
            $totalInserted += count($rowsBuffer);
        }

        $this->command?->info(sprintf(
            'EmployeeCsatDemoSeeder selesai: %d indikator, %d karyawan aktif (%d tercapai target, %d belum tercapai), %d total respon (valid + audit).',
            count($indicatorsData),
            $employees->count(),
            $achievedEmployees,
            $underEmployees,
            $totalInserted
        ));
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function pickScorePair(string $archetype, int $seed): array
    {
        $mod = $seed % 10;

        if ($archetype === 'top') {
            return match (true) {
                $mod <= 6 => [5, 10],
                $mod <= 8 => [5, 9],
                default => [4, 8],
            };
        }

        if ($archetype === 'coaching') {
            return match (true) {
                $mod <= 2 => [2, 4],
                $mod === 3 => [1, 2],
                $mod <= 5 => [3, 6],
                $mod <= 7 => [4, 7],
                default => [5, 9],
            };
        }

        // solid
        return match (true) {
            $mod <= 4 => [5, 9],
            $mod <= 6 => [4, 8],
            $mod <= 8 => [4, 9],
            default => [3, 7],
        };
    }

    /**
     * @param  array<int, string>  $allCodes
     * @return array<int, string>
     */
    private function pickIndicators(array $allCodes, int $csat, int $seed): array
    {
        $count = 1 + ($seed % 3); // 1–3 indikator per respon
        $total = count($allCodes);
        $picked = [];

        // Bias ringan agar distribusi indikator bervariasi antara pujian & keluhan
        $offset = $csat <= 3 ? ($seed + 2) : $seed;
        for ($i = 0; $i < $count; $i++) {
            $picked[] = $allCodes[($offset + $i * 3) % $total];
        }

        return array_values(array_unique($picked));
    }

    /**
     * @param  array<int, ?string>  $pos
     * @param  array<int, ?string>  $neu
     * @param  array<int, ?string>  $neg
     */
    private function pickComment(int $csat, array $pos, array $neu, array $neg, int $seed): ?string
    {
        if ($csat >= 4) {
            return $pos[$seed % count($pos)];
        }
        if ($csat === 3) {
            return $neu[$seed % count($neu)];
        }

        return $neg[$seed % count($neg)];
    }
}
