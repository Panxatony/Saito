<?php

declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Count failed second-factor attempts per account, and lock for longer each
 * time the count fills up.
 *
 * The count used to live in the cache, ten attempts per fifteen minutes with
 * no memory beyond that: about 960 guesses a day at a six-digit code, for
 * somebody who already has the password. A cache entry also cannot carry a
 * lock of a day, and is gone with every deploy.
 *
 * `second_factor_failures` counts the failures since the last success;
 * `second_factor_locked_until` (UTC) is null while nothing is locked.
 */
class AddSecondFactorLockToUsers extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('users')
            ->addColumn('second_factor_failures', 'integer', ['default' => 0, 'null' => false])
            ->addColumn('second_factor_locked_until', 'datetime', ['default' => null, 'null' => true])
            ->update();
    }
}
