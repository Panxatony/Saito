<?php

declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\Component\AuthUserComponent;
use App\Model\Entity\User;
use Cake\Core\Configure;
use Cake\Http\Cookie\CookieCollection;
use Cake\Http\Exception\MethodNotAllowedException;
use Cake\ORM\TableRegistry;
use Saito\Test\IntegrationTestCase;

/**
 * "Sign out on all devices".
 *
 * A remember-me cookie and a session were both tied to the password hash and
 * to nothing else, so the only way to end a login on another device was a new
 * password. They are now also tied to a number on the account, which this
 * action raises.
 */
class LogoutEverywhereTest extends IntegrationTestCase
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

    /**
     * Sign in with "stay signed in" and return the cookie the browser keeps.
     *
     * @return string the cookie's value as sent, encrypted
     */
    private function rememberMeCookie(): string
    {
        $this->mockSecurity();
        $this->post('/login', ['username' => 'Ulysses', 'password' => 'test', 'remember_me' => 1]);
        $name = Configure::read('Security.cookieAuthName');
        $cookies = CookieCollection::createFromHeader($this->_response->getHeader('Set-Cookie'));
        $this->assertTrue($cookies->has($name));

        return (string)$cookies->get($name)->getValue();
    }

    /**
     * A browser that has only the cookie: no session.
     *
     * @param string $cookie the cookie's value
     * @return bool whether the request was the member's
     */
    private function visitWithCookieOnly(string $cookie): bool
    {
        $this->_logoutUser();
        $this->_session = [];
        $this->cookie(Configure::read('Security.cookieAuthName'), $cookie);
        $this->get('/users/htmx-edit');

        return $this->_response->getStatusCode() === 200;
    }

    /**
     * The control: the cookie signs the member in, so that the refusal below
     * is the action's doing and not a cookie that never worked.
     */
    public function testTheCookieSignsIn(): void
    {
        $cookie = $this->rememberMeCookie();

        $this->assertTrue($this->visitWithCookieOnly($cookie));
    }

    /**
     * The same cookie, after the member signed out everywhere, is nobody's.
     */
    public function testACookieFromBeforeIsRefusedAfter(): void
    {
        $cookie = $this->rememberMeCookie();

        TableRegistry::getTableLocator()->get('Users')->endAllLogins(self::USER_ID);

        $this->assertFalse($this->visitWithCookieOnly($cookie));
        $this->assertRedirectContains('/login');
    }

    /**
     * A session on another device goes on its next request.
     */
    public function testASessionElsewhereIsDropped(): void
    {
        $Users = TableRegistry::getTableLocator()->get('Users');
        $before = hash('sha256', (string)$Users->get(self::USER_ID)->get('auth_token_material'));

        $Users->endAllLogins(self::USER_ID);

        $this->_loginUser(self::USER_ID);
        $this->session([AuthUserComponent::PW_FINGERPRINT_KEY => $before]);
        $this->get('/users/htmx-edit');

        $this->assertRedirectContains('/login');
    }

    /**
     * The button: this device is signed out too, the trusted devices are
     * forgotten, and the password is what it was.
     */
    public function testTheActionSignsOutHereAsWell(): void
    {
        $Users = TableRegistry::getTableLocator()->get('Users');
        $Devices = TableRegistry::getTableLocator()->get('TwoFactorTrustedDevices');
        $Devices->issueFor(self::USER_ID);
        $password = $Users->get(self::USER_ID)->get('password');

        $this->_loginUser(self::USER_ID);
        $this->mockSecurity();
        $this->post('/users/logout-everywhere');

        $this->assertRedirectContains('/login');
        $this->assertArrayNotHasKey('Auth', $_SESSION);
        $user = $Users->get(self::USER_ID);
        $this->assertSame(1, $user->get('login_generation'));
        $this->assertSame($password, $user->get('password'));
        $this->assertSame(0, $Devices->find()->where(['user_id' => self::USER_ID])->count());
        $this->assertSame(0, $Users->get(1)->get('login_generation'), 'nobody else is signed out');
    }

    /**
     * Not by a link: an [img] in a posting must not sign its readers out.
     */
    public function testAGetDoesNothing(): void
    {
        $this->_loginUser(self::USER_ID);
        try {
            $this->get('/users/logout-everywhere');
            $this->fail('a GET was accepted');
        } catch (MethodNotAllowedException) {
            // what a browser following an image URL gets
        }

        $user = TableRegistry::getTableLocator()->get('Users')->get(self::USER_ID);
        $this->assertSame(0, $user->get('login_generation'));
    }

    /**
     * A visitor has nothing to sign out of.
     */
    public function testAVisitorIsSentToTheLogin(): void
    {
        $this->mockSecurity();
        $this->post('/users/logout-everywhere');

        $this->assertRedirectContains('/login');
    }

    /**
     * An account nobody has signed out everywhere signs what it always did:
     * the update must not end a single login.
     */
    public function testAnUntouchedAccountSignsThePasswordHashAlone(): void
    {
        $user = new User(['password' => '$2y$10$abc', 'login_generation' => 0]);
        $this->assertSame('$2y$10$abc', $user->get('auth_token_material'));

        $user->set('login_generation', 2);
        $this->assertSame('$2y$10$abc|2', $user->get('auth_token_material'));

        $this->assertNull((new User(['username' => 'x']))->get('auth_token_material'));
    }

    /**
     * The settings page offers it.
     */
    public function testTheSettingsPageHasTheButton(): void
    {
        $this->_loginUser(self::USER_ID);
        $this->get('/users/htmx-edit');

        $this->assertResponseOk();
        $this->assertResponseContains('users/logout-everywhere');
    }
}
