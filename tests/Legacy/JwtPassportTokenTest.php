<?php

namespace Tests\Legacy;

use App\Enums\UserLevel;
use App\Enums\UserStatus;
use App\Models\LegacyUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesTestTenant;
use Tests\TestCase;

/**
 * BE.v1 accepting the RS256 access tokens BE.v2 issues.
 *
 * A signature alone is not enough: v1 has to refuse a token that expired, was
 * revoked, or carries claims the user row no longer matches, and answer
 * "refresh_token" so the frontend runs the OAuth refresh grant.
 */
class JwtPassportTokenTest extends TestCase
{
    use CreatesTestTenant;

    private const USERNAME = 'jwtv2_user';

    private const PASSWORD = 'jwtv2-pass-123';

    private const REFRESH = ['success' => false, 'error' => 'refresh_token'];

    private \JWT $jwt;

    private string $publicKeyPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensureTestTenantExists();
        $this->loadLegacyClasses();

        $this->publicKeyPath = tempnam(sys_get_temp_dir(), 'oauth-public-');
        file_put_contents($this->publicKeyPath, config('passport.public_key'));

        $instance = \InstanceConfig::createFromCode('TEST001');
        $db = new \Database($instance);
        $this->jwt = new \JWT($instance->jwt_key, $db, null, new \Systemlog($db), $this->publicKeyPath);

        $this->makeUser();
    }

    protected function tearDown(): void
    {
        self::$testTenant?->run(function () {
            $ids = LegacyUser::where('username', self::USERNAME)->pluck('id');
            DB::table('oauth_access_tokens')->whereIn('user_id', $ids)->delete();
            LegacyUser::whereIn('id', $ids)->delete();
        });
        @unlink($this->publicKeyPath);

        parent::tearDown();
    }

    public function test_a_live_passport_token_is_accepted(): void
    {
        $this->assertSame(['success' => true], $this->jwt->check_token($this->issueToken()));
    }

    public function test_an_expired_passport_token_asks_for_a_refresh(): void
    {
        $expired = $this->resign($this->issueToken(), ['exp' => time() - 60]);

        $this->assertSame(self::REFRESH, $this->jwt->check_token($expired));
    }

    /**
     * Guards the test above: re-signing alone must not be what fails it.
     */
    public function test_a_resigned_unexpired_passport_token_is_accepted(): void
    {
        $resigned = $this->resign($this->issueToken(), ['exp' => time() + 600]);

        $this->assertSame(['success' => true], $this->jwt->check_token($resigned));
    }

    public function test_a_revoked_passport_token_asks_for_a_refresh(): void
    {
        $token = $this->issueToken();

        self::$testTenant->run(fn () => DB::table('oauth_access_tokens')
            ->where('id', $this->claims($token)['jti'])
            ->update(['revoked' => true]));

        $this->assertSame(self::REFRESH, $this->jwt->check_token($token));
    }

    /**
     * Passport purges revoked and expired rows, so no row means no session.
     */
    public function test_a_passport_token_without_a_row_asks_for_a_refresh(): void
    {
        $token = $this->issueToken();

        self::$testTenant->run(fn () => DB::table('oauth_access_tokens')
            ->where('id', $this->claims($token)['jti'])
            ->delete());

        $this->assertSame(self::REFRESH, $this->jwt->check_token($token));
    }

    public function test_changed_roles_ask_for_a_refresh(): void
    {
        $token = $this->issueToken();

        $this->updateUser(['roles' => json_encode([['role' => 30, 'room' => 'room-hash']])]);

        $this->assertSame(self::REFRESH, $this->jwt->check_token($token));
    }

    public function test_a_changed_user_level_asks_for_a_refresh(): void
    {
        $token = $this->issueToken();

        $this->updateUser(['userlevel' => UserLevel::Admin->value]);

        $this->assertSame(self::REFRESH, $this->jwt->check_token($token));
    }

    public function test_a_new_temporary_password_asks_for_a_refresh(): void
    {
        $token = $this->issueToken();

        $this->updateUser(['temp_pw' => 'temp-123']);

        $this->assertSame(self::REFRESH, $this->jwt->check_token($token));
    }

    /**
     * A token issued after the change carries the new claims and passes, with
     * no flag to clear on the user row.
     */
    public function test_a_token_issued_after_the_change_is_accepted(): void
    {
        $this->updateUser(['roles' => json_encode([['role' => 30, 'room' => 'room-hash']])]);

        $this->assertSame(['success' => true], $this->jwt->check_token($this->issueToken()));
    }

    /**
     * The v1 flag is cleared only by a v1 login or refresh, so it must not
     * lock out a session that renews through OAuth.
     */
    public function test_the_v1_refresh_flag_does_not_apply_to_a_passport_token(): void
    {
        $token = $this->issueToken();

        $this->updateUser(['refresh_token' => 1]);

        $this->assertSame(['success' => true], $this->jwt->check_token($token));
    }

    /**
     * user_consent.php ignores outdated claims, never a dead session.
     */
    public function test_ignoring_the_refresh_accepts_outdated_claims_only(): void
    {
        $token = $this->issueToken();
        $expired = $this->resign($token, ['exp' => time() - 60]);

        $this->updateUser(['userlevel' => UserLevel::Admin->value]);

        $this->assertSame(['success' => true], $this->jwt->check_token($token, true));
        $this->assertSame(self::REFRESH, $this->jwt->check_token($expired, true));

        self::$testTenant->run(fn () => DB::table('oauth_access_tokens')
            ->where('id', $this->claims($token)['jti'])
            ->update(['revoked' => true]));

        $this->assertSame(self::REFRESH, $this->jwt->check_token($token, true));
    }

    /**
     * refresh_token.php uses this to keep a Passport token from being traded
     * for a v1 token, which never expires.
     */
    public function test_it_tells_a_passport_token_from_a_v1_token(): void
    {
        $this->assertTrue($this->jwt->is_oauth_token($this->issueToken()));
        $this->assertFalse($this->jwt->is_oauth_token($this->legacyJwt()));
        $this->assertFalse($this->jwt->is_oauth_token(null));
        $this->assertFalse($this->jwt->is_oauth_token('not-a-jwt'));
    }

    public function test_a_passport_token_with_a_bad_signature_is_refused(): void
    {
        [$header, $payload] = explode('.', $this->issueToken());

        $result = $this->jwt->check_token("{$header}.{$payload}.".$this->base64Url('not-a-signature'));

        $this->assertSame(['success' => false, 'error' => 'invalid_signature'], $result);
    }

    public function test_a_passport_token_of_a_suspended_user_is_refused(): void
    {
        $token = $this->issueToken();

        $this->updateUser(['status' => UserStatus::Suspended->value]);

        $this->assertSame(['success' => false, 'error' => 'user_not_active'], $this->jwt->check_token($token));
    }

    public function test_a_v1_token_still_follows_the_refresh_flag(): void
    {
        $token = $this->legacyJwt();

        $this->assertSame(['success' => true], $this->jwt->check_token($token));

        $this->updateUser(['refresh_token' => 1]);

        $this->assertSame(self::REFRESH, $this->jwt->check_token($token));
        $this->assertSame(['success' => true], $this->jwt->check_token($token, true));
    }

    public function test_a_v1_token_signed_with_another_key_is_refused(): void
    {
        $result = $this->jwt->check_token($this->legacyJwt('some-other-key'));

        $this->assertSame(['success' => false, 'error' => 'invalid_signature'], $result);
    }

    public function test_a_malformed_token_is_refused(): void
    {
        $this->assertFalse($this->jwt->check_token('not-a-jwt')['success']);
        $this->assertFalse($this->jwt->check_token('a.b.c')['success']);
    }

    // =========================================================
    // Helpers
    // =========================================================

    private function issueToken(): string
    {
        return $this->post('/api/v2/oauth/token', [
            'grant_type' => 'password',
            'client_id' => self::$client->id,
            'username' => self::USERNAME,
            'password' => self::PASSWORD,
        ], ['aula-instance-code' => 'TEST001'])->assertOk()->json('access_token');
    }

    /**
     * The same token with some claims replaced, signed with the Passport key.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function resign(string $token, array $overrides): string
    {
        $header = explode('.', $token)[0];
        $payload = $this->base64Url(json_encode([...$this->claims($token), ...$overrides]));

        openssl_sign("{$header}.{$payload}", $signature, config('passport.private_key'), OPENSSL_ALGO_SHA256);

        return "{$header}.{$payload}.".$this->base64Url($signature);
    }

    /**
     * @return array<string, mixed>
     */
    private function claims(string $token): array
    {
        return json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);
    }

    private function legacyJwt(?string $key = null): string
    {
        $user = self::$testTenant->run(fn () => LegacyUser::where('username', self::USERNAME)->firstOrFail());

        $header = $this->base64Url(json_encode(['alg' => 'HS512', 'typ' => 'JWT']));
        $payload = $this->base64Url(json_encode([
            'exp' => 0,
            'user_id' => $user->id,
            'user_hash' => $user->hash_id,
            'user_level' => 20,
            'roles' => [],
            'temp_pw' => null,
        ]));
        $signature = hash_hmac('sha512', "{$header}.{$payload}", $key ?? self::$testTenant->jwt_key, true);

        return "{$header}.{$payload}.".$this->base64Url($signature);
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function makeUser(): void
    {
        self::$testTenant->run(function () {
            LegacyUser::where('username', self::USERNAME)->delete();

            $user = new LegacyUser;
            $user->username = self::USERNAME;
            $user->displayname = self::USERNAME;
            $user->realname = self::USERNAME;
            $user->pw = password_hash(self::PASSWORD, PASSWORD_DEFAULT);
            $user->status = UserStatus::Active;
            $user->userlevel = UserLevel::User;
            $user->hash_id = 'jwtv2_'.Str::random(24);
            $user->roles = json_encode([]);
            $user->refresh_token = false;
            $user->save();
        });
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function updateUser(array $values): void
    {
        self::$testTenant->run(fn () => DB::table('au_users_basedata')
            ->where('username', self::USERNAME)
            ->update($values));
    }

    private function loadLegacyClasses(): void
    {
        global $allowed_include;
        $allowed_include = 1;

        $legacyBaseConfig = base_path('legacy/config/base_config.php');
        if (file_exists($legacyBaseConfig)) {
            require_once $legacyBaseConfig;
        }

        global $baseHelperDir, $baseClassDir;
        $baseHelperDir = base_path('legacy/src/classes/helpers/');
        $baseClassDir = base_path('legacy/src/classes/');

        if (! class_exists('Memcached')) {
            eval('
                class Memcached {
                    private $data = [];
                    public function addServer($host, $port) { return true; }
                    public function get($key) { return $this->data[$key] ?? null; }
                    public function set($key, $value, $expiration = 0) { $this->data[$key] = $value; return true; }
                    public function delete($key) { unset($this->data[$key]); return true; }
                }
            ');
        }

        foreach ([
            'InstanceConfig' => 'legacy/src/classes/helpers/InstanceConfig.php',
            'ResponseBuilder' => 'legacy/src/classes/helpers/ResponseBuilder.php',
            'Database' => 'legacy/src/classes/models/Database.php',
            'Converters' => 'legacy/src/classes/models/Converters.php',
            'Systemlog' => 'legacy/src/classes/models/Systemlog.php',
            'User' => 'legacy/src/classes/models/User.php',
            'JWT' => 'legacy/src/classes/helpers/JWT.php',
        ] as $class => $path) {
            if (! class_exists($class, false)) {
                require_once base_path($path);
            }
        }
    }
}
