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

use App\Auth\Mlf2PasswordHasher;
use Authentication\AuthenticationService;
use Cake\Core\Configure;
use Cake\Routing\Router;

/**
 * Builds AuthenticationService consumed by Authentication middleware
 */
class AuthenticationServiceFactory
{
    /**
     * Build authentication service for JWT based API
     *
     * @return AuthenticationService
     */
    public static function buildJwt(): AuthenticationService
    {
        $service = new AuthenticationService();
        // returnPayload=true: Saito does not configure an Identifier, so let
        // the JWT payload (carrying 'sub' = user-id) be the identity. The
        // controller layer (CurrentUser/AuthUserComponent) hydrates the
        // actual User entity from the database when needed.
        // Its own key or none. The fallback to Security.cookieSalt signed bearer
        // tokens with the key that also encrypts the cookies (#166). Nothing in
        // Saito issues tokens today; without a jwtSalt the API accepts none —
        // a random key nobody holds, since the service needs an authenticator
        // to answer "unauthenticated" at all.
        $jwtSalt = (string)Configure::read('Security.jwtSalt');
        if ($jwtSalt === '' || $jwtSalt === '__SALT__') {
            $jwtSalt = bin2hex(random_bytes(32));
        }
        $service->loadAuthenticator('Jwt', [
            'className' => ExpiringJwtAuthenticator::class,
            'returnPayload' => true,
            // Do not accept the JWT via a `?token=` query parameter (the Cake
            // default): bearer tokens in URLs leak into access logs, browser
            // history and Referer headers. The token travels in the
            // Authorization header, and only there — TokenAuthenticator::
            // getToken() reads the header and the query parameter, never a
            // cookie, so the `<Session.cookie>-JWT` cookie Saito used to mint
            // was never an authentication path on this side.
            'queryParam' => null,
            'secretKey' => $jwtSalt,
        ]);

        return $service;
    }

    /**
     * Build authentication service with Session, Cookie and Form
     *
     * @return AuthenticationService
     */
    public static function buildApp(): AuthenticationService
    {
        $service = new AuthenticationService();

        $service->setConfig('queryParam', 'redirect');
        $service->setConfig('unauthenticatedRedirect', Router::url(['_name' => 'login'], false));

        // Password identifier looks up users by username and verifies the
        // password against the saito-specific hashers. Passed directly to the
        // identifying authenticators (Cookie, Form): since authentication 4 an
        // authenticator owns its one identifier, named by `className`.
        $passwordIdentifier = [
            'className' => 'Authentication.Password',
            'fields' => ['username' => 'username', 'password' => 'password'],
            'resolver' => [
                'className' => 'Authentication.Orm',
                'userModel' => 'Users',
            ],
            // Two formats are accepted, and the list is deliberately this
            // short. `Default` is bcrypt, which every password set by this
            // software has used for years. `Mlf2PasswordHasher` reads the
            // salted-sha1 form mylittleforum 2.x wrote, because Saito is
            // what those forums upgraded into; a hash it matches is
            // rewritten as bcrypt on the next successful login.
            //
            // What is *not* here is the plain md5/sha1 of even older
            // installations, and it is not an oversight: accepting a
            // thirteen-year-old unsalted hash would turn something
            // trivially crackable back into a working credential. Such an
            // account is not lost — the password reset issues a bcrypt
            // hash like any other, without reading the old value.
            //
            // A reader for that format used to sit in src/Auth as
            // `LegacyPasswordHasherSaltless`, wired into nothing and with
            // no supported way to wire it in, since this chain is not
            // configurable. It was removed in 8.4.14 (#99) rather than
            // left to imply a capability that did not exist.
            // `bin/cake clear_unusable_passwords` reports what an
            // installation still carries in that format, and empties it on
            // request. Measured on macnemo.de in 2026-08: 534 accounts,
            // none used since 2013, against 287 on bcrypt.
            'passwordHasher' => [
                'className' => 'Authentication.Fallback',
                'hashers' => [
                    'Authentication.Default',
                    [
                        'className' => 'App\\Auth\\Mlf2PasswordHasher',
                    ],
                ],
            ],
        ];

        // Authenticators are checked in order of registration.
        // Personalized RSS feed token (Feeds plugin). Checked first so a signed
        // feed URL identifies the user; on any other path it reports
        // credentials-missing and the session/cookie authenticators take over.
        $service->loadAuthenticator('Feeds.FeedToken');
        // Leave Session first (after the stateless feed token).
        // `identify` stays false: Saito does not configure an Identifier
        // for the session, so the session payload is the source of truth.
        $service->loadAuthenticator('Authentication.Session');
        $service->loadAuthenticator(
            'Authentication.Cookie',
            [
                'identifier' => $passwordIdentifier,
                // What the cookie is signed over — not the bare password
                // hash, so a member can end the cookies on other devices
                // without a new password. See User::_getAuthTokenMaterial().
                // These fields are the token's only; the identifier above
                // keeps its own.
                'fields' => ['username' => 'username', 'password' => 'auth_token_material'],
                // Cake 5's Cookie::create() only understands the lower-case
                // keys expires/httponly/secure/samesite; the legacy Cake 3
                // spellings ('expire', 'httpOnly') are silently dropped, which
                // turned the remember-me cookie into a flag-less session cookie
                // (no expiry -> users logged out daily). The ten days count from
                // the last visit; see AuthUserComponent::renewAuthCookie().
                'cookie' => [
                    'expires' => new \DateTimeImmutable('+10 days'),
                    'path' => Router::url('/', false),
                    'name' => Configure::read('Security.cookieAuthName'),
                    'httponly' => true,
                    'secure' => str_starts_with(
                        (string)Configure::read('App.fullBaseUrl'),
                        'https',
                    ),
                    'samesite' => 'Lax',
                ],
            ]
        );
        // Not the stock form authenticator: ours never persists an identity on
        // its own. See the class for why that matters.
        $service->loadAuthenticator(
            'Form',
            [
                'className' => CredentialsFormAuthenticator::class,
                'identifier' => $passwordIdentifier,
                // The route, not the address it resolves to. authentication 4
                // resolves `loginUrl` through the router itself, and the router
                // prefixes a forum's directory to whatever string it is given:
                // a ready-made `/forum/login` became `/forum/forum/login`,
                // matched no request, and no login form was ever read.
                'loginUrl' => ['_name' => 'login'],
            ]
        );

        return $service;
    }
}
