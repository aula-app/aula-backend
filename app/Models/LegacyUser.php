<?php

declare(strict_types=1);

namespace App\Models;

use App\Auth\AccessTokenRevocation;
use App\Enums\UserLevel;
use App\Enums\UserStatus;
use App\Relations\RoomMember;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;
use Laravel\Socialite\Contracts\User as SocialiteUser;

/**
 * Legacy User model
 * @property-read Pivot $pivot
 */
class LegacyUser extends Model implements Authenticatable, OAuthenticatable
{
    use HasApiTokens;
    use Notifiable;

    /**
     * The table associated with the model.
     */
    protected $table = 'au_users_basedata';

    /**
     * The primary key for the model.
     */
    protected $primaryKey = 'id';

    /**
     * Indicates if the model should be timestamped.
     */
    public $timestamps = false;

    /**
     * The attributes that should be hidden for serialization.
     */
    protected $hidden = [
        'pw',
        'hash_id',
        'refresh_token',
        'temp_pw',
    ];

    /**
     * The attributes that should be cast.
     */
    protected $casts = [
        'id' => 'integer',
        'userlevel' => UserLevel::class,
        'status' => UserStatus::class,
        'refresh_token' => 'boolean',
        'created' => 'datetime',
        'last_update' => 'datetime',
        'last_login' => 'datetime',
    ];

    public function rooms(): BelongsToMany
    {
        return $this->belongsToMany(LegacyRoom::class, 'au_rel_rooms_users', 'user_id', 'room_id')->using(RoomMember::class)->withPivot('room_member_role');
    }

    /**
     * Writes that bypass the model, DB::table() ones, revoke on their own.
     */
    protected static function booted(): void
    {
        static::updated(function (self $user): void {
            if ($user->wasChanged(AccessTokenRevocation::CLAIM_COLUMNS)) {
                AccessTokenRevocation::forUser($user->id);
            }
        });
    }

    /**
     * Build an unsaved user from SSO claims. Caller is responsible for ->save().
     */
    public static function fromSocialiteUser(SocialiteUser $socialiteUser): self
    {
        if ($socialiteUser->getNickname() === null) {
            Log::warning('SSO: nickname missing from upstream IdP — falling back to email for username.', [
                'sub' => $socialiteUser->getId(),
                'email' => $socialiteUser->getEmail(),
            ]);
        }

        $username = $socialiteUser->getNickname() ?? $socialiteUser->getEmail();

        $user = new self;
        $user->email = $socialiteUser->getEmail();
        $user->sso_sub = $socialiteUser->getId();
        $user->username = $username;
        $user->displayname = $socialiteUser->getName() ?? $username;
        $user->hash_id = md5($username . \Str::random(16));
        $user->userlevel = UserLevel::User;
        $user->status = UserStatus::Active;

        return $user;
    }

    /**
     * Check if the user is active.
     */
    public function isActive(): bool
    {
        return $this->status === UserStatus::Active;
    }

    public function isAdmin(): bool
    {
        return $this->userlevel === UserLevel::Admin;
    }

    /**
     * Verify the user's password.
     * Supports both bcrypt hashed passwords and temporary passwords.
     */
    public function checkPassword(string $password): bool
    {
        // Check temporary password first (timing attack safe plain text match)
        if (! empty($this->temp_pw) && hash_equals($this->temp_pw, $password)) {
            return true;
        }

        // au_users_basedata.pw is nullable: directory-imported rows have none.
        if (empty($this->pw)) {
            return false;
        }

        // Check hashed password using PHP's password_verify (bcrypt)
        return password_verify($password, $this->pw);
    }

    /**
     * Passport calls this in preference to the configured hasher, so the
     * temp_pw path stays reachable through the password grant.
     */
    public function validateForPassportPasswordGrant(string $password): bool
    {
        return $this->checkPassword($password);
    }

    // Authenticatable interface methods

    /**
     * Get the name of the unique identifier for the user.
     */
    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    /**
     * Get the unique identifier for the user.
     */
    public function getAuthIdentifier(): mixed
    {
        return $this->id;
    }

    /**
     * Get the password for the user.
     */
    public function getAuthPassword(): string
    {
        // Nullable column; returning null here is a TypeError, which surfaces
        // as a 500 and tells a caller the username exists.
        return (string) $this->pw;
    }

    /**
     * Get the token value for the "remember me" session.
     */
    public function getRememberToken(): ?string
    {
        return null;
    }

    /**
     * Set the token value for the "remember me" session.
     */
    public function setRememberToken($value): void
    {
        // Not used in JWT authentication
    }

    /**
     * Get the column name for the "remember me" token.
     */
    public function getRememberTokenName(): string
    {
        return '';
    }

    /**
     * Get the password hash for the user (Laravel 11+).
     */
    public function getAuthPasswordName(): string
    {
        return 'pw';
    }

    /**
     * Needs a custom override because AccessTokenController::issueToken is looking for matching 'email' with
     * provided $username from the HTTP request body.
     *
     * Additionally, we can put all other unauthenticated exceptions here: status not active, sso in use. We accept
     * that failing those checks doesn't produce a more specific error message because that would be leaking
     * unnecessary information to the API client, enabling potential user enumeration et al.
     */
    public function findForPassport(string $username): ?LegacyUser
    {
        return $this
            ->where('username', $username)
            ->where('status', UserStatus::Active)
            ->where('sso_sub', null)
            ->first();
    }

    /**
     * @psalm-suppress UndefinedMagicPropertyFetch
     */
    public function updateRolesJson(): void
    {
        $legacyRoles = $this->rooms->map(fn($r) => [
            "room" => $r->hash_id,
            "role" => $r->pivot->room_member_role,
        ]);
        $this->roles = json_encode($legacyRoles);
    }
}
