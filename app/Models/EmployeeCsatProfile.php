<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class EmployeeCsatProfile extends Model
{
    protected $fillable = [
        'employee_nik',
        'public_token',
        'is_active',
        'monthly_target',
        'token_rotated_at',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'monthly_target' => 'integer',
        'token_rotated_at' => 'datetime',
    ];

    public function employee()
    {
        return $this->belongsTo(Karyawan::class, 'employee_nik', 'nik');
    }

    public function responses()
    {
        return $this->hasMany(EmployeeCsatResponse::class, 'profile_id');
    }

    public static function generateUniqueToken(): string
    {
        do {
            $token = Str::random(20);
        } while (static::query()->where('public_token', $token)->exists());

        return $token;
    }

    public static function ensureForNik(string $nik): self
    {
        $existing = static::query()->where('employee_nik', $nik)->first();
        if ($existing) {
            return $existing;
        }

        return static::query()->create([
            'employee_nik' => $nik,
            'public_token' => static::generateUniqueToken(),
            'is_active' => true,
        ]);
    }

    public function rotateToken(): self
    {
        $this->forceFill([
            'public_token' => static::generateUniqueToken(),
            'token_rotated_at' => now(),
        ])->save();

        return $this->fresh();
    }

    public function publicSurveyUrl(): string
    {
        $base = rtrim((string) config('services.frontend.base_url', 'https://hr.hompimplay.id'), '/');

        return "{$base}/nilai/{$this->public_token}";
    }
}
