<?php

declare(strict_types=1);

/**
 * Saito - The Threaded Web Forum
 *
 * @copyright Copyright (c) the Saito Project Developers
 * @link https://github.com/Schlaefer/Saito
 * @license http://opensource.org/licenses/MIT
 */

namespace Plugin\BbcodeParser\src\Lib;

use Cake\Core\Plugin;
use Cake\Log\Log;
use Cake\View\Helper;
use Plugin\BbcodeParser\src\Lib\jBBCode\Definitions;
use Plugin\BbcodeParser\src\Lib\jBBCode\Visitors;
use Plugin\BbcodeParser\src\Lib\Processors;
use Saito\Markup\MarkupSettings;

class Parser
{
    /**
     * @var \JBBCode\Parser
     */
    protected $_Parser;

    protected $_Preprocessors;

    protected $_Postprocessors;

    /**
     * @var boolean
     */
    private $areCombinedClassFilesLoaded = false;

    /**
     * @var array
     *
     * [
     *    <set title> => [
     *      <arbitrary definition title> => [ <definition> ]
     *    ]
     * ]
     *
     */
    protected $_tags = [
        'basic' => [
            // strong
            'b' => [
                'type' => 'replacement',
                'title' => 'b',
                'replacement' => '<strong>{param}</strong>',
            ],
            // code
            'codeWithAttributes' => [
                'type' => 'class',
                'title' => 'CodeWithAttributes',
            ],
            'codeWithoutAttributes' => [
                'type' => 'class',
                'title' => 'CodeWithoutAttributes',
            ],
            // edit marker
            'e' => [
                'type' => 'replacement',
                'title' => 'e',
                'replacement' => '<span class="richtext-editMark"></span>{param}',
            ],
            // float
            'float' => [
                'type' => 'replacement',
                'title' => 'float',
                'replacement' => '<div class="clearfix"></div><div class="richtext-float">{param}</div>',
            ],
            // email
            'email' => [
                'type' => 'class',
                'title' => 'email',
            ],
            'emailWithAttributes' => [
                'type' => 'class',
                'title' => 'emailWithAttributes',
            ],
            // hr
            'hr' => [
                'type' => 'replacement',
                'title' => 'hr',
                'replacement' => '<hr>{param}',
            ],
            '---' => [
                'type' => 'replacement',
                'title' => '---',
                'replacement' => '<hr>{param}',
            ],
            // emphasis
            'i' => [
                'type' => 'replacement',
                'title' => 'i',
                'replacement' => '<em>{param}</em>',
            ],
            // list
            'list' => [
                'type' => 'class',
                'title' => 'ulList',
            ],
            // spoiler
            'spoiler' => [
                'type' => 'class',
                'title' => 'spoiler',
            ],
            // strike
            's' => [
                'type' => 'replacement',
                'title' => 's',
                'replacement' => '<del>{param}</del>',
            ],
            'strike' => [
                'type' => 'replacement',
                'title' => 'strike',
                'replacement' => '<del>{param}</del>',
            ],
            // url
            'link' => [
                'type' => 'class',
                'title' => 'link',
            ],
            'linkWithAttributes' => [
                'type' => 'class',
                'title' => 'linkWithAttributes',
            ],
            'url' => [
                'type' => 'class',
                'title' => 'url',
            ],
            'urlWithAttributes' => [
                'type' => 'class',
                'title' => 'urlWithAttributes',
            ],
            // quotes
            'quote' => [
                'type' => 'replacement',
                'title' => 'quote',
                'replacement' => '<blockquote>{param}</blockquote>',
            ],
        ],
        'multimedia' => [
            'image' => [
                'type' => 'class',
                'title' => 'Image',
            ],
            'imageWithAttributes' => [
                'type' => 'class',
                'title' => 'ImageWithAttributes',
            ],
            'html5audio' => [
                'type' => 'class',
                'title' => 'Html5Audio',
            ],
            'html5audioWithAttributes' => [
                'type' => 'class',
                'title' => 'Html5AudioWithAttributes',
            ],
            'html5video' => [
                'type' => 'class',
                'title' => 'Html5Video',
            ],
            'html5videoWithAttributes' => [
                'type' => 'class',
                'title' => 'Html5VideoWithAttributes',
            ],
            'upload' => [
                'type' => 'class',
                'title' => 'Upload',
            ],
            'uploadWithAttributes' => [
                'type' => 'class',
                'title' => 'UploadWithAttributes',
            ],
            'fileWithAttributes' => [
                'type' => 'class',
                'title' => 'fileWithAttributes',
            ],
        ],
        'embed' => [
            'embed' => [
                'type' => 'class',
                'title' => 'Embed',
            ],
            'flash' => [
                'type' => 'class',
                'title' => 'Flash',
            ],
            'iframe' => [
                'type' => 'class',
                'title' => 'Iframe',
            ],
        ],
    ];

    /**
     * Initialized parsers
     *
     * @var array
     */
    protected $_initializedParsers = [];

    /**
     * @var MarkupSettings cache for app settings
     */
    protected $_cSettings;

    /**
     * @var Helper Helper usually the ParseHelper
     */
    protected $_Helper;

    /**
     * Constructor
     *
     * @param Helper $Helper helper
     * @param MarkupSettings $settings settings
     */
    public function __construct(Helper $Helper, MarkupSettings $settings)
    {
        $this->_Helper = $Helper;
        $this->_cSettings = $settings;
    }

    /**
     * Parses BBCode
     *
     * @param string $string string to parse
     * @param array $options options
     * - `return` string "html"|"text" result type
     * - `multimedia` bool true|false parse or ignore multimedia content
     * - `embed` bool true|false parse or ignore embed content
     *
     * @return mixed|string
     */
    public function parse($string, array $options = [])
    {
        $options += [
            'embed' => true,
            'multimedia' => true,
            'nsfw' => false,
            'return' => 'html',
        ];

        $this->_initParser($options);

        $original = (string)$string;
        $string = $this->_Preprocessors->process($string);

        try {
            $this->_Parser->parse($string);

            $this->_Parser->accept(
                new Visitors\JbbCodeNl2BrVisitor($this->_Helper, $this->_cSettings)
            );
            if ($this->_cSettings->get('autolink')) {
                $this->_Parser->accept(
                    new Visitors\JbbCodeAutolinkVisitor($this->_Helper, $this->_cSettings)
                );
            }
            if ($this->_cSettings->get('smilies')) {
                $this->_Parser->accept(
                    new Visitors\JbbCodeSmileyVisitor($this->_Helper, $this->_cSettings)
                );
            }

            switch ($options['return']) {
                case 'text':
                    $html = $this->_Parser->getAsText();
                    break;
                default:
                    $html = $this->_Parser->getAsHTML();
            }

            return $this->_Postprocessors->process($html);
        } catch (\Throwable $e) {
            // jbbcode's option reader loses a value in one state (an option
            // after the first one that starts with `javascript:`), and the
            // `array_combine()` after it throws a ValueError on PHP 8 —
            // `[b a=1 b=javascript:x]` is enough. Parsing happens at render
            // time, so one such posting took down every page that showed it,
            // a signature every thread its author had posted in. Show the
            // text as it was typed instead, escaped.
            //
            // The visitors and the rendering sit inside the same net: they
            // run regular expressions over the author's text, and one that
            // gives up (a JIT stack limit on a 32 KB run of dots is enough)
            // must cost that posting its formatting, not the page.
            Log::warning(sprintf('BBCode parser gave up (%s): %s', $e::class, $e->getMessage()));

            return nl2br(h($original));
        }
    }

    /**
     * Init parser
     *
     * @param array $options merged MarkupSettings and parse-run-option
     *
     * @return void
     * @throws \Exception
     */
    protected function _initParser($options)
    {
        // serializing complex objects kills PHP
        $serializable = array_filter(
            $options,
            function ($value) {
                return !is_object($value);
            }
        );
        $parserId = md5(serialize($serializable)); // parser cache id, not password hashing skipcq: PHP-A1004
        if (isset($this->_initializedParsers[$parserId])) {
            $this->_Parser = $this->_initializedParsers[$parserId];

            return;
        }

        // A posting marked not-safe-for-work covers all of its media, whatever
        // the individual tags say. The flag travels as a *per-parse* setting on
        // a copy — `$this->_cSettings` is built once for the request and shared
        // by every posting rendered in it, so setting it there would spill onto
        // the next one. The parser cache above is keyed on $options, which
        // includes this flag, so the two variants get their own cached parsers.
        $settings = $this->_cSettings;
        if (!empty($options['nsfw'])) {
            $settings = new MarkupSettings($this->_cSettings->toArray() + ['nsfw' => true]);
        }

        $this->_Parser = new \JBBCode\Parser();
        $this->_addDefinitionSet('basic', $settings);

        if ($this->_cSettings->get('bbcode_img') && $options['multimedia']) {
            $this->_addDefinitionSet('multimedia', $settings);
        }

        if ($this->_cSettings->get('bbcode_img') && $options['embed']) {
            $this->_addDefinitionSet('embed', $settings);
        }

        $this->_Preprocessors = new Processors\BbcodeProcessorCollection();
        $this->_Preprocessors->add(new Processors\BbcodePreparePreprocessor($this->_cSettings));
        $this->_Postprocessors = new Processors\BbcodeProcessorCollection();
        $this->_Postprocessors->add(new Processors\BbcodeQuotePostprocessor($this->_cSettings));

        $this->_initializedParsers[$parserId] = $this->_Parser;
    }

    /**
     * Add definitin set
     *
     * @param string $set set
     * @param MarkupSettings $options options
     *
     * @return void
     * @throws \Exception
     */
    protected function _addDefinitionSet($set, MarkupSettings $options)
    {
        $this->loadCombinedClassFiles();

        foreach ($this->_tags[$set] as $definition) {
            $title = $definition['title'];
            switch ($definition['type']) {
                case 'replacement':
                    $builder = new \JBBCode\CodeDefinitionBuilder(
                        $title,
                        $definition['replacement']
                    );
                    $this->_Parser->addCodeDefinition($builder->build());
                    break;
                case 'class':
                    $class = '\Plugin\BbcodeParser\src\Lib\jBBCode\Definitions\\' . ucfirst($title);
                    $this->_Parser->addCodeDefinition(new $class($this->_Helper, $options));
                    break;
                default:
                    throw new \Exception();
            }
        }
    }

    /**
     * Class combined definition class files before first usage
     *
     * @return void
     */
    protected function loadCombinedClassFiles()
    {
        if ($this->areCombinedClassFilesLoaded) {
            return;
        }

        $folder = __DIR__ . '/jBBCode/Definitions/';
        require_once $folder . 'JbbCodeDefinitions.php';
        require_once $folder . 'JbbHtml5MediaCodeDefinition.php';
        require_once $folder . 'JbbCodeCodeDefinition.php';

        $this->areCombinedClassFilesLoaded = true;
    }
}
