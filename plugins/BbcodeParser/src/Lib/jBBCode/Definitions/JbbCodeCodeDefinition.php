<?php

declare(strict_types=1);

/**
 * Saito - The Threaded Web Forum
 *
 * @copyright Copyright (c) the Saito Project Developers
 * @link https://github.com/Schlaefer/Saito
 * @license http://opensource.org/licenses/MIT
 */

namespace Plugin\BbcodeParser\src\Lib\jBBCode\Definitions;

use Tempest\Highlight\Highlighter;
use Tempest\Highlight\Themes\InlineTheme;

class CodeWithoutAttributes extends CodeDefinition
{
    protected $_sTagName = 'code';

    protected $_sParseContent = false;

    /** @var Highlighter|null shared highlighter (reused across code blocks) */
    private static ?Highlighter $highlighter = null;

    /** @var string U+E000, a private-use character no code contains */
    private const GUARD = "\u{E000}";

    /**
     * {@inheritDoc}
     */
    protected function _parse($content, $attributes, \JBBCode\ElementNode $node)
    {
        $type = 'text';
        if (!empty($attributes['code'])) {
            $type = $attributes['code'];
        }

        if (self::$highlighter === null) {
            // InlineTheme emits inline `style="color:…"` on the spans, so the
            // output is self-contained and needs no external stylesheet
            // (matching the old GeSHi behaviour, no frontend rebuild required).
            self::$highlighter = new Highlighter(new InlineTheme(__DIR__ . '/code-theme.css'));
        }

        // The text arrives HTML-escaped: BbcodePreparePreprocessor runs h() over
        // the whole posting before anything is parsed. The highlighter escapes
        // again — see below — so without undoing that first escape the reader is
        // shown the entities themselves. `[code]<button>[/code]` came out as
        // `&lt;button&gt;` on screen, and `a & b` as `a &amp; b`, which made code
        // blocks useless for markup of any kind.
        //
        // Undone here rather than by not escaping earlier: h() over the whole
        // posting is what keeps every other tag safe, and a code block is the one
        // place that needs the raw characters back. What follows re-escapes them,
        // so the text is escaped exactly once by the time it is emitted.
        $content = htmlspecialchars_decode($content, ENT_QUOTES);

        // SECURITY: tempest/highlight does NOT escape via htmlspecialchars. Its
        // Escape::html() first entity-escapes real <, >, ", & and then
        // reverse-maps its internal placeholder glyphs U+2776–U+277F back into
        // raw <, >, ", & — AFTER escaping. So any of those glyphs typed by the
        // user is turned into a live HTML metacharacter, bypassing the escape
        // (mutation XSS: `[code]❷img src=x onerror=…❸[/code]` renders a real
        // <img>). Strip the token range from the input before highlighting so
        // the escaper's boundary holds. These are rarely-used dingbat code
        // points; dropping them from code blocks is acceptable.
        // The `?? ''` guards the one way preg_replace('…/u') can fail: on
        // invalid UTF-8 it returns null, which would be a TypeError against
        // parse()'s `string` parameter. Input reaches here h()-sanitized (valid
        // UTF-8), so this is belt-and-suspenders, not a live path.
        $content = preg_replace('/[\x{2776}-\x{277F}]/u', '', trim($content)) ?? '';

        // parse() now HTML-escapes the sanitized content and falls back to
        // plain (escaped) text for an unknown language, so both the content and
        // the language token ($type) are safe to pass through.
        // The highlighter has a markup of its own in every language, plain
        // text included: `{:name: text :}` becomes `<span class="name">`. The
        // class is the author's choice, and the forum's scripts and styles
        // act on classes — a span classed like the "lock thread" button
        // locked the thread for the moderator who clicked it, one classed
        // like a modal backdrop covered the page. Keep `{` and `:` apart with
        // a private-use character while the highlighter looks, and take it
        // out again afterwards, so the text is shown as it was typed.
        $content = str_replace(self::GUARD, '', $content);
        $content = str_replace('{:', '{' . self::GUARD . ':', $content);

        $highlighted = str_replace(self::GUARD, '', self::$highlighter->parse($content, $type));

        // The "geshi-wrapper" class is legacy but retained: the themes still
        // style it (padding), so keeping it avoids a full theme SCSS rebuild.
        return '<div class="geshi-wrapper"><pre><code class="hl-code">'
            . $highlighted . '</code></pre></div>';
    }
}

//@codingStandardsIgnoreStart
class CodeWithAttributes extends CodeWithoutAttributes
//@codingStandardsIgnoreEnd
{
    protected $_sUseOptions = true;
}
