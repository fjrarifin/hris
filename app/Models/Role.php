<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Role extends Model
{
    protected $fillable = [
        'slug',
        'name',
        'description',
        'level',
        'is_active',
        'is_system',
    ];

    protected $casts = [
        'level' => 'integer',
        'is_active' => 'boolean',
        'is_system' => 'boolean',
    ];

    public function menus()
    {
        return $this->belongsToMany(Menu::class);
    }

    public function frontendMenus()
    {
        return $this->belongsToMany(FrontendMenu::class, 'frontend_menu_role_access')
            ->withTimestamps();
    }

    public function users()
    {
        return $this->hasMany(User::class);
    }

    public function permissions()
    {
        return $this->belongsToMany(Permission::class);
    }
}
