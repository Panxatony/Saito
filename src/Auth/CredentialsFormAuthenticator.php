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

use Authentication\Authenticator\FormAuthenticator;
use Authentication\Authenticator\StatelessInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The login form checks a name and a password. It does not log anybody in.
 *
 * The authentication middleware persists the identity of a successful
 * authenticator by itself once the action has returned — into the session,
 * and into the remember-me cookie if the form asked for one — unless the
 * authenticator is stateless. With the stock form authenticator, a login was
 * therefore only ever *prevented* by the action: by
 * {@see \App\Controller\Component\AuthUserComponent::login()} dropping the
 * identity before it decided anything. Every path that returned before that
 * call logged the account in, whatever the page said: the throttle branch of
 * the login action did, and so did the updater, which takes over `/login`
 * while the database version differs. That let a correct password through
 * the throttle and past the second factor.
 *
 * Declared stateless, the form's result is what it is: evidence that the
 * credentials are right. Whether that becomes a session is decided in exactly
 * one place, `AuthUserComponent::login()`, which sets the identity itself.
 */
class CredentialsFormAuthenticator extends FormAuthenticator implements StatelessInterface
{
    /**
     * Nothing to challenge with: a failed form login shows the form again.
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request the request
     * @return void
     */
    public function unauthorizedChallenge(ServerRequestInterface $request): void
    {
    }
}
