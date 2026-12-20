<?php

declare(strict_types=1);

/**
 * Saito - The Threaded Web Forum
 *
 * @copyright Copyright (c) the Saito Project Developers
 * @link https://github.com/Schlaefer/Saito
 * @license http://opensource.org/licenses/MIT
 */

namespace Saito\User\Auth;

use Cake\Database\Expression\QueryExpression;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;

/**
 * What guessing at an account's second factor costs.
 *
 * Whoever reaches the second step has the password already, so the step is a
 * six-digit number (or a recovery code) and nothing else. Failures are
 * counted per account, not per client — an address is cheap to change — and
 * the count is only cleared by a success:
 *
 * - every tenth failure in a row locks the step;
 * - the first lock lasts 15 minutes, each further one twice as long as the
 *   one before, up to a day.
 *
 * That is 10 attempts at once, about 60 within the first day and 10 a day
 * after that, where a flat window allowed 960 a day for as long as somebody
 * cared to try.
 *
 * The price is that a stranger who has the password can keep the member out
 * of the second step by guessing. A device the member has trusted skips the
 * step and is not affected; otherwise the way out is a new password (the
 * stranger then no longer reaches the step and the lock runs out) or a reset
 * of the second factor by an administrator, which clears the count. A
 * password reset alone does not: it would hand whoever reads the member's
 * mail ten fresh guesses for every reset.
 */
class SecondFactorLock
{
    use LocatorAwareTrait;

    /**
     * @var int failures in a row that cause a lock
     */
    public const ATTEMPTS = 10;

    /**
     * @var int length of the first lock in seconds
     */
    public const FIRST_LOCK = 900;

    /**
     * @var int longest lock in seconds
     */
    public const LONGEST_LOCK = 86400;

    /**
     * When the account's second step opens again, or null if it is open.
     *
     * @param int $userId account
     * @return \Cake\I18n\DateTime|null
     */
    public function lockedUntil(int $userId): ?DateTime
    {
        $until = $this->read($userId)['second_factor_locked_until'];
        if (!$until instanceof DateTime || $until->isPast()) {
            return null;
        }

        return $until;
    }

    /**
     * Count a failed attempt; lock the step if that fills the count.
     *
     * @param int $userId account
     * @return \Cake\I18n\DateTime|null end of the lock this failure caused
     */
    public function registerFailure(int $userId): ?DateTime
    {
        $Users = $this->fetchTable('Users');
        // In the database, not read-add-write: two requests at the same
        // moment would otherwise count as one.
        $Users->updateAll(
            [new QueryExpression('second_factor_failures = second_factor_failures + 1')],
            ['id' => $userId],
        );
        $failures = (int)$this->read($userId)['second_factor_failures'];
        if ($failures === 0 || $failures % self::ATTEMPTS !== 0) {
            return null;
        }

        $until = DateTime::now()->addSeconds(self::lockSeconds($failures));
        $Users->updateAll(['second_factor_locked_until' => $until], ['id' => $userId]);

        return $until;
    }

    /**
     * Forget the failures: the second factor was shown, or taken away.
     *
     * @param int $userId account
     * @return void
     */
    public function clear(int $userId): void
    {
        $this->fetchTable('Users')->updateAll(
            ['second_factor_failures' => 0, 'second_factor_locked_until' => null],
            ['id' => $userId, 'OR' => [
                'second_factor_failures >' => 0,
                'second_factor_locked_until IS NOT' => null,
            ]],
        );
    }

    /**
     * Length of the lock a number of failures in a row has earned.
     *
     * @param int $failures failures in a row, a multiple of ATTEMPTS
     * @return int seconds
     */
    public static function lockSeconds(int $failures): int
    {
        $locks = intdiv($failures, self::ATTEMPTS);
        if ($locks < 1) {
            return 0;
        }
        // Capped before the shift, which would overflow long before anybody
        // has failed often enough to matter.
        $doublings = min($locks - 1, 16);

        return min(self::FIRST_LOCK << $doublings, self::LONGEST_LOCK);
    }

    /**
     * The two columns of an account.
     *
     * @param int $userId account
     * @return array{second_factor_failures: int, second_factor_locked_until: \Cake\I18n\DateTime|null}
     */
    private function read(int $userId): array
    {
        $row = $this->fetchTable('Users')->find()
            ->select(['second_factor_failures', 'second_factor_locked_until'])
            ->where(['id' => $userId])
            ->disableHydration()
            ->first();

        return [
            'second_factor_failures' => (int)($row['second_factor_failures'] ?? 0),
            'second_factor_locked_until' => $row['second_factor_locked_until'] ?? null,
        ];
    }
}
