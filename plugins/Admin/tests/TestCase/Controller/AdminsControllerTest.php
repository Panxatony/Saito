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

use Cake\Cache\Cache;
use Cake\Http\Exception\MethodNotAllowedException;
use Saito\Exception\SaitoForbiddenException;
use Saito\Test\IntegrationTestCase;

/**
 * App\Controller\ToolsController Test Case
 */
class AdminsControllerTest extends IntegrationTestCase
{
    /**
     * Fixtures
     *
     * @var array
     */
    public array $fixtures = [
        'app.Category',
        'app.Entry',
        'app.Setting',
        'app.User',
        'app.UserBlock',
        'app.UserIgnore',
        'app.UserOnline',
        'app.UserRead',
    ];

    /**
     * testAdminEmptyCaches method
     *
     * @return void
     */
    public function testAdminEmptyCachesNonAdmin()
    {
        $url = '/admin/admins/emptyCaches';
        $this->get($url);
        $this->assertRedirectLogin($url);
    }

    public function testAdminEmptyCachesUser()
    {
        $this->_loginUser(2);
        $url = '/admin/admins/emptyCaches';
        $this->expectException(SaitoForbiddenException::class);
        $this->get($url);
    }

    public function testAdminEmptyCaches()
    {
        $this->_loginUser(1);
        Cache::write('foo', 'bar');
        $this->assertEquals('bar', Cache::read('foo'));
        $this->post('admin/admins/emptyCaches');
        $this->assertEmpty(Cache::read('foo'));
    }

    /**
     * Flushing the caches is a state change and must not answer to a GET —
     * otherwise an image tag on any page an admin opens can fire it, as often
     * as it likes, and CSRF protection never sees the request.
     *
     * @return void
     */
    public function testAdminEmptyCachesRejectsGet()
    {
        $this->_loginUser(1);
        Cache::write('foo', 'bar');

        $this->expectException(MethodNotAllowedException::class);
        $this->get('admin/admins/emptyCaches');
    }

    /**
     * Admin dashboard renders the system-info panel.
     *
     * Guards the Cake 5 cache-config rename: the panel calls
     * badgeForCache('_cake_translations_') (was '_cake_core_' in Cake 4);
     * the old name no longer exists and threw a 500 on /admin/.
     */
    public function testAdminIndexRendersSystemInfo()
    {
        $this->_loginUser(1);
        $this->get('/admin/');
        $this->assertResponseOk();
        $this->assertResponseContains('PHP Info');
    }

    public function testPhpInfoUserAllowence()
    {
        $this->assertRouteForRole('/admin/admins/phpinfo', 'admin');
    }


    /**
     * The page shows how PHP is set up. It must not show the environment and
     * the request: that is where the database password, the salts and the
     * administrator's own session cookie are.
     *
     * @return void
     */
    public function testPhpinfoShowsNoEnvironmentAndNoRequest()
    {
        putenv('SAITO_TEST_CANARY=canary-4f1d9c');
        $_SERVER['SAITO_TEST_CANARY'] = 'canary-4f1d9c';
        $_ENV['SAITO_TEST_CANARY'] = 'canary-4f1d9c';
        try {
            $this->_loginUser(1);
            $this->get('/admin/admins/phpinfo');
            $this->assertResponseOk();
            $sections = $this->viewVariable('sections');
            $this->assertSame(\Admin\Controller\AdminsController::PHPINFO_SECTIONS, $sections);

            // On the command line phpinfo() prints text, which the page's
            // template does not pick up, so look at what the sections hold.
            $capture = static function (int $what): string {
                ob_start();
                phpinfo($what);

                return (string)ob_get_clean();
            };
            $this->assertStringContainsString('canary-4f1d9c', $capture(INFO_ALL), 'the canary is not in place');
            $this->assertStringContainsString('PHP Version', $capture($sections));
            $this->assertStringNotContainsString('canary-4f1d9c', $capture($sections));
        } finally {
            putenv('SAITO_TEST_CANARY');
            unset($_SERVER['SAITO_TEST_CANARY'], $_ENV['SAITO_TEST_CANARY']);
        }
    }

    /**
     * A forum running with the salt the repository ships tells its
     * administrators, on every admin page and until it is repaired.
     */
    public function testAPlaceholderSaltIsNamedInTheAdminArea(): void
    {
        $salt = \Cake\Utility\Security::getSalt();
        $this->_loginUser(1);
        \Cake\Utility\Security::setSalt('__SALT__');
        try {
            $this->get('/admin');
        } finally {
            \Cake\Utility\Security::setSalt($salt);
        }

        $this->assertResponseOk();
        $this->assertResponseContains('Security.salt');
        $this->assertResponseContains('__SALT__');
    }

    /**
     * And says nothing where the salts are the installation's own.
     */
    public function testNoSaltWarningOnAConfiguredForum(): void
    {
        $this->_loginUser(1);
        $this->get('/admin');

        $this->assertResponseOk();
        $this->assertResponseNotContains('__SALT__');
    }
}
