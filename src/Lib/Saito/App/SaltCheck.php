<?php

declare(strict_types=1);

/**
 * Saito - The Threaded Web Forum
 *
 * @copyright Copyright (c) the Saito Project Developers
 * @link https://github.com/Schlaefer/Saito
 * @license http://opensource.org/licenses/MIT
 */

namespace Saito\App;

use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\Log\Log;
use Cake\Utility\Security;

/**
 * Is a salt of a running forum still the placeholder the repository ships?
 *
 * `__SALT__` in `config/app.php` is what the installer replaces with a
 * random value. A forum that runs with it — a configuration file copied over
 * an installed one, an environment variable that went missing — signs its
 * cookies and encrypts its second-factor secrets with a string anybody can
 * read in the public repository.
 *
 * This warns and does not refuse: a forum that stopped answering because of
 * a mistake in a configuration file helps nobody, and members could not even
 * be told why. The administrators are told on every page of the admin area,
 * and the error log once a day.
 */
class SaltCheck
{
    public const PLACEHOLDER = '__SALT__';

    private const CACHE_KEY = 'saito-salt-placeholder-logged';

    /**
     * Configuration keys that still hold the placeholder.
     *
     * `Security.jwtSalt` is not among them: without a value the API accepts
     * no token at all, and the placeholder is refused there the same way
     * (AuthenticationServiceFactory).
     *
     * @return list<string>
     */
    public static function placeholders(): array
    {
        $found = [];
        if (Security::getSalt() === self::PLACEHOLDER) {
            $found[] = 'Security.salt';
        }
        if (Configure::read('Security.cookieSalt') === self::PLACEHOLDER) {
            $found[] = 'Security.cookieSalt';
        }

        return $found;
    }

    /**
     * Write the finding to the error log, at most once a day.
     *
     * Called on every request of an installed forum, so the common case —
     * nothing found — must cost two string comparisons and nothing else.
     *
     * @return void
     */
    public static function logOncePerDay(): void
    {
        $found = self::placeholders();
        if ($found === []) {
            return;
        }
        $today = date('Y-m-d');
        if (Cache::read(self::CACHE_KEY) === $today) {
            return;
        }
        Cache::write(self::CACHE_KEY, $today);
        Log::error(sprintf(
            '%s in config/app.php still holds the placeholder %s: cookies are signed and second-factor '
            . 'secrets encrypted with a value that is public. Set a random value of your own; '
            . 'see docs/configuration.md.',
            implode(' and ', $found),
            self::PLACEHOLDER,
        ));
    }
}
