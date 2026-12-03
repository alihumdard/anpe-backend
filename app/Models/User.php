<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\HasApiTokens;

/**
 * A platform account. One table holds all seven profiles of section 5.3:
 * `role` decides what the account may do, `region_id` what it may see.
 */
#[Fillable([
    'name', 'email', 'password', 'telephone',
    'role', 'region_id', 'office_id', 'statut', 'matricule',
])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'derniere_activite_at' => 'datetime',
            'heure_connexion' => 'datetime',
            'heure_deconnexion' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /** The region whose data this account may see; null means national scope. */
    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    public function office(): BelongsTo
    {
        return $this->belongsTo(Office::class);
    }

    /** Reads the permission matrix rather than hardcoding role names. */
    public function hasPermission(string $permission): bool
    {
        return (bool) DB::table('role_permissions')
            ->where('role', $this->role)
            ->where('permission', $permission)
            ->value('autorise');
    }
}
