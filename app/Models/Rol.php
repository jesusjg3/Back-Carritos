<?php

namespace App\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Model;

class Rol extends Model
{
    use SoftDeletes;

    public const DRIVER = 'conductor';

    protected $fillable = [
        'rol_name',
    ];

    public function users()
    {
        return $this->hasMany(User::class);
    }

    public function tabs()
    {
        return $this->hasMany(Tabs::class);
    }
}



