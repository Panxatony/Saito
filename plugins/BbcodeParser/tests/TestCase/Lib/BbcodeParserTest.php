<?php

declare(strict_types=1);

/**
 * Saito - The Threaded Web Forum
 *
 * @copyright Copyright (c) the Saito Project Developers
 * @link https://github.com/Schlaefer/Saito
 * @license http://opensource.org/licenses/MIT
 */

namespace BbcodeParser\Test\Lib;

use App\View\Helper\ParserHelper;
use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\View\View;
use MailObfuscator\View\Helper\MailObfuscatorHelper;
use Plugin\BbcodeParser\Lib;
use Plugin\BbcodeParser\src\Lib\Parser;
use Saito\Markup\MarkupSettings;
use Saito\Test\SaitoTestCase;
use Saito\User\Userlist;
use Saito\User\Userlist\UserlistModel;

class BbcodeParserTest extends SaitoTestCase
{

    /**
     * @var Parser
     */
    protected $_Parser = null;

    /** @var MarkupSettings */
    protected $MarkupSettings;

    /** @var \App\View\Helper\ParserHelper */
    protected $_Helper;

    protected $server_name;

    protected $server_port;

    protected $autolink;

    /**
     * A closing tag that closes nothing must not cost a walk up every open
     * element. It did: deeply nested openers followed by unmatched closers
     * took depth x closers steps, about ten seconds for one posting of the
     * maximum size, on every page that showed it. The bound is generous on
     * purpose; the fixed parser needs a tenth of a second.
     */
    public function testUnmatchedClosingTagsInADeepNestDoNotCostQuadraticTime()
    {
        $n = intdiv(65535, 7);
        $input = str_repeat('[b]', $n) . str_repeat('[/i]', $n);

        $start = microtime(true);
        $result = $this->_Parser->parse($input);
        $seconds = microtime(true) - $start;

        $this->assertLessThan(3.0, $seconds);
        $this->assertSame($n, substr_count($result, '<strong>'));
        $this->assertSame($n, substr_count($result, '[/i]'));
    }

    /**
     * The same walk, reached by a closing tag whose opener exists far up but
     * which carries two options and is therefore text.
     */
    public function testAClosingTagWithOptionsDoesNotSearchForItsOpener()
    {
        $n = intdiv(65535, 15);
        $input = '[i]' . str_repeat('[b]', $n) . str_repeat('[/i a=1 c=2]', $n);

        $start = microtime(true);
        $result = $this->_Parser->parse($input);
        $seconds = microtime(true) - $start;

        $this->assertLessThan(3.0, $seconds);
        $this->assertSame($n, substr_count($result, '[/i a=1 c=2]'));
    }

    /**
     * The tree's root is called "Document" inside the library, and a closing
     * tag of that name used to close it: the parser was left without a
     * current element and gave up, so the whole posting came out as plain
     * text. It is an unknown tag like any other.
     */
    public function testAClosingTagNamedAfterTheDocumentRootIsText()
    {
        $result = $this->_Parser->parse('a [/document] [b]c[/b] [/Document]');

        $this->assertSame('a [/document] <strong>c</strong> [/Document]', $result);
    }

    public function testBold()
    {
        $input = '[b]bold[/b]';
        $expected = ['strong' => [], 'bold', '/strong'];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);
    }

    public function testEmphasis()
    {
        $input = '[i]italic[/i]';
        $expected = ['em' => [], 'italic', '/em'];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);
    }

    public function testQuoteblock()
    {
        $input = '[quote]foo bar[/quote]';
        $expected = ['blockquote' => [], 'foo bar', '/blockquote'];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);
    }

    public function testStrike()
    {
        $expected = ['del' => [], 'text', '/del'];

        // [strike]
        $input = '[strike]text[/strike]';
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);

        // [s]
        $input = '[s]text[/s]';
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);
    }

    /**
     * A code block shows the characters that were typed.
     *
     * The posting text is HTML-escaped before parsing (BbcodePreparePreprocessor)
     * and the syntax highlighter escapes again, so `<button>` used to reach the
     * reader as the literal string `&lt;button&gt;` and `a & b` as `a &amp; b`.
     * Escaped once means the entity renders as the character.
     *
     * @return void
     */
    public function testCodeBlockShowsTheCharactersTyped()
    {
        $result = $this->_Parser->parse('[code]<button hx-post="/x">[/code]');

        $this->assertStringContainsString('&lt;button hx-post=&quot;/x&quot;&gt;', $result);
        $this->assertStringNotContainsString('&amp;lt;', $result, 'escaped twice');

        $result = $this->_Parser->parse('[code]a & b[/code]');
        $this->assertStringContainsString('a &amp; b', $result);
        $this->assertStringNotContainsString('&amp;amp;', $result, 'escaped twice');
    }

    /**
     * SECURITY: no tag turns a hostile input into live markup.
     *
     * `testCodeBlockNeverProducesLiveMarkup()` guards `[code]` specifically,
     * where the 7.2.5 hole was. This is the broader sweep — the vectors an audit
     * throws at every tag: raw markup, `javascript:` and `data:` schemes,
     * attribute breakout through a stray quote, hostile content inside a
     * container, and an autolinked scheme in running text.
     *
     * The check is made against the parsed DOM, not the string: a search for
     * `onerror=` finds it in the *escaped* text too and reports a hole that is
     * not there. A rule fails only if a real element, event attribute, or
     * `javascript:` target survives.
     *
     * @return void
     */
    public function testNoTagProducesLiveMarkup()
    {
        $attempts = [
            'raw script' => '<script>alert(1)</script>',
            'img onerror' => '<img src=x onerror=alert(1)>',
            'svg onload' => '<svg onload=alert(1)>',
            'url javascript' => '[url]javascript:alert(1)[/url]',
            'url= javascript' => '[url=javascript:alert(1)]click[/url]',
            'url data-html' => '[url=data:text/html,<script>alert(1)</script>]x[/url]',
            'url attr breakout' => '[url=http://a" onmouseover="alert(1)]x[/url]',
            'img javascript' => '[img]javascript:alert(1)[/img]',
            'img attr breakout' => '[img]http://a" onerror="alert(1)[/img]',
            'email markup' => '[email]<script>alert(1)</script>@x.de[/email]',
            'email breakout' => '[email]a" onmouseover="alert(1)@x.de[/email]',
            'quote markup' => '[quote]<img src=x onerror=alert(1)>[/quote]',
            'color breakout' => '[color=red" onmouseover="alert(1)]x[/color]',
            'autolink javascript' => 'see javascript:alert(1) here',
            // parse_url() returns false for these, which the scheme check used
            // to read as "relative". The browser decodes %0a to a newline, so
            // `///` is a comment and alert(1) runs.
            'url unparseable' => '[url]javascript:///%0aalert(1)[/url]',
            'url= unparseable' => '[url=javascript://:/%0aalert(1)]x[/url]',
            'url bad port' => '[url]javascript://x.com:99999/%0aalert(1)[/url]',
            'link unparseable' => '[link]javascript:///%0aalert(1)[/link]',
            'img unparseable' => '[img]javascript:///%0aalert(1)[/img]',
            'autolink unparseable' => 'see javascript:///%0aalert(1) here',
            'flash allowed host' => '[flash_video]javascript://www.youtube.com/%0aalert(1)|100|100[/flash_video]',
            'flash width breakout' => '[flash_video]//www.youtube.com/v/x|100;background:red|100[/flash_video]',
        ];

        $problems = [];
        foreach ($attempts as $name => $input) {
            $html = (string)$this->_Parser->parse($input, ['video_domains_allowed' => 'youtube']);
            if (str_contains($html, 'background:red')) {
                $problems[] = "$name let CSS into an attribute";
            }

            $doc = new \DOMDocument();
            @$doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR);

            foreach (['script', 'svg'] as $tag) {
                if ($doc->getElementsByTagName($tag)->length > 0) {
                    $problems[] = "$name produced a live <$tag>";
                }
            }
            foreach ((new \DOMXPath($doc))->query('//*/@*') as $attr) {
                if (stripos($attr->nodeName, 'on') === 0) {
                    $problems[] = "$name produced event attribute {$attr->nodeName}";
                }
                if (stripos((string)$attr->nodeValue, 'javascript:') === 0) {
                    $problems[] = "$name produced a javascript: {$attr->nodeName}";
                }
            }
        }

        $this->assertSame([], $problems, "\n" . implode("\n", $problems) . "\n");
    }

    /**
     * A newline followed by the quote symbol inside an [img] address used to
     * get a citation span inserted into the src attribute (#173).
     *
     * @return void
     */
    public function testQuoteMarkupStaysOutOfAttributes()
    {
        $html = (string)$this->_Parser->parse("[img]http://example.com/a\n» b.png[/img]\n» quoted");
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR);
        foreach ((new \DOMXPath($doc))->query('//@href|//@src') as $attr) {
            $this->assertStringNotContainsString('<span', (string)$attr->nodeValue, $attr->nodeName);
            $this->assertStringNotContainsString('richtext-citation', (string)$attr->nodeValue, $attr->nodeName);
        }
        $this->assertStringContainsString('<span class="richtext-citation">» quoted</span>', $html);
    }

    /**
     * A tag whose later option starts with `javascript:` sends jbbcode's
     * option reader into a state that loses the value; the array_combine()
     * after it threw a ValueError, and the page holding the posting answered
     * 500 on every render. It must come back as escaped text instead.
     *
     * @return void
     */
    public function testOptionThatBreaksJbbcodeDoesNotThrow()
    {
        foreach (['[b a=1 b=javascript:x]bold[/b]', '[foo a=1 b=javascript:]x', "line\n[b a=1 b=javascript:x]<i>"] as $input) {
            $html = (string)$this->_Parser->parse($input);
            $this->assertStringContainsString('javascript:', $html, 'the text is shown, not dropped');
            $this->assertStringNotContainsString('<i>', $html, 'and it is escaped');
        }
    }

    /**
     * SECURITY: undoing the first escape must not let markup through.
     *
     * This is the spot the stored XSS of 7.2.5 lived in, so the check is made
     * against the parsed DOM rather than against the string — a search for
     * `onerror=` in the output finds it in the *escaped* text too and reports a
     * hole that is not there.
     *
     * @return void
     */
    public function testCodeBlockNeverProducesLiveMarkup()
    {
        $attempts = [
            '[code]<script>alert(1)</script>[/code]',
            '[code]<img src=x onerror=alert(1)>[/code]',
            // The highlighter maps these dingbats back to raw metacharacters
            // after escaping, which is how the 7.2.5 hole worked; they are
            // stripped before highlighting.
            "[code]\u{2776}img src=x onerror=alert(1)\u{2777}[/code]",
            "[code]\u{2776}script\u{2777}alert(1)\u{2776}/script\u{2777}[/code]",
        ];

        foreach ($attempts as $attempt) {
            $html = $this->_Parser->parse($attempt);

            $doc = new \DOMDocument();
            $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR);

            foreach (['script', 'img'] as $tag) {
                $this->assertSame(
                    0,
                    $doc->getElementsByTagName($tag)->length,
                    sprintf('"%s" produced a live <%s>', $attempt, $tag)
                );
            }
        }
    }

    /**
     * Highlighting still works, and its own markup survives the change.
     *
     * @return void
     */
    public function testCodeBlockStillHighlights()
    {
        $result = $this->_Parser->parse('[code=php]<?php echo "x"; ?>[/code]');

        $this->assertStringContainsString('<span style="color:', $result);
        $this->assertStringContainsString('&lt;?php', $result);
    }

    public function testSpoiler()
    {
        $input = 'pre [spoiler] te "\' xt[/spoiler]';
        $expected = [
            'pre',
            [
                'div' => [
                    'class' => 'richtext-spoiler',
                ],
            ],
            [
                'a' => [
                    'href' => '#',
                    'class' => 'richtext-spoiler-link js-spoiler',
                    // Escaped twice on purpose: once so the revealed text cannot
                    // introduce markup, once for the attribute it travels in.
                    'data-spoiler' => ' te &amp;quot;&amp;#039; xt',
                ],
            ],
            'preg:/.*▇ Spoiler ▇.*?(?=<)/',
            '/a',
            '/div',
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);
    }

    /**
     * The spoiler's safety rests on the content being escaped *twice* — once by
     * the parser, once by `htmlentities` in the definition — so that `<` reaches
     * the browser as `&amp;lt;`. The island reveals it with `innerHTML`, which
     * undoes only the one layer `getAttribute` left, landing on inert entity
     * text rather than a live element. If this contract ever weakens to a single
     * encode, that `innerHTML` becomes stored XSS — so pin it here.
     *
     * @return void
     */
    public function testSpoilerContentIsDoubleEscaped()
    {
        $result = $this->_Parser->parse('[spoiler]<img src=x onerror=alert(1)>[/spoiler]');

        // `<` and `>` leave the server double-encoded; the raw angle brackets of
        // an `<img>` element never appear inside the attribute.
        $this->assertStringContainsString('data-spoiler="&amp;lt;img', $result);
        $this->assertStringContainsString('onerror=alert(1)&amp;gt;"', $result);
        $this->assertStringNotContainsString('<img src=x', $result);
    }

    public function testList()
    {
        $input = "[list]\n[*]fooo\n[*]bar\n[/list]";
        $expected = [
            ['ul' => []],
            ['li' => []],
            'fooo',
            ['br' => []],
            '/li',
            ['li' => []],
            'bar',
            ['br' => []],
            '/li',
            '/ul',
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);
    }

    public function testMaskLinkWithoutProtocol()
    {
        $input = '[url=thetempe.st/station]purge[/url]';
        $expected = [
            'a' => [
                'href' => 'http://thetempe.st/station',
                'class' => 'richtext-link',
                'rel' => 'external',
                'target' => '_blank',
            ],
            'purge',
            '/a',
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);
    }

    public function testParserEngineCaching()
    {
        $input = '[img=]foo.png[/img]';
        $result = $this->_Parser->parse($input, ['multimedia' => true]);
        $this->assertStringContainsString('<img src', $result);
        $result = $this->_Parser->parse($input, ['multimedia' => false]);
        $this->assertStringNotContainsString('<img src', $result);
    }

    public function testLink()
    {
        $input = '[url=http://cgi.ebay.de/ws/eBayISAPI.dll?ViewItem&item=250678480561&ssPageName=ADME:X:RTQ:DE:1123]test[/url]';
        $result = $this->_Parser->parse($input);
        $expected = [
            'a' => [
                'href' => 'http://cgi.ebay.de/ws/eBayISAPI.dll?ViewItem&amp;item=250678480561&amp;ssPageName=ADME:X:RTQ:DE:1123',
                'class' => 'richtext-link',
                'rel' => 'external',
                'target' => '_blank',
            ],
            'test',
            '/a',
            'span' => [
                'class' => 'richtext-linkInfo',
            ],
            '[ebay.de]',
            '/span',
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);

        /*
         * external server
         */
        $input = '[url]http://heise.de/foobar[/url]';
        $expected = [
            'a' => [
                'href' => 'http://heise.de/foobar',
                'class' => 'richtext-link truncate',
                'rel' => 'external',
                'target' => '_blank',
            ],
            'http://heise.de/foobar',
            '/a',
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);

        $input = '[link]http://heise.de/foobar[/link]';
        $expected = [
            'a' => [
                'href' => 'http://heise.de/foobar',
                'class' => 'richtext-link truncate',
                'rel' => 'external',
                'target' => '_blank',
            ],
            'http://heise.de/foobar',
            '/a',
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);

        // masked link
        $input = '[url=http://heise.de/foobar]foobar[/url]';
        $expected = [
            'a' => [
                'href' => 'http://heise.de/foobar',
                'class' => 'richtext-link',
                'rel' => 'external',
                'target' => '_blank',
            ],
            'foobar',
            '/a',
            'span' => ['class' => 'richtext-linkInfo'],
            '[heise.de]',
            '/span',
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);

        // masked link with no label
        $input = '[url=http://heise.de/foobar  label=none ]foobar[/url]';
        $expected = [
            'a' => [
                'href' => 'http://heise.de/foobar',
                'class' => 'richtext-link',
                'rel' => 'external',
                'target' => '_blank',
            ],
            'foobar',
            '/a',
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);

        /*
         * local server
         */
        $input = '[url=http://macnemo.de/foobar]foobar[/url]';
        $expected = [
            'a' => [
                'href' => 'http://macnemo.de/foobar',
                'class' => 'richtext-link',
            ],
            'foobar',
            '/a',
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);

        $input = '[url]/foobar[/url]';
        $expected = [
            'a' => [
                'href' => '/foobar',
                'class' => 'richtext-link truncate',
            ],
            'preg:/\/foobar/',
            '/a',
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);

        // test lokaler server with absolute url
        $input = '[url=/foobar]foobar[/url]';
        $expected = [
            'a' => [
                'href' => '/foobar',
                'class' => 'richtext-link',
            ],
            'foobar',
            '/a',
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);

        // test 'http://' only
        $input = '[url=http://]foobar[/url]';
        $expected = [
            'a' => [
                'href' => 'http://',
                'class' => 'richtext-link',
            ],
            'foobar',
            '/a',
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);

        // test for co.uk
        $input = '[url=http://heise.co.uk/foobar]foobar[/url]';
        $expected = [
            'a' => [
                'href' => 'http://heise.co.uk/foobar',
                'class' => 'richtext-link',
                'rel' => 'external',
                'target' => '_blank',
            ],
            'foobar',
            '/a',
            'span' => ['class' => 'richtext-linkInfo'],
            '[heise.co.uk]',
            '/span',
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);
    }

    public function testHashLinkSuccess()
    {
        // inline content ([i])
        $input = "[i]#2234[/i]";
        $expected = [
            'em' => [],
            'a' => [
                'class' => 'richtext-link',
                'href' => '/hash/2234',
            ],
            '#2234',
            '/a',
            '/em',
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);

        // lists
        $input = "[list][*]#2234[/list]";
        $expected = [
            'ul' => true,
            'li' => true,
            'a' => [
                'class' => 'richtext-link',
                'href' => '/hash/2234',
            ],
            '#2234',
            '/a',
            '/li',
            '/ul',
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);

        /// in paranthesis
        $input = "foo (#2234) bar";
        $expected = [
            'foo (',
            'a' => [
                'class' => 'richtext-link',
                'href' => '/hash/2234',
            ],
            '#2234',
            '/a',
            ') bar',
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);
    }

    public function testHashLinkFailure()
    {
        // don't hash code
        $input = '[code]#2234[/code]';
        $result = $this->_Parser->parse($input);
        $this->assertStringNotContainsString('>#2234</a>', $result);

        // not a valid hash
        $input = '#2234t';
        $result = $this->_Parser->parse($input);
        $this->assertEquals('#2234t', $result);
    }

    public function testAtLinkKnownUsers()
    {
        $input = '@Alice @Bob @Bobby Junior @Bobby Tables @Dr. No';
        $expected =
            "<a href='/at/Alice' class=\"richtext-link\">@Alice</a>" .
            " @Bob " .
            "<a href='/at/Bobby+Junior' class=\"richtext-link\">@Bobby Junior</a>" .
            " @Bobby Tables " .
            "<a href='/at/Dr.+No' class=\"richtext-link\">@Dr. No</a>";

        $result = $this->_Parser->parse($input);
        $this->assertEquals(
            $expected,
            $result,
            '@User string is not replaced with link to user profile.'
        );

        $input = '[code]@Alice[/code]';
        $result = $this->_Parser->parse($input);
        $this->assertStringNotContainsString('>@Alice</a>', $result);
    }

    public function testAtLinkKnownUsersLinebreak()
    {
        $input = "@Alice\nfoo";
        $result = $this->_Parser->parse($input);
        $expected = [
            'a' => [
                'class' => 'richtext-link',
                'href' => '/at/Alice',
            ],
            '@Alice',
            '/a',
            'br' => true,
        ];
        $this->assertHtml($expected, $result);
    }

    public function testLinkEmptyUrl()
    {
        $input = '[url=][/url]';
        $expected = "<a href='' class=\"richtext-link\"></a>";
        $result = $this->_Parser->parse($input);
        $this->assertEquals($expected, $result);
    }

    public function testEditMarker()
    {
        $input = 'pre [e] post';
        $expected = [
            'pre ',
            'span' => [
                'class' => 'richtext-editMark',
            ],
            '/span',
            ' post',
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);
    }

    /*
     * without obfuscator
     *
    public function testEmail() {
        /*
            // mailto:
            $input = '[email]mailto:mail@tosomeone.com[/email]';
            $expected = "<a href='mailto:mail@tosomeone.com'>mailto:mail@tosomeone.com</a>";
            $result = $this->Bbcode->parse($input);
            $this->assertEquals($expected, $result);

            // mailto: mask
            $input = '[email=mailto:mail@tosomeone.com]Mail[/email]';
            $expected = "<a href='mailto:mail@tosomeone.com'>Mail</a>";
            $result = $this->Bbcode->parse($input);
            $this->assertEquals($expected, $result);

            // no mailto:
            $input = '[email]mail@tosomeone.com[/email]';
            $expected = "<a href='mailto:mail@tosomeone.com'>mail@tosomeone.com</a>";
            $result = $this->Bbcode->parse($input);
            $this->assertEquals($expected, $result);

            // no mailto: mask
            $input = '[email=mail@tosomeone.com]Mail[/email]';
            $expected = "<a href='mailto:mail@tosomeone.com'>Mail</a>";
            $result = $this->Bbcode->parse($input);
            $this->assertEquals($expected, $result);
    }
            */

    public function testEmailMailto()
    {
        $MO = $this->getMockBuilder(MailObfuscatorHelper::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['link'])
            ->getMock();
        $MO->expects($this->once(4))
            ->method('link')
            ->with('mail@tosomeone.com', null);
        $this->_Helper->MailObfuscator = $MO;

        $input = '[email]mailto:mail@tosomeone.com[/email]';
        $this->_Parser->parse($input);
    }

    public function testEmailMailtoMask()
    {
        $MO = $this->getMockBuilder(MailObfuscatorHelper::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['link'])
            ->getMock();
        $MO->expects($this->once(4))
            ->method('link')
            ->with('mail@tosomeone.com', 'Mail');
        $this->_Helper->MailObfuscator = $MO;

        $input = '[email=mailto:mail@tosomeone.com]Mail[/email]';
        $this->_Parser->parse($input);
    }

    public function testEmailNoMailto()
    {
        $MO = $this->getMockBuilder(MailObfuscatorHelper::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['link'])
            ->getMock();
        $MO->expects($this->once(4))
            ->method('link')
            ->with('mail@tosomeone.com', null);
        $this->_Helper->MailObfuscator = $MO;

        $input = '[email]mail@tosomeone.com[/email]';
        $this->_Parser->parse($input);
    }

    public function testEmailNoMailtoMask()
    {
        $MO = $this->getMockBuilder(MailObfuscatorHelper::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['link'])
            ->getMock();
        $MO->expects($this->once(4))
            ->method('link')
            ->with('mail@tosomeone.com', 'Mail');
        $this->_Helper->MailObfuscator = $MO;

        $input = '[email=mail@tosomeone.com]Mail[/email]';
        $this->_Parser->parse($input);
    }

    public function testFlash()
    {
        $bbcode = '[flash_video]//www.youtube.com/v/MrBRPYlrGF8?version=3&amp;hl=en_US|560|315[/flash_video]';
        $expected = <<<EOF
			<object classid="clsid:d27cdb6e-ae6d-11cf-96b8-444553540000" width="560" height="315">
									<param name="movie" value="//www.youtube.com/v/MrBRPYlrGF8?version=3&amp;amp;hl=en_US"></param>
									<embed src="//www.youtube.com/v/MrBRPYlrGF8?version=3&amp;amp;hl=en_US" width="560" height="315" type="application/x-shockwave-flash" wmode="opaque" style="width:560px; height:315px;" id="VideoPlayback" flashvars=""> </embed> </object>
EOF;
        $actual = $this->_Parser->parse(
            $bbcode,
            ['video_domains_allowed' => 'youtube']
        );
        $this->assertEquals(trim($expected), trim($actual));
    }

    public function testFloat()
    {
        $expected = [
            ['div' => ['class' => 'clearfix']],
            '/div',
            ['div' => ['class' => 'richtext-float']],
            'text',
            '/div',
            'more',
        ];

        $input = '[float]text[/float]more';
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);
    }

    public function testLinkAuto()
    {
        $input = 'http://heise.de/foobar';
        $expected = [
            'a' => [
                'class' => 'richtext-link truncate',
                'href' => 'http://heise.de/foobar',
                'rel' => 'external',
                'target' => '_blank',
            ],
            'http://heise.de/foobar',
            '/a',
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);

        // autolink surrounded by text
        $input = 'some http://heise.de/foobar text';
        $expected = "some <a href='http://heise.de/foobar' rel='external' target='_blank'>http://heise.de/foobar</a> text";
        $expected = [
            'some ',
            'a' => [
                'class' => 'richtext-link truncate',
                'href' => 'http://heise.de/foobar',
                'rel' => 'external',
                'target' => '_blank',
            ],
            'http://heise.de/foobar',
            '/a',
            ' text',
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);

        // no autolink in [code]
        $input = '[code]http://heise.de/foobar[/code]';
        $needle = 'heise.de/foobar</a>';
        $result = $this->_Parser->parse($input);
        $this->assertStringNotContainsString($needle, $result);

        // no autolink in [url]
        $input = '[url=http://a.com/]http://b.de/[/url]';
        $result = $this->_Parser->parse($input);
        $this->assertMatchesRegularExpression(
            '#href=["\']http://a.com/["\'][^>]*?>http://b.de/#',
            $result
        );

        // email autolink
        $input = 'text mail@tosomeone.com test';
        // $expected = "text <a href='mailto:mail@tosomeone.com'>mail@tosomeone.com</a> test";
        $result = $this->_Parser->parse($input);
        // $this->assertEquals($expected, $result);
        // @bogus weak test
        $this->assertMatchesRegularExpression('/^text .*href=".* test$/sm', $result);

        //# in list
        $input = <<<EOF
[list]
[*] http://heise.de
[/list]
EOF;
        $result = $this->_Parser->parse($input);
        $expected = "<a href='http://heise.de";
        $this->assertTextContains($expected, $result);
    }

    public function testLinkAutoWithoutHttpPrefix()
    {
        $input = 'some www.example.com/foobar text';
        $expected = [
            'some ',
            'a' => [
                'href' => 'http://www.example.com/foobar',
                'class' => 'richtext-link truncate',
                'rel' => 'external',
                'target' => '_blank',
            ],
            'http://www.example.com/foobar',
            '/a',
            ' text',
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);
    }

    public function testLinkAutoUrlWithinParentheses()
    {
        $input = 'some (www.example.com/foobar) text';
        $expected = [
            'some (',
            'a' => [
                'class' => 'richtext-link truncate',
                'href' => 'http://www.example.com/foobar',
                'rel' => 'external',
                'target' => '_blank',
            ],
            'http://www.example.com/foobar',
            '/a',
            ') text',
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);

        $input = 'some (www.example.com/foo_(bar)) text';
        $expected = [
            'some (',
            'a' => [
                'class' => 'richtext-link truncate',
                'href' => 'http://www.example.com/foo_(bar)',
                'rel' => 'external',
                'target' => '_blank',
            ],
            'http://www.example.com/foo_(bar)',
            '/a',
            ') text',
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);

        $input = 'some www.example.com/foo_(bar) text';
        $expected = [
            'some ',
            'a' => [
                'class' => 'richtext-link truncate',
                'href' => 'http://www.example.com/foo_(bar)',
                'rel' => 'external',
                'target' => '_blank',
            ],
            'http://www.example.com/foo_(bar)',
            '/a',
            ' text',
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);
    }

    public function testLinkAutoSurroundingChars()
    {
        $input = 'text http://example.com/?foo,,, text';
        $result = $this->_Parser->parse($input);
        $expected = [
            'text ',
            'a' => [
                'class' => 'richtext-link truncate',
                'href' => 'http://example.com/?foo,,',
                'rel' => 'external',
                'target' => '_blank',
            ],
            'http://example.com/?foo,,',
            '/a',
            ', text',
        ];
        $this->assertHtml($expected, $result);

        // Question mark
        $input = 'question http://example.com/? Text';
        $result = $this->_Parser->parse($input);
        $expected = [
            'question ',
            'a' => [
                'class' => 'richtext-link truncate',
                'href' => 'http://example.com/',
                'rel' => 'external',
                'target' => '_blank',
            ],
            'http://example.com/',
            '/a',
            '? Text',
        ];
        $this->assertHtml($expected, $result);

        // No Question mark but url
        $input = 'no question http://example.com/?foo=bar text';
        $result = $this->_Parser->parse($input);
        $expected = [
            'no question ',
            'a' => [
                'class' => 'richtext-link truncate',
                'href' => 'http://example.com/?foo=bar',
                'rel' => 'external',
                'target' => '_blank',
            ],
            'http://example.com/?foo=bar',
            '/a',
            ' text',
        ];
        $this->assertHtml($expected, $result);
    }

    public function testLinkAutoIgnoreLocalFiles()
    {
        $input = 'a file:///foo.bar b file://foo c file:// d file:///';
        $result = $this->_Parser->parse($input);
        $this->assertEquals($input, $result);
    }

    public function testReturnText()
    {
        $in = 'test [b]test[b] test';
        $expected = 'test test test';
        $actual = $this->_Parser->parse($in, ['return' => 'text']);
        $this->assertEquals($expected, $actual);
    }

    public function testIframe()
    {
        //* test allowed domain
        $input = '[iframe height=349 width=560 ' .
            'src=http://www.youtube.com/embed/HdoW3t_WorU ' .
            'frameborder=0][/iframe]';
        $expected = [
            [
                'div' => [
                    'class' => 'embed-responsive embed-responsive-16by9',
                ],
                'iframe' => [
                    'class' => 'embed-responsive-item',
                    'src' => 'http://www.youtube.com/embed/HdoW3t_WorU?&amp;wmode=Opaque',
                    'height' => '349',
                    'width' => '560',
                    'frameborder' => '0',
                ],
            ],
            '/iframe',
        ];
        $result = $this->_Parser->parse(
            $input,
            ['video_domains_allowed' => 'youtube | vimeo']
        );
        $this->assertHtml($expected, $result);

        //* test forbidden domains
        $input = '[iframe height=349 width=560 ' .
            'src=http://www.youtubescam.com/embed/HdoW3t_WorU ' .
            'frameborder=0][/iframe]';
        $pattern = '/src/i';
        $result = $this->_Parser->parse(
            $input,
            ['video_domains_allowed' => 'youtube | vimeo']
        );
        $this->assertDoesNotMatchRegularExpression($pattern, $result);
    }

    public function testIframeAllDomainsAllowed()
    {
        $input = '[iframe height=349 width=560 ' .
            'src=http://www.youtubescam.com/embed/HdoW3t_WorU ' .
            '][/iframe]';
        $expected = 'src="http://www.youtubescam.com/embed/HdoW3t_WorU';
        $this->MarkupSettings->setSingle('video_domains_allowed', '*');
        $result = $this->_Parser->parse($input);
        $this->assertStringContainsString($expected, $result);
    }

    public function testIframeNoDomainAllowed()
    {
        $input = '[iframe height=349 width=560 ' .
            'src=http://www.youtubescam.com/embed/HdoW3t_WorU ' .
            '][/iframe]';
        $expected = '/src/i';
        $result = $this->_Parser->parse(
            $input,
            ['video_domains_allowed' => '']
        );
        $this->assertDoesNotMatchRegularExpression($expected, $result);
    }

    public function testExternalImageAbsoluteAutoLinked()
    {
        // test for standard URIs
        $input = '[img]http://foo.bar/img/macnemo.png[/img]';
        $expected = [
            'a' => [
                'href' => 'http://foo.bar/img/macnemo.png',
                // 'rel' => 'external',
                'target' => '_blank',
            ],
            'img' => [
                'src' => 'http://foo.bar/img/macnemo.png',
                'alt' => '',
            ],
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);
    }

    public function testExternalImageRelativeAutoLinked()
    {
        // test for standard URIs
        $input = '[img]/somewhere/macnemo.png[/img]';
        $expected = [
            'a' => [
                'href' => '/somewhere/macnemo.png',
                'target' => '_blank',
            ],
            'img' => [
                'src' => '/somewhere/macnemo.png',
                'alt' => '',
            ],
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);
    }

    /**
     * SECURITY: a top-level [img] wraps the image in a link. A javascript:
     * URL must not survive into the href (click-to-XSS).
     *
     * @return void
     */
    public function testImageWithJavascriptSchemeIsRejected()
    {
        $result = $this->_Parser->parse('[img]javascript:alert(document.cookie)[/img]');
        // Blocked -> no anchor and no "…script:" href survives. ("script:"
        // also matches the tab/newline-obfuscated variants below.)
        $this->assertStringNotContainsStringIgnoringCase('script:', $result);
        $this->assertStringNotContainsString('<a ', $result);
    }

    /**
     * SECURITY: the javascript:/data: blocklist must not be bypassable by
     * hiding a tab or newline inside the scheme ("jav<TAB>ascript:"), which
     * browsers strip before executing the URL.
     *
     * @return void
     */
    public function testUrlWithObfuscatedJavascriptSchemeIsRejected()
    {
        foreach (["jav\tascript:alert(1)", "java\nscript:alert(1)", "java\rscript:alert(1)"] as $payload) {
            $result = $this->_Parser->parse('[url]' . $payload . '[/url]');
            $msg = sprintf('payload %s leaked into output', json_encode($payload));
            // "script:" survives the embedded tab/newline; a blocked URL
            // emits no anchor at all.
            $this->assertStringNotContainsStringIgnoringCase('script:', $result, $msg);
            $this->assertStringNotContainsString('<a ', $result, $msg);
        }
    }

    /**
     * SECURITY: the plain javascript: scheme stays blocked in [url].
     *
     * @return void
     */
    public function testUrlWithJavascriptSchemeIsRejected()
    {
        $result = $this->_Parser->parse('[url]javascript:alert(1)[/url]');
        $this->assertStringNotContainsStringIgnoringCase('javascript:', $result);
        $this->assertStringNotContainsString('<a ', $result);
    }

    /**
     * SECURITY: a control character inside the scheme must not defeat the
     * blocklist. parse_url() reports an *empty* scheme for "j\0avascript:",
     * which the check used to read as "relative URL, therefore safe".
     *
     * @return void
     */
    public function testUrlWithControlCharacterInSchemeIsRejected()
    {
        $result = $this->_Parser->parse("[url]j\x00avascript:alert(1)[/url]");
        $this->assertStringNotContainsStringIgnoringCase('script:', $result);
        $this->assertStringNotContainsString('<a ', $result);
    }

    /**
     * SECURITY: media tags put the address straight into a src attribute and
     * had no scheme check at all — [img] and [url] were hardened, these were
     * missed.
     *
     * @return void
     */
    public function testMediaTagsRejectUnsafeSchemes()
    {
        // A rejected tag is left as the literal BBCode, so the text still reads
        // "javascript:" — harmless, it is escaped plain text. What must not
        // exist is the element carrying it as a src.
        foreach (['video', 'audio'] as $tag) {
            $result = $this->_Parser->parse("[$tag]javascript:alert(1)[/$tag]");
            $this->assertStringNotContainsString(
                "<$tag",
                $result,
                "[$tag] rendered an element for a javascript: URL"
            );
        }
    }

    /**
     * …while an ordinary address still plays.
     *
     * @return void
     */
    public function testMediaTagsKeepOrdinaryUrls()
    {
        $result = $this->_Parser->parse('[video]https://example.com/clip.mp4[/video]');
        $this->assertStringContainsString('https://example.com/clip.mp4', $result);
        $this->assertStringContainsString('<video', $result);
    }

    /**
     * The email autolink regex was linearized to remove a nested quantifier
     * (ReDoS). A bare multi-label email must still autolink.
     *
     * @return void
     */
    public function testAutolinkEmailWithHardenedPattern()
    {
        $MO = $this->getMockBuilder(MailObfuscatorHelper::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['link'])
            ->getMock();
        $MO->expects($this->once())
            ->method('link')
            ->with('user@sub.domain.co.uk', null);
        $this->_Helper->MailObfuscator = $MO;

        $this->_Parser->parse('mail me at user@sub.domain.co.uk please');
    }

    /**
     * ReDoS guard: inputs crafted against the old nested-quantifier autolink
     * patterns must parse quickly. (PCRE's backtrack_limit is the ultimate
     * backstop, but the linearized patterns avoid burning CPU up to it.)
     *
     * @return void
     */
    public function testAutolinkIsNotReDoSVulnerable()
    {
        $payloads = [
            'x@' . str_repeat('a.', 60),
            'http://' . str_repeat('a', 8000) . ' end',
        ];
        foreach ($payloads as $payload) {
            $start = microtime(true);
            $this->_Parser->parse($payload);
            $this->assertLessThan(
                2.0,
                microtime(true) - $start,
                'autolink took too long -> possible ReDoS',
            );
        }
    }

    /**
     * test scaling with 1 parameter
     */
    public function testExternalImageAbsoluteAutoLinkedScaledByOne()
    {
        // test for standard URIs
        $input = '[img=50]http://foo.bar/img/macnemo.png[/img]';
        $expected = [
            'a' => [
                'href' => 'http://foo.bar/img/macnemo.png',
                'target' => '_blank',
            ],
            'img' => [
                'src' => 'http://foo.bar/img/macnemo.png',
                'alt' => '',
                'width' => '50',
            ],
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);
    }

    /**
     * test scaling with 2 parameter
     */
    public function testExternalImageAbsoluteAutoLinkedScaledByTwo()
    {
        // test for standard URIs
        $input = '[img=50x100]http://foo.bar/img/macnemo.png[/img]';
        $expected = [
            'a' => [
                'href' => 'http://foo.bar/img/macnemo.png',
                'target' => '_blank',
            ],
            'img' => [
                'src' => 'http://foo.bar/img/macnemo.png',
                'alt' => '',
                'height' => '100',
                'width' => '50',
            ],
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);
    }

    public function testExternalImageWithHttpsEnforced()
    {
        $_SERVER['HTTPS'] = true;
        $input = '[img=]http://foo.bar/img/macnemo.png[/img]';
        $expected = [
            'a' => [
                'href' => 'https://foo.bar/img/macnemo.png',
                'target' => '_blank',
            ],
            'img' => [
                'src' => 'https://foo.bar/img/macnemo.png',
                'alt' => '',
            ],
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);
        unset($_SERVER['HTTPS']);
    }

    public function testImageNestedInExternalLink()
    {
        $input = '[url=http://heise.de][img]http://heise.de/img.png[/img][/url]';

        $expected = [
            [
                'a' => [
                    'class' => 'richtext-link',
                    'href' => 'http://heise.de',
                    'rel' => 'external',
                    'target' => '_blank',
                ],
            ],
            [
                'img' => [
                    'src' => 'http://heise.de/img.png',
                    'alt' => '',
                ],
            ],
            '/a',
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);
    }

    /**
     * [uploads]<image>[/uploads]
     */
    public function testInternalImageAutoLinked()
    {
        //// internal image
        $input = '[upload]test.png[/upload]';
        $expected = [
            [
                'a' => [
                    'href' => '/useruploads/test.png',
                    'target' => '_blank',
                ],
                'img' => [
                    'alt' => '',
                    'src' => '/useruploads/test.png',
                ],
            ],
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);

        //// internal image with attributes
        $input = '[upload width=50 height=60]test.png[/upload]';
        $expected = [
            [
                'a' => [
                    'href' => '/useruploads/test.png',
                    'target' => '_blank',
                ],
                'img' =>
                    [
                        'alt' => '',
                        'src' => '/useruploads/test.png',
                        'width' => '50',
                        'height' => '60',
                    ],
            ],
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);

        // nested image does not have [domain.info]
        $input = '[url=http://heise.de][upload]test.png[/upload][/url]';
        $expected = "/richtext-linkInfo/";
        $result = $this->_Parser->parse($input);
        $this->assertDoesNotMatchRegularExpression($expected, $result);
    }

    public function testInternalImageExternallyLinked()
    {
        /// internal image
        $input = '[url=http://foo.de][upload]test.png[/upload][/url]';
        $expected = [
            [
                'a' => [
                    'class' => 'richtext-link',
                    'href' => 'http://foo.de',
                    'rel' => 'external',
                    'target' => '_blank',
                ],
                'img' => [
                    'src' => '/useruploads/test.png',
                    'alt' => '',
                ],
            ],
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);
    }

    public function testUploadTypeImage()
    {
        //// internal image
        $input = '[img src=upload]test.png[/img]';
        $expected = [
            [
                'a' => [
                    'href' => '/useruploads/test.png',
                    'target' => '_blank',
                ],
                'img' => [
                    'src' => '/useruploads/test.png',
                    'alt' => '',
                ],
            ],
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);
    }

    public function testUploadTypeAudio()
    {
        /// internal image
        $input = '[audio src=upload]test.mp3[/audio]';
        $expected = [
            'audio' => [
                'controls' => 'controls',
                'preload' => 'auto',
                'src' => '/useruploads/test.mp3',
                'x-webkit-airplay' => 'allow',
            ],
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);
    }

    public function testUploadTypeVideo()
    {
        $input = '[video src=upload]test.mp4[/video]';
        $expected = [
            'video' => [
                'controls' => 'controls',
                'preload' => 'auto',
                'src' => '/useruploads/test.mp4',
                'x-webkit-airplay' => 'allow',
            ],
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);
    }

    public function testUploadTypeFile()
    {
        $input = '[file src=upload]test.txt[/file]';
        $expected = [
            'a' => [
                'href' => '/useruploads/test.txt',
                'target' => '_blank',
            ],
            'test.txt',
            '/a',
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);
    }

    /**
     * An image marked NSFW comes back inside its cover, and the cover sits
     * *outside* the link to the full-size file — put it inside and the click
     * that is meant to uncover the picture opens it instead.
     *
     * @return void
     */
    public function testUploadNsfwImageIsCovered()
    {
        $result = $this->_Parser->parse('[img src=upload nsfw=1]test.png[/img]');

        $this->assertStringContainsString('class="nsfwShield"', $result);
        $this->assertStringContainsString('class="nsfwShield-media"', $result);
        $this->assertStringContainsString('/useruploads/test.png', $result);

        // The wrapper opens before the link and closes after it.
        $shield = strpos($result, '<span class="nsfwShield"');
        $link = strpos($result, '<a href="/useruploads/test.png"');
        $this->assertNotFalse($shield);
        $this->assertNotFalse($link);
        $this->assertLessThan($link, $shield, 'the cover has to enclose the link, not sit inside it');

        // The checkbox and its label have to agree on an id, or the cover
        // cannot be opened at all.
        $this->assertSame(
            1,
            preg_match('/id="(nsfw-[0-9a-f]{16})"/', $result, $m),
            'the toggle needs a generated id'
        );
        $this->assertStringContainsString('for="' . $m[1] . '"', $result);
    }

    /**
     * Two covered images on one page must not share an id — a label would then
     * open the wrong picture, and postings are rendered from a cache that keeps
     * whatever was generated.
     *
     * @return void
     */
    public function testUploadNsfwIdsAreUnique()
    {
        $result = $this->_Parser->parse(
            '[img src=upload nsfw=1]a.png[/img][img src=upload nsfw=1]b.png[/img]'
        );

        preg_match_all('/id="(nsfw-[0-9a-f]{16})"/', $result, $m);
        $this->assertCount(2, $m[1]);
        $this->assertNotSame($m[1][0], $m[1][1]);
    }

    /**
     * Without the marker nothing changes — the covered rendering must not leak
     * into the eleven thousand postings that never asked for it.
     *
     * @return void
     */
    public function testUploadWithoutNsfwIsUnchanged()
    {
        $this->assertStringNotContainsString(
            'nsfwShield',
            $this->_Parser->parse('[img src=upload]test.png[/img]')
        );
    }

    /**
     * A marker that reads as a denial does not cover. Authors type these by
     * hand, and `nsfw=0` meaning "yes" would be the worst possible reading.
     *
     * @return void
     */
    public function testUploadNsfwDeniedValuesDoNotCover()
    {
        foreach (['0', 'false', 'no', 'off'] as $value) {
            $this->assertStringNotContainsString(
                'nsfwShield',
                $this->_Parser->parse("[img src=upload nsfw=$value]test.png[/img]"),
                "nsfw=$value must not cover"
            );
        }
    }

    /**
     * Video and audio carry the marker too: `preload='auto'` means the browser
     * has already drawn a video's first frame by the time anyone looks.
     *
     * @return void
     */
    public function testUploadNsfwCoversMediaAndFiles()
    {
        foreach (
            [
            '[video src=upload nsfw=1]test.mp4[/video]' => 'video',
            '[audio src=upload nsfw=1]test.mp3[/audio]' => 'audio',
            '[file src=upload nsfw=1]test.txt[/file]' => 'file',
            ] as $input => $kind
        ) {
            $result = $this->_Parser->parse($input);
            $this->assertStringContainsString('class="nsfwShield"', $result, $input);
            $this->assertStringContainsString('data-nsfw-kind="' . $kind . '"', $result, $input);
        }
    }

    /**
     * A posting marked not-safe-for-work covers its media without the tags
     * saying so — that is what gives the postings carrying the flag from
     * Saito 4 their cover back without rewriting anyone's text.
     *
     * @return void
     */
    public function testNsfwPostingCoversMediaWithoutTagAttribute()
    {
        $result = $this->_Parser->parse('[img src=upload]test.png[/img]', ['nsfw' => true]);

        $this->assertStringContainsString('class="nsfwShield"', $result);
        $this->assertStringContainsString('/useruploads/test.png', $result);
    }

    /**
     * And the flag must not leak into the next posting. The markup settings are
     * built once per request and shared by everything rendered in it, so the
     * per-parse flag lives on a copy — if it did not, one marked posting would
     * cover every posting after it on the page.
     *
     * @return void
     */
    public function testNsfwDoesNotLeakIntoTheNextPosting()
    {
        $this->_Parser->parse('[img src=upload]marked.png[/img]', ['nsfw' => true]);
        $plain = $this->_Parser->parse('[img src=upload]plain.png[/img]');

        $this->assertStringNotContainsString('nsfwShield', $plain);
    }

    public function testUploadTypeFileSrcNotValid()
    {
        $input = '[file src=foo]test.txt[/file]';
        $expected = [
            'div' => [
                'class' => 'richtext-imessage',
            ],
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);
    }

    public function testUploadTypeFileNoSource()
    {
        $input = '[file]test.txt[/file]';
        $result = $this->_Parser->parse($input);
        $this->assertEquals($input, $result);
    }

    public function testSmiliesNoSmiliesInCodeTag()
    {
        $input = '[code text]:)[/code]';
        $needle = '<img';
        $result = $this->_Parser->parse($input, ['cache' => false]);
        $this->assertStringNotContainsString($needle, $result);
    }

    public function testCodeNestedTags()
    {
        $input = '[code][b]text[b][/code]';
        $expected = [
            [
                'div' => ['class' => 'geshi-wrapper'],
            ],
            'preg:/.*?\[b\]text\[b\].*/',
        ];
        $result = $this->_Parser->parse($input);
        $this->assertHtml($expected, $result);
    }

    public function testCodeWhitespace()
    {
        $input = "[code]\ntest\n[/code]";
        $expected = "/>test</";
        $result = $this->_Parser->parse($input);
        $this->assertMatchesRegularExpression($expected, $result);
    }

    public function testCodeSimple()
    {
        $input = '[code]text[/code]';
        $result = $this->_Parser->parse($input);
        // wrapped as a code block; plain text is passed through (escaped)
        $this->assertStringContainsString('<code class="hl-code">', $result);
        $this->assertStringContainsString('text', $result);
    }

    public function testCodeLangAttribute()
    {
        // The language attribute drives syntax highlighting: PHP source gets
        // highlight colours (inline styles), which plain text would not.
        $input = '[code=php]function foo(){}[/code]';
        $result = $this->_Parser->parse($input);
        $this->assertStringContainsString('<span style="color:', $result);
        $this->assertStringContainsString('function', $result);
    }

    /**
     * SECURITY regression: tempest/highlight's escaper uses the private-use
     * glyphs U+2776–U+277F as internal tokens and reverse-maps them to raw
     * <, >, ", & after escaping. A user typing those glyphs inside [code] could
     * therefore smuggle live HTML past the escape (mutation XSS). The parser
     * must strip the token range before highlighting.
     */
    public function testCodeGlyphMutationXssStripped()
    {
        $u2776 = "\u{2776}"; $u2777 = "\u{2777}"; $u2778 = "\u{2778}";
        $u2779 = "\u{2779}"; $u277f = "\u{277F}";

        // <img> smuggled via U+2777 / U+2778
        $result = $this->_Parser->parse(
            '[code]' . $u2777 . 'img src=x onerror=alert(1)' . $u2778 . '[/code]',
            ['return' => 'html', 'cache' => false]
        );
        $this->assertStringNotContainsString('<img', $result);
        $this->assertStringNotContainsString('onerror=alert(1)>', $result);

        // full <script> smuggled via the glyphs
        $result2 = $this->_Parser->parse(
            '[code]' . $u2777 . 'script' . $u2778 . 'alert(1)' . $u2777 . '/script' . $u2778 . '[/code]',
            ['return' => 'html', 'cache' => false]
        );
        $this->assertStringNotContainsString('<script>', $result2);

        // none of the token glyphs survive into the output
        foreach ([$u2776, $u2777, $u2778, $u2779, $u277f] as $glyph) {
            $out = $this->_Parser->parse(
                '[code]' . $glyph . 'x[/code]',
                ['return' => 'html', 'cache' => false]
            );
            $this->assertStringNotContainsString($glyph, $out);
        }

        // Positive control: a legitimate code block with real HTML
        // metacharacters must still render — escaped (as text), never as a
        // live tag, and the glyph-strip must not eat the surrounding source.
        $normal = $this->_Parser->parse(
            '[code]if (a < b && c > d) { echo "<b>hi</b>"; }[/code]',
            ['return' => 'html', 'cache' => false],
        );
        $this->assertStringNotContainsString('<b>hi</b>', $normal);
        // Real `<`/`>` survive as inert, escaped text and are not glyph-stripped.
        //
        // This line used to expect `&amp;lt;b&amp;gt;` — the doubly-escaped form —
        // and called it "cosmetic". It was not: the reader saw `&lt;b&gt;` on
        // screen, so a code block could not show markup at all, which is most of
        // what a code block is for. Escaped once is both correct and safe; the
        // assertions above are what prove the second part.
        $this->assertStringContainsString('&lt;b&gt;hi&lt;/b&gt;', $normal);
        $this->assertStringContainsString('echo', $normal);
    }

    /**
     * tests that citation marks are not replaced in code-blocks
     */
    public function testCodeNoCitationMark()
    {
        // [code]<citation mark>[/code] should not be cited
        $input = h(
            "[code]\n" . $this->_Helper->getConfig('quote_symbol') . "\n[/code]"
        );
        $expected = '`span class=.*?richtext-citation`';
        $result = $this->_Parser->parse($input);
        $this->assertDoesNotMatchRegularExpression($expected, $result);
    }

    public function testCodeDetaginize()
    {
        $input = '[code bash]pre http://example.com post[/code]';
        $result = $this->_Parser->parse($input);
        $this->assertStringNotContainsString('autoLink', $result);
    }

    public function testQuote()
    {
        $_qs = $this->MarkupSettings->get('quote_symbol');
        $input = $_qs . ' fo [b]test[/b] ba';
        $result = $this->_Parser->parse($input);
        $expected = [
            'span' => ['class' => 'richtext-citation'],
            $_qs . ' fo ',
            'strong' => [],
            'test',
            '/strong',
            ' ba',
            '/span',
        ];
        $this->assertHtml($expected, $result);
    }

    public function testHtml5Video()
    {
        //* setup
        $bbcodeImg = Configure::read('Saito.Settings.bbcode_img');
        Configure::write('Saito.Settings.bbcode_img', true);

        //* @td write video tests
        $url = 'http://example.com/audio.mp4';
        $input = "[video]{$url}[/video]";
        $result = $this->_Parser->parse($input);
        $expected = [
            'video' => [
                'src' => $url,
                'preload' => 'auto',
                'controls' => 'controls',
                'x-webkit-airplay' => 'allow',
            ],
        ];
        $this->assertHtml($expected, $result);

        //* teardown
        Configure::write('Saito.Settings.bbcode_img', $bbcodeImg);
    }

    public function testHr()
    {
        $input = '[hr][hr]';
        $expected = '<hr><hr>';
        $result = $this->_Parser->parse($input);
        $this->assertEquals($result, $expected);
    }

    public function testHrShort()
    {
        $input = '[---][---]';
        $expected = '<hr><hr>';
        $result = $this->_Parser->parse($input);
        $this->assertEquals($result, $expected);
    }

    /**
     * A text PCRE gives up on must cost the posting a link, not the page.
     *
     * ` a@a.a.a…` with 16,000 labels exhausts the JIT stack of the e-mail
     * autolink expression; preg_replace_callback() then returns null, and
     * passing that on was a TypeError wherever the posting was shown.
     *
     * @return void
     */
    public function testATextTheAutolinkExpressionGivesUpOnIsStillShown()
    {
        $this->MarkupSettings->setSingle('autolink', true);
        $input = ' a@a' . str_repeat('.a', 16000);

        $result = $this->_Parser->parse($input);

        $this->assertStringContainsString('a@a.a.a', $result);
    }

    /**
     * The link shown in place of a preview is an href, so `javascript:` has
     * no business in it.
     *
     * @return void
     */
    public function testEmbedFallbackLinkRefusesAScriptAddress()
    {
        $this->MarkupSettings->setSingle('autolink', true);
        $this->MarkupSettings->setSingle('content_embed_active', false);

        $result = $this->_Parser->parse('[embed]javascript:alert(document.domain)[/embed]');

        $this->assertStringNotContainsString('href=', $result);
        $this->assertStringContainsString('javascript:alert(document.domain)', $result);
    }

    /**
     * Pages are fetched while the posting is rendered. One request fetches a
     * handful; what is over the budget is a link, and is not cached as one.
     *
     * The addresses are loopback ones, which the SSRF guard refuses before
     * anything is resolved or connected — the budget counts them all the same.
     *
     * @return void
     */
    public function testEmbedFetchesAreBoundedPerRequest()
    {
        $this->MarkupSettings->setSingle('autolink', true);
        $max = \Plugin\BbcodeParser\src\Lib\jBBCode\Definitions\Embed::MAX_FETCHES_PER_REQUEST;
        // A name of its own each run: previews are cached for a month, in a
        // file cache that outlives the test.
        $run = bin2hex(random_bytes(4));
        $input = '';
        for ($i = 0; $i < $max + 3; $i++) {
            $input .= "[embed]http://127.0.0.1/budget-{$run}-{$i}[/embed]\n";
        }

        $result = $this->_Parser->parse($input);

        $this->assertSame($max, substr_count($result, 'class="js-embed"'));
        $this->assertSame(3, substr_count($result, '<a href="http://127.0.0.1/budget-'));

        // A later request has a budget of its own and picks up the rest.
        \Plugin\BbcodeParser\src\Lib\jBBCode\Definitions\Embed::resetFetchBudget();
        $result = $this->_Parser->parse($input);
        $this->assertSame($max + 3, substr_count($result, 'class="js-embed"'));
    }

    /**
     * The highlighter turns `{:name: text :}` into a span with that class, in
     * every language. The forum's scripts act on classes, so the author must
     * not get to choose one.
     *
     * @return void
     */
    public function testCodeBlockDoesNotLetTheAuthorChooseAClass()
    {
        foreach (['', '=php', '=text'] as $language) {
            $result = $this->_Parser->parse(
                "[code{$language}]{:js-btn-toggle-locked: Click :} {:island-modal-backdrop: x :}[/code]"
            );

            $this->assertStringNotContainsString('class="js-btn-toggle-locked"', $result, $language);
            $this->assertStringNotContainsString('class="island-modal-backdrop"', $result, $language);
            // …and nothing of what was typed is lost or left behind.
            $this->assertStringContainsString('{:js-btn-toggle-locked: Click :}', strip_tags($result), $language);
            $this->assertStringNotContainsString("\u{E000}", $result, $language);
        }
    }

    /**
     * Two shapes of address PHP and the browser read differently, and the
     * domain list in its exact form.
     *
     * @return void
     */
    public function testIframeHostCannotBeDisguised()
    {
        $this->MarkupSettings->setSingle('video_domains_allowed', 'youtube | vimeo');
        $disguised = [
            // a browser reads the backslash as a slash and loads evil.example
            '[iframe src=https://evil.example\@www.youtube.com/x][/iframe]',
            // a name in front of the @
            '[iframe src=https://www.youtube.com@evil.example/x][/iframe]',
            '[iframe src=https://evil.example@www.youtube.com/x][/iframe]',
        ];
        foreach ($disguised as $input) {
            $result = $this->_Parser->parse($input);
            $this->assertStringNotContainsString('<iframe', $result, $input);
        }
    }

    /**
     * An entry with a dot names the whole domain, ending included. (An entry
     * without one is the older form and matches the name under any ending.)
     *
     * @return void
     */
    public function testIframeDomainListTakesWholeDomains()
    {
        $this->MarkupSettings->setSingle('video_domains_allowed', 'youtube.com | vimeo.com');
        $result = $this->_Parser->parse('[iframe src=https://www.youtube.com/embed/x][/iframe]');
        $this->assertStringContainsString('<iframe', $result);
        $result = $this->_Parser->parse('[iframe src=https://youtube.icu/embed/x][/iframe]');
        $this->assertStringNotContainsString('<iframe', $result);
    }

    public function testEmbedNoReplacement()
    {
        $input = '[embed]http://no.provider/unreplaced[/embed]';

        $result = $this->_Parser->parse($input);

        $expected = [
            'div' => [
                'class' => 'js-embed',
                'data-embed' => '{&quot;url&quot;:&quot;http:\/\/no.provider\/unreplaced&quot;}',
                'id' => 'embed-10478631dd9f8f00da95953f63f6e5f3',
            ],
            '/div',
        ];

        $this->assertHtml($expected, $result);
    }

    public function testEmbedDisabledWithoutAutolinking()
    {
        $this->MarkupSettings->setSingle('autolink', false);
        $this->MarkupSettings->setSingle('content_embed_active', false);

        $url = 'http://foo.bar/baz';
        $input = "[embed]{$url}[/embed]";

        $result = $this->_Parser->parse($input);

        $this->assertStringContainsString($url, $result);
    }

    public function testEmbedDisabledWithAutolinking()
    {
        $this->MarkupSettings->setSingle('autolink', true);
        $this->MarkupSettings->setSingle('content_embed_active', false);

        $url = 'http://foo.bar/baz';
        $input = "[embed]{$url}[/embed]";

        $result = $this->_Parser->parse($input);

        $expected = [
            'a' => [
                'href' => $url,
                'target' => '_blank',
            ],
            $url,
            '/a',
        ];

        $this->assertHtml($expected, $result);
    }

    public function testHtml5Audio()
    {
        //* setup
        $bbcodeImg = Configure::read('Saito.Settings.bbcode_img');
        Configure::write('Saito.Settings.bbcode_img', true);

        //* simple test
        $url = 'http://example.com/audio3.m4a';
        $input = "[audio]{$url}[/audio]";
        $result = $this->_Parser->parse($input);
        $expected = [
            'audio' => [
                'src' => $url,
                'controls' => 'controls',
                'preload' => 'auto',
                'x-webkit-airplay' => 'allow',
            ],
            '/audio',
        ];
        $this->assertHtml($expected, $result);

        //* teardown
        Configure::write('Saito.Settings.bbcode_img', $bbcodeImg);
    }

    /* ******************** Setup ********************** */

    public function setUp(): void
    {
        Cache::clear();

        if (Cache::getConfig('bbcodeParserEmbed') === null) {
            Cache::setConfig(
                'bbcodeParserEmbed',
                [
                    'className' => 'File',
                    'prefix' => 'saito_embed-',
                    'path' => CACHE,
                    'groups' => ['embed'],
                    'duration' => '+1 year',

                ]
            );
        }

        if (isset($_SERVER['SERVER_NAME'])) {
            $this->server_name = $_SERVER['SERVER_NAME'];
        } else {
            $this->server_name = false;
        }

        if (isset($_SERVER['SERVER_PORT'])) {
            $this->server_port = $_SERVER['SERVER_PORT'];
        } else {
            $this->server_port = false;
        }

        $this->autolink = Configure::read('Saito.Settings.autolink');
        Configure::write('Saito.Settings.autolink', true);

        $_SERVER['SERVER_NAME'] = 'macnemo.de';
        $_SERVER['SERVER_PORT'] = '80';

        parent::setUp();

        $View = new View();

        //= smiley fixture
        $smiliesFixture = [
            [
                'order' => 1,
                'icon' => 'wink.png',
                'image' => 'wink.png',
                'title' => 'Wink',
                'code' => ';)',
                'type' => 'image',
            ],
            [
                'order' => 2,
                'icon' => 'smile_icon.svg',
                'image' => 'smile_image.svg',
                'title' => 'Smile',
                'code' => ':-)',
                'type' => 'image',
            ],
            [
                'order' => 3,
                'icon' => 'coffee',
                'image' => 'coffee',
                'title' => 'Coffee',
                'code' => '[_]P',
                'type' => 'font',
            ],
        ];
        Cache::write('Saito.Smilies.data', $smiliesFixture);
        $SmileyLoader = new \Saito\Smiley\SmileyLoader();

        //= userlist fixture
        $Userlist = $this->createStub(UserlistModel::class);
        $Userlist->method('get')->willReturn(['Alice', 'Bobby Junior', 'Dr. No']);

        //= ParserHelper
        $markupSettingsMock = new class extends MarkupSettings {
            public function setSingle(string $key, $value)
            {
                $this->_settings[$key] = $value;
            }
        };
        $this->MarkupSettings = new $markupSettingsMock([
            'UserList' => $Userlist,
            'atBaseUrl' => '/at/',
            'autolink' => true,
            'bbcode_img' => true,
            'content_embed_active' => true,
            'content_embed_media' => true,
            'content_embed_text' => true,
            'hashBaseUrl' => '/hash/',
            'quote_symbol' => '»',
            'smilies' => true,
            'smiliesData' => $SmileyLoader,
            'video_domains_allowed' => 'youtube',
            'webroot' => '',
        ]);
        $this->_Helper = $ParserHelper = new ParserHelper($View);

        //= Smiley Renderer
        $this->_Helper->getView()->set('smiliesData', $SmileyLoader);

        //= Parser
        $this->_Parser = new Parser($ParserHelper, $this->MarkupSettings);
    }

    public function tearDown(): void
    {
        parent::tearDown();
        if ($this->server_name) {
            $_SERVER['SERVER_NAME'] = $this->server_name;
        } else {
            unset($_SERVER['SERVER_NAME']);
        }

        if ($this->server_port) {
            $_SERVER['SERVER_PORT'] = $this->server_port;
        } else {
            unset($_SERVER['SERVER_PORT']);
        }

        Configure::write('Saito.Settings.autolink', $this->autolink);

        Cache::clear();
        \Plugin\BbcodeParser\src\Lib\jBBCode\Definitions\Embed::resetFetchBudget();
        unset($this->_Parser);
    }
}
