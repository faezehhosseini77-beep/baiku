<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

// role and phone are deliberately not fillable: a request can never choose its own role.
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * A new user is a customer unless a command or the panel says otherwise.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'role' => 'customer',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
        ];
    }

    /**
     * Customers sign in by SMS code and have no password (stage 9-5). Laravel's remember-me
     * refuses a user whose password is not a string, so an empty string stands in for null.
     * It never passes a password check (Hash::check against an empty hash is false), and the
     * remember-me cookie still needs the user's random remember_token, rotated on logout.
     */
    public function getAuthPassword(): string
    {
        return (string) $this->password;
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function isStaff(): bool
    {
        return $this->role->isStaff();
    }

    public function isAdmin(): bool
    {
        return $this->role === UserRole::Admin;
    }

    /** What goods cost the shop and its profit: admin only, never staff. */
    public function canSeeCosts(): bool
    {
        return $this->isAdmin();
    }

    /**
     * Only admin and staff may use the admin panel (B-7-5); a customer gets 403 there,
     * and Filament's login page answers a customer like a wrong password.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return $panel->getId() === 'admin' && $this->isStaff();
    }
}
