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

use App\Controller\Component\AuthUserComponent;
use App\Model\Table\TwoFactorCredentialsTable;
use App\Model\Table\TwoFactorRecoveryCodesTable;
use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\ORM\TableRegistry;
use OTPHP\TOTP;
use Saito\Test\IntegrationTestCase;

/**
 * The two-phase login (#62).
 *
 * These are the tests that decide whether the feature is real. A second factor
 * that can be walked past is worse than none, because it is believed in — so
 * the weight here is on what must *not* happen: no identity from the password
 * alone, no session, no remember-me cookie, and no way to spend one code twice.
 */
class TwoFactorLoginTest extends IntegrationTestCase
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
        'plugin.Bookmarks.Bookmark',
        'plugin.ImageUploader.Uploads',
    ];

    private TwoFactorCredentialsTable $Credentials;
    private TwoFactorRecoveryCodesTable $Codes;
    private string $secret = '';

    /** Ulysses, id 3 in the fixture, with the password the other login tests use. */
    private const USER_ID = 3;
    private const USERNAME = 'Ulysses';
    private const PASSWORD = 'test';

    public function setUp(): void
    {
        parent::setUp();
        Cache::clear('default');
        /** @var TwoFactorCredentialsTable $credentials */
        $credentials = TableRegistry::getTableLocator()->get('TwoFactorCredentials');
        $this->Credentials = $credentials;
        /** @var TwoFactorRecoveryCodesTable $codes */
        $codes = TableRegistry::getTableLocator()->get('TwoFactorRecoveryCodes');
        $this->Codes = $codes;
    }

    /**
     * Enrol the test account and confirm it, so the second factor is live.
     *
     * @return void
     */
    private function enrol(): void
    {
        $this->secret = $this->Credentials->beginEnrolment(self::USER_ID);
        $this->Credentials->confirmEnrolment(self::USER_ID, $this->currentCode());
    }

    /**
     * @return string a code valid right now
     */
    private function currentCode(): string
    {
        return TOTP::createFromSecret($this->secret)->now();
    }

    /**
     * @return void
     */
    private function postPassword(): void
    {
        $this->mockSecurity();
        $this->post('/login', ['username' => self::USERNAME, 'password' => self::PASSWORD]);
    }

    /**
     * The pending marker as the server actually stored it.
     *
     * `Session::write()` reads dots as a path, so the constant
     * `Saito.pending2fa` lands at `$_SESSION['Saito']['pending2fa']` — not
     * under its own literal key.
     *
     * @return array<string, mixed>|null
     */
    private function pendingMarker(): ?array
    {
        $marker = $_SESSION['Saito']['pending2fa'] ?? null;

        return is_array($marker) ? $marker : null;
    }

    /**
     * Hand what the server wrote into the session to the next request.
     *
     * The test harness builds each request's session from what the test seeded,
     * not from the previous response, so a two-request flow has to carry it
     * across by hand. The browser does this with a cookie.
     *
     * @return void
     */
    private function carrySession(): void
    {
        $this->session(['Saito' => $_SESSION['Saito'] ?? []]);
    }

    /**
     * The heart of it: the right password, and still not logged in.
     *
     * @return void
     */
    public function testThePasswordAloneDoesNotLogIn(): void
    {
        $this->enrol();
        $this->postPassword();

        // No identity was set…
        $this->assertArrayNotHasKey('Auth', $_SESSION);
        // …and the account is parked for its second factor instead.
        $this->assertNotNull($this->pendingMarker());
        $this->assertSame(self::USER_ID, (int)$this->pendingMarker()['userId']);
    }

    /**
     * Nor does it when the client is throttled.
     *
     * The throttle branch of the login action returns before anything looks at
     * the second factor. While the authentication middleware still persisted
     * the form's identity on its own, that early return was a way in: ten
     * wrong passwords from the same client, then the right one, and the
     * session was logged in without a code.
     *
     * @return void
     */
    public function testAThrottledPasswordDoesNotLogInEither(): void
    {
        $this->enrol();
        $this->mockSecurity();
        for ($i = 0; $i < 10; $i++) {
            $this->post('/login', ['username' => self::USERNAME, 'password' => 'wrong']);
        }

        $this->post('/login', [
            'username' => self::USERNAME,
            'password' => self::PASSWORD,
            'remember_me' => '1',
        ]);

        $this->assertResponseContains('Too many failed login attempts');
        $this->assertArrayNotHasKey('Auth', $_SESSION);
        $this->assertNull($this->pendingMarker());
        $this->assertCookieNotSet(Configure::read('Security.cookieAuthName'));

        $this->session($_SESSION);
        $this->get('/');
        $this->assertFalse($this->_controller->CurrentUser->isLoggedIn());
    }

    /**
     * The remember-me cookie is minted by setIdentity(). If it appeared here it
     * would be a standing bypass of the factor that has not been proved yet.
     *
     * @return void
     */
    public function testNoRememberMeCookieIsMintedBeforeTheSecondFactor(): void
    {
        $this->enrol();
        $this->mockSecurity();
        $this->post('/login', [
            'username' => self::USERNAME,
            'password' => self::PASSWORD,
            'remember_me' => 1,
        ]);

        $this->assertEmpty(
            $this->_response->getCookie((string)Configure::read('Security.cookieAuthName')),
            'no persistent-login cookie may be minted before the second factor',
        );
    }

    /**
     * The other half of the same hole: a cookie minted *before* the account
     * enrolled. It cannot be revoked — it validates against username and
     * password hash, not against anything the server keeps — so it has to be
     * refused at the door, or it would walk past 2FA until it expired.
     *
     * The cookie is taken from a real remember-me login rather than assembled
     * here. An earlier version of this test hand-built one, and it turned out to
     * pass for the wrong reason: the shape was out of date, so the cookie never
     * authenticated at all and the test would have gone on passing with the
     * guard removed entirely. A test of a refusal has to be sure the thing being
     * refused would otherwise have worked.
     *
     * @return void
     */
    public function testARememberMeCookieIsRefusedForAnAccountWithASecondFactor(): void
    {
        // Sign in the ordinary way, ticking "stay signed in", while the account
        // still has no second factor — exactly how such a cookie comes to exist.
        $this->mockSecurity();
        $this->post('/login', [
            'username' => self::USERNAME,
            'password' => self::PASSWORD,
            'remember_me' => 1,
        ]);
        $cookieName = (string)Configure::read('Security.cookieAuthName');
        $cookie = $this->issuedCookie($cookieName);
        $this->assertNotNull($cookie, 'the premise of this test is a cookie that does work');

        // Now the account enrols, and the old cookie comes back.
        $this->enrol();
        $this->cookie($cookieName, $cookie);
        $this->get('/');

        $this->assertResponseOk();
        $this->assertFalse(
            $this->_controller->CurrentUser->isLoggedIn(),
            'a remember-me cookie from before enrolment must not stand in for the second factor',
        );
    }

    /**
     * A cookie the last response set, read out of the raw `Set-Cookie` header
     * the authenticator writes.
     *
     * @param string $name cookie name
     * @return string|null
     */
    private function issuedCookie(string $name): ?string
    {
        foreach ($this->_response->getHeader('Set-Cookie') as $line) {
            [$pair] = explode(';', $line, 2);
            [$cookieName, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if ($cookieName === $name) {
                return rawurldecode($value);
            }
        }

        return null;
    }

    /**
     * A secret encrypted under a salt the installation no longer has can never
     * match, however right the code is. Telling the member "wrong code" there
     * is a dead end they cannot reason about — this happened on the test system
     * and cost an evening, with recovery codes still working and so hiding the
     * cause.
     *
     * @return void
     */
    public function testAnUnreadableSecretSaysSoInsteadOfBlamingTheCode(): void
    {
        $this->enrol();

        // Corrupt the stored ciphertext, which is what a changed salt looks
        // like from here: present, confirmed, undecryptable.
        $this->Credentials->updateAll(
            ['secret' => base64_encode('not-decryptable-with-any-key')],
            ['user_id' => self::USER_ID],
        );
        $this->assertFalse($this->Credentials->isReadableFor(self::USER_ID));

        $this->postPassword();
        $this->carrySession();
        $this->mockSecurity();
        $this->post('/users/two-factor', ['code' => $this->currentCode()]);

        // The message points at the way that still works, rather than blaming
        // the code. Asserted on the English catalogue, which is what the suite
        // renders.
        $this->assertResponseContains('recovery code');
        $this->assertResponseNotContains('That code is not right');
        $this->assertArrayNotHasKey('Auth', $_SESSION);
    }

    public function testTheCodeCompletesTheLogin(): void
    {
        $this->enrol();
        $this->postPassword();
        $this->carrySession();

        $this->mockSecurity();
        $this->post('/users/two-factor', ['code' => $this->currentCode()]);

        $this->assertRedirect();
        $this->assertArrayHasKey('Auth', $_SESSION);
        $this->assertNull($this->pendingMarker());
    }

    /**
     * In the overlay the second factor is a second *step*, not a second page:
     * the code form swaps into the modal the member already has open.
     *
     * @return void
     */
    public function testTheOverlayGetsTheCodeFormInPlace(): void
    {
        $this->enrol();
        $this->configRequest(['headers' => ['HX-Request' => 'true']]);
        $this->postPassword();

        $this->assertResponseOk();
        // A fragment, not a page…
        $this->assertResponseNotContains('<html');
        // …carrying the code field and posting back into the same modal body.
        $this->assertResponseContains('name="code"');
        $this->assertResponseContains('js-loginModalBody');
        // …and emphatically not a navigation away from the overlay.
        $this->assertNull($this->_response->getHeaderLine('HX-Redirect') ?: null);
    }

    /**
     * Once the code is right the overlay has nothing left to show, so the
     * member is navigated properly — the same way an ordinary login ends.
     *
     * @return void
     */
    public function testTheOverlayNavigatesOnceTheCodeIsRight(): void
    {
        $this->enrol();
        $this->configRequest(['headers' => ['HX-Request' => 'true']]);
        $this->postPassword();
        $this->carrySession();

        $this->configRequest(['headers' => ['HX-Request' => 'true']]);
        $this->mockSecurity();
        $this->post('/users/two-factor', ['code' => $this->currentCode()]);

        $this->assertNotEmpty(
            $this->_response->getHeaderLine('HX-Redirect'),
            'a completed login must navigate, not swap into the modal',
        );
        $this->assertArrayHasKey('Auth', $_SESSION);
    }

    /**
     * Exactly what the browser posts from the overlay: a real CSRF token and
     * **no** form-tampering token, because the fragment is rendered by `login`,
     * where FormProtection is unloaded and emits none.
     *
     * Without this the button did nothing at all on the test system — the POST
     * was blackholed into a 403 and htmx does not swap those, so there was not
     * even an error to see. The earlier tests missed it because mockSecurity()
     * fakes a token the real form never has.
     *
     * @return void
     */
    public function testTheOverlayFormPostsWithoutAFormProtectionToken(): void
    {
        $this->enrol();
        $this->configRequest(['headers' => ['HX-Request' => 'true']]);
        $this->postPassword();
        $this->carrySession();

        $this->configRequest(['headers' => ['HX-Request' => 'true']]);
        // A real CSRF token under Saito's cookie name, plus a `_Token` that
        // cannot validate — the shape that makes FormProtection actually run
        // and refuse. (Omitting `_Token` entirely does reproduce it in a
        // browser, but not through this harness, which is how the bug reached
        // the test system in the first place.)
        $this->disableCsrf();
        $this->post('/users/two-factor', [
            'code' => $this->currentCode(),
            '_Token' => ['fields' => 'not-a-valid-token', 'unlocked' => ''],
        ]);

        $this->assertResponseSuccess();
        $this->assertNotEmpty(
            $this->_response->getHeaderLine('HX-Redirect'),
            'the overlay button must complete the login, not be blackholed',
        );
        $this->assertArrayHasKey('Auth', $_SESSION);
    }

    public function testAWrongCodeDoesNotLogIn(): void
    {
        $this->enrol();
        $this->postPassword();
        $this->carrySession();

        $this->mockSecurity();
        $this->post('/users/two-factor', ['code' => '000000']);

        $this->assertArrayNotHasKey('Auth', $_SESSION);
        // Still pending, so the member may try again — but only within budget.
        $this->assertNotNull($this->pendingMarker());
    }

    public function testARecoveryCodeAlsoCompletesTheLoginAndIsThenSpent(): void
    {
        $this->enrol();
        $codes = $this->Codes->issueFor(self::USER_ID);
        $this->postPassword();
        $this->carrySession();

        $this->mockSecurity();
        $this->post('/users/two-factor', ['code' => $codes[0]]);
        $this->assertRedirect();
        $this->assertArrayHasKey('Auth', $_SESSION);

        $this->assertSame(
            TwoFactorRecoveryCodesTable::CODE_COUNT - 1,
            $this->Codes->remainingFor(self::USER_ID),
        );
    }

    /**
     * The challenge is reachable without an identity by necessity. What stands
     * in for one is the pending marker — so without it there is nothing to do.
     *
     * @return void
     */
    public function testTheChallengeIsUselessWithoutAPendingLogin(): void
    {
        $this->enrol();

        $this->mockSecurity();
        $this->post('/users/two-factor', ['code' => $this->currentCode()]);

        $this->assertRedirectContains('login');
        $this->assertArrayNotHasKey('Auth', $_SESSION);
    }

    /**
     * A password verified long enough ago should not still be redeemable.
     *
     * @return void
     */
    public function testAStalePendingLoginExpires(): void
    {
        $this->enrol();
        $this->postPassword();

        // Wind the marker back past its life.
        $this->session([
            'Saito' => [
                'pending2fa' => [
                    'userId' => self::USER_ID,
                    'at' => time() - AuthUserComponent::PENDING_2FA_TTL - 1,
                ],
            ],
        ]);

        $this->mockSecurity();
        $this->post('/users/two-factor', ['code' => $this->currentCode()]);

        $this->assertRedirectContains('login');
        $this->assertArrayNotHasKey('Auth', $_SESSION);
    }

    /**
     * An account without a second factor is unaffected — the ordinary login
     * still logs in, in one step.
     *
     * @return void
     */
    public function testAnAccountWithoutASecondFactorLogsInAsBefore(): void
    {
        $this->postPassword();

        $this->assertArrayHasKey('Auth', $_SESSION);
        $this->assertNull($this->pendingMarker());
    }

    /**
     * Guessing six digits must cost something.
     *
     * @return void
     */
    public function testTheSecondFactorIsThrottled(): void
    {
        $this->enrol();
        $this->postPassword();
        $this->carrySession();

        for ($i = 0; $i < 12; $i++) {
            $this->mockSecurity();
            $this->post('/users/two-factor', ['code' => '000000']);
        }

        // Even the right code is refused once the budget is spent.
        $this->mockSecurity();
        $this->post('/users/two-factor', ['code' => $this->currentCode()]);
        $this->assertArrayNotHasKey('Auth', $_SESSION);
    }

    /**
     * The count is the account's and lives in the database: emptying the
     * cache — every deploy does — used to hand out a fresh budget.
     *
     * @return void
     */
    public function testTheLockSurvivesTheCacheAndSaysHowLong(): void
    {
        $this->enrol();
        $this->postPassword();
        $this->carrySession();

        for ($i = 0; $i < 10; $i++) {
            $this->mockSecurity();
            $this->post('/users/two-factor', ['code' => '000000']);
        }
        Cache::clear('default');

        $this->mockSecurity();
        $this->post('/users/two-factor', ['code' => $this->currentCode()]);

        $this->assertArrayNotHasKey('Auth', $_SESSION);
        $this->assertResponseContains(__('user.2fa.locked.minutes', 15));
        $user = TableRegistry::getTableLocator()->get('Users')->get(self::USER_ID);
        $this->assertSame(10, $user->get('second_factor_failures'), 'an attempt during the lock is not counted');
    }

    /**
     * The member is told when the step locks: whoever got this far had the
     * password. One mail for the lock, none for the nine failures before it
     * and none for attempts during it.
     *
     * @return void
     */
    public function testTheMemberIsMailedWhenTheStepLocks(): void
    {
        \Cake\Mailer\TransportFactory::drop('saito');
        \Cake\Mailer\TransportFactory::setConfig('saito', ['className' => \Cake\TestSuite\TestEmailTransport::class]);
        \Cake\TestSuite\TestEmailTransport::clearMessages();
        $this->enrol();
        $this->postPassword();
        $this->carrySession();

        for ($i = 0; $i < 9; $i++) {
            $this->mockSecurity();
            $this->post('/users/two-factor', ['code' => '000000']);
        }
        $this->assertSame([], \Cake\TestSuite\TestEmailTransport::getMessages());

        for ($i = 0; $i < 3; $i++) {
            $this->mockSecurity();
            $this->post('/users/two-factor', ['code' => '000000']);
        }

        $messages = \Cake\TestSuite\TestEmailTransport::getMessages();
        $this->assertCount(1, $messages);
        $user = TableRegistry::getTableLocator()->get('Users')->get(self::USER_ID);
        $this->assertArrayHasKey($user->get('user_email'), $messages[0]->getTo());
        $body = $messages[0]->getBodyText();
        $this->assertStringContainsString(self::USERNAME, $body);
        $this->assertStringContainsString(__('user.2fa.locked.duration.minutes', 15), $body);
    }

    /**
     * Ten more failures after a lock has run out lock for twice as long.
     *
     * @return void
     */
    public function testTheSecondLockLastsTwiceAsLong(): void
    {
        $this->enrol();
        $Users = TableRegistry::getTableLocator()->get('Users');
        $Users->updateAll(
            ['second_factor_failures' => 19, 'second_factor_locked_until' => new \Cake\I18n\DateTime('-1 minute')],
            ['id' => self::USER_ID],
        );
        $this->postPassword();
        $this->carrySession();

        $this->mockSecurity();
        $this->post('/users/two-factor', ['code' => '000000']);

        $until = $Users->get(self::USER_ID)->get('second_factor_locked_until');
        $this->assertNotNull($until);
        $this->assertEqualsWithDelta(time() + 1800, $until->getTimestamp(), 30);
    }

    /**
     * A lock that has run out lets the right code in, and the success wipes
     * the count: a member who mistypes now and then never collects a lock.
     *
     * @return void
     */
    public function testASuccessClearsTheCount(): void
    {
        $this->enrol();
        $Users = TableRegistry::getTableLocator()->get('Users');
        $Users->updateAll(
            ['second_factor_failures' => 14, 'second_factor_locked_until' => new \Cake\I18n\DateTime('-1 minute')],
            ['id' => self::USER_ID],
        );
        $this->postPassword();
        $this->carrySession();

        $this->mockSecurity();
        $this->post('/users/two-factor', ['code' => $this->currentCode()]);

        $this->assertSame(self::USER_ID, $_SESSION['Auth']['id'] ?? null);
        $user = $Users->get(self::USER_ID);
        $this->assertSame(0, $user->get('second_factor_failures'));
        $this->assertNull($user->get('second_factor_locked_until'));
    }

    /**
     * The right password must not refill the second factor's budget. The two
     * steps shared one counter, and the password step cleared it: nine wrong
     * codes, the password again, nine more, without end.
     *
     * @return void
     */
    public function testThePasswordDoesNotResetTheSecondFactorBudget(): void
    {
        $this->enrol();
        for ($round = 0; $round < 2; $round++) {
            $this->postPassword();
            $this->carrySession();
            for ($i = 0; $i < 9; $i++) {
                $this->mockSecurity();
                $this->post('/users/two-factor', ['code' => '000000']);
            }
        }

        $this->mockSecurity();
        $this->post('/users/two-factor', ['code' => $this->currentCode()]);
        $this->assertArrayNotHasKey('Auth', $_SESSION);
    }
}
