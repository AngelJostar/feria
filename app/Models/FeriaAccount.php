<?php

namespace App\Models;

use Database\Factories\FeriaAccountFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;

class FeriaAccount extends Authenticatable
{
    /** @use HasFactory<FeriaAccountFactory> */
    use HasFactory, HasUuids;

    protected $table = 'demo_accounts';

    protected $fillable = ['name', 'username', 'password'];

    protected $hidden = ['password', 'remember_token'];

    protected $attributes = ['role' => 'USER', 'session_version' => 1];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'session_version' => 'integer'];
    }

    public function destination(): string
    {
        return $this->role === 'ADMIN' ? '/administracion' : '/wallet';
    }
}
