<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmployeeCsatIndicator extends Model
{
    protected $fillable = [
        'code',
        'label',
        'description',
        'sort_order',
        'is_active',
    ];

    protected $casts = [
        'sort_order' => 'integer',
        'is_active' => 'boolean',
    ];
}
