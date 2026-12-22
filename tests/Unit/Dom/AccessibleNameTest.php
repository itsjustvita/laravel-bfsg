<?php

namespace ItsJustVita\LaravelBfsg\Tests\Unit\Dom;

use ItsJustVita\LaravelBfsg\Dom\AccessibleName;
use ItsJustVita\LaravelBfsg\Dom\HtmlDocument;
use ItsJustVita\LaravelBfsg\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class AccessibleNameTest extends TestCase
{
    private function nameOf(string $html, string $xpath = '//*[@data-t]'): string
    {
        $doc = HtmlDocument::fromHtml('<html><body>'.$html.'</body></html>');

        return AccessibleName::of($doc->query($xpath)[0], $doc);
    }

    public function test_aria_labelledby_wins_and_joins_references(): void
    {
        $this->assertSame('Vorname Pflichtfeld', $this->nameOf('<span id="a">Vorname</span><span id="b" hidden>Pflichtfeld</span><input data-t aria-labelledby="a  b" aria-label="ignored">'));
        $this->assertSame('fallback', $this->nameOf('<input data-t aria-labelledby="missing" aria-label="fallback">'));
    }

    public function test_unrendered_content_is_skipped_unless_reached_through_aria_labelledby(): void
    {
        $this->assertSame('', $this->nameOf('<button data-t><span hidden>X</span></button>'));
        $this->assertSame('Save', $this->nameOf('<button data-t>Save<span style="display: none">draft</span><span style="visibility:hidden">!</span></button>'));
        $this->assertSame('Main menu', $this->nameOf('<button data-t aria-labelledby="l"></button><span id="l" hidden>Main <span hidden>menu</span></span>'), 'aria-labelledby includes hidden text');
    }

    public function test_aria_label_then_title(): void
    {
        $this->assertSame('Suche', $this->nameOf('<input data-t aria-label=" Suche ">'));
        $this->assertSame('Suchbegriff', $this->nameOf('<input data-t type="search" title="Suchbegriff">'));
    }

    public function test_images_and_areas_use_alt(): void
    {
        $this->assertSame('Acme GmbH', $this->nameOf('<img data-t src="l.svg" alt="Acme GmbH">'));
        $this->assertSame('', $this->nameOf('<img data-t src="l.svg" alt="">'));
        $this->assertSame('', $this->nameOf('<img data-t src="l.svg">'));
        $this->assertSame('Zone', $this->nameOf('<map><area data-t href="#" alt="Zone"></map>'));
    }

    public function test_inputs_use_labels_and_values(): void
    {
        $this->assertSame('E-Mail', $this->nameOf('<label for="e">E-Mail</label><input data-t id="e">'));
        $this->assertSame('Nachricht', $this->nameOf('<label>Nachricht <textarea data-t></textarea></label>'));
        $this->assertSame('', $this->nameOf('<label for="x"></label><input data-t id="x">'), 'empty label is no name');
        $this->assertSame('Senden', $this->nameOf('<input data-t type="submit" value="Senden">'));
        $this->assertSame('Suchen', $this->nameOf('<input data-t type="image" src="go.png" alt="Suchen">'));
        $this->assertSame('E-Mail', $this->nameOf('<label for="o\'x">E-Mail</label><input data-t id="o\'x">'));
    }

    public function test_links_buttons_and_headings_use_content_including_descendant_names(): void
    {
        $this->assertSame('Read more', $this->nameOf('<a data-t href="/">Read <b>more</b></a>'));
        $this->assertSame('Acme GmbH', $this->nameOf('<a data-t href="/"><img src="logo.svg" alt="Acme GmbH"></a>'));
        $this->assertSame('', $this->nameOf('<a data-t href="https://twitter.com/x"><i class="fa fa-twitter"></i></a>'));
        $this->assertSame('Twitter', $this->nameOf('<a data-t href="/"><svg><title>Twitter</title></svg></a>'));
        $this->assertSame('Schließen', $this->nameOf('<button data-t><span aria-hidden="true">×</span><span class="sr-only">Schließen</span></button>'));
        $this->assertSame('Acme', $this->nameOf('<h1 data-t><a href="/"><img src="l.svg" alt="Acme"></a></h1>'));
        $this->assertSame('Menü öffnen', $this->nameOf('<button data-t><span aria-label="Menü öffnen"></span></button>'));
    }

    public function test_tables_figures_and_fieldsets(): void
    {
        $this->assertSame('Preise', $this->nameOf('<table data-t><caption>Preise</caption><tr><td>x</td></tr></table>'));
        $this->assertSame('Grafik', $this->nameOf('<figure data-t><img src="x" alt=""><figcaption>Grafik</figcaption></figure>'));
        $this->assertSame('Anrede', $this->nameOf('<fieldset data-t><legend>Anrede</legend></fieldset>'));
    }

    public function test_authored_name_ignores_content_and_native_sources(): void
    {
        $doc = HtmlDocument::fromHtml('<html><body><h2 id="t">Anmelden</h2>'
            .'<div role="dialog" aria-labelledby="t" id="a"><p>Inhalt</p></div>'
            .'<div role="dialog" id="b"><p>Inhalt</p></div>'
            .'<iframe id="c" title=" Karte "></iframe>'
            .'<section id="d" aria-label="Neuigkeiten"><h2>x</h2></section>'
            .'</body></html>');
        $byId = $doc->elementsById();

        $this->assertSame('Anmelden', AccessibleName::authored($byId['a'], $doc));
        $this->assertSame('', AccessibleName::authored($byId['b'], $doc));
        $this->assertSame('Inhalt', AccessibleName::of($byId['b'], $doc));
        $this->assertSame('Karte', AccessibleName::authored($byId['c'], $doc));
        $this->assertSame('Neuigkeiten', AccessibleName::authored($byId['d'], $doc));
    }

    public function test_label_for_names_a_button(): void
    {
        $this->assertSame('Remember me', $this->nameOf('<button data-t type="button" role="checkbox" aria-checked="false" id="remember"></button><label for="remember">Remember me</label>'));
        $this->assertSame('Save all', $this->nameOf('<button data-t id="b"></button><label for="b">Save all</label>'));
    }

    public function test_wrapping_label_names_a_switch_button(): void
    {
        $this->assertSame('Notifications', $this->nameOf('<label>Notifications <button data-t role="switch" aria-checked="true"></button></label>'));
    }

    public function test_aria_label_still_beats_the_label_on_a_button(): void
    {
        $this->assertSame('Aria', $this->nameOf('<button data-t id="b" aria-label="Aria">Content</button><label for="b">Label</label>'));
        $this->assertSame('Label', $this->nameOf('<button data-t id="b">Content</button><label for="b">Label</label>'), 'label element beats the subtree');
        $this->assertSame('Content', $this->nameOf('<button data-t id="b">Content</button>'));
    }

    public function test_wrapping_label_names_only_its_first_labelable_control(): void
    {
        $this->assertSame('Subscribe', $this->nameOf('<label>Email <input id="i"> <button data-t id="b">Subscribe</button></label>'));
        $this->assertSame('Notifications', $this->nameOf('<label><button data-t role="switch"></button> Notifications</label>'));
    }

    // The labeled control of a wrapping label (D6). These pass before and after the change.
    public function test_a_wrapping_label_still_names_its_labeled_control(): void
    {
        $this->assertSame('Name', $this->nameOf('<label>Name <input data-t></label>'));
        $this->assertSame('Name', $this->nameOf('<label for="a">Name <input data-t id="a"></label>'), 'for is the id of the wrapped control');
        $this->assertSame('I agree', $this->nameOf('<label><input data-t type="checkbox"> I agree</label>'), 'text after the control');
        $this->assertSame('Name', $this->nameOf('<label>Name <input type="hidden" name="n"><input data-t></label>'), 'a hidden input is not labelable');
        $this->assertSame('Name', $this->nameOf('<label>Name <my-x></my-x><input data-t></label>'), 'an unknown element is not labelable');
        $this->assertSame('Ext', $this->nameOf('<label>Wrap <input data-t id="a"></label><label for="a">Ext</label>'), 'a label for comes before the wrapping one');
        $this->assertSame('One', $this->nameOf('<label for="a">One</label><input data-t id="a"><label for="a">Two</label>'));
    }

    // Template and noscript content is not in the browser's DOM: it neither takes a label nor owns an id.
    public function test_a_control_or_an_id_in_a_template_does_not_take_the_label(): void
    {
        $this->assertSame('Name', $this->nameOf('<label>Name <template x-if="a"><input></template><input data-t></label>'));
        $this->assertSame('Name', $this->nameOf('<label>Name <noscript><input></noscript><input data-t></label>'));
        $this->assertSame('Search', $this->nameOf('<template x-if="mobile"><input id="q"></template><label for="q">Search</label><input data-t id="q">'));
    }

    // Server HTML: a bound `for` (or a bound id that no static `for` target contradicts) leaves the target unknown.
    public function test_a_wrapped_control_keeps_its_name_when_the_target_of_the_label_is_unknown(): void
    {
        $this->assertSame('Name', $this->nameOf('<label :for="x">Name <input data-t></label>'));
        $this->assertSame('Name', $this->nameOf('<label x-bind:for="x">Name <input><input data-t></label>'), 'not the first control');
        $this->assertSame('Name A', $this->nameOf('<label v-bind:for="x">Name <select><option>A</option></select><textarea data-t></textarea></label>'));
        $this->assertSame('Name', $this->nameOf('<label for="a" :for="x">Name <input><input data-t></label>'), 'next to a static one');
        $this->assertSame('Name', $this->nameOf('<label x-bind="attributes">Name <input><input data-t></label>'), 'a spread binding');
        $this->assertSame('Name', $this->nameOf('<label :for="x">Name <button data-t>Go</button></label>'), 'without the content of the control');
        $this->assertSame('Name', $this->nameOf('<label :for="x">Name <select data-t><option>A</option></select></label>'));
        $this->assertSame('', $this->nameOf('<label :for="x"><input><select data-t><option>A</option></select></label>'), 'the label has no other text');
        $this->assertSame('A B', $this->nameOf('<label :for="x"><select><option>A</option></select><input><textarea data-t></textarea><select><option>B</option></select></label>'));
        $this->assertSame('', $this->nameOf('<label :for="x">Name <input><button data-t></button></label>'), 'a button only as the first control');
        $this->assertSame('Name', $this->nameOf('<label for="q">Name <input data-t :id="q"></label>'), 'the control binds id');
    }

    // A label that binds `for` changes nothing against 3.2.0 for the controls in it: the closest label counts as it did.
    public function test_a_label_that_binds_for_keeps_the_result_of_3_2(): void
    {
        $this->assertSame('', $this->nameOf('<label :for="x">Name <template x-if="edit"><input :id="x"></template><button data-t></button></label>'), 'a button behind a control in a template');
        $this->assertSame('Name', $this->nameOf('<label for="a" :for="x">Name <input id="a"><button data-t id="a"></button></label>'), 'the static for is its id');
        $this->assertSame('', $this->nameOf('<label :for="x">Outer <label><input data-t></label></label>'), 'the closest label is empty');
        $this->assertSame('', $this->nameOf('<label :for="x">Outer <label><input><input data-t></label></label>'));
        $this->assertSame('Inner', $this->nameOf('<label :for="x">Outer <label>Inner <input><input data-t></label></label>'), 'the outer label may name the second input');
        $this->assertSame('Inner', $this->nameOf('<label :for="x">Outer <label for="zz">Inner <input data-t></label></label>'));
    }

    /** @return array<string, array{0: string, 1: list<string>}> markup and the ids of the controls it names (the table of D6 and its corner cases) */
    public static function labeledControls(): array
    {
        return [
            'two controls' => ['<label>Name <input id="a"><input id="b"></label>', ['a']],
            'for another control' => ['<label for="b">Name <input id="a"></label><input id="b">', ['b']],
            'for the second control' => ['<label for="b">Name <input id="a"><input id="b"></label>', ['b']],
            'for a missing id' => ['<label for="zz">Name <input id="a"></label>', []],
            'an empty for' => ['<label for="">Name <input id="a"></label>', []],
            'a button first' => ['<label>Name <button id="g">Go</button><input id="a"></label>', ['g']],
            'select and textarea' => ['<label>Name <select id="a"></select><textarea id="b"></textarea></label>', ['a']],
            'nested labels' => ['<label>Outer <label>Inner <input id="a"></label><input id="b"></label>', ['a']],
            'an empty label in a label' => ['<label>Outer <label><input id="a"></label></label>', ['a']],
            'a label in a label that names another control' => ['<label>Outer <label for="b">Inner <input id="a"></label></label><input id="b">', ['a', 'b']],
            'for an element that takes no label' => ['<div id="a"></div><label for="a">Name <input id="b"></label>', []],
            'the first element with the id' => ['<label for="a">Name</label><input id="a"><input id="a">', ['a']],
            'a label that binds for in a label' => ['<label>Outer <label :for="x"><input id="a"></label></label>', ['a']],
            'a second element with the id in a label that binds for' => ['<input id="a"><label for="a">Name</label><label :for="x"><input id="a"></label>', ['a']],
            'an id that a div has first' => ['<div id="a"></div><label for="a">Name</label><input id="a">', []],
            'for is compared exactly' => ['<label for="a">Name</label><input id=" a">', []],
            'for with the same blank' => ['<label for=" a">Name</label><input id=" a">', [' a']],
        ];
    }

    /** @param  list<string>  $named */
    #[DataProvider('labeledControls')]
    public function test_a_label_names_only_its_labeled_control(string $html, array $named): void
    {
        $document = HtmlDocument::fromHtml('<html><body>'.$html.'</body></html>');
        $actual = [];

        foreach ($document->query('//input|//select|//textarea|//button') as $control) {
            if (! in_array(AccessibleName::of($control, $document), ['', 'Go'], true)) {
                $actual[] = $control->getAttribute('id');
            }
        }

        $this->assertSame($named, $actual);
    }

    public function test_the_text_of_the_labeled_control_is_not_part_of_its_name(): void
    {
        $this->assertSame('Name', $this->nameOf('<label>Name <button data-t>Go</button><input></label>'));
        $this->assertSame('Outer Inner', $this->nameOf('<label>Outer <label for="b">Inner <select data-t><option>A</option></select></label></label><input id="b">'), 'the outer label names it, the inner one is part of its text');
        $this->assertSame('', $this->nameOf('<label><label><select data-t><option>A</option></select></label></label>'));
        $this->assertSame('Aria', $this->nameOf('<label><label aria-label="Aria"><input data-t></label></label>'), 'the aria-label of an inner label is text of the outer one');
    }

    // In a rendered document the bindings are evaluated: only the static `for` counts.
    public function test_a_rendered_label_names_by_its_static_for(): void
    {
        $name = function (string $html): string {
            $document = HtmlDocument::fromHtml('<html><body>'.$html.'</body></html>', ['rendered' => true]);

            return AccessibleName::of($document->query('//*[@data-t]')[0], $document);
        };

        $this->assertSame('Name', $name('<label :for="x" for="b">Name <input><input data-t id="b"></label>'));
        $this->assertSame('', $name('<label :for="x" for="b">Name <input data-t><input id="b"></label>'));
        $this->assertSame('', $name('<label for="q">Name <input data-t :id="q"></label>'));
    }

    public function test_the_labeled_controls_are_found_again_after_elements_are_removed(): void
    {
        $document = HtmlDocument::fromHtml('<html><body><label>Name <input class="gone" id="a"><input id="b"></label></body></html>');
        $second = $document->elementsById()['b'];

        $this->assertSame('', AccessibleName::of($second, $document));

        $document->removeMatching(['.gone']);

        $this->assertSame('Name', AccessibleName::of($second, $document));
    }

    public function test_labelledby_uses_the_referenced_elements_aria_label(): void
    {
        $this->assertSame('Search the site', $this->nameOf('<span id="lbl" aria-label="Search the site"></span><input data-t aria-labelledby="lbl">'));
        $this->assertSame('Label text', $this->nameOf('<span id="lbl" aria-label="Label text">ignored</span><input data-t aria-labelledby="lbl">'));
    }

    public function test_labelledby_uses_the_alt_of_a_referenced_image(): void
    {
        $this->assertSame('Acme', $this->nameOf('<img id="logo" src="l.png" alt="Acme"><button data-t aria-labelledby="logo"></button>'));
        $this->assertSame('Zone', $this->nameOf('<map><area id="z" href="#" alt="Zone"></map><button data-t aria-labelledby="z"></button>'));
        $this->assertSame('Go', $this->nameOf('<input id="i" type="image" alt="Go"><button data-t aria-labelledby="i"></button>'));
    }

    public function test_labelledby_still_uses_text_content(): void
    {
        $this->assertSame('Plain text', $this->nameOf('<span id="l">Plain <b>text</b></span><input data-t aria-labelledby="l">'));
    }

    public function test_labelledby_to_an_empty_element_is_still_unnamed(): void
    {
        $this->assertSame('', $this->nameOf('<span id="l"></span><img id="m" src="x.png"><input data-t aria-labelledby="l m">'));
        $this->assertSame('', $this->nameOf('<span id="l" aria-label=" "></span><input data-t aria-labelledby="l">'));
    }

    public function test_labelledby_multiple_ids_are_joined_in_order(): void
    {
        $this->assertSame('Acme Search the site Rest', $this->nameOf('<img id="a" src="l.png" alt="Acme"><span id="b" aria-label="Search the site"></span><span id="c">Rest</span><input data-t aria-labelledby="a b c">'));
        $this->assertSame('Rest Acme', $this->nameOf('<img id="a" src="l.png" alt="Acme"><span id="c">Rest</span><input data-t aria-labelledby="c a">'));
    }

    public function test_labelledby_does_not_follow_the_referenced_elements_own_labelledby(): void
    {
        $this->assertSame('', $this->nameOf('<span id="a" aria-labelledby="b"></span><span id="b">B</span><input data-t aria-labelledby="a">'));
    }

    public function test_hidden_references_still_contribute(): void
    {
        $this->assertSame('Hidden label', $this->nameOf('<span id="l" hidden aria-label="Hidden label"></span><input data-t aria-labelledby="l">'));
        $this->assertSame('Hidden text', $this->nameOf('<span id="l" hidden>Hidden text</span><input data-t aria-labelledby="l">'));
        $this->assertSame('Hidden alt', $this->nameOf('<img id="l" hidden src="x.png" alt="Hidden alt"><input data-t aria-labelledby="l">'));
    }

    /** isDynamic() of an element whose static name is empty; of() must not change because of a binding. */
    private function dynamic(string $html): bool
    {
        $doc = HtmlDocument::fromHtml('<html><body>'.$html.'</body></html>');
        $element = $doc->query('//*[@data-t]')[0];

        $this->assertSame('', AccessibleName::of($element, $doc), 'a binding does not change the static name');

        return AccessibleName::isDynamic($element, $doc);
    }

    public function test_dynamic_when_the_element_binds_aria_label_aria_labelledby_or_title(): void
    {
        $this->assertTrue($this->dynamic('<button data-t :aria-label="t"></button>'));
        $this->assertTrue($this->dynamic('<input data-t x-bind:aria-labelledby="t">'));
        $this->assertTrue($this->dynamic('<div data-t role="dialog" v-bind:title="t"></div>'));
        $this->assertFalse($this->dynamic('<button data-t :aria-describedby="t" :class="c" x-on:click="go"></button>'));
    }

    public function test_dynamic_when_the_element_binds_its_native_name_attribute(): void
    {
        $this->assertTrue($this->dynamic('<img data-t :alt="t">'));
        $this->assertTrue($this->dynamic('<map><area data-t href="/" :alt="t"></map>'));
        $this->assertTrue($this->dynamic('<input data-t type="image" src="go.png" :alt="t">'));
        $this->assertTrue($this->dynamic('<input data-t type="submit" :value="t">'));
        $this->assertTrue($this->dynamic('<input data-t type="reset" :value="t">'));
        $this->assertFalse($this->dynamic('<img data-t :src="t">'));
        $this->assertFalse($this->dynamic('<input data-t type="text" :value="t">'), 'the value of a text field is not its name');
        $this->assertFalse($this->dynamic('<input data-t type="submit" :alt="t">'));
        $this->assertFalse($this->dynamic('<img data-t x-text="t">'), 'an image does not take its name from content');
        $this->assertFalse($this->dynamic('<input data-t type="text" x-text="t">'));
    }

    public function test_dynamic_when_content_that_names_the_element_is_bound(): void
    {
        $this->assertTrue($this->dynamic('<a data-t href="/" x-text="t"></a>'), 'on the element');
        $this->assertTrue($this->dynamic('<a data-t href="/"><span><b wire:text="t"></b></span></a>'), 'in a descendant');
        $this->assertTrue($this->dynamic('<button data-t><span :aria-label="t"></span></button>'), 'a descendant binds aria-label');
        $this->assertTrue($this->dynamic('<button data-t><img src="i.png" :alt="t"></button>'), 'a descendant image binds alt');
        $this->assertTrue($this->dynamic('<a data-t href="/x"><input type="button" :value="v"></a>'), 'a descendant button input binds value');
        $this->assertTrue($this->dynamic('<label for="a"><input type="submit" x-bind:value="v"></label><input data-t id="a">'), 'a submit input in the label');
        $this->assertTrue($this->dynamic('<a data-t href="/"><svg><title x-text="t"></title></svg></a>'), 'a descendant svg title');
        $this->assertTrue($this->dynamic('<h2 data-t><template x-if="t"><span x-text="t"></span></template></h2>'), 'a template renders into it');
        $this->assertTrue($this->dynamic('<button data-t><template x-if="open">Close</template><template v-if="!open"><span>Open</span></template></button>'), 'text a template renders');
        $this->assertTrue($this->dynamic('<a data-t href="/"><template x-for="u in users"><img :src="u.src" alt="Avatar"></template></a>'), 'an alt a template renders');
        $this->assertTrue($this->dynamic('<a data-t href="/"><template x-if="t"><svg><title>Home</title></svg></template></a>'), 'an svg title a template renders');
        $this->assertTrue($this->dynamic('<a data-t href="/"><template x-if="a"><template x-for="i in items"><b x-text="i"></b></template></template></a>'), 'a nested template');
        $this->assertTrue($this->dynamic('<div data-t role="heading"><p v-html="t"></p></div>'));
    }

    public function test_bound_content_the_name_does_not_read_is_not_dynamic(): void
    {
        $this->assertFalse($this->dynamic('<button data-t><span aria-hidden="true" x-text="t"></span></button>'), 'aria-hidden');
        $this->assertFalse($this->dynamic('<button data-t><span hidden x-text="t"></span></button>'), 'not rendered');
        $this->assertFalse($this->dynamic('<button data-t><span style="display:none"><b x-text="t"></b></span></button>'), 'inside an unrendered element');
        $this->assertFalse($this->dynamic('<a data-t href="/"><template><span x-text="t"></span></template></a>'), 'a template without a directive');
        $this->assertFalse($this->dynamic('<button data-t><template x-if="!loading"><svg aria-hidden="true"></svg></template></button>'), 'a template that renders a hidden icon');
        $this->assertFalse($this->dynamic('<a data-t href="/"><template x-for="s in stars"><i class="fa fa-star"></i>  </template></a>'), 'a template that renders no text');
        $this->assertFalse($this->dynamic('<h2 data-t><template x-if="t"><span hidden>Loading</span><span style="display: none" x-text="t"></span></template></h2>'), 'a template that renders unrendered content');
        $this->assertFalse($this->dynamic('<a data-t href="/"><template x-if="t"><img src="a.png" alt=""></template></a>'), 'a template that renders a decorative image');
        $this->assertFalse($this->dynamic('<a data-t href="/"><script x-text="t"></script></a>'));
        $this->assertFalse($this->dynamic('<button data-t><img src="i.png" :src="t"></button>'), 'a descendant image binds another attribute');
        $this->assertFalse($this->dynamic('<a data-t href="/x"><input type="button"></a>'), 'a button input without a value');
        $this->assertFalse($this->dynamic('<a data-t href="/x"><input type="text" :value="v"></a>'), 'the value of a text field names nothing');
        $this->assertFalse($this->dynamic('<button data-t><svg :viewbox="t"><title></title></svg></button>'));
    }

    public function test_dynamic_when_a_caption_legend_figcaption_or_svg_title_is_bound(): void
    {
        $this->assertTrue($this->dynamic('<table data-t><caption x-text="t"></caption><tr><td>1</td></tr></table>'));
        $this->assertTrue($this->dynamic('<figure data-t><img src="a.png" alt=""><figcaption><span v-text="t"></span></figcaption></figure>'));
        $this->assertTrue($this->dynamic('<fieldset data-t><legend wire:text="t"></legend></fieldset>'));
        $this->assertTrue($this->dynamic('<svg data-t><title x-text="t"></title></svg>'));
        $this->assertFalse($this->dynamic('<table data-t x-text="t"><tr><td></td></tr></table>'), 'a table is named by its caption, not its content');
        $this->assertFalse($this->dynamic('<fieldset data-t><legend></legend><p x-text="t"></p></fieldset>'));
        $this->assertFalse($this->dynamic('<svg data-t><desc x-text="t"></desc></svg>'));
    }

    public function test_dynamic_when_a_bound_id_meets_a_label_that_binds_for_in_the_same_scope(): void
    {
        $this->assertTrue($this->dynamic('<div x-id="[\'i\']"><label x-bind:for="$id(\'i\')">Search</label><input data-t type="search" x-bind:id="$id(\'i\')"></div>'), 'x-id scope');
        $this->assertTrue($this->dynamic('<form x-data="{}"><div><label :for="f">Name</label></div><div><textarea data-t :id="f"></textarea></div></form>'), 'x-data scope');
        $this->assertTrue($this->dynamic('<label :for="f">Name</label><select data-t :id="f"></select>'), 'the document is the scope');
        $this->assertTrue($this->dynamic('<div x-data="{}"><label :for="f">Size</label><meter data-t :id="f"></meter></div>'));
        $this->assertFalse($this->dynamic('<div x-data="{}"><label :for="f">Name</label></div><div x-data="{}"><input data-t :id="f"></div>'), 'another scope');
        $this->assertFalse($this->dynamic('<div x-data="{}"><label :for="f">Name</label><div x-data="{}"><input data-t :id="f"></div></div>'), 'a nested scope');
        $this->assertFalse($this->dynamic('<div x-data="{}"><label :for="f">Name</label><input data-t id="n"></div>'), 'the control does not bind id');
        $this->assertFalse($this->dynamic('<div x-data="{}"><label for="f">Name</label><input data-t :id="f"></div>'), 'the label does not bind for');
        $this->assertFalse($this->dynamic('<div x-data="{}"><label :for="f">Name</label><a data-t href="/" :id="f"></a></div>'), 'a link is not labelable');
    }

    public function test_a_label_that_binds_for_counts_only_when_it_could_name(): void
    {
        $this->assertTrue($this->dynamic('<div x-data="{}"><label :for="f" x-text="t"></label><input data-t :id="f"></div>'), 'bound content');
        $this->assertTrue($this->dynamic('<div x-data="{}"><label :for="f"><img src="i.png" alt="Search"></label><input data-t :id="f"></div>'), 'an image alt');
        $this->assertTrue($this->dynamic('<div x-data="{}"><label :for="f"></label><label :for="g">Name</label><input data-t :id="f"></div>'), 'another label in the scope names');
        $this->assertFalse($this->dynamic('<div x-data="{}"><label :for="f"></label><input data-t type="text" :id="f"></div>'), 'an empty label');
        $this->assertFalse($this->dynamic('<div x-data="{}"><label :for="f"><svg aria-hidden="true"></svg></label><input data-t type="search" :id="f"></div>'), 'a hidden icon');
        $this->assertFalse($this->dynamic('<div x-data="{}"><label :for="f"><span hidden>Name</span></label><input data-t :id="f"></div>'), 'unrendered text');
        $this->assertFalse($this->dynamic('<div x-data="{}"><label :for="f"><select data-t :id="f"><option>A</option></select></label></div>'), 'only the control it wraps');
        $this->assertFalse($this->dynamic('<div x-data="{}"><label :for="f"><input type="text" :id="a"><select data-t :id="b"><option>A</option></select></label></div>'), 'only controls it wraps that bind id');
        $this->assertFalse($this->dynamic('<div x-data="{}"><label :for="f"><span></span><label>Inner</label></label><input data-t :id="f"></div>'), 'a nested label reads its own content');
        $this->assertTrue($this->dynamic('<div x-data="{}"><label :for="f"><label>Inner</label>Outer</label><input data-t :id="f"></div>'), 'the label\'s own text beside a nested label');
    }

    public function test_dynamic_when_a_label_or_a_labelledby_reference_has_bound_content(): void
    {
        $this->assertTrue($this->dynamic('<label for="a" x-text="t"></label><input data-t id="a">'), 'label for');
        $this->assertTrue($this->dynamic('<label><span v-text="t"></span><input data-t type="text"></label>'), 'wrapping label');
        $this->assertTrue($this->dynamic('<label><img src="i.png" :alt="t"><input data-t type="checkbox"></label>'), 'wrapping label with a bound image');
        $this->assertTrue($this->dynamic('<span id="n" x-text="t"></span><input data-t aria-labelledby="n">'), 'aria-labelledby');
        $this->assertTrue($this->dynamic('<span id="n" hidden><b x-text="t"></b></span><input data-t aria-labelledby="n">'), 'a hidden reference is read');
        $this->assertTrue($this->dynamic('<span id="n" :aria-label="t"></span><div data-t role="dialog" aria-labelledby="n"></div>'), 'a reference that binds aria-label');
        $this->assertFalse($this->dynamic('<span id="n"></span><input data-t aria-labelledby="n">'));
        $this->assertFalse($this->dynamic('<span id="n" x-text="t"></span><input data-t aria-labelledby="m">'), 'another id');
        $this->assertFalse($this->dynamic('<label><span x-text="t"></span><input type="text"><button data-t></button></label>'), 'the label names its first control only');
        $this->assertFalse($this->dynamic('<label for="a"><span aria-hidden="true" x-text="t"></span></label><input data-t id="a">'), 'hidden label content');
        // Only the labeled control is named (D6), whatever its type.
        $this->assertFalse($this->dynamic('<label><span x-text="t"></span><input type="text"><input data-t></label>'), 'the second input');
        $this->assertFalse($this->dynamic('<label for="b"><span x-text="t"></span><input data-t></label><input id="b">'), 'for names another control');
        $this->assertFalse($this->dynamic('<label for="zz"><span x-text="t"></span><input data-t></label>'), 'for names nothing');
        $this->assertTrue($this->dynamic('<label :for="b"><span x-text="t"></span><input><input data-t></label>'), 'the target is unknown');
        $this->assertTrue($this->dynamic('<label><span x-text="t"></span><label><input data-t></label></label>'), 'an outer label');
        $options = '<template x-for="o in options"><option x-text="o"></option></template>';
        $this->assertFalse($this->dynamic('<label :for="b"><input><select data-t>'.$options.'</select></label>'), 'only the control itself has bound content');
        $this->assertTrue($this->dynamic('<label :for="b"><select>'.$options.'</select><select data-t>'.$options.'</select></label>'), 'another control has bound content');
        $this->assertTrue($this->dynamic('<label><label :aria-label="t"><input data-t></label></label>'), 'the bound aria-label of an inner label is text of the outer one');
    }

    public function test_authored_dynamic_ignores_content_and_native_sources(): void
    {
        $doc = HtmlDocument::fromHtml('<html><body><span id="n" x-text="t"></span>'
            .'<div role="dialog" id="a" aria-labelledby="n"></div>'
            .'<div role="dialog" id="b" x-bind:aria-label="t"></div>'
            .'<iframe id="c" :title="t"></iframe>'
            .'<div role="dialog" id="d"><h2 x-text="t"></h2></div>'
            .'<table id="e"><caption x-text="t"></caption></table>'
            .'</body></html>');
        $byId = $doc->elementsById();

        $this->assertTrue(AccessibleName::isAuthoredDynamic($byId['a'], $doc));
        $this->assertTrue(AccessibleName::isAuthoredDynamic($byId['b'], $doc));
        $this->assertTrue(AccessibleName::isAuthoredDynamic($byId['c'], $doc));
        $this->assertFalse(AccessibleName::isAuthoredDynamic($byId['d'], $doc), 'content does not give an authored name');
        $this->assertTrue(AccessibleName::isDynamic($byId['d'], $doc));
        $this->assertFalse(AccessibleName::isAuthoredDynamic($byId['e'], $doc), 'a caption does not give an authored name');
    }

    // Flux (finding A2, D3): in server HTML a ui-label names the control of its ui-field, as Flux's script does with aria-labelledby.

    public function test_flux_label_names_textarea_select_and_ui_controls(): void
    {
        $this->assertSame('Message', $this->nameOf('<ui-field><ui-label>Message</ui-label><textarea data-t></textarea></ui-field>'));
        $this->assertSame('Country', $this->nameOf('<ui-field><ui-label>Country</ui-label><div><select data-t><option>DE</option></select></div></ui-field>'));
        $this->assertSame('Role', $this->nameOf('<ui-field><ui-label>Role</ui-label><ui-select data-t data-flux-control><ui-options></ui-options></ui-select></ui-field>'));
        $this->assertSame('Remember me', $this->nameOf('<ui-field variant="inline"><ui-checkbox data-t data-flux-control></ui-checkbox><ui-label>Remember me</ui-label></ui-field>'), 'the label may follow the control');
        $this->assertSame('Email', $this->nameOf('<ui-field><ui-label>Email</ui-label><div data-flux-control></div><input data-t type="email"></ui-field>'), 'data-flux-control marks only ui-* elements');
        $this->assertSame('Street', $this->nameOf('<ui-field><ui-field><ui-label>Inner</ui-label><input></ui-field><ui-label>Street</ui-label><input data-t></ui-field>'), 'a nested field keeps its label and control');
    }

    // Ruling R15: flux-lite's control classes are controls by tag, also without data-flux-control (the groups are rendered without it).
    public function test_flux_group_elements_are_controls_by_tag(): void
    {
        foreach (['radio', 'checkbox'] as $kind) {
            $doc = HtmlDocument::fromHtml('<html><body><ui-field><ui-label>Plan</ui-label>'
                .'<ui-'.$kind.'-group id="g" data-flux-'.$kind.'-group><ui-field><ui-'.$kind.' id="o" data-flux-control></ui-'.$kind.'><ui-label>Free</ui-label></ui-field></ui-'.$kind.'-group>'
                .'<input id="i" type="text" name="other"></ui-field></body></html>');
            $byId = $doc->elementsById();

            $this->assertSame('Plan', AccessibleName::of($byId['g'], $doc), $kind.' group');
            $this->assertSame('Free', AccessibleName::of($byId['o'], $doc), $kind.' in its own nested field');
            $this->assertSame('', AccessibleName::of($byId['i'], $doc), 'a native control after the '.$kind.' group');
        }

        $this->assertSame('Code', $this->nameOf('<ui-field><ui-label>Code</ui-label><ui-otp data-t><input type="text"></ui-otp></ui-field>'), 'ui-otp');
        $this->assertSame('Notify', $this->nameOf('<ui-field><ui-switch data-t></ui-switch><ui-label>Notify</ui-label></ui-field>'), 'ui-switch');
        $this->assertSame('Due', $this->nameOf('<ui-field><ui-label>Due</ui-label><ui-date-picker data-t data-flux-control></ui-date-picker></ui-field>'), 'another ui-* element with data-flux-control (Flux Pro)');
        $this->assertSame('Due', $this->nameOf('<ui-field><ui-label>Due</ui-label><ui-date-picker></ui-date-picker><input data-t></ui-field>'), 'without data-flux-control it is not a control');
    }

    public function test_flux_label_wins_over_aria_label_like_aria_labelledby(): void
    {
        $this->assertSame('Email address', $this->nameOf('<ui-field><ui-label>Email address</ui-label><input data-t type="email" aria-label="Mail" title="E-Mail"></ui-field>'));
        $this->assertSame('Email address', $this->nameOf('<ui-field><ui-label>Email address</ui-label><label for="e">E-Mail</label><input data-t id="e"></ui-field>'));
    }

    public function test_own_aria_labelledby_wins_over_the_flux_label(): void
    {
        $this->assertSame('Own', $this->nameOf('<span id="o">Own</span><ui-field><ui-label>Flux</ui-label><input data-t aria-labelledby="o"></ui-field>'));
        $this->assertSame('Mail', $this->nameOf('<ui-field><ui-label>Flux</ui-label><input data-t aria-labelledby="missing" aria-label="Mail"></ui-field>'), 'Flux leaves any aria-labelledby alone');
        $this->assertSame('Mail', $this->nameOf('<ui-field><ui-label>Flux</ui-label><input data-t :aria-labelledby="ref" aria-label="Mail"></ui-field>'), 'a bound one too');
        $this->assertTrue($this->dynamic('<ui-field><ui-label>Flux</ui-label><input data-t x-bind:aria-labelledby="ref"></ui-field>'));
    }

    public function test_the_first_flux_label_names_the_control_and_an_empty_one_falls_through(): void
    {
        $this->assertSame('First', $this->nameOf('<ui-field><ui-label>First</ui-label><input data-t><ui-label>Second</ui-label></ui-field>'));
        $this->assertSame('Mail', $this->nameOf('<ui-field><ui-label> </ui-label><input data-t aria-label="Mail"></ui-field>'));
        $this->assertSame('E-Mail', $this->nameOf('<ui-field><ui-label><span hidden></span></ui-label><label for="e">E-Mail</label><input data-t id="e"></ui-field>'));
    }

    // Flux reads its label like an aria-labelledby reference: it hides the ui-label, whose hidden content then counts.
    public function test_flux_label_text_is_read_like_a_labelledby_reference(): void
    {
        $this->assertSame('Email Required', $this->nameOf('<ui-field><ui-label>Email <span aria-hidden="true">Required</span></ui-label><input data-t type="email"></ui-field>'));
        $this->assertSame('Search the site', $this->nameOf('<ui-field><ui-label aria-label="Search the site">Search</ui-label><input data-t type="search"></ui-field>'));
    }

    public function test_flux_label_names_the_first_child_button_of_a_flux_control(): void
    {
        $doc = HtmlDocument::fromHtml('<html><body><ui-field><ui-label>Country</ui-label>'
            .'<ui-select id="s" data-flux-control> <button id="b" type="button"><ui-selected></ui-selected></button><ui-options></ui-options></ui-select></ui-field></body></html>');
        $byId = $doc->elementsById();

        $this->assertSame('Country', AccessibleName::of($byId['b'], $doc));
        $this->assertSame('', AccessibleName::of($byId['s'], $doc), 'the control itself gets nothing');
    }

    public function test_with_the_button_redirect_the_last_flux_label_wins(): void
    {
        $this->assertSame('Last', $this->nameOf('<ui-field><ui-label>First</ui-label><ui-select data-flux-control><button data-t type="button"></button></ui-select><ui-label>Last</ui-label></ui-field>'));
        $this->assertSame('First', $this->nameOf('<ui-field><ui-label>First</ui-label><ui-select data-t data-flux-control><span></span></ui-select><ui-label>Last</ui-label></ui-field>'), 'without the redirect the first one');
    }

    // Flux's R() keeps an author's id on the label or legend; aria-labelledby then holds that value, an IDREF list.
    public function test_a_flux_label_id_is_resolved_like_aria_labelledby(): void
    {
        $this->assertSame('Email', $this->nameOf('<ui-field><ui-label id="email-label">Email</ui-label><input data-t></ui-field>'));
        $this->assertSame('Mail', $this->nameOf('<ui-field><ui-label id="">Email</ui-label><input data-t aria-label="Mail"></ui-field>'), 'an empty id references nothing');
        $this->assertSame('Other', $this->nameOf('<span id="x">Other</span><ui-field><ui-label id="x">Email</ui-label><input data-t></ui-field>'), 'the first element with the id');
        $this->assertSame('Other', $this->nameOf('<span id="o">Other</span><ui-field><ui-label id="e o">Email</ui-label><input data-t></ui-field>'), 'split like an IDREF list: neither token is the label\'s own id');
        $this->assertSame('', $this->nameOf('<span id="lg"></span><fieldset data-t><ui-legend id="lg">Ship</ui-legend></fieldset>'));
        $this->assertFalse($this->dynamic('<span id="lg"></span><fieldset data-t><ui-legend id="lg" x-text="t"></ui-legend></fieldset>'), 'the bound legend is not the one referenced');
        $this->assertTrue($this->dynamic('<span id="lg" x-text="t"></span><fieldset data-t><ui-legend id="lg">Ship</ui-legend></fieldset>'));
    }

    // One template is shared by every input of a ui-otp: only a bounded part of it is read, and no label is stored per input.
    public function test_a_long_flux_otp_template_is_bounded_and_not_stored_per_input(): void
    {
        $template = str_repeat('a', 100000).' {current} of {total}';
        $html = '<ui-otp data-flux-control data-flux-input-aria-label="'.$template.'">'.str_repeat('<input data-flux-otp-input>', 1999).'<input data-t data-flux-otp-input></ui-otp>';
        $document = HtmlDocument::fromHtml($html);
        $input = $document->query('//*[@data-t]')[0];

        $before = memory_get_usage();
        $name = AccessibleName::of($input, $document);
        $grown = memory_get_usage() - $before;

        $this->assertSame(str_repeat('a', 200), $name);
        $this->assertLessThan(8 * 1024 * 1024, $grown, 'the lookup of 2 000 inputs holds no copy of the 100 KB template per input');
    }

    // Ruling R16: ui-otp.mount() gives each [data-flux-otp-input] descendant an aria-label from its template.
    public function test_flux_otp_inputs_get_the_aria_label_the_script_sets(): void
    {
        $otp = fn (string $attributes, string $inputs) => '<ui-otp data-flux-control'.$attributes.'>'.$inputs.'</ui-otp>';

        $this->assertSame('Character 2 of 3', $this->nameOf($otp('', '<input data-flux-otp-input><input data-t data-flux-otp-input><div><input data-flux-otp-input></div>')), 'the default template, descendants in tree order');
        $this->assertSame('Character 1 of 1', $this->nameOf($otp(' data-flux-input-aria-label=""', '<input data-t data-flux-otp-input aria-label="Digit">')), 'an empty template; the own aria-label is replaced');
        $this->assertSame('1/2 {current}', $this->nameOf($otp(' data-flux-input-aria-label="{current}/{total} {current}"', '<input data-t data-flux-otp-input><input data-flux-otp-input>')), 'the first placeholder only, as String.replace()');
        $this->assertSame('Code', $this->nameOf('<span id="c">Code</span>'.$otp('', '<input data-t data-flux-otp-input aria-labelledby="c">')), 'aria-labelledby still comes first');
        $this->assertSame('Character 1 of 1', $this->nameOf($otp('', '<template><input data-flux-otp-input></template><input data-t data-flux-otp-input>')), 'template content is not counted');

        $nested = $otp('', '<input data-flux-otp-input>'.$otp(' data-flux-input-aria-label="Inner {current} of {total}"', '<input id="b" data-flux-otp-input><input data-flux-otp-input>').'<input id="d" data-flux-otp-input>');
        $doc = HtmlDocument::fromHtml('<html><body>'.$nested.'</body></html>');
        $this->assertSame('Inner 1 of 2', AccessibleName::of($doc->elementsById()['b'], $doc), 'a nested ui-otp mounts later and names its own inputs');
        $this->assertSame('Character 4 of 4', AccessibleName::of($doc->elementsById()['d'], $doc), 'the outer one counts the inner one\'s inputs');
    }

    public function test_flux_legend_names_its_fieldset(): void
    {
        $doc = HtmlDocument::fromHtml('<html><body><span id="o">Delivery</span>'
            .'<fieldset id="a"><ui-legend>Shipping</ui-legend><input type="radio" name="s"></fieldset>'
            .'<fieldset id="b"><legend>Native</legend><ui-legend>Flux</ui-legend></fieldset>'
            .'<fieldset id="c"><ui-legend>First</ui-legend><div><ui-legend>Last</ui-legend></div></fieldset>'
            .'<fieldset id="d" aria-labelledby="o"><ui-legend>Shipping</ui-legend></fieldset>'
            .'<fieldset id="e"><fieldset><ui-legend>Inner</ui-legend></fieldset></fieldset>'
            .'</body></html>');
        $byId = $doc->elementsById();

        $this->assertSame('Shipping', AccessibleName::of($byId['a'], $doc));
        $this->assertSame('Shipping', AccessibleName::authored($byId['a'], $doc), 'Flux writes aria-labelledby');
        $this->assertSame('Flux', AccessibleName::of($byId['b'], $doc), 'aria-labelledby comes before the legend element');
        $this->assertSame('Last', AccessibleName::of($byId['c'], $doc), 'each ui-legend overwrites the attribute: the last one wins');
        $this->assertSame('Delivery', AccessibleName::of($byId['d'], $doc), 'the fieldset\'s own aria-labelledby is kept');
        $this->assertSame('', AccessibleName::of($byId['e'], $doc), 'a legend names its closest fieldset only');
    }

    public function test_dynamic_when_a_flux_label_or_legend_has_bound_content(): void
    {
        $this->assertTrue($this->dynamic('<ui-field><ui-label x-text="label"></ui-label><input data-t></ui-field>'));
        $this->assertTrue($this->dynamic('<ui-field><ui-label><span :aria-label="t"></span></ui-label><input data-t></ui-field>'));
        $this->assertTrue($this->dynamic('<fieldset data-t><ui-legend wire:text="legend"></ui-legend></fieldset>'));
        $this->assertFalse($this->dynamic('<ui-field><ui-label x-text="label"></ui-label><input><input data-t></ui-field>'), 'the second control');
        $this->assertFalse($this->dynamic('<div><ui-label x-text="label"></ui-label><input data-t></div>'), 'outside a field');

        $doc = HtmlDocument::fromHtml('<html><body><fieldset id="f"><ui-legend x-text="t"></ui-legend></fieldset></body></html>');
        $this->assertTrue(AccessibleName::isAuthoredDynamic($doc->elementsById()['f'], $doc));
    }

    public function test_flux_names_do_not_count_in_a_rendered_document(): void
    {
        $doc = HtmlDocument::fromHtml('<html><body><ui-field><ui-label>Email</ui-label><input id="i"></ui-field>'
            .'<fieldset id="f"><ui-legend>Shipping</ui-legend></fieldset></body></html>', ['rendered' => true]);
        $byId = $doc->elementsById();

        $this->assertSame('', AccessibleName::of($byId['i'], $doc));
        $this->assertSame('', AccessibleName::of($byId['f'], $doc));
        $this->assertSame('', AccessibleName::authored($byId['f'], $doc));
    }
}
