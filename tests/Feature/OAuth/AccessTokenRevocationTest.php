<?php

declare(strict_types=1);

namespace Tests\Feature\OAuth;

use App\Auth\AccessTokenRevocation;
use App\Enums\UserLevel;
use App\Enums\UserStatus;
use App\Models\LegacyUser;
use App\Services\Idp\RoomEnrolment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesTestTenant;
use Tests\TestCase;

/**
 * BE.v1 no longer compares the claims of a Passport token with the user row,
 * so every BE.v2 write to those claims has to revoke the user's access tokens.
 */
class AccessTokenRevocationTest extends TestCase
{
    use CreatesTestTenant;

    private const USERNAME = 'revocation_user';

    private const OTHER_USERNAME = 'revocation_other';

    private const PASSWORD = 'revocation-pass-123';

    private const ROOM_HASH = 'revocation-room-hash';

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensureTestTenantExists();

        $this->makeUser(self::USERNAME);
        $this->makeUser(self::OTHER_USERNAME);
    }

    protected function tearDown(): void
    {
        self::$testTenant?->run(function () {
            $ids = LegacyUser::whereIn('username', [self::USERNAME, self::OTHER_USERNAME])->pluck('id');
            DB::table('oauth_access_tokens')->whereIn('user_id', $ids)->delete();
            DB::table('au_rel_rooms_users')->whereIn('user_id', $ids)->delete();
            DB::table('au_rooms')->where('hash_id', self::ROOM_HASH)->delete();
            LegacyUser::whereIn('id', $ids)->delete();
        });

        parent::tearDown();
    }

    public function test_it_revokes_the_access_tokens_of_one_user(): void
    {
        $mine = $this->issueToken(self::USERNAME);
        $theirs = $this->issueToken(self::OTHER_USERNAME);

        self::$testTenant->run(fn () => AccessTokenRevocation::forUser($this->user()->id));

        $this->assertTrue($this->isRevoked($mine));
        $this->assertFalse($this->isRevoked($theirs));
    }

    public function test_a_changed_user_level_revokes_the_access_tokens(): void
    {
        $token = $this->issueToken(self::USERNAME);

        self::$testTenant->run(function () {
            $user = $this->user();
            $user->userlevel = UserLevel::Admin;
            $user->save();
        });

        $this->assertTrue($this->isRevoked($token));
    }

    public function test_changed_roles_revoke_the_access_tokens(): void
    {
        $token = $this->issueToken(self::USERNAME);

        self::$testTenant->run(function () {
            $user = $this->user();
            $user->roles = json_encode([['role' => 30, 'room' => self::ROOM_HASH]]);
            $user->save();
        });

        $this->assertTrue($this->isRevoked($token));
    }

    public function test_a_changed_temporary_password_revokes_the_access_tokens(): void
    {
        $token = $this->issueToken(self::USERNAME);

        self::$testTenant->run(function () {
            $user = $this->user();
            $user->temp_pw = 'temp-123';
            $user->save();
        });

        $this->assertTrue($this->isRevoked($token));
    }

    public function test_a_change_outside_the_claims_keeps_the_access_tokens(): void
    {
        $token = $this->issueToken(self::USERNAME);

        self::$testTenant->run(function () {
            $user = $this->user();
            $user->displayname = 'Another name';
            $user->save();
        });

        $this->assertFalse($this->isRevoked($token));
    }

    public function test_enrolling_into_a_room_revokes_the_access_tokens(): void
    {
        $token = $this->issueToken(self::USERNAME);

        $this->enrol();

        $this->assertTrue($this->isRevoked($token));
    }

    public function test_enrolling_again_keeps_the_access_tokens(): void
    {
        $this->enrol();
        $token = $this->issueToken(self::USERNAME);

        $this->enrol();

        $this->assertFalse($this->isRevoked($token));
    }

    public function test_unenrolling_from_a_room_revokes_the_access_tokens(): void
    {
        $roomId = $this->enrol();
        $token = $this->issueToken(self::USERNAME);

        self::$testTenant->run(fn () => app(RoomEnrolment::class)
            ->unenrol($this->user()->id, $roomId, self::ROOM_HASH));

        $this->assertTrue($this->isRevoked($token));
    }

    // =========================================================
    // Helpers
    // =========================================================

    private function enrol(): int
    {
        return self::$testTenant->run(function (): int {
            $roomId = DB::table('au_rooms')->where('hash_id', self::ROOM_HASH)->value('id')
                ?? DB::table('au_rooms')->insertGetId([
                    'room_name' => 'Revocation room',
                    'hash_id' => self::ROOM_HASH,
                    'status' => 1,
                    'type' => 0,
                ]);

            app(RoomEnrolment::class)->enrol($this->user()->id, (int) $roomId, self::ROOM_HASH, 20);

            return (int) $roomId;
        });
    }

    private function issueToken(string $username): string
    {
        return $this->post('/api/v2/oauth/token', [
            'grant_type' => 'password',
            'client_id' => self::$client->id,
            'username' => $username,
            'password' => self::PASSWORD,
        ], ['aula-instance-code' => 'TEST001'])->assertOk()->json('access_token');
    }

    private function isRevoked(string $token): bool
    {
        $claims = json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);

        $row = self::$testTenant->run(fn () => DB::table('oauth_access_tokens')
            ->where('id', $claims['jti'])
            ->first(['revoked']));

        $this->assertNotNull($row, 'The token has no row on the tenant connection.');

        return (bool) $row->revoked;
    }

    /**
     * Only callable inside the tenant.
     */
    private function user(): LegacyUser
    {
        return LegacyUser::where('username', self::USERNAME)->firstOrFail();
    }

    private function makeUser(string $username): void
    {
        self::$testTenant->run(function () use ($username) {
            LegacyUser::where('username', $username)->delete();

            $user = new LegacyUser;
            $user->username = $username;
            $user->displayname = $username;
            $user->realname = $username;
            $user->pw = password_hash(self::PASSWORD, PASSWORD_DEFAULT);
            $user->status = UserStatus::Active;
            $user->userlevel = UserLevel::User;
            $user->hash_id = 'revocation_'.Str::random(24);
            $user->roles = json_encode([]);
            $user->refresh_token = false;
            $user->save();
        });
    }
}
