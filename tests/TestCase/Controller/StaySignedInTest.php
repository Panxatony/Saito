<?php

declare(strict_types=1);

/**
 * Saito - The Threaded Web Forum
 *
 * @copyright Copyright (c) the Saito Project Developers
 * @link https://github.com/Schlaefer/Saito
 * @license http://opensource.org/licenses/MIT
 */

namespace App\Test\TestCase\Controller;

use Authentication\Authenticator\CookieAuthenticator;
use Cake\Core\Configure;
use Cake\Http\Cookie\CookieCollection;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Cake\ORM\TableRegistry;
use OTPHP\TOTP;
use Saito\Test\IntegrationTestCase;

/**
 * "Stay signed in": the box in the form, and how long the cookie lasts.
 */
class StaySignedInTest extends IntegrationTestCase
{
    public array $fixtures = [
        'app.Category',
        'app.Entry',
        'app.Setting',
        'app.Smiley',
        'app.SmileyCode',
        'app.User',
        'app.UserBlock',
        'app.UserIgnore',
        'app.UserOnline',
        'app.UserRead',
        'app.TwoFactorCredential',
        'app.TwoFactorRecoveryCode',
        'app.TwoFactorTrustedDevice',
        'plugin.Bookmarks.Bookmark',
        'plugin.ImageUploader.Uploads',
    ];

    private const USER_ID = 3;

    private function cookieName(): string
    {
        return (string)Configure::read('Security.cookieAuthName');
    }

    /**
     * Send a remember-me cookie that runs out at the given time, and no session.
     *
     * @param string $expires a strtotime() string
     * @return void
     */
    private function holdCookieExpiring(string $expires): void
    {
        $user = TableRegistry::getTableLocator()->get('Users')->get(self::USER_ID);
        $authenticator = new CookieAuthenticator(null, [
            'fields' => ['username' => 'username', 'password' => 'auth_token_material'],
            'cookie' => ['name' => $this->cookieName(), 'expires' => $expires],
        ]);
        $result = $authenticator->persistIdentity(
            (new ServerRequest())->withParsedBody(['remember_me' => '1']),
            new Response(),
            $user,
        );
        $cookies = CookieCollection::createFromHeader($result['response']->getHeader('Set-Cookie'));
        $this->cookieEncrypted(
            $this->cookieName(),
            $cookies->get($this->cookieName())->getValue(),
            'aes',
            Configure::read('Security.cookieSalt'),
        );
    }

    /**
     * When the remember-me cookie the last response set runs out.
     *
     * @return int|null null if the response set none
     */
    private function newExpiry(): ?int
    {
        $cookies = CookieCollection::createFromHeader($this->_response->getHeader('Set-Cookie'));

        return $cookies->has($this->cookieName())
            ? $cookies->get($this->cookieName())->getExpiresTimestamp()
            : null;
    }

    /**
     * @return void
     */
    public function testBothLoginFormsStartWithTheBoxTicked(): void
    {
        $this->get('/login');
        $this->assertResponseRegExp('/<input type="checkbox"[^>]*name="remember_me"[^>]*checked/');

        $this->configRequest(['headers' => ['HX-Request' => 'true']]);
        $this->get('/login');
        $this->assertResponseRegExp('/<input type="checkbox"[^>]*name="remember_me"[^>]*checked/');
    }

    /**
     * Somebody on a borrowed computer who unticks the box and mistypes the
     * password must not find it ticked again.
     *
     * @return void
     */
    public function testAFailedLoginKeepsTheBoxUnticked(): void
    {
        $this->mockSecurity();
        $this->configRequest(['headers' => ['HX-Request' => 'true']]);
        $this->post('/login', ['username' => 'Ulysses', 'password' => 'wrong', 'remember_me' => '0']);

        $this->assertResponseRegExp('/<input type="checkbox"[^>]*name="remember_me"/');
        $this->assertResponseNotRegExp('/<input type="checkbox"[^>]*name="remember_me"[^>]*checked/');
    }

    /**
     * @return void
     */
    public function testAVisitMovesTheEndOfTheCookieForward(): void
    {
        $this->holdCookieExpiring('+2 days');
        $this->get('/');

        $this->assertTrue($this->_controller->CurrentUser->isLoggedIn());
        $this->assertGreaterThan(time() + 9 * 86400, (int)$this->newExpiry());
    }

    /**
     * The new end has to be in the signed token, or the browser would keep a
     * cookie the forum refuses.
     *
     * @return void
     */
    public function testTheRenewedCookieSignsInByItself(): void
    {
        $this->holdCookieExpiring('+2 days');
        $this->get('/');
        $cookies = CookieCollection::createFromHeader($this->_response->getHeader('Set-Cookie'));
        $renewed = (string)$cookies->get($this->cookieName())->getValue();

        $this->_logoutUser();
        $this->_session = [];
        $this->cookie($this->cookieName(), $renewed);
        $this->get('/');

        $this->assertTrue($this->_controller->CurrentUser->isLoggedIn());
        $this->assertNull($this->newExpiry(), 'a cookie renewed today is not renewed again');
    }

    /**
     * @return void
     */
    public function testAnExpiredCookieIsNotRenewed(): void
    {
        $this->holdCookieExpiring('-1 minute');
        $this->get('/');

        $this->assertFalse($this->_controller->CurrentUser->isLoggedIn());
        $this->assertNull($this->newExpiry());
    }

    /**
     * The renewal must not hand back a login the second factor just refused.
     *
     * @return void
     */
    public function testACookieRefusedForItsSecondFactorIsNotRenewed(): void
    {
        /** @var \App\Model\Table\TwoFactorCredentialsTable $credentials */
        $credentials = TableRegistry::getTableLocator()->get('TwoFactorCredentials');
        $secret = $credentials->beginEnrolment(self::USER_ID);
        $credentials->confirmEnrolment(self::USER_ID, TOTP::createFromSecret($secret)->now());

        $this->holdCookieExpiring('+2 days');
        $this->get('/');

        $this->assertFalse($this->_controller->CurrentUser->isLoggedIn());
        $this->assertLessThan(time(), (int)$this->newExpiry());
    }

    /**
     * Signing out on the request that would have renewed the cookie ends it.
     *
     * @return void
     */
    public function testLoggingOutBeatsTheRenewal(): void
    {
        $this->holdCookieExpiring('+2 days');
        $this->mockSecurity();
        $this->post('/logout');

        $expiry = $this->newExpiry();
        $this->assertNotNull($expiry);
        $this->assertLessThan(time(), $expiry);
    }
}
