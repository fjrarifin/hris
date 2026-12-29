<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmployeeCsatTarget extends Model
{
    protected $fillable = [
        'employee_nik',
        'period_month',
        'target_count',
        'achieved_notified_at',
        'last_reminded_at',
        'reminder_count',
        'updated_by',
    ];

    protected $casts = [
        'target_count' => 'integer',
        'achieved_notified_at' => 'datetime',
        'last_reminded_at' => 'datetime',
        'reminder_count' => 'integer',
    ];

    public function employee()
    {
        return $this->belongsTo(Karyawan::class, 'employee_nik', 'nik');
    }
}
