<?php

declare(strict_types=1);

/**
 * Saito - The Threaded Web Forum
 *
 * @copyright Copyright (c) the Saito Project Developers
 * @link https://github.com/Schlaefer/Saito
 * @license http://opensource.org/licenses/MIT
 */

namespace Saito\Http;

use Cake\Event\EventManager;
use Saito\Exception\Logger\ExceptionLogger;
use Throwable;

/**
 * Work that must not show in how long a request takes to answer.
 *
 * Some requests are careful to say the same thing whatever the truth is —
 * "if that address is one of ours, a link is on the way". Saying the same is
 * not enough when one of the two cases sends a mail first: the reply that
 * took 300 ms longer is the one for a member. A task handed to
 * {@see self::run()} is done once the reply has left instead.
 *
 * That only exists under PHP-FPM, where CakePHP ends the request towards the
 * client (`fastcgi_finish_request()`) and then fires `Server.terminate`.
 * Under any other server API — mod_php, the built-in server, the command
 * line and with it the test suite — the task runs at once, as it did before,
 * and the difference in timing stays.
 */
final class AfterResponse
{
    /**
     * @var array<callable> tasks waiting for the response to leave
     */
    private static array $queue = [];

    /**
     * @var bool|null null: decide by the server API
     */
    private static ?bool $deferred = null;

    /**
     * Run a task after the response, or now where that is not possible.
     *
     * The task must not depend on the session or on anything the response
     * would still have to carry: both are gone by the time it runs.
     *
     * @param callable $task the work
     * @return void
     */
    public static function run(callable $task): void
    {
        if (!self::isDeferred()) {
            $task();

            return;
        }
        if (self::$queue === []) {
            // Re-attached for every first task rather than once per process:
            // the global event manager can be replaced, and a listener
            // registered twice would only find an empty queue.
            EventManager::instance()->on('Server.terminate', [self::class, 'flush']);
        }
        self::$queue[] = $task;
    }

    /**
     * Whether tasks wait for the response.
     *
     * @return bool
     */
    public static function isDeferred(): bool
    {
        return self::$deferred ?? function_exists('fastcgi_finish_request');
    }

    /**
     * Force the answer of {@see self::isDeferred()}; null returns to detection.
     *
     * For tests, which have no server API that can defer.
     *
     * @param bool|null $deferred the answer, or null
     * @return void
     */
    public static function setDeferred(?bool $deferred): void
    {
        self::$deferred = $deferred;
        self::$queue = [];
    }

    /**
     * Number of tasks waiting.
     *
     * @return int
     */
    public static function pending(): int
    {
        return count(self::$queue);
    }

    /**
     * Run what is waiting. Called by `Server.terminate`.
     *
     * A task that fails is logged and does not stop the others: nobody is
     * left to show the error to.
     *
     * @return void
     */
    public static function flush(): void
    {
        $tasks = self::$queue;
        self::$queue = [];
        if ($tasks === []) {
            return;
        }
        // The member's next request would otherwise wait for these tasks:
        // PHP holds the session file locked until the script ends.
        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        foreach ($tasks as $task) {
            try {
                $task();
            } catch (Throwable $e) {
                (new ExceptionLogger())->write('Task after the response failed', ['e' => $e]);
            }
        }
    }
}
