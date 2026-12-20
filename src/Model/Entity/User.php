<?php

declare(strict_types=1);

/**
 * Saito - The Threaded Web Forum
 *
 * @copyright Copyright (c) the Saito Project Developers
 * @link https://github.com/Schlaefer/Saito
 * @license http://opensource.org/licenses/MIT
 */

namespace App\Model\Entity;

use Cake\ORM\Entity;
use Saito\User\ForumsUserInterface;
use Saito\User\ForumsUserTrait;

class User extends Entity implements ForumsUserInterface
{
    use ForumsUserTrait;

    /**
     * Mass-assignment guard.
     *
     * The framework default is fully-open (`'*' => true`), so a
     * `patchEntity($user, $requestData)` that forgets a `fields` whitelist
     * would let a user set ANY column on themselves — including their own
     * role. Deny the privilege- and security-relevant columns by default so
     * such a slip cannot escalate:
     *  - `user_type`     — the role (user/mod/owner)
     *  - `activate_code` — account-activation gate
     *  - `user_lock`     — the locked/blocked flag
     *  - `id`            — the identity itself
     *
     * The legitimate writers of these columns are unaffected: they either use
     * `->set()` (which is unguarded) or pass an explicit `fields` /
     * `accessibleFields` option — both bypass this guard. Only the accidental
     * bulk-assignment path is closed. Everything else stays assignable via the
     * retained `'*' => true`.
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [
        '*' => true,
        'id' => false,
        'user_type' => false,
        'activate_code' => false,
        'user_lock' => false,
        // Which terms version this account has agreed to. Never mass-assignable:
        // it is set by the code that witnesses the agreement (registration, and
        // UsersController::tosAccept), and a request that could name it could
        // pre-accept terms it never saw.
        'tos_accepted_version' => false,
        // What every login of the account is tied to; raised by "sign out
        // everywhere" (UsersTable::endAllLogins()) and by nothing else.
        'login_generation' => false,
        // Kept by Saito\User\Auth\SecondFactorLock.
        'second_factor_failures' => false,
        'second_factor_locked_until' => false,
    ];

    /**
     * What a login of this account is signed over.
     *
     * The remember-me cookie is an HMAC over the user name and this value,
     * and a session carries a hash of it (AuthUserComponent). It is the
     * password hash, so a new password ends every login elsewhere, followed
     * by the account's `login_generation` once that is above zero, so "sign
     * out everywhere" does the same without a new password.
     *
     * At generation zero it is the password hash alone, byte for byte what
     * was signed before the column existed: an update signs nobody out.
     *
     * @return string|null null if the password was not loaded
     */
    protected function _getAuthTokenMaterial(): ?string
    {
        $password = $this->get('password');
        if ($password === null) {
            return null;
        }
        $generation = (int)$this->get('login_generation');

        return $generation > 0 ? $password . '|' . $generation : (string)$password;
    }
}
