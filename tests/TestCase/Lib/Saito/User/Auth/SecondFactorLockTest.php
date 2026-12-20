<?php

declare(strict_types=1);

namespace Saito\Test\User\Auth;

use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use Saito\Test\SaitoTestCase;
use Saito\User\Auth\SecondFactorLock;

class SecondFactorLockTest extends SaitoTestCase
{
    public array $fixtures = ['app.User'];

    private const USER_ID = 3;

    /**
     * 15 minutes, then twice as long each time, and never more than a day.
     */
    public function testLockLengths(): void
    {
        $this->assertSame(0, SecondFactorLock::lockSeconds(9));
        $this->assertSame(900, SecondFactorLock::lockSeconds(10));
        $this->assertSame(1800, SecondFactorLock::lockSeconds(20));
        $this->assertSame(3600, SecondFactorLock::lockSeconds(30));
        $this->assertSame(57600, SecondFactorLock::lockSeconds(70));
        $this->assertSame(86400, SecondFactorLock::lockSeconds(80));
        $this->assertSame(86400, SecondFactorLock::lockSeconds(10000));
    }

    /**
     * Nine failures cost nothing; the tenth locks.
     */
    public function testTheTenthFailureLocks(): void
    {
        $lock = new SecondFactorLock();
        for ($i = 0; $i < 9; $i++) {
            $this->assertNull($lock->registerFailure(self::USER_ID));
        }
        $this->assertNull($lock->lockedUntil(self::USER_ID));

        $until = $lock->registerFailure(self::USER_ID);

        $this->assertNotNull($until);
        $this->assertEqualsWithDelta(time() + 900, $until->getTimestamp(), 30);
        $this->assertNotNull($lock->lockedUntil(self::USER_ID));
        $this->assertNull($lock->lockedUntil(1), 'another account is not locked');
    }

    /**
     * A lock in the past is no lock.
     */
    public function testALockRunsOut(): void
    {
        TableRegistry::getTableLocator()->get('Users')->updateAll(
            ['second_factor_failures' => 10, 'second_factor_locked_until' => new DateTime('-1 second')],
            ['id' => self::USER_ID],
        );

        $this->assertNull((new SecondFactorLock())->lockedUntil(self::USER_ID));
    }

    /**
     * Clearing forgets the count and the lock.
     */
    public function testClear(): void
    {
        $lock = new SecondFactorLock();
        for ($i = 0; $i < 10; $i++) {
            $lock->registerFailure(self::USER_ID);
        }

        $lock->clear(self::USER_ID);

        $this->assertNull($lock->lockedUntil(self::USER_ID));
        $user = TableRegistry::getTableLocator()->get('Users')->get(self::USER_ID);
        $this->assertSame(0, $user->get('second_factor_failures'));
    }

    /**
     * Taking the second factor away takes the lock with it.
     */
    public function testAResetOfTheSecondFactorClears(): void
    {
        $lock = new SecondFactorLock();
        for ($i = 0; $i < 10; $i++) {
            $lock->registerFailure(self::USER_ID);
        }

        TableRegistry::getTableLocator()->get('Users')->resetSecondFactor(self::USER_ID);

        $this->assertNull($lock->lockedUntil(self::USER_ID));
    }
}
