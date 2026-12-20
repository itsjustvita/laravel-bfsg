<?php

namespace ItsJustVita\LaravelBfsg\Tests\Unit\Dom;

use DOMElement;
use ItsJustVita\LaravelBfsg\Bfsg;
use ItsJustVita\LaravelBfsg\Dom\HtmlDocument;
use ItsJustVita\LaravelBfsg\Tests\Support\PerformanceBudget;
use ItsJustVita\LaravelBfsg\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

class HtmlDocumentTest extends TestCase
{
    public function test_full_document_is_not_a_fragment_and_has_head_and_body(): void
    {
        $doc = HtmlDocument::fromHtml('<!DOCTYPE html><html lang="de"><head><title>T</title></head><body><p>x</p></body></html>');

        $this->assertFalse($doc->isFragment());
        $this->assertFalse($doc->isEmpty());
        $this->assertSame('html', $doc->root()->nodeName);
        $this->assertSame('head', $doc->head()->nodeName);
        $this->assertSame('body', $doc->body()->nodeName);
    }

    public function test_fragment_is_detected_and_not_wrapped(): void
    {
        $doc = HtmlDocument::fromHtml('<div><p>Partial</p></div>');

        $this->assertTrue($doc->isFragment());
        $this->assertSame('div', $doc->root()->nodeName);
        $this->assertNull($doc->body());
        $this->assertCount(1, $doc->query('//p'));
    }

    public function test_fragment_option_overrides_detection(): void
    {
        $doc = HtmlDocument::fromHtml('<p>x</p>', ['fragment' => false]);

        $this->assertFalse($doc->isFragment());
        $this->assertSame('html', $doc->root()->nodeName);
    }

    public function test_a_document_is_rendered_only_when_the_option_says_so(): void
    {
        $this->assertFalse(HtmlDocument::fromHtml('<p>x</p>')->isRendered());
        $this->assertFalse(HtmlDocument::fromHtml('<p>x</p>', ['rendered' => false])->isRendered());
        $this->assertTrue(HtmlDocument::fromHtml('<p>x</p>', ['rendered' => true])->isRendered());
        $this->assertTrue(HtmlDocument::fromHtml('<!DOCTYPE html><html><body><p>x</p></body></html>', ['rendered' => true])->isRendered());
        $this->assertTrue(HtmlDocument::fromHtml(' ', ['rendered' => true])->isRendered());
    }

    public function test_scope_has_label_binding_for_looks_at_the_nearest_x_data_or_x_id_scope(): void
    {
        $doc = HtmlDocument::fromHtml('<html><body>'
            .'<div x-id="[\'a\']" id="s1"><label x-bind:for="$id(\'a\')">A</label><p><input id="in1"></p></div>'
            .'<div x-data="{}" id="s2"><input id="in2"><div x-data="{}"><input id="in3"></div></div>'
            .'<div x-data="{}"><label :for="b">B</label><div x-data="{}" id="s4"><input id="in4"><label for="c">C</label></div></div>'
            .'<input id="in5"><input x-data="{}" id="in6">'
            .'</body></html>');
        $byId = $doc->elementsById();
        $all = fn (DOMElement $label): bool => true;

        $this->assertTrue($doc->scopeHasLabelBindingFor($byId['in1'], $all), 'x-id scope with a label that binds for');
        $this->assertTrue($doc->scopeHasLabelBindingFor($byId['s1'], $all), 'the scope element itself');
        $this->assertFalse($doc->scopeHasLabelBindingFor($byId['in2'], $all), 'x-data scope without one');
        $this->assertFalse($doc->scopeHasLabelBindingFor($byId['in3'], $all));
        $this->assertFalse($doc->scopeHasLabelBindingFor($byId['in4'], $all), 'the label is in the enclosing scope, not the nearest');
        $this->assertFalse($doc->scopeHasLabelBindingFor($byId['in5'], $all), 'no label binds for in the document scope');
        $this->assertFalse($doc->scopeHasLabelBindingFor($byId['in6'], $all), 'the control is its own scope');

        $document = HtmlDocument::fromHtml('<body><label :for="x" class="gone">A</label><input id="i"></body>');
        $input = $document->elementsById()['i'];

        $this->assertTrue($document->scopeHasLabelBindingFor($input, $all), 'the document is the scope');

        $document->removeMatching(['.gone']);

        $this->assertFalse($document->scopeHasLabelBindingFor($input, $all), 'the lookup is rebuilt after elements are removed');
    }

    public function test_scope_has_label_binding_for_asks_the_predicate_once_per_label_while_it_is_built(): void
    {
        $doc = HtmlDocument::fromHtml('<html><body>'
            .'<div x-data="{}"><label :for="a" class="no">A</label><input id="in1"></div>'
            .'<div x-data="{}"><label :for="b" class="no">B</label><label :for="c" class="yes">C</label><input id="in2"></div>'
            .'<div x-data="{}"><label :for="d" class="yes">D</label><label :for="e" class="yes">E</label><input id="in3"><input id="in4"></div>'
            .'<label for="f" class="yes">F</label><input id="in5">'
            .'</body></html>');
        $byId = $doc->elementsById();
        $asked = [];
        $counts = function (DOMElement $label) use (&$asked): bool {
            $asked[] = $label->textContent;

            return $label->getAttribute('class') === 'yes';
        };

        $this->assertFalse($doc->scopeHasLabelBindingFor($byId['in1'], $counts), 'the only label in the scope does not count');
        $this->assertTrue($doc->scopeHasLabelBindingFor($byId['in2'], $counts), 'another label in the scope counts');
        $this->assertTrue($doc->scopeHasLabelBindingFor($byId['in3'], $counts));
        $this->assertTrue($doc->scopeHasLabelBindingFor($byId['in4'], $counts));
        $this->assertFalse($doc->scopeHasLabelBindingFor($byId['in5'], $counts), 'a static for is no binding');
        $this->assertSame(['A', 'B', 'C', 'D'], $asked, 'asked once per label that binds for, until its scope counts');
    }

    public function test_blank_input_yields_empty_document(): void
    {
        $doc = HtmlDocument::fromHtml("  \n ");

        $this->assertTrue($doc->isEmpty());
        $this->assertNull($doc->root());
        $this->assertSame([], $doc->query('//*'));
    }

    public function test_decodes_utf8_without_charset_and_respects_declared_charset(): void
    {
        $utf8 = HtmlDocument::fromHtml('<html><body><a href="#n">Zum Menü</a></body></html>');
        $this->assertStringContainsString('Menü', $utf8->dom()->textContent);

        $latin = HtmlDocument::fromHtml("<html><head><meta charset=\"iso-8859-1\"></head><body><p>f\xFCr</p></body></html>");
        $this->assertStringContainsString('für', $latin->dom()->textContent);

        foreach ($utf8->dom()->childNodes as $node) {
            $this->assertNotSame(XML_PI_NODE, $node->nodeType);
        }
        $this->assertSame([], libxml_get_errors());
    }

    public function test_query_returns_elements_only_and_swallows_invalid_xpath(): void
    {
        $doc = HtmlDocument::fromHtml('<html><body><div><p id="a">t</p></div><p>u</p></body></html>');

        $this->assertCount(2, $doc->query('//p'));
        $this->assertSame([], $doc->query('//p[@id=\'unterminated'));
        $this->assertSame([], $doc->query('//p/text()'), 'text nodes are filtered out');
        $this->assertCount(1, $doc->query('.//p', $doc->query('//div')[0]), 'context node scopes the query');
    }

    public function test_id_index_and_duplicates(): void
    {
        $doc = HtmlDocument::fromHtml('<html><body><div id="a"></div><span id="b"></span><i id="a"></i></body></html>');

        $ids = $doc->elementsById();
        $this->assertSame(['a', 'b'], array_keys($ids));
        $this->assertSame('div', $ids['a']->nodeName, 'first occurrence wins');
        $this->assertSame(['a' => 2], $doc->duplicateIds());
    }

    public function test_stylesheets_skips_print_media(): void
    {
        $doc = HtmlDocument::fromHtml('<html><head><style>p{color:#000}</style><style media="print">p{color:#999}</style><style media="screen">a{color:#00f}</style></head><body></body></html>');

        $this->assertSame(['p{color:#000}', 'a{color:#00f}'], array_map('trim', $doc->styleSheets()));
    }

    public function test_remove_matching_css_selectors_and_reset_id_index(): void
    {
        $doc = HtmlDocument::fromHtml('<html><body><div id="chat" class="widget"></div><iframe src="https://chatbase.co/x"></iframe><p id="keep">x</p></body></html>');

        $removed = $doc->removeMatching(['#chat', 'iframe[src*="chatbase"]', 'not a selector [[[']);

        $this->assertSame(2, $removed);
        $this->assertSame([], $doc->query('//iframe'));
        $this->assertSame(['keep'], array_keys($doc->elementsById()));
    }

    public function test_selector_for_builds_an_indexed_absolute_xpath(): void
    {
        $doc = HtmlDocument::fromHtml('<html><body><main><img src="a"><img src="b"></main></body></html>');
        [$first, $second] = $doc->query('//img');

        $this->assertSame('/html[1]/body[1]/main[1]/img[1]', $doc->selectorFor($first));
        $this->assertSame('/html[1]/body[1]/main[1]/img[2]', $doc->selectorFor($second));
        $this->assertSame($second, $doc->query($doc->selectorFor($second))[0]);
    }

    public function test_xpath_literal_quotes_safely(): void
    {
        $doc = HtmlDocument::fromHtml('<html><body><label for="o\'brien">x</label></body></html>');

        $this->assertCount(1, $doc->query('//label[@for='.$doc->xpathLiteral("o'brien").']'));
        $this->assertSame("'plain'", $doc->xpathLiteral('plain'));
        $this->assertSame('"it\'s"', $doc->xpathLiteral("it's"));
    }

    public function test_xpath_literal_handles_values_with_both_quote_kinds(): void
    {
        $doc = HtmlDocument::fromHtml('<html><body><label for="a&quot;b\'c">x</label></body></html>');
        $value = 'a"b\'c';

        $literal = $doc->xpathLiteral($value);

        $this->assertStringStartsWith('concat(', $literal);
        $this->assertCount(1, $doc->query('//label[@for='.$literal.']'));
    }

    public function test_style_elements_apply_the_screen_media_predicate(): void
    {
        $doc = HtmlDocument::fromHtml('<html><head>'
            .'<style>a{}</style>'
            .'<style media="print">b{}</style>'
            .'<style media="not screen">c{}</style>'
            .'<style media="(min-width: 768px)">d{}</style>'
            .'<style media="only screen and (max-width: 600px)">e{}</style>'
            .'<style media="print, screen">f{}</style>'
            .'<style media="SCREEN">g{}</style>'
            .'<style media="speech">h{}</style>'
            .'</head><body></body></html>');

        $this->assertSame(['a{}', 'd{}', 'e{}', 'f{}', 'g{}'], array_map(fn ($style) => $style->textContent, $doc->styleElements()));
        $this->assertSame(['a{}', 'd{}', 'e{}', 'f{}', 'g{}'], $doc->styleSheets());
    }

    public function test_media_applies_to_screen(): void
    {
        $this->assertTrue(HtmlDocument::mediaAppliesToScreen(''));
        $this->assertTrue(HtmlDocument::mediaAppliesToScreen('all'));
        $this->assertTrue(HtmlDocument::mediaAppliesToScreen('screen and (min-width: 40em)'));
        $this->assertTrue(HtmlDocument::mediaAppliesToScreen('(prefers-reduced-motion: reduce)'));
        $this->assertTrue(HtmlDocument::mediaAppliesToScreen('not print'));
        $this->assertFalse(HtmlDocument::mediaAppliesToScreen('print'));
        $this->assertFalse(HtmlDocument::mediaAppliesToScreen('not screen'));
        $this->assertFalse(HtmlDocument::mediaAppliesToScreen('not all and (monochrome)'));
    }

    public function test_style_elements_inside_template_or_noscript_never_apply(): void
    {
        $doc = HtmlDocument::fromHtml('<html><head><style>a{}</style><noscript><style>b{}</style></noscript></head>'
            .'<body><template><style>c{}</style></template><div><style>d{}</style></div></body></html>');

        $this->assertSame(['a{}', 'd{}'], $doc->styleSheets());
    }

    public function test_xpath_literal_is_callable_statically(): void
    {
        $this->assertSame("'a'", HtmlDocument::xpathLiteral('a'));
        $this->assertSame("'a'", HtmlDocument::fromHtml('<p>x</p>')->xpathLiteral('a'));
    }

    public function test_unknown_html5_void_elements_do_not_swallow_their_siblings(): void
    {
        $doc = HtmlDocument::fromHtml('<html><body><video id="v"><source id="s" src="a.webm"><track id="t1" kind="captions"><track id="t2" kind="descriptions"></video>'
            .'<p id="p">Lorem<wbr>ipsum</p><embed id="e" src="x.swf"><p id="after">x</p></body></html>');
        $byId = $doc->elementsById();

        foreach (['s', 't1', 't2'] as $id) {
            $this->assertSame('video', $byId[$id]->parentNode->nodeName, $id);
        }

        $this->assertSame('body', $byId['after']->parentNode->nodeName);
        $this->assertSame('Loremipsum', $byId['p']->textContent);
        $this->assertCount(1, $doc->query('//track[@id="t1"]'));
    }

    public function test_css_parser_is_parsed_once_and_memoised_per_document(): void
    {
        $document = HtmlDocument::fromHtml('<html><head><style>p { color: red }</style></head><body><p>x</p></body></html>');
        $other = HtmlDocument::fromHtml('<html><head><style>p { color: red }</style></head><body><p>x</p></body></html>');

        $this->assertSame($document->cssParser(), $document->cssParser());
        $this->assertNotSame($document->cssParser(), $other->cssParser());
        $this->assertSame(['p'], array_column($document->cssParser()->rules(), 'selector'));
    }

    public function test_void_element_closing_leaves_scripts_styles_and_comments_alone(): void
    {
        $script = 'var html = "<source src=a.mp4><track kind=captions>";';
        $doc = HtmlDocument::fromHtml('<html><head><style>/* <wbr> */ .x { content: "<embed>" }</style></head><body>'
            .'<!-- <source src="old.mp4"> --><script>'.$script.'</script>'
            .'<video id="v"><source id="s" src="a.webm"><track id="t" kind="captions"></video><p id="after">x</p></body></html>');
        $byId = $doc->elementsById();

        $this->assertSame($script, $doc->query('//script')[0]->textContent);
        $this->assertSame('/* <wbr> */ .x { content: "<embed>" }', $doc->styleSheets()[0]);
        $this->assertSame(' <source src="old.mp4"> ', $doc->xpath()->query('//comment()')->item(0)->nodeValue);
        $this->assertSame('video', $byId['t']->parentNode->nodeName);
        $this->assertSame('body', $byId['after']->parentNode->nodeName);
    }

    public function test_custom_elements_named_like_raw_text_elements_are_not_raw_text(): void
    {
        $doc = HtmlDocument::fromHtml('<html><body><script-loader><video id="v"><source id="s" src="a.webm"><track id="t" kind="captions"></video></script-loader>'
            .'<style-guide><p id="p">x</p></style-guide><script>var x = 1;</script><style>p { color: red }</style></body></html>');
        $byId = $doc->elementsById();

        $this->assertSame('video', $byId['t']->parentNode->nodeName, 'the source inside <script-loader> is closed');
        $this->assertSame('video', $byId['s']->parentNode->nodeName);
    }

    public function test_deeply_nested_markup_keeps_later_elements(): void
    {
        $doc = HtmlDocument::fromHtml(str_repeat('<div>', 300).'<img src=a.png>'.str_repeat('</div>', 300).'<img src=b.png>');

        $this->assertCount(2, $doc->query('//img'));
        $this->assertLessThanOrEqual(HtmlDocument::MAX_DEPTH, $this->maxDepth($doc));
        $this->assertContains('Nesting deeper than 256 levels was flattened; the structure below that depth is approximate.', $doc->warnings());
    }

    public function test_markup_nested_deeper_than_its_depth_bound_is_flattened_without_crashing(): void
    {
        // libxml ignores </b> under an open <div>, so every repetition nests one level deeper while the per-name
        // depth bound stays at 2: on libxml 2.9 the parser builds 50 000 levels, which are unwrapped deepest first.
        $deep = str_repeat('<b><div></b></div>', 50000).'<img src=a.png>';
        $doc = HtmlDocument::fromHtml('<html><body><p>kept</p>'.$deep.'</body></html>');
        $ignored = HtmlDocument::fromHtml('<html><body><p>kept</p><b data-chatbase>'.$deep.'</b></body></html>', ['ignoredSelectors' => ['[data-chatbase]']]);

        $this->assertLessThanOrEqual(HtmlDocument::MAX_DEPTH, $this->maxDepth($doc));
        $this->assertSame([], $ignored->query('//img'));
        $this->assertSame([], $ignored->query('//b'));
        $this->assertCount(1, $ignored->query('//p'));
    }

    public function test_an_ignored_element_with_a_deep_subtree_is_removed_without_crashing(): void
    {
        $doc = HtmlDocument::fromHtml('<html><body><div data-chatbase></div><p>kept</p></body></html>');
        $chain = $doc->dom()->createElement('div');

        // Built from the inside out: appendChild() walks the parent's ancestors.
        for ($i = 1; $i < 100000; $i++) {
            $outer = $doc->dom()->createElement('div');
            $outer->appendChild($chain);
            $chain = $outer;
        }

        $doc->query('//div')[0]->appendChild($chain);
        unset($chain, $outer);

        $this->assertSame(1, $doc->removeMatching(['[data-chatbase]']));
        $this->assertSame([], $doc->query('//div'));
        $this->assertSame('kept', $doc->query('//p')[0]->textContent);
    }

    private function maxDepth(HtmlDocument $doc): int
    {
        $max = 0;
        $stack = [[$doc->root(), 1]];

        while ($stack !== []) {
            [$node, $depth] = array_pop($stack);
            $max = max($max, $depth);

            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement) {
                    $stack[] = [$child, $depth + 1];
                }
            }
        }

        return $max;
    }

    public function test_leading_bom_is_ignored(): void
    {
        $doc = HtmlDocument::fromHtml("\xEF\xBB\xBF<!doctype html><html lang=de><head><title>Über uns</title></head><body><p>x</p></body></html>");

        $this->assertSame('de', $doc->root()->getAttribute('lang'));
        $this->assertFalse($doc->isFragment());
        $this->assertSame('Über uns', $doc->query('//title')[0]->textContent);
    }

    /** @return array<string, array{string}> */
    public static function documentsWithoutHtmlTag(): array
    {
        return [
            'doctype' => ['<!doctype html><title>T</title><body><p>x</p>'],
            'head' => ['<head><title>T</title></head><body>x</body>'],
            'comment first' => ['<!-- c --><body><p>x</p></body>'],
        ];
    }

    #[DataProvider('documentsWithoutHtmlTag')]
    public function test_document_without_html_tag_is_a_document(string $html): void
    {
        $this->assertFalse(HtmlDocument::fromHtml($html)->isFragment());
    }

    public function test_late_utf8_meta_charset_is_not_mojibake(): void
    {
        $doc = HtmlDocument::fromHtml('<html><head><title>Über uns</title><meta charset="utf-8"></head><body>x</body></html>');

        $this->assertSame('Über uns', $doc->query('//title')[0]->textContent);
    }

    /** @return array<string, array{string}> */
    public static function legacyCharsets(): array
    {
        return ['latin1' => ['iso-8859-1'], 'windows-1252' => ['windows-1252']];
    }

    #[DataProvider('legacyCharsets')]
    public function test_declared_latin1_document_is_still_decoded(string $charset): void
    {
        $doc = HtmlDocument::fromHtml("<html><head><meta charset=\"$charset\"><title>\xDCber</title></head><body>x</body></html>");

        $this->assertSame('Über', $doc->query('//title')[0]->textContent);
    }

    public function test_encoding_hint_leaves_no_node(): void
    {
        $doc = HtmlDocument::fromHtml('<html><body><!-- mine --><p>Über</p></body></html>');

        $comments = $doc->xpath()->query('//comment()');
        $this->assertCount(1, $comments);
        $this->assertSame(' mine ', $comments->item(0)->data);
        $this->assertSame(0, $doc->xpath()->query('//processing-instruction()')->length);
    }

    public function test_parse_huge_only_applies_to_bounded_input(): void
    {
        $deep = str_repeat('<div>', 300).'<img src=a.png>'.str_repeat('</div>', 300).'<img src=b.png>';

        $this->assertCount(2, HtmlDocument::fromHtml($deep)->query('//img'));

        $oversized = HtmlDocument::fromHtml('<img src=first.png><!--'.str_repeat('x', 1048576).'-->'.$deep);

        $this->assertCount(1, $oversized->query('//img'));
        $this->assertContains('The document is nested too deeply for the parser; content after that point was not analyzed.', $oversized->warnings());
    }

    public function test_bom_only_input_is_empty(): void
    {
        $this->assertTrue(HtmlDocument::fromHtml("\xEF\xBB\xBF")->isEmpty());
        $this->assertTrue(HtmlDocument::fromHtml("\xEF\xBB\xBF \n")->isEmpty());
    }

    public function test_output_before_the_doctype_still_makes_a_document(): void
    {
        $doc = HtmlDocument::fromHtml("<br />\n<b>Deprecated</b>: notice <br />\n<!DOCTYPE html><html><head><title>T</title></head><body><p>x</p></body></html>");

        $this->assertFalse($doc->isFragment());
        $this->assertContains('language.missing_lang', array_map(fn ($v) => $v->key, app(Bfsg::class)->analyze("<br />\n<!DOCTYPE html><html><head><title>T</title></head><body><p>x</p></body></html>")->all()));
    }

    /** @return array<string, array{string, bool}> */
    public static function fragmentOrDocument(): array
    {
        return [
            'custom body element' => ['<body-text>x</body-text>', true],
            'custom head element' => ['<head-line>x</head-line>', true],
            'header first' => ['<header><p>x</p></header>', true],
            'big leading comment' => ['<!--'.str_repeat('x', 1048576).'--><!doctype html><title>T</title><p>x</p>', false],
        ];
    }

    #[DataProvider('fragmentOrDocument')]
    public function test_fragment_detection_edge_cases(string $html, bool $fragment): void
    {
        $this->assertSame($fragment, HtmlDocument::fromHtml($html)->isFragment());
    }

    /** @return array<string, array{string}> */
    public static function otherCharsetMentions(): array
    {
        return [
            'accept-charset' => ['<form accept-charset="ISO-8859-1"><label>Straße</label></form>'],
            'script charset' => ['<script src=a.js charset="iso-8859-1"></script><p>Straße</p>'],
            'js string' => ['<script>var s = "charset=ISO-8859-1";</script><p>Straße</p>'],
        ];
    }

    #[DataProvider('otherCharsetMentions')]
    public function test_charset_mentions_that_are_not_declarations_do_not_suppress_utf8(string $html): void
    {
        $doc = HtmlDocument::fromHtml('<html><body>'.$html.'</body></html>');

        $this->assertStringContainsString('Straße', $doc->body()->textContent);
    }

    public function test_http_equiv_content_type_is_a_declaration(): void
    {
        $doc = HtmlDocument::fromHtml('<html><head><meta content="text/html;charset=iso-8859-1" http-equiv="Content-Type"><title>Über</title></head><body>x</body></html>');

        $title = $doc->query('//title')[0]->textContent;

        // The declared latin1 is followed, so the UTF-8 bytes of "Ü" come out as mojibake ("Ã" plus a C1 control or "œ").
        $this->assertNotSame('Über', $title);
        $this->assertStringStartsWith('Ã', $title);
    }

    public function test_charset_in_another_meta_attribute_is_not_a_declaration(): void
    {
        $doc = HtmlDocument::fromHtml('<html><head><meta name="description" content="Why charset=latin1 breaks umlauts"><title>Über uns</title></head><body>x</body></html>');

        $this->assertSame('Über uns', $doc->query('//title')[0]->textContent);
    }

    public function test_spaced_charset_attribute_is_recognised(): void
    {
        $doc = HtmlDocument::fromHtml('<html><head><meta charset = " utf-8"><title>Über</title></head><body>x</body></html>');

        $this->assertSame('Über', $doc->query('//title')[0]->textContent);
    }

    #[Group('performance')]
    public function test_charset_regex_is_linear(): void
    {
        $start = microtime(true);
        $doc = HtmlDocument::fromHtml('<html><head><meta charset='.str_repeat(' ', 1048576).'><title>Über</title></head><body>x</body></html>');

        $this->assertLessThan(PerformanceBudget::seconds(0.5), microtime(true) - $start);
        $this->assertNotEmpty($doc->query('//title'));
    }

    public function test_ignored_selectors_apply_before_flattening(): void
    {
        $html = str_repeat('<div>', 280).'<div class="skip"><img src=a.png></div><img src=b.png>'.str_repeat('</div>', 280);
        $doc = HtmlDocument::fromHtml($html, ['ignoredSelectors' => ['.skip']]);

        $this->assertCount(1, $doc->query('//img'));
    }

    #[Group('performance')]
    public function test_deep_chains_stay_within_twice_the_time_of_shallow_ones(): void
    {
        $chain = fn (int $depth) => str_repeat('<div>', $depth).'<img src=a.png>'.str_repeat('</div>', $depth);
        $deep = str_repeat($chain(5000), 4);
        $shallow = str_repeat($chain(200), 100);
        $bfsg = app(Bfsg::class);

        $start = microtime(true);
        $bfsg->analyze($shallow);
        $shallowTime = microtime(true) - $start;

        $start = microtime(true);
        $bfsg->analyze($deep);
        $deepTime = microtime(true) - $start;

        $this->assertLessThan(max(PerformanceBudget::seconds(2 * $shallowTime), PerformanceBudget::seconds(0.5)), $deepTime);
    }

    /** A private copy of the selector loop as it was before the per-parent index (3.2.0). */
    private static function legacySelector(DOMElement $element): string
    {
        $parts = [];

        for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
            $index = 1;

            for ($sibling = $node->previousSibling; $sibling !== null; $sibling = $sibling->previousSibling) {
                if ($sibling instanceof DOMElement && $sibling->nodeName === $node->nodeName) {
                    $index++;
                }
            }

            $parts[] = $node->nodeName.'['.$index.']';
        }

        return '/'.implode('/', array_reverse($parts));
    }

    public function test_selector_paths_are_unchanged(): void
    {
        $html = '<!DOCTYPE html><html lang="en"><head><title>T</title></head><body>'
            .'<p class="skip">gone</p><p>one</p> text <!-- c --><div class="skip"></div><div id="a"><span>x</span> y <b>b</b><span>z</span><!-- c --><span>w</span></div>'
            .'<ul><li>1<ul><li>1.1</li><li class="skip">1.2</li><li>1.3</li></ul></li><li>2</li><li class="skip">3</li><li>4</li></ul>'
            .'<p>two</p><svg viewBox="0 0 1 1"><linearGradient id="g"/><linearGradient id="h"/><path d="M0 0"/><PATH d="M1 1"/></svg>'
            .'<math><mi>x</mi><mo>+</mo><mi>y</mi></math><p>three</p></body></html>';

        foreach ([[], ['.skip']] as $ignored) {
            $doc = HtmlDocument::fromHtml($html, ['ignoredSelectors' => $ignored]);
            $elements = $doc->query('//*');
            $this->assertGreaterThan(20, count($elements));

            // ask in reverse document order first, so the first call for each parent is for a late sibling
            foreach (array_reverse($elements) as $element) {
                $this->assertSame(self::legacySelector($element), $doc->selectorFor($element));
            }

            foreach ($elements as $element) {
                $this->assertSame(self::legacySelector($element), $doc->selectorFor($element));
                $this->assertSame($element, $doc->query($doc->selectorFor($element))[0]);
            }
        }
    }

    public function test_selector_paths_follow_a_tree_that_changed_after_the_first_call(): void
    {
        $doc = HtmlDocument::fromHtml('<div><p class="x">a</p><p>b</p><p>c</p></div>');
        $last = $doc->query('//p')[2];

        $this->assertSame('/div[1]/p[3]', $doc->selectorFor($last));

        $doc->removeMatching(['.x']);

        $this->assertSame('/div[1]/p[2]', $doc->selectorFor($last));
        $this->assertSame(self::legacySelector($last), $doc->selectorFor($last));
    }

    #[Group('performance')]
    public function test_selectors_of_many_sibling_findings_stay_in_budget(): void
    {
        $count = 20000;
        $pages = [
            'one parent' => '<main>'.str_repeat('<button></button>', $count).'</main>',
            '200 parents' => '<main>'.str_repeat('<div>'.str_repeat('<button></button>', intdiv($count, 200)).'</div>', 200).'</main>',
        ];

        foreach ($pages as $name => $body) {
            $html = '<!DOCTYPE html><html lang="en"><head><title>Siblings</title></head><body>'.$body.'</body></html>';
            $this->assertLessThan(500000, strlen($html));

            $start = microtime(true);
            $result = (new Bfsg)->analyze($html, ['ignoredSelectors' => []]);
            $elapsed = microtime(true) - $start;

            $selectors = array_map(fn ($violation) => $violation->selector, $result->forAnalyzer('forms'));
            $selectors = array_values(array_filter($selectors));

            $this->assertCount($count, $selectors, $name);
            $this->assertLessThan(PerformanceBudget::seconds(3.0), $elapsed, sprintf('%s: analysis took %.2f s', $name, $elapsed));

            if ($name === 'one parent') {
                $this->assertContains('/html[1]/body[1]/main[1]/button[1]', $selectors);
                $this->assertContains('/html[1]/body[1]/main[1]/button[20000]', $selectors);
            } else {
                $this->assertContains('/html[1]/body[1]/main[1]/div[1]/button[1]', $selectors);
                $this->assertContains('/html[1]/body[1]/main[1]/div[200]/button[100]', $selectors);
            }
        }
    }
}
