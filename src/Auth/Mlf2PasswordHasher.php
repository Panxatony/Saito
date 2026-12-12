<?php

declare(strict_types=1);

/**
 * Saito - The Threaded Web Forum
 *
 * @copyright Copyright (c) the Saito Project Developers
 * @link https://github.com/Schlaefer/Saito
 * @license http://opensource.org/licenses/MIT
 */

namespace App\Auth;

use Authentication\PasswordHasher\AbstractPasswordHasher;
use Cake\Utility\Security;
use Cake\Utility\Text;

/**
 * mylittleforum 2.x salted sha1 passwords.
 */
class Mlf2PasswordHasher extends AbstractPasswordHasher
{
    /**
     * {@inheritDoc}
     */
    public function hash($password): string
    {
        // compare to includes/functions.inc.php generate_pw_hash() mlf 2.3
        $salt = self::_generateRandomString(10);
        $saltedHash = sha1($password . $salt); // legacy mylittleforum 2.x format; new passwords use bcrypt via the Fallback hasher skipcq: PHP-A1004
        $hashWithSalt = $saltedHash . $salt;

        return $hashWithSalt;
    }

    /**
     * Generate random string
     *
     * @param int $maxLength maximum length
     * @return string
     */
    protected static function _generateRandomString($maxLength = null)
    {
        $string = Security::hash(Text::uuid());
        if ($maxLength) {
            $string = substr($string, 0, $maxLength);
        }

        return $string;
    }

    /**
     * {@inheritDoc}
     */
    public function check($password, string $hash): bool
    {
        $out = false;
        // 40 hex digits of sha1 and 10 of salt, nothing else. Without this a
        // stored value of 40 characters has an empty salt and is checked as a
        // plain unsalted sha1 — the format the login chain says it refuses.
        if (preg_match('/\A[0-9a-f]{50}\z/i', $hash) !== 1) {
            return false;
        }
        // compare to includes/functions.inc.php is_pw_correct() mlf 2.3
        $saltedHash = substr($hash, 0, 40);
        $salt = substr($hash, 40, 10);
        // hash_equals: constant-time and, unlike ==, immune to PHP's
        // numeric-string type-juggling on "magic hash" (0e…) digests.
        if (hash_equals($saltedHash, sha1($password . $salt))) : // verifies legacy mlf2 passwords (constant-time); upgraded to bcrypt on next login skipcq: PHP-A1004
            $out = true;
        endif;

        return $out;
    }
}
