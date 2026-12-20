<?php

declare(strict_types=1);

namespace Saito\Test\Http;

use Cake\Event\Event;
use Cake\Event\EventManager;
use Cake\TestSuite\TestCase;
use RuntimeException;
use Saito\Http\AfterResponse;

class AfterResponseTest extends TestCase
{
    public function tearDown(): void
    {
        AfterResponse::setDeferred(null);
        EventManager::instance()->off('Server.terminate');
        parent::tearDown();
    }

    /**
     * No server API that can answer first: the task runs where it stands.
     */
    public function testRunsAtOnceWhereNothingCanBeDeferred(): void
    {
        AfterResponse::setDeferred(false);
        $ran = 0;

        AfterResponse::run(function () use (&$ran): void {
            $ran++;
        });

        $this->assertSame(1, $ran);
        $this->assertSame(0, AfterResponse::pending());
    }

    /**
     * Deferred, the task waits for the event CakePHP fires once the response
     * has been handed to the client.
     */
    public function testWaitsForServerTerminate(): void
    {
        AfterResponse::setDeferred(true);
        $ran = [];

        AfterResponse::run(function () use (&$ran): void {
            $ran[] = 'a';
        });
        AfterResponse::run(function () use (&$ran): void {
            $ran[] = 'b';
        });
        $this->assertSame([], $ran);
        $this->assertSame(2, AfterResponse::pending());

        EventManager::instance()->dispatch(new Event('Server.terminate'));

        $this->assertSame(['a', 'b'], $ran);
        $this->assertSame(0, AfterResponse::pending());

        // Each task once, also when the event comes again.
        EventManager::instance()->dispatch(new Event('Server.terminate'));
        $this->assertSame(['a', 'b'], $ran);
    }

    /**
     * Nobody is left to show an error to; it must not cost the next task.
     */
    public function testAFailingTaskDoesNotStopTheNext(): void
    {
        AfterResponse::setDeferred(true);
        $ran = false;

        AfterResponse::run(function (): void {
            throw new RuntimeException('mail server gone');
        });
        AfterResponse::run(function () use (&$ran): void {
            $ran = true;
        });
        AfterResponse::flush();

        $this->assertTrue($ran);
    }
}
