<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmployeeCsatResponse extends Model
{
    public const ATTENDANCE_WITHIN_SHIFT = 'within_shift';

    public const ATTENDANCE_NO_CHECKIN = 'no_checkin';

    public const ATTENDANCE_BEFORE_CHECKIN = 'before_checkin';

    public const ATTENDANCE_AFTER_CHECKOUT = 'after_checkout';

    public const ATTENDANCE_ON_ABSENCE = 'on_absence_correction';

    public const VALIDITY_VALID = 'valid';

    public const VALIDITY_EXCLUDED_ATTENDANCE = 'excluded_attendance';

    public const VALIDITY_EXCLUDED_SUSPECT = 'excluded_suspect';

    public const VALIDITY_EXCLUDED_MANUAL = 'excluded_manual';

    public const VALIDITY_APPROVED_MANUAL = 'approved_manual';

    protected $fillable = [
        'profile_id',
        'employee_nik',
        'csat_score',
        'nps_score',
        'nps_category',
        'indicator_codes',
        'comment',
        'customer_name',
        'customer_phone',
        'submitted_at',
        'attendance_date',
        'attendance_scan_in',
        'attendance_scan_out',
        'attendance_status',
        'validity_status',
        'is_counted',
        'audit_flags',
        'audit_note',
        'audited_by',
        'audited_at',
        'ip_address',
        'device_hash',
        'submit_duration_ms',
        'follow_up_status',
        'follow_up_notes',
        'followed_up_by',
        'followed_up_at',
    ];

    protected $casts = [
        'csat_score' => 'integer',
        'nps_score' => 'integer',
        'indicator_codes' => 'array',
        'submitted_at' => 'datetime',
        'attendance_date' => 'date',
        'is_counted' => 'boolean',
        'audit_flags' => 'array',
        'audited_at' => 'datetime',
        'submit_duration_ms' => 'integer',
        'followed_up_at' => 'datetime',
    ];

    public function profile()
    {
        return $this->belongsTo(EmployeeCsatProfile::class, 'profile_id');
    }

    public function employee()
    {
        return $this->belongsTo(Karyawan::class, 'employee_nik', 'nik');
    }

    public function auditor()
    {
        return $this->belongsTo(User::class, 'audited_by');
    }

    public function follower()
    {
        return $this->belongsTo(User::class, 'followed_up_by');
    }

    public static function resolveNpsCategory(?int $npsScore): ?string
    {
        if ($npsScore === null) {
            return null;
        }
        if ($npsScore >= 9) {
            return 'promoter';
        }
        if ($npsScore >= 7) {
            return 'passive';
        }

        return 'detractor';
    }

    public function isManualOverride(): bool
    {
        return in_array($this->validity_status, [
            self::VALIDITY_APPROVED_MANUAL,
            self::VALIDITY_EXCLUDED_MANUAL,
        ], true);
    }
}
