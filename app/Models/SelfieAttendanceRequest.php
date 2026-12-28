<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class SelfieAttendanceRequest extends Model
{
    protected $fillable = [
        'user_id',
        'karyawan_nik',
        'pin',
        'supervisor_nik',
        'scan_date',
        'attendance_type',
        'status_scan',
        'latitude',
        'longitude',
        'distance_meters',
        'attendance_radius_required',
        'photo_path',
        'photo_type',
        'location_address',
        'visit_note',
        'status',
        'approval_code',
        'approval_token',
        'approval_token_expires_at',
        'manager_approved_at',
        'manager_approved_by',
        'approved_via',
        'reject_reason',
        'fingerspot_attendance_log_id',
        'reminder_count',
        'last_reminded_at',
    ];

    protected $casts = [
        'scan_date' => 'datetime',
        'latitude' => 'float',
        'longitude' => 'float',
        'distance_meters' => 'float',
        'attendance_radius_required' => 'boolean',
        'approval_token_expires_at' => 'datetime',
        'manager_approved_at' => 'datetime',
        'last_reminded_at' => 'datetime',
        'reminder_count' => 'integer',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function karyawan()
    {
        return $this->belongsTo(Karyawan::class, 'karyawan_nik', 'nik');
    }

    public function supervisor()
    {
        return $this->belongsTo(Karyawan::class, 'supervisor_nik', 'nik');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'manager_approved_by');
    }

    public function attendanceLog()
    {
        return $this->belongsTo(FingerspotAttendanceLog::class, 'fingerspot_attendance_log_id');
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', 'pending')->whereNull('manager_approved_at');
    }

    public function scopeForSupervisor(Builder $query, string $supervisorNik): Builder
    {
        return $query->where('supervisor_nik', $supervisorNik);
    }

    public function googleMapsUrl(): ?string
    {
        if ($this->latitude === null || $this->longitude === null) {
            return null;
        }

        return sprintf('https://www.google.com/maps?q=%.7f,%.7f', (float) $this->latitude, (float) $this->longitude);
    }
}
