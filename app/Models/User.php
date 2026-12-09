<?php

namespace App\Models;

use App\Support\EmailIndex;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use Notifiable;

    public const STATUS_INVITED = 'invited';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_SUSPENDED = 'suspended';

    protected $fillable = ['name', 'email', 'is_admin'];

    /** Nada criptográfico ni de 2FA debe salir en serializaciones accidentales. */
    protected $hidden = [
        'email_hash', 'auth_hash', 'remember_token',
        'protected_vault_key', 'recovery_vault_key', 'escrow_vault_key', 'protected_private_key',
        'two_factor_secret', 'two_factor_last_timestep',
    ];

    protected function casts(): array
    {
        return [
            'email' => 'encrypted',
            'two_factor_secret' => 'encrypted',
            'is_admin' => 'boolean',
            'calendar_digest' => 'boolean',
            'sales_digest' => 'boolean',
            'sales_alerts' => 'boolean',
            'modules' => 'array',
            'kdf_iterations' => 'integer',
            'two_factor_confirmed_at' => 'datetime',
            'activated_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password_changed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (User $user) {
            if ($user->isDirty('email')) {
                $user->email_hash = EmailIndex::hash($user->email);
            }
        });
    }

    public static function findByEmail(string $email): ?self
    {
        return static::where('email_hash', EmailIndex::hash($email))->first();
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('status', self::STATUS_ACTIVE);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /** Módulos efectivos (asignados por un administrador o los de por defecto según el rol). */
    public function moduleKeys(): array
    {
        return \App\Support\Modules::of($this);
    }

    public function hasModule(string $module): bool
    {
        return in_array($module, $this->moduleKeys(), true);
    }

    /** Rol en el módulo Ventas: vendedor | supervisor, o null si no tiene el módulo. */
    public function salesRole(): ?string
    {
        if (! $this->hasModule('ventas')) {
            return null;
        }

        return $this->sales_role === 'supervisor' ? 'supervisor' : 'vendedor';
    }

    public function isSalesSupervisor(): bool
    {
        return $this->salesRole() === 'supervisor';
    }

    /** ¿Custodia la llave de la organización vigente? (reasignación de prospectos y recuperación asistida) */
    public function holdsOrganizationKey(): bool
    {
        $org = OrganizationKey::current();

        return $org && $org->holders()->where('user_id', $this->id)->exists();
    }

    public function homeRoute(): string
    {
        return \App\Support\Modules::homeRoute($this);
    }

    public function hasTwoFactor(): bool
    {
        return $this->two_factor_confirmed_at !== null && $this->two_factor_secret !== null;
    }

    /** El "password" del guard es el hash del authKey (nunca la contraseña maestra). */
    public function getAuthPassword(): string
    {
        return (string) $this->auth_hash;
    }

    /** Material que el navegador necesita para desbloquear la bóveda. Todo va cifrado. */
    public function keyMaterial(): array
    {
        return [
            'kdf_salt' => $this->kdf_salt,
            'kdf_iterations' => $this->kdf_iterations,
            'protected_vault_key' => $this->protected_vault_key,
            'protected_private_key' => $this->protected_private_key,
            'public_key' => $this->public_key,
        ];
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(Invitation::class);
    }

    public function consents(): HasMany
    {
        return $this->hasMany(Consent::class);
    }

    public function ownedItems(): HasMany
    {
        return $this->hasMany(VaultItem::class, 'owner_id');
    }

    public function ownedLists(): HasMany
    {
        return $this->hasMany(DataList::class, 'owner_id');
    }

    public function calendar(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Calendar::class, 'owner_id');
    }

    public function knownDevices(): HasMany
    {
        return $this->hasMany(KnownDevice::class);
    }
}
