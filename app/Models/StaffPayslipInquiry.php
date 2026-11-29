<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StaffPayslipInquiry extends Model
{
    protected $fillable = [
        'payroll_id',
        'user_id',
        'karyawan_nik',
        'category',
        'message',
        'status',
        'hr_response',
        'responded_by',
        'responded_at',
    ];

    protected $casts = [
        'responded_at' => 'datetime',
    ];

    public function payroll()
    {
        return $this->belongsTo(Payroll::class, 'payroll_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function responder()
    {
        return $this->belongsTo(User::class, 'responded_by');
    }
}
