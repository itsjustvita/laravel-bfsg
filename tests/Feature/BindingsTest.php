<?php

namespace ItsJustVita\LaravelBfsg\Tests\Feature;

use ItsJustVita\LaravelBfsg\Bfsg;
use ItsJustVita\LaravelBfsg\Severity;
use ItsJustVita\LaravelBfsg\Tests\TestCase;
use ItsJustVita\LaravelBfsg\Violation;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Finding A1 and A19 (D1, D2): attributes and text that Alpine, Vue or Livewire bind in the browser; finding A2 (D3):
 * the labels and legends Flux's script connects in the browser; through Bfsg::analyze().
 */
class BindingsTest extends TestCase
{
    /**
     * @param  array{rendered?: bool}  $options
     * @return list<Violation>
     */
    private function violations(string $html, array $options = []): array
    {
        return (new Bfsg)->analyze($html, $options)->all();
    }

    /** @param  list<Violation>  $violations */
    private function assertFinding(array $violations, string $key, string $element): void
    {
        foreach ($violations as $violation) {
            if ($violation->key === $key && $violation->element === $element) {
                $this->addToAssertionCount(1);

                return;
            }
        }

        $this->fail("No {$key} on {$element}. Found: ".$this->describe($violations));
    }

    /**
     * @param  list<Violation>  $violations
     * @param  list<string>  $keys
     */
    private function assertNoFinding(array $violations, array $keys): void
    {
        $found = array_values(array_filter($violations, fn (Violation $violation) => in_array($violation->key, $keys, true)));

        $this->assertSame([], array_map(fn (Violation $violation) => $violation->key.' '.$violation->element, $found), $this->describe($violations));
    }

    /** @param  list<Violation>  $violations */
    private function describe(array $violations): string
    {
        return implode(', ', array_map(fn (Violation $violation) => $violation->key.' '.$violation->element, $violations));
    }

    /** The elements of the control tests, with {a} where extra attributes go, the finding each has today and its element. */
    private const ELEMENTS = [
        ['<button type="button"{a}><svg aria-hidden="true"></svg></button>', 'forms.button_missing_name', 'button'],
        ['<img src="a.png"{a}{img}>', 'images.missing_alt', 'img'],
        ['<a href="/x"{a}{link}></a>', 'links.missing_name', 'a'],
        ['<h2{a}></h2>', 'headings.empty_heading', 'h2'],
        ['<input type="text"{a}>', 'forms.control_missing_label', 'input'],
        ['<div role="switch" tabindex="0"{a}>Dark</div>', 'aria.missing_required_state', 'div'],
        ['<iframe src="/x"{a}></iframe>', 'media.iframe_missing_title', 'iframe'],
        ['<ul{a}></ul>', 'semantic.empty_list', 'ul'],
    ];

    /** @param  list<string>  $without  keys of ELEMENTS left out */
    private function assertElementsKeepTheirFindings(string $attributes, string $image = '', string $link = '', array $without = []): void
    {
        $elements = array_values(array_filter(self::ELEMENTS, fn (array $element) => ! in_array($element[1], $without, true)));
        $html = '';

        foreach ($elements as [$element]) {
            $html .= str_replace(['{a}', '{img}', '{link}'], [$attributes, $image, $link], $element);
        }

        foreach ([[], ['rendered' => true]] as $options) {
            $violations = $this->violations('<div>'.$html.'</div>', $options);

            foreach ($elements as [, $key, $element]) {
                $this->assertFinding($violations, $key, $element);
            }
        }
    }

    // Step 1: controls. They pass before and after the change.

    public function test_elements_without_bindings_keep_their_errors(): void
    {
        $this->assertElementsKeepTheirFindings('');
    }

    // The list is left out: any framework attribute marks a list as likely dynamic (ruling R5, test_framework_attributes_make_a_list_dynamic).
    public function test_unrelated_bindings_do_not_exempt(): void
    {
        $this->assertElementsKeepTheirFindings(
            ' :class="x" x-bind:class="x" @click="go()" x-on:click="go()" wire:click="go" x-show="open" x-data="{}" :type="t"',
            ' :src="u"',
            ' :href="u"',
            ['semantic.empty_list'],
        );
    }

    // Ruling R8: a label that binds `for` exempts a bound-id control only when the label could name something.
    public function test_a_label_that_binds_for_but_names_nothing_does_not_exempt(): void
    {
        $this->assertFinding($this->violations('<div x-data="{}"><label :for="i"></label><input type="text" :id="i"></div>'), 'forms.control_missing_label', 'input');
        $this->assertFinding($this->violations('<div x-data="{}"><label :for="i"><svg aria-hidden="true"></svg></label><input type="search" :id="i"></div>'), 'forms.control_missing_label', 'input');
        $this->assertFinding($this->violations('<div x-data="{}"><label :for="i"><select :id="i"><option>A</option></select></label></div>'), 'forms.control_missing_label', 'select');
        // Every wrapped control that binds id is skipped, not only the first (fix round 2, item 3).
        $this->assertFinding($this->violations('<div x-data="{}"><label :for="i"><input type="text" :id="a"><select :id="b"><option>A</option></select></label></div>'), 'forms.control_missing_label', 'select');
    }

    public function test_a_button_input_without_a_value_does_not_name_its_link(): void
    {
        $this->assertFinding($this->violations('<div><a href="/x"><input type="button"></a></div>'), 'links.missing_name', 'a');
        $this->assertFinding($this->violations('<div><a href="/x"><input type="text" :value="v"></a></div>'), 'links.missing_name', 'a');
    }

    public function test_lists_without_framework_attributes_keep_their_result(): void
    {
        $this->assertFinding($this->violations('<div><ul class="list"></ul></div>'), 'semantic.empty_list', 'ul.list');
        $this->assertNoFinding($this->violations('<div><ul data-foo></ul></div>'), ['semantic.empty_list']);
        $this->assertFinding($this->violations('<div><ul x-data="{}"></ul></div>', ['rendered' => true]), 'semantic.empty_list', 'ul');
        $this->assertFinding($this->violations('<div><ul wire:poll><template x-for="i in items"><li x-text="i"></li></template></ul></div>', ['rendered' => true]), 'semantic.empty_list', 'ul');

        // Only the exact prefixes x-, wire:, v- and : count (fix round 2, item 4).
        foreach (['xylophone', 'wired', 'value="1"', 'x', 'v'] as $attribute) {
            $this->assertFinding($this->violations('<div><ul '.$attribute.'></ul></div>'), 'semantic.empty_list', 'ul');
        }
    }

    public function test_a_binding_on_another_element_does_not_exempt(): void
    {
        $this->assertFinding($this->violations('<div><span :aria-label="x"></span><button type="button"><svg aria-hidden="true"></svg></button></div>'), 'forms.button_missing_name', 'button');
        $this->assertFinding($this->violations('<div><button type="button"><span aria-hidden="true" x-text="n"></span></button></div>'), 'forms.button_missing_name', 'button');
        $this->assertFinding($this->violations('<div><button type="button"><span hidden x-text="n"></span></button></div>'), 'forms.button_missing_name', 'button');
        $this->assertFinding($this->violations('<div><h2><span style="display: none" wire:text="t"></span></h2></div>'), 'headings.empty_heading', 'h2');
        $this->assertFinding($this->violations('<div><label :for="f">Name</label><input type="text" id="n"></div>'), 'forms.control_missing_label', 'input#n');
    }

    // A template renders its content into the element, but content that names nothing stays nameless once rendered.
    public function test_a_template_that_renders_no_name_does_not_exempt(): void
    {
        $this->assertFinding($this->violations('<div><button type="button"><template x-if="!loading"><svg aria-hidden="true"></svg></template></button></div>'), 'forms.button_missing_name', 'button');
        $this->assertFinding($this->violations('<div><a href="/r"><template x-for="star in stars"><i class="fa fa-star"></i></template></a></div>'), 'links.missing_name', 'a');
        $this->assertFinding($this->violations('<div><h2><template x-if="loading"><span class="skeleton" hidden x-text="t"></span></template></h2></div>'), 'headings.empty_heading', 'h2');
    }

    public function test_bound_id_without_a_label_that_binds_for_is_still_missing_a_label(): void
    {
        $this->assertFinding($this->violations('<div><input type="search" x-bind:id="$id(\'q\')"></div>'), 'forms.control_missing_label', 'input');
        $this->assertFinding(
            $this->violations('<div><div x-data="{}"><label x-bind:for="$id(\'q\')">Search</label></div><div x-data="{}"><input type="search" x-bind:id="$id(\'q\')"></div></div>'),
            'forms.control_missing_label',
            'input',
        );
        // A static IDREF to an element whose id is bound stays as today.
        $this->assertFinding($this->violations('<div><label for="q">Search</label><input type="search" :id="q"></div>'), 'forms.control_missing_label', 'input');
    }

    // A label that binds `for` may name any control it wraps (D6): none of them is reported.
    public function test_a_wrapping_label_that_binds_for_exempts_the_controls_it_wraps(): void
    {
        $label = '<div x-data="{}"><label :for="id">Period <input type="text" name="from"><input type="text" name="to"></label></div>';

        $this->assertNoFinding($this->violations($label), ['forms.control_missing_label']);
        $this->assertNoFinding($this->violations('<div x-data="{}"><label for="q">Search <input type="search" :id="q"></label></div>'), ['forms.control_missing_label']);
    }

    // The browser gives the bound text of a wrapping label to its labeled control only (D6).
    public function test_bound_content_of_a_wrapping_label_names_its_labeled_control_only(): void
    {
        $violations = $this->violations('<div><label><span x-text="t"></span><input type="text" id="a"><input type="text" id="b"></label></div>');

        $this->assertFinding($violations, 'forms.control_missing_label', 'input#b');
        $this->assertSame(1, count(array_filter($violations, fn (Violation $violation) => $violation->key === 'forms.control_missing_label')));
    }

    public function test_static_values_next_to_a_binding_are_still_judged(): void
    {
        $violations = $this->violations('<div><a href="/x" :title="t">here</a><h2 :title="t">Hi</h2><img src="a.png" alt="image" :title="t"></div>');

        $this->assertFinding($violations, 'links.non_descriptive', 'a');
        $this->assertFinding($violations, 'headings.short_heading', 'h2');
        $this->assertFinding($violations, 'images.suspicious_alt', 'img');
    }

    // Ruling R5 (audit §A19): an x-, wire:, v- or : attribute on the list marks it as likely filled in the browser.
    public function test_framework_attributes_make_a_list_dynamic(): void
    {
        $html = '<div><ul wire:poll></ul><ul x-data="{ items: [] }"></ul><ol v-show="open"></ol><ul :class="c"></ul><ul @click="go()"></ul></div>';

        $this->assertNoFinding($this->violations($html), ['semantic.empty_list']);
    }

    // Step 2.

    private const MISSING_NAME_KEYS = [
        'forms.button_missing_name', 'forms.control_missing_label', 'aria.missing_required_state', 'images.missing_alt',
        'links.missing_name', 'headings.empty_heading', 'media.iframe_missing_title', 'keyboard.dialog_missing_name',
        'semantic.empty_list', 'images.svg_missing_name',
    ];

    /** Finding A1, first repro: Filament 5.9 search field. */
    private const FILAMENT_SEARCH = <<<'HTML'
        <div x-id="['input']"><label x-bind:for="$id('input')" class="fi-sr-only">Search</label><input type="search" autocomplete="off" placeholder="Search" x-bind:id="$id('input')" class="fi-input"></div>
        HTML;

    /** Finding A1, second repro: generic Alpine. */
    private const ALPINE = <<<'HTML'
        <div x-data="{ on: false, open: false }"><button type="button" :aria-label="open ? 'Close menu' : 'Open menu'" @click="open = !open"><svg aria-hidden="true" viewBox="0 0 20 20"><path d="M3 5h14"/></svg></button><button type="button" role="switch" x-bind:aria-checked="on.toString()" @click="on = !on">Dark mode</button><img :src="photo.url" :alt="photo.caption"><a href="/profile" x-text="user.name"></a><h2 x-text="title"></h2></div>
        HTML;

    /** Finding A19. */
    private const ALPINE_LIST = <<<'HTML'
        <ul x-data="{ items: ['a','b'] }"><template x-for="item in items" :key="item"><li x-text="item"></li></template></ul>
        HTML;

    public function test_filament_search_field_is_not_missing_a_label(): void
    {
        $this->assertNoFinding($this->violations(self::FILAMENT_SEARCH), ['forms.control_missing_label']);
    }

    public function test_alpine_bound_names_states_and_content_are_not_missing(): void
    {
        $this->assertNoFinding($this->violations(self::ALPINE), self::MISSING_NAME_KEYS);
    }

    public function test_vue_and_livewire_bindings_count(): void
    {
        $html = '<div id="app">'
            .'<button type="button" v-bind:aria-label="label"><svg aria-hidden="true"></svg></button>'
            .'<a href="/p" v-text="name"></a>'
            .'<h2 v-html="title"></h2>'
            .'<h3 wire:text="heading"></h3>'
            .'<img src="a.png" v-bind:alt="caption">'
            .'<iframe src="/map" :title="mapTitle"></iframe>'
            .'<dialog :aria-label="dialogTitle"><p>Body</p></dialog>'
            .'<button type="button" :aria-label.attr="close"><svg aria-hidden="true"></svg></button>'
            .'</div>';

        $this->assertNoFinding($this->violations($html), self::MISSING_NAME_KEYS);
    }

    public function test_spread_binding_counts_for_any_attribute(): void
    {
        $this->assertNoFinding(
            $this->violations('<div><button type="button" x-bind="trigger"><svg aria-hidden="true"></svg></button><img v-bind="attrs"></div>'),
            self::MISSING_NAME_KEYS,
        );
    }

    public function test_bound_content_in_a_descendant_names_the_ancestor(): void
    {
        $html = '<div><a href="/p"><span x-text="user.name"></span></a>'
            .'<button type="button"><img :alt="t" src="i.png"></button>'
            .'<h2><template x-if="t"><span x-text="t"></span></template></h2>'
            .'<a href="/x"><input type="button" :value="v"></a></div>';

        $this->assertNoFinding($this->violations($html), self::MISSING_NAME_KEYS);
    }

    public function test_labels_with_bound_content_or_bound_for_name_their_control(): void
    {
        $html = '<div><label for="a" x-text="l"></label><input id="a">'
            .'<label><span v-text="l"></span><input type="text"></label>'
            .'<span id="n" x-text="t"></span><input aria-labelledby="n">'
            .'<div x-data="{}"><label :for="$id(\'c\')">City</label><select x-bind:id="$id(\'c\')"></select></div></div>';

        $this->assertNoFinding($this->violations($html), self::MISSING_NAME_KEYS);
    }

    public function test_dynamic_lists_are_not_empty_lists(): void
    {
        $html = '<div>'.self::ALPINE_LIST
            .'<ol><template v-for="item in items"><li>{{ item }}</li></template></ol>'
            .'<ul><template data-row></template></ul>'
            .'<ul x-html="itemsHtml"></ul>'
            .'<ul wire:text="summary"></ul></div>';

        $this->assertNoFinding($this->violations($html), ['semantic.empty_list']);
    }

    public function test_bindings_do_not_count_in_a_rendered_document(): void
    {
        $violations = $this->violations(self::ALPINE, ['rendered' => true]);

        $this->assertFinding($violations, 'forms.button_missing_name', 'button');
        $this->assertFinding($violations, 'aria.missing_required_state', 'button');
        $this->assertFinding($violations, 'images.missing_alt', 'img');
        $this->assertFinding($violations, 'links.missing_name', 'a');
        $this->assertFinding($violations, 'headings.empty_heading', 'h2');

        $this->assertFinding($this->violations(self::FILAMENT_SEARCH, ['rendered' => true]), 'forms.control_missing_label', 'input.fi-input');
        $this->assertFinding($this->violations(self::ALPINE_LIST, ['rendered' => true]), 'semantic.empty_list', 'ul');
    }

    /**
     * Every other check that reports a missing or empty name, attribute or content: the static page has the finding,
     * the page with the binding has it only when it is rendered.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function otherMissingChecks(): array
    {
        $document = fn (string $html, string $head = '<title>Bindings test page</title>') => '<!DOCTYPE html>'.str_replace('{head}', $head, $html);
        $page = '<html{lang}><head>{head}</head><body><main><h1>Bindings</h1></main></body></html>';
        $th = '<table><caption>C</caption><tr><th{a}>X</th><th{a}>A</th></tr><tr><th{a}>R</th><td>1</td></tr></table>';
        $radios = '<input type="radio" name="r" aria-label="A"><input type="radio" name="r" aria-label="B">';

        return [
            'image input alt' => ['<div><input type="image" src="go.png"></div>', '<div><input type="image" src="go.png" :alt="t"></div>', 'images.missing_alt', 'input'],
            'image input aria-label' => ['<div><input type="image" src="go.png"></div>', '<div><input type="image" src="go.png" :aria-label="t"></div>', 'images.missing_alt', 'input'],
            'area alt' => ['<div><map name="m"><area href="/a"></map></div>', '<div><map name="m"><area href="/a" :alt="t"></map></div>', 'images.area_missing_alt', 'area'],
            'svg title' => ['<div><svg viewBox="0 0 1 1"><title></title></svg></div>', '<div><svg viewBox="0 0 1 1"><title x-text="t"></title></svg></div>', 'images.svg_missing_name', 'svg'],
            'svg in a control with a bound name' => ['<div><button type="button"><svg viewBox="0 0 1 1"></svg></button></div>', '<div><button type="button" :aria-label="t"><svg viewBox="0 0 1 1"></svg></button></div>', 'images.svg_missing_name', 'svg'],
            'empty alt in a link with a bound name' => ['<div><a href="/p"><img src="a.png" alt=""></a></div>', '<div><a href="/p" :aria-label="t"><img src="a.png" alt=""></a></div>', 'images.possibly_decorative', 'img'],
            'fieldset legend' => ['<div><fieldset><legend></legend>'.$radios.'</fieldset></div>', '<div><fieldset><legend x-text="t"></legend>'.$radios.'</fieldset></div>', 'forms.radio_group_missing_legend', 'input'],
            'radiogroup name' => ['<div><div role="radiogroup">'.$radios.'</div></div>', '<div><div role="radiogroup" :aria-label="t">'.$radios.'</div></div>', 'forms.radio_group_missing_legend', 'input'],
            'dialog labelledby' => ['<div><div role="dialog" aria-modal="true"></div></div>', '<div><div role="dialog" aria-modal="true" x-bind:aria-labelledby="t"></div></div>', 'keyboard.dialog_missing_name', 'div'],
            'dialog aria-modal' => ['<div><div role="dialog" aria-label="Settings"></div></div>', '<div><div role="dialog" aria-label="Settings" :aria-modal="open"></div></div>', 'keyboard.dialog_missing_aria_modal', 'div'],
            'video controls' => ['<div><video src="v.mp4" muted></video></div>', '<div><video src="v.mp4" muted :controls="c"></video></div>', 'media.video_missing_controls', 'video'],
            'autoplay video controls' => ['<div><video src="v.mp4" autoplay muted></video></div>', '<div><video src="v.mp4" autoplay muted :controls="c"></video></div>', 'media.autoplay_without_pause', 'video'],
            'audio description' => ['<div><audio src="a.mp3" controls></audio></div>', '<div><audio src="a.mp3" controls :aria-describedby="t"></audio></div>', 'media.audio_missing_transcript', 'audio'],
            'section name' => ['<div><section><p>Text</p></section></div>', '<div><section :aria-label="t"><p>Text</p></section></div>', 'semantic.section_without_heading', 'section'],
            'table name' => ['<div><table><tr><th>A</th></tr><tr><td>1</td></tr></table></div>', '<div><table :aria-label="t"><tr><th>A</th></tr><tr><td>1</td></tr></table></div>', 'tables.missing_caption', 'table'],
            'th scope' => ['<div>'.str_replace('{a}', '', $th).'</div>', '<div>'.str_replace('{a}', ' :scope="s"', $th).'</div>', 'tables.th_missing_scope', 'th'],
            'cell headers' => ['<div><table><caption>C</caption><tr><td>A</td></tr><tr><td>1</td></tr></table></div>', '<div><table><caption>C</caption><tr><td>A</td></tr><tr><td :headers="h">1</td></tr></table></div>', 'tables.missing_headers', 'table'],
            'document language' => [$document(str_replace('{lang}', '', $page)), $document(str_replace('{lang}', ' :lang="locale"', $page)), 'language.missing_lang', 'html'],
            'page title' => [$document(str_replace('{lang}', ' lang="en"', $page), '<title></title>'), $document(str_replace('{lang}', ' lang="en"', $page), '<title x-text="t"></title>'), 'page_title.empty_title', 'title'],
            'autocomplete' => ['<div><input type="email" name="email" aria-label="E-Mail"></div>', '<div><input type="email" name="email" aria-label="E-Mail" :autocomplete="a"></div>', 'input_purpose.missing_autocomplete', 'input'],
            'error attributes' => ['<div><form novalidate aria-label="F"><input type="email" name="email" aria-label="E-Mail" autocomplete="email"></form></div>', '<div><form novalidate aria-label="F"><input type="email" name="email" aria-label="E-Mail" autocomplete="email" :aria-invalid="bad"></form></div>', 'error_handling.no_error_strategy', 'form'],
            'live region' => ['<div><div class="alert">Saved</div></div>', '<div><div class="alert" :aria-live="mode">Saved</div></div>', 'status_messages.alert_without_live_region', 'div.alert'],
        ];
    }

    #[DataProvider('otherMissingChecks')]
    public function test_other_checks_for_a_missing_name_attribute_or_content_accept_a_binding(string $static, string $bound, string $key, string $element): void
    {
        $this->assertFinding($this->violations($static), $key, $element);
        $this->assertNoFinding($this->violations($bound), [$key]);
        $this->assertFinding($this->violations($bound, ['rendered' => true]), $key, $element);
    }

    /**
     * Finding A2 (D3): the login form of the Livewire starter kit (livewire/auth/login.blade.php) as Flux's Blade stubs
     * render it: flux:input with a label (field, label, input, error), flux:checkbox with a label (an inline field with a
     * ui-checkbox), flux:link and a flux:button with text, in a page frame with a main landmark and a heading.
     */
    private const STARTER_KIT_LOGIN = <<<'HTML'
        <!DOCTYPE html>
        <html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Log in - Laravel</title></head>
        <body class="min-h-screen bg-white antialiased"><main class="flex min-h-svh flex-col items-center justify-center gap-6 p-6">
        <h1 class="text-xl font-semibold">Log in to your account</h1>
        <form method="POST" wire:submit="login" class="flex flex-col gap-6">
            <ui-field class="min-w-0 block *:data-flux-label:mb-3 [&>[data-flux-label]+[data-flux-description]]:mt-0" data-flux-field>
                <ui-label class="inline-flex items-center text-sm font-medium [:where(&)]:text-zinc-800" data-flux-label>
                    Email address
                </ui-label>
                <div class="w-full relative block group/input" data-flux-input>
                    <input type="email" class="w-full border block appearance-none text-base rounded-lg py-2 h-10 ps-3 pe-3 bg-white" required autofocus autocomplete="email" placeholder="email@example.com" wire:model="email" name="email" data-flux-control data-flux-group-target>
                </div>
                <div role="alert" aria-live="polite" aria-atomic="true" class="mt-3 text-sm font-medium text-red-500 hidden" data-flux-error></div>
            </ui-field>
            <div class="relative">
                <ui-field class="min-w-0 block *:data-flux-label:mb-3" data-flux-field>
                    <ui-label class="inline-flex items-center text-sm font-medium [:where(&)]:text-zinc-800" data-flux-label>
                        Password
                    </ui-label>
                    <div class="w-full relative block group/input" data-flux-input>
                        <input type="password" class="w-full border block appearance-none text-base rounded-lg py-2 h-10 ps-3 pe-3 bg-white" required autocomplete="current-password" placeholder="Password" wire:model="password" name="password" data-flux-control data-flux-group-target>
                    </div>
                    <div role="alert" aria-live="polite" aria-atomic="true" class="mt-3 text-sm font-medium text-red-500 hidden" data-flux-error></div>
                </ui-field>
                <a href="/forgot-password" class="absolute top-0 text-sm end-0 inline font-medium underline" wire:navigate data-flux-link>Forgot your password?</a>
            </div>
            <ui-field variant="inline" class="min-w-0 grid gap-x-3 gap-y-1.5 has-[[data-flux-control]~[data-flux-label]]:grid-cols-[auto_1fr]" data-flux-field>
                <ui-checkbox wire:model="remember" class="flex size-[1.125rem] rounded-[.3rem] mt-px outline-offset-2" data-flux-control data-flux-checkbox>
                    <div class="shrink-0 size-[1.125rem] rounded-[.3rem] flex justify-center items-center" data-flux-checkbox-indicator><svg class="shrink-0 size-3.5 hidden" data-flux-icon xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true" data-slot="icon"><path fill-rule="evenodd" d="M16.704 4.153a.75.75 0 0 1 .143 1.052l-8 10.5a.75.75 0 0 1-1.127.075l-4.5-4.5a.75.75 0 0 1 1.06-1.06l3.894 3.893 7.48-9.817a.75.75 0 0 1 1.05-.143Z" clip-rule="evenodd"/></svg></div>
                </ui-checkbox>
                <ui-label class="inline-flex items-center text-sm font-medium [:where(&)]:text-zinc-800" data-flux-label>
                    Remember me
                </ui-label>
                <div role="alert" aria-live="polite" aria-atomic="true" class="mt-3 text-sm font-medium text-red-500 hidden" data-flux-error></div>
            </ui-field>
            <div class="flex items-center justify-end">
                <button type="submit" class="relative items-center font-medium justify-center gap-2 whitespace-nowrap h-10 text-sm rounded-lg ps-4 pe-4 inline-flex w-full" data-flux-button data-test="login-button">Log in</button>
            </div>
        </form>
        </main></body></html>
        HTML;

    public function test_livewire_starter_kit_login_form_has_no_errors(): void
    {
        $violations = $this->violations(self::STARTER_KIT_LOGIN);
        $errors = array_filter($violations, fn (Violation $violation) => $violation->severity === Severity::Error);

        $this->assertSame([], array_values(array_map(fn (Violation $violation) => $violation->key.' '.$violation->element, $errors)), $this->describe($violations));
    }

    public function test_a_flux_label_with_bound_text_names_its_control(): void
    {
        $html = '<div><ui-field><ui-label x-text="label"></ui-label><input type="text" name="q"></ui-field></div>';

        $this->assertNoFinding($this->violations($html), ['forms.control_missing_label']);
        $this->assertFinding($this->violations($html, ['rendered' => true]), 'forms.control_missing_label', 'input');
    }
}
