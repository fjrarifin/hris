<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Karyawan;
use App\Models\StaffLetterRequest;
use App\Models\User;
use App\Services\HrdAuditLogService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class StaffLetterController extends Controller
{
    public const LETTER_TYPES = [
        'active_employment' => [
            'label' => 'Surat Keterangan Aktif Bekerja',
            'description' => 'Menyatakan bahwa Anda tercatat sebagai karyawan aktif di perusahaan.',
        ],
        'visa_bank' => [
            'label' => 'Surat Keterangan untuk Bank / KPR / Visa',
            'description' => 'Surat keterangan bekerja untuk keperluan administrasi perbankan, kredit, atau pengajuan visa.',
        ],
        'reference' => [
            'label' => 'Surat Referensi / Keterangan Kerja',
            'description' => 'Surat keterangan masa kerja dan jabatan saat ini untuk kebutuhan administratif.',
        ],
    ];

    public function index(Request $request): JsonResponse
    {
        $employee = $this->employeeFor($request->user());

        $letters = StaffLetterRequest::query()
            ->where('karyawan_nik', $employee->nik)
            ->latest('issued_at')
            ->latest('id')
            ->get()
            ->map(fn (StaffLetterRequest $letter): array => $this->serializeLetter($letter))
            ->values();

        return response()->json([
            'employee' => [
                'nik' => $employee->nik,
                'name' => $employee->nama_karyawan,
                'position' => $employee->jabatan ?: $employee->posisi,
                'department' => $employee->departement ?: $employee->divisi,
                'status' => $employee->status_karyawan ?: 'Aktif',
                'join_date' => $employee->join_date?->toDateString(),
            ],
            'types' => collect(self::LETTER_TYPES)->map(fn (array $meta, string $key): array => [
                'value' => $key,
                'label' => $meta['label'],
                'description' => $meta['description'],
            ])->values(),
            'letters' => $letters,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $employee = $this->employeeFor($user);

        $validated = $request->validate([
            'letter_type' => ['required', 'string', Rule::in(array_keys(self::LETTER_TYPES))],
            'purpose' => ['required', 'string', 'min:5', 'max:255'],
            'recipient_name' => ['nullable', 'string', 'max:150'],
        ]);

        $now = now();
        $sequence = StaffLetterRequest::query()
            ->whereYear('issued_at', $now->year)
            ->whereMonth('issued_at', $now->month)
            ->count() + 1;

        $letterNumber = sprintf(
            'SKK/%s/%s/%04d-%s',
            $now->format('Y'),
            $now->format('m'),
            $sequence,
            strtoupper(Str::random(4))
        );

        $letter = StaffLetterRequest::query()->create([
            'user_id' => $user->id,
            'karyawan_nik' => $employee->nik,
            'letter_number' => $letterNumber,
            'letter_type' => $validated['letter_type'],
            'purpose' => trim((string) $validated['purpose']),
            'recipient_name' => filled($validated['recipient_name'] ?? null) ? trim((string) $validated['recipient_name']) : null,
            'status' => 'issued',
            'verification_code' => strtoupper(Str::random(12)),
            'issued_at' => $now,
        ]);

        $this->recordAudit($request, 'created', 'Terbitkan '.$letterNumber, $letter->id, [
            'letter_type' => $letter->letter_type,
            'purpose' => $letter->purpose,
        ]);

        return response()->json([
            'message' => 'Surat keterangan berhasil diterbitkan dan siap diunduh.',
            'data' => $this->serializeLetter($letter),
        ], 201);
    }

    public function downloadPdf(Request $request, int $letterId): JsonResponse
    {
        $employee = $this->employeeFor($request->user());

        $letter = StaffLetterRequest::query()
            ->where('id', $letterId)
            ->where('karyawan_nik', $employee->nik)
            ->first();

        abort_unless($letter !== null, 404, 'Surat keterangan tidak ditemukan.');
        abort_if($letter->status !== 'issued', 422, 'Surat keterangan ini sudah tidak berlaku.');

        $typeMeta = self::LETTER_TYPES[$letter->letter_type] ?? self::LETTER_TYPES['active_employment'];
        $verifyUrl = url("/api/public/verify-letter/{$letter->verification_code}");

        $pdf = Pdf::loadView('staff.letter_pdf', [
            'letter' => $letter,
            'employee' => $employee,
            'typeLabel' => $typeMeta['label'],
            'verifyUrl' => $verifyUrl,
            'companyName' => config('app.name', 'Hompim Play'),
        ])->setPaper('a4', 'portrait');

        $letter->increment('download_count');
        $letter->forceFill(['last_downloaded_at' => now()])->save();

        $this->recordAudit($request, 'downloaded', 'Unduh PDF '.$letter->letter_number, $letter->id);

        $safeNumber = preg_replace('/[^A-Za-z0-9_-]+/', '_', $letter->letter_number);

        return response()->json([
            'filename' => "Surat_Keterangan_{$safeNumber}.pdf",
            'mime_type' => 'application/pdf',
            'content_base64' => base64_encode($pdf->output()),
        ])
            ->header('Cache-Control', 'private, no-store, no-cache, must-revalidate')
            ->header('Pragma', 'no-cache');
    }

    public function verifyPublic(string $code): JsonResponse
    {
        $letter = StaffLetterRequest::query()
            ->with('karyawan')
            ->where('verification_code', strtoupper(trim($code)))
            ->first();

        if (! $letter) {
            return response()->json([
                'valid' => false,
                'message' => 'Kode verifikasi surat tidak ditemukan.',
            ], 404);
        }

        $typeMeta = self::LETTER_TYPES[$letter->letter_type] ?? self::LETTER_TYPES['active_employment'];

        return response()->json([
            'valid' => $letter->status === 'issued',
            'status' => $letter->status,
            'letter_number' => $letter->letter_number,
            'letter_type_label' => $typeMeta['label'],
            'employee_name' => $letter->karyawan?->nama_karyawan ?? '-',
            'employee_position' => $letter->karyawan?->jabatan ?: ($letter->karyawan?->posisi ?? '-'),
            'department' => $letter->karyawan?->departement ?: ($letter->karyawan?->divisi ?? '-'),
            'issued_at' => $letter->issued_at?->toIso8601String(),
        ]);
    }

    private function serializeLetter(StaffLetterRequest $letter): array
    {
        $typeMeta = self::LETTER_TYPES[$letter->letter_type] ?? self::LETTER_TYPES['active_employment'];

        return [
            'id' => $letter->id,
            'letter_number' => $letter->letter_number,
            'letter_type' => $letter->letter_type,
            'letter_type_label' => $typeMeta['label'],
            'purpose' => $letter->purpose,
            'recipient_name' => $letter->recipient_name,
            'status' => $letter->status,
            'verification_code' => $letter->verification_code,
            'verify_url' => url("/api/public/verify-letter/{$letter->verification_code}"),
            'issued_at' => $letter->issued_at?->toIso8601String(),
            'download_count' => (int) $letter->download_count,
            'last_downloaded_at' => $letter->last_downloaded_at?->toIso8601String(),
        ];
    }

    private function employeeFor(User $user): Karyawan
    {
        $employee = Karyawan::query()->where('nik', $user->username)->first();
        abort_unless($employee !== null, 404, 'Data karyawan tidak ditemukan.');

        return $employee;
    }

    private function recordAudit(Request $request, string $action, string $label, string|int|null $subjectId = null, array $metadata = []): void
    {
        try {
            if (! Schema::hasTable('hrd_audit_logs')) {
                return;
            }

            app(HrdAuditLogService::class)->record(
                $request,
                'Surat Keterangan Karyawan',
                $action,
                $label,
                null,
                null,
                StaffLetterRequest::class,
                $subjectId,
                $metadata
            );
        } catch (\Throwable) {
            // Keep letter actions resilient if audit table is unavailable.
        }
    }
}
