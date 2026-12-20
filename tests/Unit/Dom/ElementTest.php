<?php

namespace ItsJustVita\LaravelBfsg\Tests\Unit\Dom;

use DOMElement;
use ItsJustVita\LaravelBfsg\Dom\Element;
use ItsJustVita\LaravelBfsg\Dom\HtmlDocument;
use ItsJustVita\LaravelBfsg\Dom\Text;
use ItsJustVita\LaravelBfsg\Tests\Support\PerformanceBudget;
use ItsJustVita\LaravelBfsg\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

class ElementTest extends TestCase
{
    private function el(string $html, string $xpath = '//*[@data-t]'): DOMElement
    {
        return HtmlDocument::fromHtml('<html><body>'.$html.'</body></html>')->query($xpath)[0];
    }

    public function test_describe_uses_tag_id_and_up_to_two_classes(): void
    {
        $this->assertSame('img#hero.banner.wide', Element::describe($this->el('<img data-t id="hero" class="banner  wide extra">')));
        $this->assertSame('p', Element::describe($this->el('<p data-t>x</p>')));
        $this->assertSame('a.btn', Element::describe($this->el('<a data-t class="btn" href="/">x</a>')));
    }

    public function test_snippet_is_normalized_and_truncated(): void
    {
        $el = $this->el("<p data-t class=\"x\">\n   Hello\n   <b>world</b>  </p>");
        $this->assertSame('<p data-t class="x"> Hello <b>world</b> </p>', Element::snippet($el));

        $long = $this->el('<p data-t>'.str_repeat('ü', 200).'</p>');
        $snippet = Element::snippet($long, 50);
        $this->assertLessThanOrEqual(50, mb_strlen($snippet));
        $this->assertTrue(mb_check_encoding($snippet, 'UTF-8'));
    }

    public function test_own_text_versus_text(): void
    {
        $el = $this->el('<li data-t style="color:#aaa"> Menu <a href="/">Impressum</a> </li>');

        $this->assertSame('Menu', Element::ownText($el));
        $this->assertSame('Menu Impressum', Element::text($el));
    }

    public function test_hidden_detection(): void
    {
        $this->assertTrue(Element::isHidden($this->el('<p data-t hidden>x</p>')));
        $this->assertTrue(Element::isHidden($this->el('<div aria-hidden="true"><p data-t>x</p></div>')));
        $this->assertTrue(Element::isHidden($this->el('<p data-t style="display: none">x</p>')));
        $this->assertTrue(Element::isHidden($this->el('<div style="visibility:hidden"><p data-t>x</p></div>')));
        $this->assertTrue(Element::isHidden($this->el('<template><p data-t>x</p></template>')));
        $this->assertTrue(Element::isHidden($this->el('<noscript><p data-t>x</p></noscript>')));
        $this->assertFalse(Element::isHidden($this->el('<p data-t aria-hidden="false">x</p>')));
        $this->assertFalse(Element::isHidden($this->el('<p data-t class="d-none">x</p>')), 'classes are not interpreted');
    }

    public function test_class_tokens_and_enum_attr(): void
    {
        $el = $this->el('<div data-t class="alert  alert-success yellow" scope="COL">x</div>');

        $this->assertSame(['alert', 'alert-success', 'yellow'], Element::classTokens($el));
        $this->assertTrue(Element::hasClassToken($el, 'alert'));
        $this->assertFalse(Element::hasClassToken($el, 'owl'), 'substring of "yellow" must not match');
        $this->assertSame('col', Element::enumAttr($el, 'scope'));
        $this->assertSame('', Element::enumAttr($el, 'missing'));
        $this->assertNull(Element::attr($el, 'missing'));
        $this->assertSame('COL', Element::attr($el, 'scope'));
    }

    public function test_roles_and_tabindex(): void
    {
        $this->assertSame(['none', 'presentation'], Element::roles($this->el('<table data-t role=" none  presentation ">')));
        $this->assertSame([], Element::roles($this->el('<div data-t role="">')));
        $this->assertSame([], Element::roles($this->el('<div data-t>')));
        $this->assertSame(-1, Element::tabindex($this->el('<div data-t tabindex="-1">')));
        $this->assertNull(Element::tabindex($this->el('<div data-t tabindex="abc">')));
        $this->assertNull(Element::tabindex($this->el('<div data-t>')));
    }

    public function test_interactive_focusable_and_disabled(): void
    {
        $this->assertTrue(Element::isNativelyInteractive($this->el('<a data-t href="/">x</a>')));
        $this->assertFalse(Element::isNativelyInteractive($this->el('<a data-t>x</a>')));
        $this->assertTrue(Element::isNativelyInteractive($this->el('<input data-t type="text">')));
        $this->assertFalse(Element::isNativelyInteractive($this->el('<input data-t type="hidden">')));
        $this->assertTrue(Element::isNativelyInteractive($this->el('<summary data-t>x</summary>')));
        $this->assertTrue(Element::isNativelyInteractive($this->el('<div data-t contenteditable="true">x</div>')));

        $this->assertTrue(Element::isFocusable($this->el('<button data-t>x</button>')));
        $this->assertFalse(Element::isFocusable($this->el('<button data-t disabled>x</button>')));
        $this->assertFalse(Element::isFocusable($this->el('<fieldset disabled><button data-t>x</button></fieldset>')));
        $this->assertFalse(Element::isFocusable($this->el('<button data-t tabindex="-1">x</button>')));
        $this->assertTrue(Element::isFocusable($this->el('<div data-t tabindex="0">x</div>')));
        $this->assertFalse(Element::isFocusable($this->el('<div data-t>x</div>')));
        $this->assertTrue(Element::isDisabled($this->el('<fieldset disabled><input data-t></fieldset>')));
    }

    public function test_is_focusable_rules(): void
    {
        $this->assertTrue(Element::isFocusable($this->el('<a data-t href="/">x</a>')));
        $this->assertFalse(Element::isFocusable($this->el('<a data-t>x</a>')));
        $this->assertTrue(Element::isFocusable($this->el('<map><area data-t href="/"></map>')));
        $this->assertTrue(Element::isFocusable($this->el('<input data-t type="text">')));
        $this->assertFalse(Element::isFocusable($this->el('<input data-t type="hidden">')));
        $this->assertTrue(Element::isFocusable($this->el('<select data-t></select>')));
        $this->assertTrue(Element::isFocusable($this->el('<textarea data-t></textarea>')));
        $this->assertFalse(Element::isFocusable($this->el('<textarea data-t disabled></textarea>')));
        $this->assertTrue(Element::isFocusable($this->el('<details><summary data-t>x</summary>y</details>')));
        $this->assertFalse(Element::isFocusable($this->el('<details><p>a</p><summary data-t>x</summary></details>')));
        $this->assertFalse(Element::isFocusable($this->el('<div><summary data-t>x</summary></div>')));
        $this->assertTrue(Element::isFocusable($this->el('<iframe data-t></iframe>')));
        $this->assertTrue(Element::isFocusable($this->el('<audio data-t controls></audio>')));
        $this->assertFalse(Element::isFocusable($this->el('<video data-t></video>')));
        $this->assertTrue(Element::isFocusable($this->el('<div data-t contenteditable>x</div>')));
        $this->assertFalse(Element::isFocusable($this->el('<div data-t contenteditable="false">x</div>')));
        $this->assertTrue(Element::isFocusable($this->el('<div data-t tabindex="3">x</div>')));
        $this->assertFalse(Element::isFocusable($this->el('<div data-t tabindex="-1">x</div>')));
    }

    public function test_is_focusable_is_false_when_hidden_inert_or_in_a_template(): void
    {
        $this->assertFalse(Element::isFocusable($this->el('<button data-t hidden>x</button>')));
        $this->assertFalse(Element::isFocusable($this->el('<div hidden><button data-t>x</button></div>')));
        $this->assertFalse(Element::isFocusable($this->el('<div inert><button data-t>x</button></div>')));
        $this->assertFalse(Element::isFocusable($this->el('<button data-t inert>x</button>')));
        $this->assertFalse(Element::isFocusable($this->el('<template><button data-t>x</button></template>')));
    }

    public function test_is_focusable_only_by_script(): void
    {
        $this->assertTrue(Element::isFocusableOnlyByScript($this->el('<main data-t tabindex="-1">x</main>')));
        $this->assertTrue(Element::isFocusableOnlyByScript($this->el('<button data-t tabindex="-1">x</button>')));
        $this->assertFalse(Element::isFocusableOnlyByScript($this->el('<div data-t tabindex="0">x</div>')));
        $this->assertFalse(Element::isFocusableOnlyByScript($this->el('<div data-t>x</div>')));
        $this->assertFalse(Element::isFocusableOnlyByScript($this->el('<div hidden data-t tabindex="-1">x</div>')));
        $this->assertFalse(Element::isFocusableOnlyByScript($this->el('<button data-t tabindex="-1" disabled>x</button>')));
    }

    public function test_previous_element_and_closest(): void
    {
        $doc = HtmlDocument::fromHtml('<html><body><label><span>Name</span> <input id="i"></label></body></html>');
        $input = $doc->query('//input')[0];

        $this->assertSame('span', Element::previousElement($input)->nodeName);
        $this->assertSame('label', Element::closest($input, 'label')->nodeName);
        $this->assertNull(Element::closest($input, 'form'));
        $this->assertSame('input', Element::tag($input));
    }

    public function test_hidden_style_must_be_a_whole_declaration(): void
    {
        $this->assertTrue(Element::isHidden($this->el('<p data-t style="color:red; display : none !important">x</p>')));
        $this->assertTrue(Element::isHidden($this->el('<p data-t style="VISIBILITY:HIDDEN">x</p>')));
        $this->assertFalse(Element::isHidden($this->el('<p data-t style="--display:none">x</p>')));
        $this->assertFalse(Element::isHidden($this->el('<p data-t style="display: none-ish">x</p>')));
        $this->assertFalse(Element::isHidden($this->el('<p data-t style="content-visibility: hidden">x</p>')));
    }

    public function test_not_rendered_ignores_aria_hidden(): void
    {
        $this->assertFalse(Element::isNotRendered($this->el('<div aria-hidden="true"><a data-t href="/">x</a></div>')));
        $this->assertTrue(Element::isHidden($this->el('<div aria-hidden="TRUE"><a data-t href="/">x</a></div>')));
        $this->assertTrue(Element::isNotRendered($this->el('<div hidden><a data-t href="/">x</a></div>')));
        $this->assertTrue(Element::isNotRendered($this->el('<div style="display:none"><a data-t href="/">x</a></div>')));
    }

    public function test_idrefs_split_on_any_whitespace(): void
    {
        $this->assertSame(['a', 'b', 'c'], Element::idrefs($this->el("<p data-t aria-describedby=\" a\tb\n c \">x</p>"), 'aria-describedby'));
        $this->assertSame([], Element::idrefs($this->el('<p data-t>x</p>'), 'aria-describedby'));
    }

    public function test_snippet_stops_serializing_large_subtrees(): void
    {
        $document = HtmlDocument::fromHtml('<html lang="en"><body class="page">'.str_repeat('<div class="row"><p>Paragraph text</p></div>', 60000).'</body></html>');
        $body = $document->body();

        $snippet = Element::snippet($body);

        $this->assertStringStartsWith('<body class="page"><div class="row"><p>Paragraph text</p></div>', $snippet);
        $this->assertSame(120, mb_strlen($snippet));
        $this->assertSame(Text::truncate(Text::normalize((string) $document->dom()->saveHTML($body)), 120), $snippet);
    }

    #[Group('performance')]
    public function test_snippet_of_a_large_subtree_stays_within_the_time_budget(): void
    {
        $document = HtmlDocument::fromHtml('<html lang="en"><body class="page">'.str_repeat('<div class="row"><p>Paragraph text</p></div>', 60000).'</body></html>');
        $body = $document->body();

        $start = microtime(true);
        Element::snippet($body);
        $elapsed = microtime(true) - $start;

        $this->assertLessThan(PerformanceBudget::seconds(0.05), $elapsed, sprintf('snippet took %.3f s', $elapsed));
    }

    public function test_a_cut_snippet_ends_with_an_ellipsis_and_closes_nothing_after_the_cut(): void
    {
        $html = '<div data-t>';

        for ($level = 1; $level <= 30; $level++) {
            $html .= "\n".str_repeat(' ', 40).'<div>';
        }

        $snippet = Element::snippet($this->el($html.'Deep text'.str_repeat('</div>', 31)));

        $this->assertStringStartsWith('<div data-t> <div> <div>', $snippet);
        $this->assertStringEndsWith('…', $snippet);
        $this->assertLessThanOrEqual(120, mb_strlen($snippet));
        $this->assertSame(0, substr_count($snippet, '</div>'), 'no element is closed once its content was cut');
    }

    public function test_snippet_of_small_elements_equals_the_full_serialization(): void
    {
        foreach (['<img data-t src="a.jpg" alt="">', '<input data-t type="checkbox" checked disabled>', '<p data-t>a &amp; b <br> c</p>', '<a data-t href="/x?a=1&amp;b=2">x</a>', '<table data-t><tr><td>1</td></tr></table>'] as $html) {
            $element = $this->el($html);

            $this->assertSame(Text::truncate(Text::normalize((string) $element->ownerDocument->saveHTML($element)), 120), Element::snippet($element), $html);
        }
    }

    public function test_has_any_class_token_is_case_insensitive_and_whole_token(): void
    {
        $element = $this->el('<div data-t class="Alert  alert-success">x</div>');

        $this->assertTrue(Element::hasAnyClassToken($element, ['toast', 'alert']));
        $this->assertTrue(Element::hasAnyClassToken($element, ['ALERT-SUCCESS']));
        $this->assertFalse(Element::hasAnyClassToken($element, ['success', 'aler']));
        $this->assertFalse(Element::hasAnyClassToken($this->el('<div data-t>x</div>'), ['alert']));
    }

    public function test_binds_knows_the_three_binding_prefixes(): void
    {
        foreach ([':aria-label', 'x-bind:aria-label', 'v-bind:aria-label'] as $name) {
            $this->assertTrue(Element::binds($this->el('<button data-t '.$name.'="x"></button>'), 'aria-label'), $name);
        }
    }

    public function test_binds_accepts_modifiers_and_ignores_case(): void
    {
        $this->assertTrue(Element::binds($this->el('<button data-t :aria-label.attr="x"></button>'), 'aria-label'));
        $this->assertTrue(Element::binds($this->el('<button data-t v-bind:aria-label.attr.prop="x"></button>'), 'aria-label'));
        $this->assertTrue(Element::binds($this->el('<button data-t X-BIND:ARIA-LABEL="x"></button>'), 'aria-label'));
        $this->assertTrue(Element::binds($this->el('<button data-t :aria-label="x"></button>'), 'Aria-Label'));
    }

    public function test_an_argument_less_spread_binding_binds_every_attribute(): void
    {
        $this->assertTrue(Element::binds($this->el('<button data-t x-bind="trigger"></button>'), 'aria-label'));
        $this->assertTrue(Element::binds($this->el('<img data-t v-bind="attrs">'), 'alt'));
        $this->assertFalse(Element::binds($this->el('<img data-t x-binding="attrs">'), 'alt'));
    }

    public function test_binds_ignores_static_attributes_handlers_and_other_names(): void
    {
        $cases = [
            '<button data-t aria-label="x"></button>' => 'a static attribute is not bound',
            '<button data-t x-on:aria-label="x"></button>' => 'x-on: is a handler',
            '<button data-t @aria-label="x"></button>' => '@ is rewritten to x-on:',
            '<button data-t :class="x"></button>' => 'another attribute',
            '<button data-t :aria-labelledby="x"></button>' => 'a longer name with the same start',
            '<button data-t :aria-labelx.attr="x"></button>' => 'a longer name before a modifier',
            '<button data-t data-bind:aria-label="x"></button>' => 'not a binding prefix',
            '<button data-t wire:model="aria-label"></button>' => 'a Livewire directive',
            '<button data-t :="x"></button>' => 'no attribute name',
        ];

        foreach ($cases as $html => $reason) {
            $this->assertFalse(Element::binds($this->el($html), 'aria-label'), $reason);
        }
    }

    public function test_has_bound_content(): void
    {
        foreach (['x-text', 'x-html', 'v-text', 'v-html', 'wire:text', 'WIRE:TEXT'] as $name) {
            $this->assertTrue(Element::hasBoundContent($this->el('<h2 data-t '.$name.'="t"></h2>')), $name);
        }

        foreach (['x-for', 'x-if', 'v-for', 'v-if'] as $name) {
            $this->assertTrue(Element::hasBoundContent($this->el('<ul data-t><template '.$name.'="t"><li>x</li></template></ul>')), $name);
        }
    }

    public function test_other_directives_and_templates_are_no_bound_content(): void
    {
        $cases = [
            '<h2 data-t x-show="t"></h2>' => 'visibility',
            '<h2 data-t wire:model="t"></h2>' => 'a Livewire model',
            '<h2 data-t :text="t"></h2>' => 'a bound attribute named text',
            '<h2 data-t x-on:text="t"></h2>' => 'a handler',
            '<h2 data-t x-texts="t"></h2>' => 'a longer name',
            '<ul data-t><template><li>x</li></template></ul>' => 'a template without a directive',
            '<ul data-t><template x-teleport="body"><li>x</li></template></ul>' => 'a teleported template',
            '<ul data-t><li><template x-for="i in items"><b>x</b></template></li></ul>' => 'a template that is not a child',
            '<ul data-t><li x-for="i in items">x</li></ul>' => 'a directive on a child that is not a template',
        ];

        foreach ($cases as $html => $reason) {
            $this->assertFalse(Element::hasBoundContent($this->el($html)), $reason);
        }
    }

    public function test_binds_content_and_rendering_templates_are_the_two_halves_of_bound_content(): void
    {
        $this->assertTrue(Element::bindsContent($this->el('<p data-t x-text="t"></p>')));
        $this->assertFalse(Element::bindsContent($this->el('<ul data-t><template x-for="i in items"><li>x</li></template></ul>')));
        $this->assertTrue(Element::isRenderingTemplate($this->el('<template data-t x-if="t"><b>x</b></template>')));
        $this->assertFalse(Element::isRenderingTemplate($this->el('<template data-t><b>x</b></template>')));
        $this->assertFalse(Element::isRenderingTemplate($this->el('<div data-t x-for="i in items"></div>')), 'only a template renders its content');
    }

    public function test_hides_itself_looks_at_the_element_only(): void
    {
        $this->assertTrue(Element::hidesItself($this->el('<p data-t hidden>x</p>')));
        $this->assertTrue(Element::hidesItself($this->el('<p data-t style="display: none">x</p>')));
        $this->assertFalse(Element::hidesItself($this->el('<div hidden><p data-t>x</p></div>')));
        $this->assertFalse(Element::hidesItself($this->el('<template><p data-t>x</p></template>')));
        $this->assertTrue(Element::hidesItself($this->el('<template data-t><p>x</p></template>')), 'a template is not rendered');
        $this->assertTrue(Element::hidesItself($this->el('<noscript data-t><p>x</p></noscript>')));
    }

    public function test_declares_is_a_static_or_a_bound_attribute(): void
    {
        $this->assertTrue(Element::declares($this->el('<img data-t alt="">'), 'alt'));
        $this->assertTrue(Element::declares($this->el('<img data-t :alt="t">'), 'alt'));
        $this->assertTrue(Element::declares($this->el('<img data-t x-bind="attrs">'), 'alt'));
        $this->assertFalse(Element::declares($this->el('<img data-t :src="t">'), 'alt'));
    }
}
