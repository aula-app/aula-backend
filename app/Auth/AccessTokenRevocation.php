<?php

declare(strict_types=1);

namespace App\Auth;

use Laravel\Passport\Passport;

/**
 * BE.v1 authorizes with the claims of the access token and does not compare
 * them with the user row. A write to one of CLAIM_COLUMNS therefore revokes
 * the user's access tokens: the client then runs the refresh grant and gets
 * the current claims from PassportJwtClaims\AulaClaims.
 *
 * BE.v1 does the same in User::revokeOAuthTokens.
 */
final class AccessTokenRevocation
{
    /** @var list<string> */
    public const array CLAIM_COLUMNS = ['userlevel', 'roles', 'temp_pw'];

    /**
     * Refresh tokens stay valid. Has to run on the tenant connection.
     */
    public static function forUser(int $userId): void
    {
        Passport::token()->newQuery()
            ->where('user_id', $userId)
            ->where('revoked', false)
            ->update(['revoked' => true]);
    }
}
