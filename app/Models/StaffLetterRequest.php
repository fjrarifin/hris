<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StaffLetterRequest extends Model
{
    protected $fillable = [
        'user_id',
        'karyawan_nik',
        'letter_number',
        'letter_type',
        'purpose',
        'recipient_name',
        'status',
        'verification_code',
        'issued_at',
        'download_count',
        'last_downloaded_at',
    ];

    protected $casts = [
        'issued_at' => 'datetime',
        'last_downloaded_at' => 'datetime',
        'download_count' => 'integer',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function karyawan()
    {
        return $this->belongsTo(Karyawan::class, 'karyawan_nik', 'nik');
    }
}
