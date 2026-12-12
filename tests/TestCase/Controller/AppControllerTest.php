<?php

namespace App\Test\TestCase\Controller;

use Cake\Core\Configure;
use Saito\Test\IntegrationTestCase;
use Saito\User\Permission\ResourceAC;

class AppControllerTest extends IntegrationTestCase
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
        'plugin.Bookmarks.Bookmark',
    ];

    /**
     * Test empty titleForLayout
     */
    public function testSetTitleForLayoutEmpty()
    {
        $this->get('/entries/htmx-index');
        $result = $this->viewVariable('titleForLayout');
        $this->assertEquals('Forum – macnemo', $result);
        $result = $this->viewVariable('titleForPage');
        $this->assertEquals('Forum', $result);
        $result = $this->viewVariable('forumName');
        $this->assertEquals('macnemo', $result);
    }

    /**
     * test nonempty titleForLayout
     */
    public function testSetTitleForLayoutNotEmpty()
    {
        $this->get('/entries/htmx-posting/1');
        $result = $this->viewVariable('titleForLayout');
        $this->assertEquals('First_Subject | Ontopic – macnemo', $result);
    }

    /**
     * test empty title for layout with page_titles.po set
     */
    public function testSetTitleForLayoutPoFile()
    {
        $this->get('/users/htmx-register');
        $result = $this->viewVariable('titleForLayout');
        $this->assertEquals('Register – macnemo', $result);
    }

    /**
     * `?lang=` ends up in filesystem paths; only an installed language may.
     */
    public function testLangParameterAcceptsOnlyInstalledLanguages()
    {
        $this->_loginUser(3);
        $before = Configure::read('Saito.language');
        foreach (['../../config', 'de/../../x', 'xx', 'zz_ZZ'] as $lang) {
            Configure::write('Saito.language', $before);
            $this->get('/entries/htmx-index?lang=' . urlencode($lang));
            $this->assertSame($before, Configure::read('Saito.language'), "accepted ?lang=$lang");
        }

        $this->get('/entries/htmx-index?lang=de');
        $this->assertSame('de', Configure::read('Saito.language'));
        Configure::write('Saito.language', $before);
    }

    public function testForumDisabledUser()
    {
        Configure::write('Saito.Settings.forum_disabled', true);

        $this->get('/');

        $text = Configure::read('Saito.Settings.forum_disabled_text');
        $this->assertResponseContains($text);
        $this->assertResponseCode(503);
    }

    public function testForumDisabledAdmin()
    {
        $this->_loginUser(1);
        Configure::write('Saito.Settings.forum_disabled', true);

        $this->get('/');

        $text = Configure::read('Saito.Settings.forum_disabled_text');
        $this->assertResponseNotContains($text);
        $this->assertResponseCode(200);
    }

    public function testForumDisabledLogin()
    {
        Configure::write('Saito.Settings.forum_disabled', true);

        $this->get('/login');

        $text = Configure::read('Saito.Settings.forum_disabled_text');
        $this->assertResponseNotContains($text);
        $this->assertResponseCode(200);
    }

    public function testRegisterLinkIsShown()
    {
        $this->setI18n('bzg');
        $this->get('/');
        $this->assertResponseContains('register_linkname');
    }

    public function testRegisterLinkNotShown()
    {
        $this->setI18n('bzg');
        Configure::read('Saito.Permission.Resources')
            ->get('saito.core.user.register')
            ->disallow((new ResourceAC())->asEverybody());
        $this->get('/');
        $this->assertResponseNotContains('register_linkname');
    }


    /**
     * With the forum closed, an administrator has to be able to sign in to
     * open it again — with a second factor too. The code form and the passkey
     * requests are steps of that login and run before anybody is signed in.
     *
     * @return void
     */
    public function testForumDisabledLetsTheSecondLoginStepThrough()
    {
        Configure::write('Saito.Settings.forum_disabled', true);

        // Without a pending login the code form sends back to the login form;
        // what matters is that it is not answered with the "closed" page.
        $this->get('/users/two-factor');

        $this->assertNotSame(503, $this->_response->getStatusCode());

        // Anything else still is.
        $this->get('/users/htmx-users');
        $this->assertResponseCode(503);
    }
}
