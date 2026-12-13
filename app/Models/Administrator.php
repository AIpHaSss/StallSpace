<?php

namespace App\Models;

use App\Support\GeneratedLoginId;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class Administrator extends Authenticatable
{
    use Notifiable;

    protected $table = 'administrator';

    protected $primaryKey = 'admin_id';

    public $timestamps = false;

    protected $fillable = [
        'first_name',
        'last_name',
        'username',
        'password_hash',
        'is_active',
        'must_change_password',
    ];

    protected $hidden = [
        'password_hash',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'must_change_password' => 'boolean',
        'created_at' => 'datetime',
    ];

    public function getAuthPasswordName()
    {
        return 'password_hash';
    }

    public function getAuthPassword()
    {
        return $this->password_hash;
    }

    public function loginId(): ?string
    {
        return GeneratedLoginId::format('ADM', $this->getKey());
    }
}
