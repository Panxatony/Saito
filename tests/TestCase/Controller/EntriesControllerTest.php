<?php

namespace App\Test\TestCase\Controller;

use App\Controller\EntriesController;
use App\Model\Entity\Entry;
use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\Database\Schema\Table;
use Cake\Datasource\Exception\RecordNotFoundException;
use Cake\Http\Exception\BadRequestException;
use Cake\Controller\Exception\InvalidParameterException;
use Cake\ORM\TableRegistry;
use Cake\Routing\Router;
use Cake\Http\Exception\MethodNotAllowedException;
use Saito\Exception\SaitoForbiddenException;
use Saito\Test\IntegrationTestCase;

class EntriesMockController extends EntriesController
{

    // @codingStandardsIgnoreStart
    public $uses = ['Entries'];

    // @codingStandardsIgnoreEnd

    public function getInitialThreads(
        $User,
        $order = ['Entry.last_answer' => 'DESC']
    ) {
        $this->_getInitialThreads($User, $order);
    }
}

/**
 * Class EntriesControllerTestCase
 *
 * @package App\Test\TestCase\Controller
 */
class EntriesControllerTest extends IntegrationTestCase
{

    /**
     * @var table for the controller
     */
    public $Table;

    public array $fixtures = [
        'plugin.Bookmarks.Bookmark',
        'plugin.ImageUploader.Uploads',
        'app.Draft',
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
    ];

    public function setUp(): void
    {
        parent::setUp();
        $this->Table = TableRegistry::getTableLocator()->get('Entries');
    }

    public function tearDown(): void
    {
        parent::tearDown();
        unset($this->Table);
    }

    /**
     * The island's single-posting page: posting plus the tree of its thread.
     *
     * @return void
     */
    public function testHtmxPostingShowsPostingAndThread(): void
    {
        $this->get('/entries/htmx-posting/1');

        $this->assertResponseOk();
        $this->assertNotEmpty($this->viewVariable('entry'), 'the posting itself');
        $this->assertNotEmpty($this->viewVariable('tree'), 'the thread it belongs to');
    }

    /**
     * A link preview may name a posting only when a guest could read it.
     *
     * Sharing a forum link sends a fetcher after it, and that fetcher has no
     * session — it is a stranger, and the preview it produces is rendered in a
     * conversation this forum cannot see. So the subject is released on the
     * category's read level and not on who is looking: posting 1 sits in
     * Ontopic, which `accession = 0` opens to everyone.
     *
     * @return void
     */
    public function testSharePreviewNamesAGuestReadablePosting(): void
    {
        $this->get('/entries/htmx-posting/1');

        $this->assertResponseOk();
        $this->assertNotEmpty(
            $this->viewVariable('sharePreviewSubject'),
            'a posting anyone may read may be named in a preview',
        );
    }

    /**
     * And never names one a guest may not read — not even to a member who is
     * entitled to read it themselves.
     *
     * This is the case the rule exists for. Posting 4 is in Offtopic
     * (`accession = 1`), so a guest is redirected to the login and never sees
     * the page at all; a logged-in member does see it, and the subject must
     * still stay out of the markup, because the link they might share leads a
     * stranger's fetcher to exactly this page.
     *
     * @return void
     */
    public function testSharePreviewStaysSilentOnAMembersOnlyPosting(): void
    {
        $this->_loginUser(1);
        $this->get('/entries/htmx-posting/4');

        $this->assertResponseOk();
        $this->assertNull(
            $this->viewVariable('sharePreviewSubject'),
            'a members-only subject must not reach a link preview',
        );
        $this->assertResponseNotContains(
            'og:title" content="Re',
            'and must not appear in the rendered Open Graph markup either',
        );
    }

    /**
     * An HX-Request gets the bare posting fragment — that is what the island
     * fetches to open a posting inline. Without disabling the layout the whole
     * page would be swapped into the thread line.
     *
     * @return void
     */
    public function testHtmxPostingReturnsFragmentForHtmx(): void
    {
        $this->configRequest(['headers' => ['HX-Request' => 'true']]);
        $this->get('/entries/htmx-posting/1');

        $this->assertResponseOk();
        $this->assertResponseNotContains('<html');
        // The tree is only needed by the full page.
        $this->assertNull($this->viewVariable('tree'));
        // Opened inline, the posting sits right under the thread line that
        // carries its subject; the heading would only repeat it, so it is gone.
        $this->assertResponseNotContains('postingBody-heading');
    }

    /**
     * The counterpart: the posting's own page keeps the subject heading, because
     * there it is the page title, not a line repeated one row down.
     *
     * @return void
     */
    public function testHtmxPostingKeepsSubjectHeadingOnFullPage(): void
    {
        $this->get('/entries/htmx-posting/1');

        $this->assertResponseOk();
        $this->assertResponseContains('postingBody-heading');
    }

    /**
     * Regression guard. The answering panel is switched on by action name, and
     * the list knew only view/mix — so when the inline open moved to this
     * action, the reply button silently disappeared from every expanded
     * posting. It took a user to notice.
     *
     * @return void
     */
    public function testHtmxPostingOffersReplyToMembers(): void
    {
        $this->_loginUser(1);
        $this->configRequest(['headers' => ['HX-Request' => 'true']]);
        $this->get('/entries/htmx-posting/1');

        $this->assertResponseOk();
        $this->assertTrue(
            $this->viewVariable('showAnsweringPanel'),
            'a logged-in member must be offered the reply button'
        );
    }

    /**
     * The same guard for the thread view, which shares the rule.
     *
     * @return void
     */
    /**
     * After a reply the island reloads the thread in place. Inside a thread box
     * on the front page that has to come back as the tree of subject lines the
     * reader had — the default fragment returns every posting in full, so
     * answering silently unfolded the whole thread.
     *
     * @return void
     */
    /**
     * The front page filter takes several categories at once, as the retired
     * chooser allowed. The query layer has always accepted a list; only the
     * controller read a single value.
     *
     * @return void
     */
    public function testCategoryFilterAcceptsSeveralCategories()
    {
        $this->_loginUser(1);
        $this->get('/entries/htmx-index?category=2,4');

        $this->assertResponseOk();
        $this->assertSame([2, 4], $this->viewVariable('activeCategories'));
    }

    /**
     * A single category still works — the common case must not regress.
     *
     * @return void
     */
    public function testCategoryFilterStillAcceptsOne()
    {
        $this->_loginUser(1);
        $this->get('/entries/htmx-index?category=2');

        $this->assertResponseOk();
        $this->assertSame([2], $this->viewVariable('activeCategories'));
    }

    /**
     * `all` and an absent parameter both mean "no filter".
     *
     * @return void
     */
    public function testCategoryFilterAllMeansUnfiltered()
    {
        $this->_loginUser(1);

        $this->get('/entries/htmx-index?category=all');
        $this->assertSame([], $this->viewVariable('activeCategories'));

        $this->get('/entries/htmx-index');
        $this->assertSame([], $this->viewVariable('activeCategories'));
    }

    /**
     * Garbage in the parameter must not reach the query. Anything that is not a
     * plain number drops out, and a parameter made only of junk falls back to
     * showing everything rather than showing nothing.
     *
     * @return void
     */
    public function testCategoryFilterIgnoresJunk()
    {
        $this->_loginUser(1);

        $this->get('/entries/htmx-index?category=2,%27;DROP,4');
        $this->assertResponseOk();
        $this->assertSame([2, 4], $this->viewVariable('activeCategories'));

        $this->get('/entries/htmx-index?category=nonsense');
        $this->assertResponseOk();
        $this->assertSame([], $this->viewVariable('activeCategories'));
    }

    /**
     * A category the member may not read must not become visible by asking for
     * it in the URL. paginate() intersects the requested list with the readable
     * set — this pins that the filter can only ever narrow, never widen.
     *
     * Category 1 ("Admin") has accession 2 in the fixture, so a plain member
     * cannot read it; category 4 ("Offtopic") is accession 1 and *is* readable,
     * which is what makes the pair worth testing together.
     *
     * @return void
     */
    public function testCategoryFilterCannotWidenAccess()
    {
        $this->_loginUser(3);
        $this->get('/entries/htmx-index?category=1');

        $this->assertResponseOk();
        $this->assertResponseNotContains('Third Thread First_Subject');
    }

    /**
     * And the admin, for whom the same request is legitimate, does see it —
     * otherwise the test above would pass even if the filter were broken.
     *
     * @return void
     */
    public function testCategoryFilterShowsRestrictedCategoryToAdmin()
    {
        $this->_loginUser(1);
        $this->get('/entries/htmx-index?category=1');

        $this->assertResponseOk();
        $this->assertResponseContains('Third Thread First_Subject');
    }

    public function testHtmxThreadTreeFragmentReturnsSubjectLinesOnly()
    {
        $this->configRequest(['headers' => ['HX-Request' => 'true']]);
        $this->get('/entries/htmx-thread/1?view=tree');

        $this->assertResponseOk();
        // Measured discriminator: the tree is subject links (6 of them for this
        // thread), the full fragment has none because every posting is open.
        $this->assertResponseContains('link_show_thread');
    }

    /**
     * Without the parameter the same route keeps returning the full thread, so
     * the mix button is unaffected.
     *
     * @return void
     */
    public function testHtmxThreadWithoutViewParamStillReturnsFullPostings()
    {
        $this->configRequest(['headers' => ['HX-Request' => 'true']]);
        $this->get('/entries/htmx-thread/1');

        $this->assertResponseOk();
        $this->assertResponseNotContains(
            'link_show_thread',
            'the default fragment collapsed into subject lines'
        );
    }

    public function testHtmxThreadOffersReplyToMembers(): void
    {
        $this->_loginUser(1);
        $this->get('/entries/htmx-thread/1');

        $this->assertResponseOk();
        $this->assertTrue($this->viewVariable('showAnsweringPanel'));
    }

    /**
     * Guests get no reply button — they cannot post.
     *
     * @return void
     */
    public function testHtmxPostingHidesReplyFromGuests(): void
    {
        $this->get('/entries/htmx-posting/1');

        $this->assertResponseOk();
        $this->assertFalse($this->viewVariable('showAnsweringPanel'));
    }

    /**
     * view_posting reads the thread's root to decide who may mark an answer as
     * helpful. Without it the button vanishes — the same class of bug as the
     * reply button above.
     *
     * @return void
     */
    public function testHtmxPostingProvidesRootEntry(): void
    {
        $this->get('/entries/htmx-posting/1');

        $this->assertResponseOk();
        $this->assertNotEmpty($this->viewVariable('rootEntry'));
    }

    /**
     * A category the reader may not read stays closed, exactly as on the SPA
     * route it replaces.
     *
     * @return void
     */
    public function testHtmxPostingNoAuthorization(): void
    {
        $url = '/entries/htmx-posting/4';
        $this->mockSecurity();
        $this->post($url);

        $this->assertRedirectLogin($url);
    }

    /**
     * A nonsensical id must not reach the database layer.
     *
     * @return void
     */
    public function testHtmxPostingRejectsBadId(): void
    {
        // Wie die uebrigen Tests dieser Datei: die Ausnahme wird durchgereicht,
        // nicht als Antwort gerendert.
        $this->expectException(BadRequestException::class);
        $this->get('/entries/htmx-posting/0');
    }

    /**
     * A posting that does not exist behaves like the SPA route it replaces.
     *
     * @return void
     */
    public function testHtmxPostingNotFound(): void
    {
        $this->expectException(RecordNotFoundException::class);
        $this->get('/entries/htmx-posting/9999');
    }

    /**
     * Regression: pinning/locking is authorized by saito.core.posting.pinAndLock,
     * so a moderator must be able to toggle a thread even when they may not
     * *edit* it. Make root entry 10 the moderator's own, past the edit window and
     * unpinned -> isEditingAllowed() is false. ajaxToggle used to route through
     * PostingComponent::update() (which requires edit permission) and threw a
     * SaitoForbiddenException here.
     */
    /**
     * The role may pin; the category must still be readable (#173). Thread 6
     * sits in category 1, narrowed here to admins.
     */
    public function testAjaxToggleRefusesACategoryTheModeratorCannotRead()
    {
        TableRegistry::getTableLocator()->get('Categories')
            ->updateAll(['accession' => 3], ['id' => 1]);
        \Cake\Cache\Cache::clearAll();
        (new \ReflectionProperty(\App\Model\Table\CategoriesTable::class, '__rememberStatic'))->setValue(null, []);
        try {
            $this->_loginUser(2);
            $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
            try {
                $this->post('/entries/ajaxToggle/6/fixed');
            } catch (\Cake\Http\Exception\NotFoundException) {
                $this->addToAssertionCount(1);
            }
            $this->assertFalse((bool)$this->Table->get(6)->get('fixed'));
        } finally {
            \Cake\Cache\Cache::clearAll();
            (new \ReflectionProperty(\App\Model\Table\CategoriesTable::class, '__rememberStatic'))->setValue(null, []);
        }
    }

    public function testAjaxToggleFixedAllowedForModerator()
    {
        $this->Table->updateAll(
            ['user_id' => 2, 'time' => '2015-01-01 00:00:00', 'fixed' => 0],
            ['id' => 10]
        );

        // Mitch (role mod): has pinAndLock but not edit.unrestricted.
        $this->_loginUser(2);
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->post('/entries/ajaxToggle/10/fixed');

        $this->assertResponseOk();
        $this->assertResponseContains('OK');
        $this->assertTrue((bool)$this->Table->get(10)->get('fixed'));
    }

    /**
     * Regression: pin/unpin from the browser, which sends no form token.
     *
     * The island posts this with a CSRF token in the header and nothing else —
     * there is no form behind it. FormProtection had `ajaxToggle` outside its
     * unlocked list, found no `_Token` field to validate, and blackholed every
     * attempt: pinning and unpinning did nothing at all, silently, with the
     * failure visible only in the server log.
     *
     * It has to be tested with the form token switched **off**. IntegrationTestCase
     * turns it on for every request by default, which is why the whole suite —
     * including the moderator test above — passed while the feature was dead in
     * every browser. The harness was more permissive than the thing it stands in
     * for.
     *
     * @return void
     */
    public function testAjaxToggleWorksWithoutAFormToken()
    {
        $this->Table->updateAll(['fixed' => 1], ['id' => 10]);

        // What a browser actually sends: session, CSRF header, no form token.
        $this->_securityToken = false;

        $this->_loginUser(1);
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->post('/entries/ajaxToggle/10/fixed');

        $this->assertResponseOk();
        $this->assertFalse(
            (bool)$this->Table->get(10)->get('fixed'),
            'the thread was unpinned'
        );
    }

    /**
     * Autosave: the editor stores what is being written.
     *
     * The whole storage layer for this has been in the code since Saito 5 with
     * nothing to write to it — the controller that did was removed with the old
     * frontend. This is that writer.
     *
     * @return void
     */
    public function testHtmxDraftSavesWhatIsBeingWritten()
    {
        $Drafts = TableRegistry::getTableLocator()->get('Drafts');
        $this->_securityToken = false;
        $this->_loginUser(3);
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);

        $this->post('/entries/htmx-draft', ['pid' => 1, 'subject' => 'halb fertig', 'text' => 'noch am Tippen']);

        $this->assertResponseCode(204);
        $draft = $Drafts->find()->where(['pid' => 1, 'user_id' => 3])->first();
        $this->assertNotNull($draft);
        $this->assertSame('halb fertig', $draft->get('subject'));
        $this->assertSame('noch am Tippen', $draft->get('text'));
    }

    /**
     * One draft per parent posting, updated rather than piled up — the table has
     * a uniqueness rule on (pid, user_id), so a second save must patch the first.
     *
     * @return void
     */
    public function testHtmxDraftUpdatesInsteadOfAccumulating()
    {
        $Drafts = TableRegistry::getTableLocator()->get('Drafts');
        // Fixture draft 1: user 3, pid 4.
        $before = $Drafts->find()->count();

        $this->_securityToken = false;
        $this->_loginUser(3);
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->post('/entries/htmx-draft', ['pid' => 4, 'subject' => 'neuer Betreff', 'text' => 'neuer Text']);

        $this->assertResponseCode(204);
        $this->assertSame($before, $Drafts->find()->count(), 'no second row for the same parent');
        $this->assertSame('neuer Betreff', $Drafts->get(1)->get('subject'));
    }

    /**
     * Emptying the form is how a draft is discarded — the table refuses one with
     * neither subject nor text, and an empty row would offer the writer their own
     * blank page back.
     *
     * @return void
     */
    public function testHtmxDraftDeletesWhenEmptied()
    {
        $Drafts = TableRegistry::getTableLocator()->get('Drafts');
        $this->assertNotNull($Drafts->find()->where(['id' => 1])->first());

        $this->_securityToken = false;
        $this->_loginUser(3);
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->post('/entries/htmx-draft', ['pid' => 4, 'subject' => '', 'text' => '   ']);

        $this->assertResponseCode(204);
        $this->assertNull($Drafts->find()->where(['id' => 1])->first());
    }

    /**
     * A member's draft is their own: the row is found by parent id *and* user id,
     * so there is no id here that could reach somebody else's.
     *
     * @return void
     */
    public function testHtmxDraftTouchesOnlyTheCurrentUsersDraft()
    {
        $Drafts = TableRegistry::getTableLocator()->get('Drafts');
        // Draft 1 belongs to user 3 on parent 4.
        $this->_securityToken = false;
        $this->_loginUser(1);
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->post('/entries/htmx-draft', ['pid' => 4, 'subject' => 'von jemand anderem', 'text' => 'x']);

        $this->assertResponseCode(204);
        $this->assertSame('Draft Subject 1', $Drafts->get(1)->get('subject'), "user 3's draft is untouched");
    }

    /**
     * The reply form offers a saved draft when it is opened.
     *
     * @return void
     */
    public function testReplyFormRestoresADraft()
    {
        // Posting 1, not 4: the fixture locks 4, so answering it is forbidden and
        // the form returns before there is anywhere to put a draft.
        $Drafts = TableRegistry::getTableLocator()->get('Drafts');
        $Drafts->saveOrFail($Drafts->newEntity(
            ['pid' => 1, 'user_id' => 3, 'subject' => 'halb getippt', 'text' => 'und weiter']
        ));

        $this->_loginUser(3);
        $this->get('/entries/htmx-reply/1');

        $this->assertResponseOk();
        $this->assertResponseContains('halb getippt');
        $this->assertResponseContains('und weiter');
    }

    /**
     * But a rejected submission wins over it. What the writer just typed is newer
     * than what was stored seconds earlier, and putting the draft back would throw
     * it away — the worst possible moment to do that, since the form is being
     * redisplayed precisely because something needs fixing.
     *
     * @return void
     */
    public function testARejectedSubmissionIsNotOverwrittenByTheDraft()
    {
        $Drafts = TableRegistry::getTableLocator()->get('Drafts');
        $Drafts->saveOrFail($Drafts->newEntity(
            ['pid' => 1, 'user_id' => 3, 'subject' => 'aus dem Entwurf', 'text' => 'aus dem Entwurf']
        ));

        $this->_loginUser(3);
        // Over the 40-character subject limit of the test settings, so the posting
        // is refused and the form comes back carrying what was submitted.
        $tooLong = str_repeat('a', 60);
        $this->post('/entries/htmx-reply/1', ['subject' => $tooLong, 'text' => 'gerade getippt']);

        $this->assertResponseContains('gerade getippt');
        $this->assertResponseNotContains('aus dem Entwurf');
    }

    /**
     * Posting successfully clears the draft, so the next reply does not open with
     * text that has already been published.
     *
     * @return void
     */
    public function testPostingClearsTheDraft()
    {
        $Drafts = TableRegistry::getTableLocator()->get('Drafts');
        $Drafts->saveOrFail($Drafts->newEntity(
            ['pid' => 1, 'user_id' => 3, 'subject' => 'fast fertig', 'text' => 'fast fertig']
        ));
        $this->assertNotNull($Drafts->find()->where(['pid' => 1, 'user_id' => 3])->first());

        $this->_loginUser(3);
        $this->post('/entries/htmx-reply/1', ['subject' => 'fertig', 'text' => 'abgeschickt']);

        $this->assertNull(
            $Drafts->find()->where(['pid' => 1, 'user_id' => 3])->first(),
            'the draft went with the posting'
        );
    }

    /**
     * only logged in users should be able to answer
     */
    public function testAddUserNotLoggedInGet()
    {
        $url = '/entries/add';
        $this->mockSecurity();
        $this->post($url);
        $this->assertRedirectLogin($url);
    }

    public function testDeleteNotLoggedIn()
    {
        $url = '/entries/delete/1';
        $this->mockSecurity();
        $this->post($url);
        $this->assertRedirectLogin($url);
    }

    public function testDeleteSuccess()
    {
        $this->_loginUser(1);
        $count = $this->Table->postingsForThread(1)->getThread()->count();
        $this->assertEquals(6, $count);

        $this->mockSecurity();
        $this->post('/entries/delete/9');

        $count = $this->Table->postingsForThread(1)->getThread()->count();
        $this->assertEquals(4, $count);
    }

    public function testDeleteGetShowsConfirmationAndDoesNotDelete()
    {
        // Regression (CSRF): a bare GET must NOT delete — it renders a
        // CSRF-protected confirmation form; only POST/DELETE performs the
        // deletion. A lured cross-site GET therefore destroys nothing.
        $this->_loginUser(1);
        $before = $this->Table->postingsForThread(1)->getThread()->count();

        $this->get('/entries/delete/9');

        $this->assertResponseOk();
        $after = $this->Table->postingsForThread(1)->getThread()->count();
        $this->assertEquals($before, $after);
        $this->assertResponseContains('action="/entries/delete/9"');
    }

    public function testDeleteNoAuthorization()
    {
        $this->_loginUser(3);
        $this->mockSecurity();
        $this->expectException(SaitoForbiddenException::class);

        $this->post('/entries/delete/1');
    }

    public function testDeletePostingDoesntExist()
    {
        $this->_loginUser(1);
        $this->mockSecurity();
        $this->expectException(RecordNotFoundException::class);
        $this->post('/entries/delete/9999');
    }

    public function testDeletePostingFailureCategoryAccess()
    {
        $this->_loginUser(2);
        $this->mockSecurity();

        ///
        $this->post('/entries/delete/15');
        $this->assertRedirect('/entries/htmx-thread/14');

        // Category 4 new threads are not allowed for mods
        $this->expectException(SaitoForbiddenException::class);
        $this->post('/entries/delete/14');
    }

    /**
     * @param int $postingId
     */
    protected function _viewOk($postingId)
    {
        $this->get('/entries/view/' . $postingId);
        $this->assertResponseOk();
        $this->assertNoRedirect();
        $resultId = $this->viewVariable('entry')->get('id');
        $this->assertEquals($resultId, $postingId);
    }

    /**
     * don't increase view counter if user views its own posting
     */
    public function testViewIncreaseViewCounterSameUser()
    {
        $postingId = 1;

        $EntriesTable = TableRegistry::getTableLocator()->get('Entries');
        $posting = $EntriesTable->get($postingId);
        $viewsExpected = $posting->get('views');

        $this->_loginUser(3);
        $this->get('/entries/view/' . $postingId);

        $posting = $EntriesTable->get($postingId);
        $viewsResult = $posting->get('views');

        $this->assertEquals($viewsExpected, $viewsResult);
    }

    /**
     * don't increase view counter on spiders/crawlers
     */
    public function testViewIncreaseViewCounterCrawler()
    {
        $this->_setUserAgent('A Crawler Agent');
        $postingId = 1;

        $EntriesTable = TableRegistry::getTableLocator()->get('Entries');
        $posting = $EntriesTable->get($postingId);
        $viewsExpected = $posting->get('views');

        $this->_loginUser(3);
        $this->get('/entries/view/' . $postingId);

        $posting = $EntriesTable->get($postingId);
        $viewsResult = $posting->get('views');

        $this->assertEquals($viewsExpected, $viewsResult);
    }

    public function testSolveNotLoggedIn()
    {
        $url = '/entries/solve/1';
        $this->mockSecurity();
        $this->post($url);
        $this->assertRedirectLogin($url);
    }

    public function testSolveNoEntry()
    {
        $this->_loginUser(1);
        $this->expectException(
            'Cake\Http\Exception\BadRequestException'
        );
        $this->mockSecurity();
        $this->post('/entries/solve/9999');
    }

    public function testSolveNotRootEntryDoesntBelongToCurrentUser()
    {
        $this->_loginUser(2);
        // A refused attempt is a 403 and gets logged with who tried what. It
        // used to be caught and re-thrown as an anonymous 400, which threw that
        // away and made a forbidden action look like a malformed request.
        $this->expectException(SaitoForbiddenException::class);
        $this->mockSecurity();
        $this->post('/entries/solve/2');
    }

    /**
     * Pinning changes state, so it does not answer to a GET — the ajax header
     * the action insists on keeps a cross-origin request out by accident, but
     * CSRF protection never sees a GET at all.
     *
     * @return void
     */
    public function testAjaxToggleRejectsGet()
    {
        $this->_loginUser(2);
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);

        $this->expectException(MethodNotAllowedException::class);
        $this->get('/entries/ajaxToggle/10/fixed');
    }

    public function testSolveIsRootEntry()
    {
        $this->_loginUser(3);
        $this->expectException(
            'Cake\Http\Exception\BadRequestException'
        );
        $this->mockSecurity();
        $this->post('/entries/solve/1');
    }

    public function testSolveSaveError()
    {
        $Entries = $this->getMockForTable('Entries', ['updateEntry']);
        $this->_loginUser(3);
        $Entries->expects($this->once())
            ->method('updateEntry')
            ->willReturn(null);
        $this->expectException(
            'Cake\Http\Exception\BadRequestException'
        );
        $this->mockSecurity();
        $this->post('/entries/solve/2');
    }

    /**
     * `[img]/entries/solve/2[/img]` and `[img]/entries/update[/img]` in a
     * posting fired these for every reader; they are POST-only now.
     *
     * @return void
     */
    public function testSolveAndMarkAllReadRejectGet()
    {
        $this->_loginUser(3);
        foreach (['/entries/solve/2', '/entries/update'] as $url) {
            try {
                $this->get($url);
                $this->fail("$url answered a GET");
            } catch (MethodNotAllowedException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testSolveSuccess()
    {
        $Entries = $this->getMockForTable('Entries', ['updateEntry']);
        $this->_loginUser(3);
        $Entries->expects($this->once())
            ->method('updateEntry')
            ->willReturn(new Entry());
        $this->mockSecurity();
        $this->post('/entries/solve/2');
        $this->assertResponseOk();
        $this->assertResponseEquals('');
    }

    public function testSourceNotLoggedIn()
    {
        $this->get('/entries/source/1');
        $this->assertRedirectContains('/login');
    }

    public function testThreadLineAnon()
    {
        $this->_setJson();
        $this->get('/entries/threadLine/6');
        $this->assertRedirectContains('/login');
    }


    /**
     * The "new postings" counter is public, and that is exactly why it needs a
     * test: it reports how much has appeared since a given entry, and it must
     * count only what the visitor is allowed to read. A number is information —
     * telling a guest that six things appeared in a category they cannot open
     * would leak the existence of those postings.
     *
     * The fixture makes this measurable: category 2 is public, category 4 needs
     * an account, categories 1 and 5 are for moderators. A guest asking about
     * everything after entry 3 may therefore only be told about 7, 8, 9, 10 and
     * 13 — never about 4, 5, 11, 12, 14 or 15.
     *
     * @return void
     */
    public function testHtmxNewCountCountsOnlyWhatTheVisitorMayRead(): void
    {
        $this->get('/entries/htmx-new-count?since=3');

        $this->assertResponseOk();
        $this->assertSame(5, $this->viewVariable('newCount'), 'public category only');
    }

    /**
     * The counterpart: a member sees their categories counted too. Without this
     * the test above would also pass if the counter always returned the same
     * small number, or nothing at all.
     *
     * @return void
     */
    public function testHtmxNewCountIncludesMemberCategoriesForMembers(): void
    {
        $this->_loginUser(3);
        $this->get('/entries/htmx-new-count?since=3');

        $this->assertResponseOk();
        // 5 from the public category plus 4 from the members-only one; still
        // nothing from the two that need moderator rights.
        $this->assertSame(9, $this->viewVariable('newCount'), 'public plus members-only');
    }

    /**
     * Without a reference point there is nothing to count, and the action must
     * not fall back to "everything".
     *
     * @return void
     */
    public function testHtmxNewCountWithoutSinceCountsNothing(): void
    {
        $this->get('/entries/htmx-new-count');

        $this->assertResponseOk();
        $this->assertSame(0, $this->viewVariable('newCount'));
    }

    /**
     * The widget rail is public: a guest gets who is online and what was written
     * recently, but no "your postings" — there is no "your" to speak of.
     *
     * @return void
     */
    public function testHtmxWidgetsArePublicButWithoutOwnPostsForGuests(): void
    {
        $this->get('/entries/htmx-widgets');

        $this->assertResponseOk();
        $this->assertNotNull($this->viewVariable('recentEntries'), 'recent postings');
        $this->assertNull($this->viewVariable('myPosts'), 'nothing personal for a guest');
    }

    /**
     * Signed in, the third widget appears.
     *
     * @return void
     */
    public function testHtmxWidgetsIncludeOwnPostsForMembers(): void
    {
        $this->_loginUser(3);
        $this->get('/entries/htmx-widgets');

        $this->assertResponseOk();
        $this->assertNotNull($this->viewVariable('myPosts'));
    }

    /**
     * A forum can keep the rail for members. The fragment has its own URL, so
     * hiding the markup is not enough — asking for it directly must return
     * nothing, or who is online stays readable by anyone who knows the path.
     *
     * @return void
     */
    public function testHtmxWidgetsAreWithheldFromGuestsWhenConfigured(): void
    {
        Configure::write('Saito.widgetsForGuests', false);
        $this->get('/entries/htmx-widgets');

        $this->assertResponseOk();
        $this->assertSame('', (string)$this->_response->getBody());
        $this->assertNull($this->viewVariable('online'), 'who is online must not even be looked up');
    }

    /**
     * The same setting must not take the rail away from members.
     *
     * @return void
     */
    public function testHtmxWidgetsStayForMembersWhenGuestsAreExcluded(): void
    {
        Configure::write('Saito.widgetsForGuests', false);
        $this->_loginUser(3);
        $this->get('/entries/htmx-widgets');

        $this->assertResponseOk();
        $this->assertNotNull($this->viewVariable('recentEntries'));
        $this->assertNotNull($this->viewVariable('myPosts'));
    }

    /**
     * An installation that predates the setting has no such key, and must keep
     * behaving as it always did.
     *
     * @return void
     */
    public function testHtmxWidgetsStayPublicWithoutTheSetting(): void
    {
        Configure::delete('Saito.widgetsForGuests');
        $this->get('/entries/htmx-widgets');

        $this->assertResponseOk();
        $this->assertNotNull($this->viewVariable('recentEntries'));
    }


    /**
     * Replying starts from the parent's subject, so the writer does not retype
     * what the thread is already called.
     *
     * @return void
     */
    public function testReplyFormPrefillsTheSubject(): void
    {
        $this->_loginUser(3);
        $this->get('/entries/htmx-reply/1');

        $this->assertResponseOk();
        $this->assertResponseContains('placeholder="Re: First_Subject"');
        // As a placeholder, not a value — the writer must not have to delete
        // a line to type their own.
        $this->assertResponseNotContains('value="Re: First_Subject"');
    }

    /**
     * …but the prefix does not stack. Three replies deep the subject should
     * still read "Re: X", not "Re: Re: Re: X".
     *
     * @return void
     */
    public function testReplyFormDoesNotStackThePrefix(): void
    {
        $table = $this->getTableLocator()->get('Entries');
        $table->updateAll(['subject' => 'Re: First_Subject'], ['id' => 1]);

        $this->_loginUser(3);
        $this->get('/entries/htmx-reply/1');

        $this->assertResponseContains('placeholder="Re: First_Subject"');
        $this->assertResponseNotContains('Re: Re:');
    }

    /**
     * A parent with no subject leaves the field empty rather than offering a
     * bare "Re:".
     *
     * @return void
     */
    public function testReplyFormLeavesAnEmptySubjectEmpty(): void
    {
        $table = $this->getTableLocator()->get('Entries');
        $table->updateAll(['subject' => ''], ['id' => 1]);

        $this->_loginUser(3);
        $this->get('/entries/htmx-reply/1');

        $this->assertResponseNotContains('placeholder="Re:');
    }


    /**
     * Submitting without touching the subject stores exactly what the
     * placeholder offered.
     *
     * This is the half that is easy to miss: the field sends nothing when it is
     * left alone, and the fallback further down used to take the parent's
     * subject *without* the "Re:" the writer had just been shown.
     *
     * @return void
     */
    public function testReplyWithoutASubjectStoresThePlaceholder(): void
    {
        $this->_loginUser(3);
        $this->post('/entries/htmx-reply/1', ['subject' => '', 'text' => 'Antwort']);

        $posting = $this->getTableLocator()->get('Entries')
            ->find()->orderByDesc('id')->first();
        $this->assertSame('Re: First_Subject', $posting->get('subject'));
    }
    /**
     * What was typed survives a rejected submission — the prefill must not
     * overwrite it.
     *
     * @return void
     */
    public function testReplyFormKeepsWhatWasTyped(): void
    {
        $this->_loginUser(3);
        // The form only comes back when the save failed, so this has to fail:
        // a subject past the allowed length does it without needing a fixture.
        $tooLong = str_repeat('a', 400) . ' Etwas ganz anderes';
        $this->post('/entries/htmx-reply/1', ['subject' => $tooLong, 'text' => 'x']);

        $this->assertResponseContains('Etwas ganz anderes', 'the typed subject was replaced by the prefill');
    }
    /**
     * A disabled forum must not serve postings.
     *
     * The 503 page alone was never enough: rendering it in beforeFilter left
     * the action to run afterwards, so the content was produced and — for any
     * action returning its own response — sent instead of the 503.
     *
     * @return void
     */
    public function testForumDisabledDoesNotServePostings(): void
    {
        Configure::write('Saito.Settings.forum_disabled', true);
        $this->get('/entries/htmx-posting/1');

        $this->assertResponseCode(503);
        $this->assertResponseNotContains('postingBody');
    }

    /**
     * …and must not accept new ones either.
     *
     * @return void
     */
    public function testForumDisabledDoesNotAcceptPostings(): void
    {
        $table = $this->getTableLocator()->get('Entries');
        $before = $table->find()->count();

        Configure::write('Saito.Settings.forum_disabled', true);
        $this->_loginUser(3);
        $this->post('/entries/htmx-add', [
            'category_id' => 2,
            'subject' => 'written while closed',
            'text' => 'should not exist',
        ]);

        $this->assertSame($before, $table->find()->count(), 'a posting was created');
    }

    /**
     * The accent rail beside unread thread lines is drawn unless asked otherwise.
     *
     * @return void
     */
    public function testUnreadRailIsDrawnByDefault(): void
    {
        $this->_loginUser(3);
        $this->get('/');

        $this->assertResponseOk();
        $this->assertResponseNotContains('no-unread-rail');
    }

    /**
     * Switching it off marks the body, which is what both the island stylesheet
     * and the theme hang their rail rule on. Asserting on the class rather than
     * on either stylesheet keeps this honest: the two are built separately and a
     * grep through compiled CSS has fooled us before.
     *
     * @return void
     */
    public function testUnreadRailCanBeSwitchedOff(): void
    {
        Configure::write('Saito.unreadRail', false);
        $this->_loginUser(3);
        $this->get('/');

        $this->assertResponseOk();
        $this->assertResponseContains('no-unread-rail');
    }

    /**
     * An installation whose config predates the setting keeps the rail.
     *
     * @return void
     */
    public function testUnreadRailStaysWithoutTheSetting(): void
    {
        Configure::delete('Saito.unreadRail');
        $this->_loginUser(3);
        $this->get('/');

        $this->assertResponseOk();
        $this->assertResponseNotContains('no-unread-rail');
    }

    /**
     * The preview shows the posting, not just its body: a writer checking their
     * work wants to see the heading they typed above the text it belongs to.
     *
     * @return void
     */
    public function testHtmxPreviewRendersSubjectAndText(): void
    {
        $this->mockSecurity();
        $this->_loginUser(3);
        $this->post('/entries/htmx-preview', ['subject' => 'Ein Betreff', 'text' => 'Der Text']);

        $this->assertResponseOk();
        $this->assertResponseContains('Ein Betreff');
        $this->assertResponseContains('Der Text');
        $this->assertResponseContains('postingBody-heading');
    }

    /**
     * A subject with no text is a posting Saito has always allowed, and renders
     * with " n/t" appended. The preview has to say the same, or it promises a
     * shape the posting will not have.
     *
     * @return void
     */
    public function testHtmxPreviewMarksATextlessPostingAsNt(): void
    {
        $this->mockSecurity();
        $this->_loginUser(3);
        $this->post('/entries/htmx-preview', ['subject' => 'Nur Betreff', 'text' => '']);

        $this->assertResponseOk();
        $this->assertResponseContains('Nur Betreff n/t');
    }

    /**
     * The info line carries the category, the author, the time and the view
     * count — the same four the posting itself shows. Category and views come
     * from the form, because a reply inherits its parent's category and an edit
     * keeps the count the posting already has.
     *
     * @return void
     */
    public function testHtmxPreviewShowsCategoryAndViews(): void
    {
        $this->mockSecurity();
        $this->_loginUser(3);
        $categories = \Cake\ORM\TableRegistry::getTableLocator()->get('Categories');
        $readable = $categories->find()->where(['accession' => 0])->first();
        $this->post('/entries/htmx-preview', [
            'subject' => 'Betreff', 'text' => 'Text',
            'categoryId' => $readable->get('id'), 'views' => 42,
        ]);

        $this->assertResponseOk();
        $this->assertResponseContains((string)$readable->get('category'));
        $this->assertResponseContains('42');
        $this->assertResponseContains('c-category');
    }

    /**
     * The author's name links to their profile, as it does on a real posting —
     * drawn by the same helper, so the markup and the target cannot drift
     * apart.
     *
     * @return void
     */
    public function testHtmxPreviewLinksTheAuthorToTheirProfile(): void
    {
        $this->mockSecurity();
        $this->_loginUser(3);
        $this->post('/entries/htmx-preview', ['subject' => 'Betreff', 'text' => 'Text']);

        $this->assertResponseOk();
        $this->assertResponseContains('/users/htmx-profile/3');
        $this->assertResponseContains('c-username');
    }

    /**
     * The member's place sits between their name and the time, when they have
     * set one — the last piece that separated the preview's info line from the
     * posting's.
     *
     * @return void
     */
    public function testHtmxPreviewShowsTheAuthorsPlace(): void
    {
        $users = \Cake\ORM\TableRegistry::getTableLocator()->get('Users');
        $user = $users->get(3);
        $users->patchEntity($user, ['user_place' => 'Buxtehude']);
        $users->saveOrFail($user);

        $this->mockSecurity();
        $this->_loginUser(3);
        $this->post('/entries/htmx-preview', ['subject' => 'Betreff', 'text' => 'Text']);

        $this->assertResponseOk();
        $this->assertResponseContains('Buxtehude');
    }

    /**
     * A member without a place gets no stray comma — the posting views leave it
     * out entirely, and so must this.
     *
     * @return void
     */
    public function testHtmxPreviewOmitsAnEmptyPlace(): void
    {
        $users = \Cake\ORM\TableRegistry::getTableLocator()->get('Users');
        $user = $users->get(3);
        $users->patchEntity($user, ['user_place' => '']);
        $users->saveOrFail($user);

        $this->mockSecurity();
        $this->_loginUser(3);
        $this->post('/entries/htmx-preview', ['subject' => 'Betreff', 'text' => 'Text']);

        $this->assertResponseOk();
        $body = preg_replace('/\s+/', ' ', (string)$this->_response->getBody());
        $this->assertStringNotContainsString('</span>, , ', $body);
    }

    /**
     * Nothing written yet means an empty fragment, so the island can keep the
     * panel shut instead of opening an empty frame above every reply box.
     *
     * @return void
     */
    public function testHtmxPreviewIsEmptyWhenNothingWasWritten(): void
    {
        $this->mockSecurity();
        $this->_loginUser(3);
        $this->post('/entries/htmx-preview', ['subject' => '', 'text' => '  ']);

        $this->assertResponseOk();
        $this->assertSame('', trim((string)$this->_response->getBody()));
    }

    /**
     * The category shown in the preview comes from the form, so it is a value
     * the member controls. It must be checked against what they may read, or
     * the preview becomes a way to look up the name of a hidden category.
     *
     * @return void
     */
    public function testHtmxPreviewRefusesACategoryTheMemberCannotRead(): void
    {
        $this->mockSecurity();
        $this->_loginUser(3);
        $categories = \Cake\ORM\TableRegistry::getTableLocator()->get('Categories');
        $unreadable = $categories->find()
            ->where(['accession >' => 1])
            ->first();
        $this->post('/entries/htmx-preview', [
            'subject' => 'Betreff', 'text' => 'Text',
            'categoryId' => $unreadable ? $unreadable->get('id') : 9999,
        ]);

        $this->assertResponseOk();
        if ($unreadable !== null) {
            $this->assertResponseNotContains((string)$unreadable->get('category'));
        }
    }

    /**
     * The order the widgets appear in, as rendered.
     *
     * @return list<string>
     */
    protected function renderedWidgetOrder(): array
    {
        preg_match_all('/data-widget="([a-z]+)"/', (string)$this->_response->getBody(), $matches);

        return $matches[1];
    }

    /**
     * Give member 3 a stored rail arrangement.
     *
     * @param list<string> $order the order to store
     * @return void
     */
    protected function storeWidgetOrderForUser3(array $order): void
    {
        $users = TableRegistry::getTableLocator()->get('Users');
        $user = $users->get(3);
        $users->patchEntity($user, [
            'slidetab_order' => \Saito\User\WidgetPreferences::write($order, [], EntriesController::WIDGETS),
        ]);
        $users->saveOrFail($user);
    }

    /**
     * The rail is rendered in the member's order rather than reshuffled by a
     * script afterwards — otherwise it visibly rearranges itself on every load,
     * and on every one of the sidebar's 60-second refreshes.
     *
     * @return void
     */
    public function testHtmxWidgetsRenderInTheMembersOrder(): void
    {
        $this->storeWidgetOrderForUser3(['mine', 'recent', 'online']);
        $this->_loginUser(3);
        $this->get('/entries/htmx-widgets');

        $this->assertResponseOk();
        $this->assertSame(['mine', 'recent', 'online'], $this->renderedWidgetOrder());
    }

    /**
     * A member who never dragged anything gets the catalogue order. Worth
     * pinning: the rendering loop is driven by stored data, and "nothing
     * stored" is the state almost every member is in.
     *
     * @return void
     */
    public function testHtmxWidgetsFallBackToTheCatalogueOrder(): void
    {
        $this->_loginUser(3);
        $this->get('/entries/htmx-widgets');

        $this->assertResponseOk();
        $this->assertSame(EntriesController::WIDGETS, $this->renderedWidgetOrder());
    }

    /**
     * A stored order naming a widget the viewer does not get — a guest has no
     * "your postings" — must not leave a gap or drop the others.
     *
     * @return void
     */
    public function testHtmxWidgetsSkipAnOrderedWidgetTheViewerCannotSee(): void
    {
        $this->get('/entries/htmx-widgets');

        $this->assertResponseOk();
        $this->assertSame(['online', 'recent'], $this->renderedWidgetOrder());
    }

    /**
     * "Mark all read" from the island answers with an empty 204 and a trigger the
     * thread list listens for. Returning a redirect instead — which is what the
     * classic path does — would make htmx replace the list with a whole page.
     *
     * @return void
     */
    public function testUpdateAnswersHtmxWithAnEmptyResponseAndATrigger(): void
    {
        $this->_loginUser(3);
        $this->configRequest(['headers' => ['HX-Request' => 'true']]);
        $this->mockSecurity();
        $this->post('/entries/update');

        $this->assertResponseCode(204);
        $this->assertHeader('HX-Trigger', 'refresh-recent');
        $this->assertResponseEmpty();
    }

    /**
     * Without htmx the same action redirects, so the no-JavaScript path still
     * lands somewhere sensible.
     *
     * @return void
     */
    public function testUpdateRedirectsWithoutHtmx(): void
    {
        $this->_loginUser(3);
        $this->mockSecurity();
        $this->post('/entries/update');

        $this->assertRedirect();
    }

    /**
     * `saito.plugin.uploader.view` grants admins another member's uploads. The
     * permission was declared throughout, but this action hard-coded the current
     * user, so nothing in the island could act on it.
     *
     * @return void
     */
    public function testHtmxUploadsLetsAnAdminSeeAnotherMembersArchive(): void
    {
        $this->_loginUser(1);
        $this->get('/entries/htmx-uploads?id=3');

        $this->assertResponseOk();
    }

    /**
     * The other half of the same permission: an ordinary member asking for
     * somebody else's archive is refused, not quietly shown their own.
     *
     * @return void
     */
    public function testHtmxUploadsRefusesAnotherMembersArchiveToAMember(): void
    {
        $this->expectException(SaitoForbiddenException::class);

        $this->_loginUser(3);
        $this->get('/entries/htmx-uploads?id=1');
    }

    /**
     * Asking for your own id is the default path, not the permission-checked
     * one — a member must not be locked out of their own archive.
     *
     * @return void
     */
    public function testHtmxUploadsAllowsAMembersOwnIdExplicitly(): void
    {
        $this->_loginUser(3);
        $this->get('/entries/htmx-uploads?id=3');

        $this->assertResponseOk();
    }

    /**
     * SECURITY: a member cannot post without limit.
     *
     * The eleventh posting inside the window is refused. Login, registration and
     * the contact form all throttle; this closes the last open write path.
     *
     * @return void
     */
    public function testPostingIsRateLimited(): void
    {
        Cache::clear();
        $table = $this->getTableLocator()->get('Entries');
        $this->_loginUser(3); // role: user

        $written = 0;
        for ($i = 1; $i <= 12; $i++) {
            $before = $table->find()->count();
            $this->post('/entries/htmx-add', [
                'category_id' => 2,
                'subject' => "posting $i",
                'text' => "body of posting $i",
            ]);
            if ($table->find()->count() > $before) {
                $written++;
            }
        }

        $this->assertSame(
            10,
            $written,
            'a member wrote more than the per-window limit of postings'
        );
    }

    /**
     * A moderator is exempt: `saito.core.posting.unthrottled` is theirs, so a
     * burst of clean-up postings is not stopped.
     *
     * @return void
     */
    public function testModeratorIsNotRateLimited(): void
    {
        Cache::clear();
        $table = $this->getTableLocator()->get('Entries');
        $this->_loginUser(2); // role: mod

        $written = 0;
        for ($i = 1; $i <= 12; $i++) {
            $before = $table->find()->count();
            $this->post('/entries/htmx-add', [
                'category_id' => 2,
                'subject' => "mod posting $i",
                'text' => "body $i",
            ]);
            if ($table->find()->count() > $before) {
                $written++;
            }
        }

        $this->assertSame(12, $written, 'a moderator was throttled');
    }

    /**
     * The levels of a category are set one by one. One that only moderators
     * may read can still say "members may answer"; a member must not get to
     * reply into it, nor learn the subject of what is in there.
     *
     * @return void
     */
    public function testNoReplyIntoACategoryTheMemberCannotRead()
    {
        $Categories = TableRegistry::getTableLocator()->get('Categories');
        // readable by moderators, answerable by members
        $Categories->updateAll(['accession' => 2, 'accession_new_posting' => 1], ['id' => 2]);
        // The category list is memoised per process and in the cache.
        \Cake\Cache\Cache::clear('default');
        (new \ReflectionProperty(\App\Model\Table\CategoriesTable::class, '__rememberStatic'))->setValue(null, []);
        try {
            $this->_loginUser(3);
            $this->get('/entries/htmx-reply/1');

            $this->assertTrue($this->viewVariable('forbidden'));
            $this->assertResponseNotContains('First_Subject');

            $this->mockSecurity();
            $before = $this->Table->find()->count();
            $this->post('/entries/htmx-reply/1', ['subject' => 'hinein', 'text' => 'ungesehen']);
            $this->assertSame($before, $this->Table->find()->count());
        } finally {
            \Cake\Cache\Cache::clear('default');
            (new \ReflectionProperty(\App\Model\Table\CategoriesTable::class, '__rememberStatic'))->setValue(null, []);
        }
    }
}
