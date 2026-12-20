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

use Authentication\PasswordHasher\DefaultPasswordHasher;
use Cake\ORM\TableRegistry;
use Saito\Test\IntegrationTestCase;

/**
 * The self-service password-reset flow (#63).
 *
 * @covers \App\Controller\UsersController::htmxForgotPassword
 * @covers \App\Controller\UsersController::htmxResetPassword
 */
class UsersControllerPasswordResetTest extends IntegrationTestCase
{
    public array $fixtures = [
        'app.Category',
        'app.Draft',
        'app.Entry',
        'app.Setting',
        'app.Smiley',
        'app.SmileyCode',
        'app.User',
        'app.UserBlock',
        'app.UserIgnore',
        'app.UserOnline',
        'app.UserRead',
        'app.PasswordResetToken',
        'plugin.Bookmarks.Bookmark',
        'plugin.ImageUploader.Uploads',
    ];

    protected \App\Model\Table\UsersTable $Users;
    protected \App\Model\Table\PasswordResetTokensTable $Tokens;

    public function setUp(): void
    {
        parent::setUp();
        /** @var \App\Model\Table\UsersTable $users */
        $users = TableRegistry::getTableLocator()->get('Users');
        $this->Users = $users;
        /** @var \App\Model\Table\PasswordResetTokensTable $tokens */
        $tokens = TableRegistry::getTableLocator()->get('PasswordResetTokens');
        $this->Tokens = $tokens;

        // A known, activated account to request a reset for.
        $this->Users->updateAll(['activate_code' => 0], ['id' => 1]);
    }

    public function tearDown(): void
    {
        parent::tearDown();
        // The whole suite shares one database connection. A forgot-password
        // request here can leave that connection inside an open transaction;
        // carried into the next test it turns a nested rollback into a no-op
        // (savepoints are off), which surfaced as PostingBehaviorTest's
        // mid-merge-rollback test failing only when this class ran before it.
        // Leave the connection as we would want to find it.
        $connection = \Cake\Datasource\ConnectionManager::get('default');
        while ($connection->inTransaction()) {
            $connection->rollback();
        }
    }

    /**
     * An unknown address is answered exactly like a known one, and nothing is
     * issued — the flow never reveals who is a member.
     */
    public function testUnknownAddressSaysSentAndIssuesNothing(): void
    {
        $this->post('/users/htmx-forgot-password', ['user_email' => 'nobody@example.com']);

        $this->assertResponseOk();
        // The form is gone (the "check your mail" status replaced it).
        $this->assertResponseNotContains('name="user_email"');
        $this->assertSame(0, $this->Tokens->find()->count(), 'no token for an unknown address');
    }

    /**
     * A known, activated address gets a token issued (and a mail sent).
     */
    public function testKnownAddressIssuesAToken(): void
    {
        $this->post('/users/htmx-forgot-password', ['user_email' => 'alice@example.com']);

        $this->assertResponseOk();
        $this->assertSame(1, $this->Tokens->find()->where(['user_id' => 1])->count());
    }

    /**
     * The token and the mail wait until the reply has left: issued before it,
     * they made the reply for a member measurably slower than the one for a
     * stranger, which is the answer the identical wording refuses to give.
     */
    public function testTokenAndMailWaitForTheResponseToLeave(): void
    {
        \Cake\Mailer\TransportFactory::drop('saito');
        \Cake\Mailer\TransportFactory::setConfig('saito', ['className' => \Cake\TestSuite\TestEmailTransport::class]);
        \Cake\TestSuite\TestEmailTransport::clearMessages();
        \Saito\Http\AfterResponse::setDeferred(true);
        try {
            $this->post('/users/htmx-forgot-password', ['user_email' => 'alice@example.com']);

            $this->assertResponseOk();
            $this->assertResponseNotContains('name="user_email"');
            $this->assertSame(0, $this->Tokens->find()->count(), 'no token while the reply is being made');
            $this->assertSame([], \Cake\TestSuite\TestEmailTransport::getMessages());
            $this->assertSame(1, \Saito\Http\AfterResponse::pending());

            \Saito\Http\AfterResponse::flush();
        } finally {
            \Saito\Http\AfterResponse::setDeferred(null);
        }

        $this->assertSame(1, $this->Tokens->find()->where(['user_id' => 1])->count());
        $this->assertCount(1, \Cake\TestSuite\TestEmailTransport::getMessages());
    }

    /**
     * A stranger's address leaves nothing to do after the reply either.
     */
    public function testUnknownAddressQueuesNothing(): void
    {
        \Saito\Http\AfterResponse::setDeferred(true);
        try {
            $this->post('/users/htmx-forgot-password', ['user_email' => 'nobody@example.com']);
            $this->assertSame(0, \Saito\Http\AfterResponse::pending());
        } finally {
            \Saito\Http\AfterResponse::setDeferred(null);
        }
        $this->assertResponseOk();
    }

    /**
     * Without a configured base URL the links come from the request's Host
     * header, which the requester chooses: the victim's genuine reset mail
     * would carry the token to `attacker.example`. Such a mail is not sent —
     * and the reply still says "sent", so it is no membership oracle either.
     */
    public function testNoResetMailWhenItsLinkWouldComeFromTheHostHeader(): void
    {
        \Cake\Core\Configure::write('Saito.fullBaseUrlFromRequest', true);
        \Cake\Core\Configure::write('debug', false);
        \Cake\Mailer\TransportFactory::drop('saito');
        \Cake\Mailer\TransportFactory::setConfig('saito', ['className' => \Cake\TestSuite\TestEmailTransport::class]);
        \Cake\TestSuite\TestEmailTransport::clearMessages();
        try {
            $this->post('/users/htmx-forgot-password', ['user_email' => 'alice@example.com']);
        } finally {
            \Cake\Core\Configure::delete('Saito.fullBaseUrlFromRequest');
            \Cake\Core\Configure::write('debug', true);
        }

        $this->assertResponseOk();
        $this->assertResponseNotContains('name="user_email"');
        $this->assertSame([], \Cake\TestSuite\TestEmailTransport::getMessages());
    }

    /**
     * The heart of it: the reply for a known and an unknown address is
     * byte-for-byte the same, so it cannot be used to probe membership.
     */
    public function testResponseIsIdenticalForKnownAndUnknownAddress(): void
    {
        $this->post('/users/htmx-forgot-password', ['user_email' => 'alice@example.com']);
        $this->assertResponseNotContains('name="user_email"', 'a known address gets the sent status, not the form');
        $known = $this->normaliseChrome((string)$this->_response->getBody());

        $this->post('/users/htmx-forgot-password', ['user_email' => 'nobody@example.com']);
        $this->assertResponseNotContains('name="user_email"', 'an unknown address gets the same sent status');
        $unknown = $this->normaliseChrome((string)$this->_response->getBody());

        // Identical once the two per-request bits of page chrome are levelled:
        // the CSRF token and the render-time footer vary on every call and are
        // not part of the reply.
        $this->assertSame($known, $unknown);
    }

    /**
     * Blank out the page chrome that changes on every request, so the rest of
     * the response can be compared byte-for-byte.
     *
     * @param string $html the rendered page
     * @return string
     */
    private function normaliseChrome(string $html): string
    {
        $html = (string)preg_replace('/(name="csrf-token" content=)"[^"]*"/', '$1"_"', $html);

        return (string)preg_replace('/Generated in [0-9.]+ s/', 'Generated in _ s', $html);
    }

    /**
     * An account that never finished activating cannot be reset into.
     */
    public function testUnactivatedAccountIssuesNothing(): void
    {
        $this->Users->updateAll(['activate_code' => 12345], ['id' => 1]);

        $this->post('/users/htmx-forgot-password', ['user_email' => 'alice@example.com']);

        $this->assertResponseOk();
        $this->assertSame(0, $this->Tokens->find()->count());
    }

    /**
     * A bad or expired token lands on the "no good" message, never the form.
     */
    public function testInvalidTokenShowsNoForm(): void
    {
        $this->get('/users/htmx-reset-password?token=deadbeefdeadbeef');

        $this->assertResponseOk();
        $this->assertResponseNotContains('name="password"');
    }

    /**
     * A valid token shows the new-password form.
     */
    public function testValidTokenShowsTheForm(): void
    {
        $token = $this->Tokens->issueFor(1);

        $this->get('/users/htmx-reset-password?token=' . $token);

        $this->assertResponseOk();
        $this->assertResponseContains('name="password"');
    }

    /**
     * A matching new password is set, the token is burned, and the member is
     * sent to the login page.
     */
    public function testResetSetsPasswordAndBurnsToken(): void
    {
        $token = $this->Tokens->issueFor(1);
        $before = $this->Users->get(1)->get('password');

        $this->post('/users/htmx-reset-password', [
            'token' => $token,
            'password' => 'a-brand-new-secret',
            'password_confirm' => 'a-brand-new-secret',
        ]);

        $this->assertRedirectContains('/login');

        $after = $this->Users->get(1)->get('password');
        $this->assertNotSame($before, $after, 'the stored hash changed');
        $this->assertTrue(
            (new DefaultPasswordHasher())->check('a-brand-new-secret', $after),
            'the new password verifies',
        );
        $this->assertSame(0, $this->Tokens->find()->where(['user_id' => 1])->count(), 'token burned');
    }

    /**
     * A mismatched confirmation changes nothing and leaves the token usable.
     */
    public function testMismatchedConfirmationChangesNothing(): void
    {
        $token = $this->Tokens->issueFor(1);
        $before = $this->Users->get(1)->get('password');

        $this->post('/users/htmx-reset-password', [
            'token' => $token,
            'password' => 'a-brand-new-secret',
            'password_confirm' => 'does-not-match',
        ]);

        $this->assertResponseOk();
        $this->assertSame($before, $this->Users->get(1)->get('password'));
        $this->assertSame(1, $this->Tokens->find()->where(['user_id' => 1])->count(), 'token not burned');
    }
}
