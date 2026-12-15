<?php

namespace App\Models;


use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use App\Enums\Role;

class Employee extends Model
{
    use HasFactory;

    protected $casts = ['role' => \App\Enums\Role::class];

    public function role(): ?\App\Enums\Role
    {
        return $this->employee?->role;
    }

    public function user():HasOne{
        return $this->hasOne(User::class,'employees_id');
    }

    

    
}
