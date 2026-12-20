<?php

declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * A number per account that every login is tied to.
 *
 * A remember-me cookie is signed over the account's password hash, and a
 * session carries a fingerprint of it, so a new password ends every login
 * elsewhere. Nothing else did: a cookie copied off a device stayed good until
 * it ran out, and the member had no way to end it short of changing the
 * password.
 *
 * `login_generation` goes into both the signature and the fingerprint once it
 * is above zero. "Sign out everywhere" raises it. At zero, which is where
 * every account starts, cookies and sessions are what they were, so nobody is
 * signed out by this migration.
 */
class AddLoginGenerationToUsers extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('users')
            ->addColumn('login_generation', 'integer', ['default' => 0, 'null' => false])
            ->update();
    }
}
