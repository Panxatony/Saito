<?php

declare(strict_types=1);

/**
 * Saito - The Threaded Web Forum
 *
 * @copyright Copyright (c) the Saito Project Developers
 * @link https://github.com/Schlaefer/Saito
 * @license http://opensource.org/licenses/MIT
 */

namespace App\Test\TestCase\Controller\Admin;

use Cake\ORM\TableRegistry;
use Saito\Test\IntegrationTestCase;

/**
 * Class SettingsControllerTest
 */
class SettingsControllerTest extends IntegrationTestCase
{
    public array $fixtures = [
        'app.Category',
        'app.Entry',
        'app.Setting',
        'app.User',
        'app.UserBlock',
        'app.UserIgnore',
        'app.UserRead',
        'app.UserOnline',
    ];

    public function testIndexAccess()
    {
        $this->assertRouteForRole('/admin/settings/index', 'admin');
    }

    /**
     * Only settings the page offers can be edited; `db_version` would send
     * every visitor to the updater (#173).
     */
    public function testEditRefusesSettingsNotOnThePage()
    {
        $this->_loginUser(1);
        $this->expectException(\Cake\Http\Exception\NotFoundException::class);
        $this->get('/admin/settings/edit/db_version');
    }

    /**
     * Set the list of video sources directly, as an older installation has it.
     *
     * @param string $value the list
     * @return void
     */
    private function setVideoDomains(string $value): void
    {
        $Settings = \Cake\ORM\TableRegistry::getTableLocator()->get('Settings');
        if ($Settings->exists(['name' => 'video_domains_allowed'])) {
            $Settings->updateAll(['value' => $value], ['name' => 'video_domains_allowed']);
        } else {
            $Settings->save($Settings->newEntity(['name' => 'video_domains_allowed', 'value' => $value]));
        }
        \Cake\Cache\Cache::clear('default');
    }

    /**
     * `youtube` allows youtube.icu as well. The list keeps working, and the
     * administrator who opens it is told which entries are of that kind.
     */
    public function testEntriesWithoutAnEndingAreNamedOnTheEditPage(): void
    {
        $this->setVideoDomains('youtube | vimeo.com|twitch');
        $this->_loginUser(1);

        $this->get('/admin/settings/edit/video_domains_allowed');

        $this->assertResponseOk();
        $this->assertResponseContains('youtube, twitch');
        $this->assertResponseContains('youtube.icu');
    }

    /**
     * Whole domains, and the documented `*`, are nothing to warn about.
     */
    public function testWholeDomainsAndTheStarAreNotWarnedAbout(): void
    {
        $this->_loginUser(1);
        foreach (['youtube.com|vimeo.com', '*', ''] as $value) {
            $this->setVideoDomains($value);
            $this->get('/admin/settings/edit/video_domains_allowed');

            $this->assertResponseOk();
            $this->assertResponseNotContains('.icu');
        }
    }

    /**
     * Saving such a list succeeds and says so in the same breath.
     */
    public function testSavingEntriesWithoutAnEndingWarns(): void
    {
        $this->setVideoDomains('youtube.com');
        $this->_loginUser(1);
        $this->mockSecurity();

        $this->post('/admin/settings/edit/video_domains_allowed', ['value' => 'youtube.com|vimeo']);

        $this->assertRedirectContains('/admin/settings');
        $Settings = \Cake\ORM\TableRegistry::getTableLocator()->get('Settings');
        $this->assertSame('youtube.com|vimeo', $Settings->get('video_domains_allowed')->get('value'));
        $flash = json_encode($_SESSION['Flash'] ?? []);
        $this->assertStringContainsString('vimeo.icu', (string)$flash);
    }
}
