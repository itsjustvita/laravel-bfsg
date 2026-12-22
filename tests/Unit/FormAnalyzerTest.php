<?php

namespace ItsJustVita\LaravelBfsg\Tests\Unit;

use ItsJustVita\LaravelBfsg\Analyzers\FormAnalyzer;
use ItsJustVita\LaravelBfsg\Contracts\Analyzer;
use ItsJustVita\LaravelBfsg\Dom\AccessibleName;
use ItsJustVita\LaravelBfsg\Dom\HtmlDocument;
use ItsJustVita\LaravelBfsg\Severity;
use ItsJustVita\LaravelBfsg\Tests\Support\AnalyzerTestCase;
use ItsJustVita\LaravelBfsg\Violation;
use PHPUnit\Framework\Attributes\DataProvider;

class FormAnalyzerTest extends AnalyzerTestCase
{
    protected function analyzer(): Analyzer
    {
        return new FormAnalyzer;
    }

    public function test_detects_inputs_without_labels(): void
    {
        $violations = $this->analyze('<form><input type="text" name="email"></form>');

        $violation = $this->assertHasViolation($violations, 'forms.control_missing_label', element: 'input', severity: Severity::Error);
        $this->assertSame('4.1.2', $violation->rule);
        $this->assertSame(['1.3.1', '3.3.2'], $violation->related);
        $this->assertSame(['name' => 'email', 'type' => 'text'], $violation->params);
        $this->assertCount(1, $violations);
    }

    public function test_input_without_type_and_uppercase_type_are_checked(): void
    {
        $violations = $this->analyze('<form><input name="a"><input TYPE="Email" name="b"><input type="HIDDEN" name="c"></form>');

        $this->assertViolationCount($violations, 'forms.control_missing_label', 2);
        $this->assertSame([['name' => 'a', 'type' => 'text'], ['name' => 'b', 'type' => 'email']], array_map(fn ($v) => $v->params, $violations));
    }

    public function test_accepts_every_naming_technique(): void
    {
        $html = '<form>'
            .'<label for="a">Email</label><input type="text" id="a">'
            .'<label>Name <input type="text"></label>'
            .'<input type="text" aria-label="Search">'
            .'<span id="lbl">Phone</span><input type="tel" aria-labelledby="lbl">'
            .'<input type="text" title="Postcode">'
            .'<select aria-label="Country"><option>DE</option></select>'
            .'<textarea aria-label="Message"></textarea>'
            .'</form>';

        $this->assertSame([], $this->analyze($html));
    }

    public function test_empty_label_does_not_count(): void
    {
        $violations = $this->analyze('<form><label for="x"> </label><input type="text" id="x" name="x"></form>');

        $this->assertHasViolation($violations, 'forms.control_missing_label', element: 'input#x');
    }

    public function test_label_lookup_is_safe_for_ids_with_quotes(): void
    {
        $html = '<form><label for="it\'s">Item</label><input type="text" id="it\'s"><input type="text" id="a&quot;b\'c"></form>';

        $violations = $this->analyze($html);

        $this->assertViolationCount($violations, 'forms.control_missing_label', 1);
    }

    public function test_detects_textareas_and_selects_without_labels(): void
    {
        $violations = $this->analyze('<form><textarea name="message"></textarea><select name="country"><option>DE</option></select></form>');

        $this->assertSame(['name' => 'message', 'type' => 'textarea'], $this->assertHasViolation($violations, 'forms.control_missing_label', element: 'textarea')->params);
        $this->assertSame(['name' => 'country', 'type' => 'select'], $this->assertHasViolation($violations, 'forms.control_missing_label', element: 'select')->params);
    }

    public function test_name_param_falls_back_to_id_then_unnamed(): void
    {
        $violations = $this->analyze('<form><input type="text" id="phone"><input type="text"></form>');

        $this->assertSame('phone', $this->assertHasViolation($violations, 'forms.control_missing_label', element: 'input#phone')->params['name']);
        $this->assertContains('unnamed', array_map(fn ($v) => $v->params['name'], $violations));
    }

    public function test_hidden_controls_and_buttons_are_not_labelled_controls(): void
    {
        $html = '<form><input type="hidden" name="_token"><input type="submit"><input type="reset"><input type="image" src="go.png" alt="Go">'
            .'<div hidden><input type="text" name="ghost"></div></form>';

        $this->assertSame([], $this->analyze($html));
    }

    public function test_detects_buttons_without_name(): void
    {
        $html = '<form><button id="icon"><svg aria-hidden="true"></svg></button><input type="button" id="ib">'
            .'<div role="button" id="rb" tabindex="0"></div>'
            .'<button>Send</button><button aria-label="Close">×</button><input type="submit"></form>';

        $violations = $this->analyze($html);

        $violation = $this->assertHasViolation($violations, 'forms.button_missing_name', element: 'button#icon', severity: Severity::Error);
        $this->assertSame('4.1.2', $violation->rule);
        $this->assertSame(['tag' => 'button'], $violation->params);
        $this->assertHasViolation($violations, 'forms.button_missing_name', element: 'input#ib');
        $this->assertHasViolation($violations, 'forms.button_missing_name', element: 'div#rb');
        $this->assertViolationCount($violations, 'forms.button_missing_name', 3);
    }

    public function test_radio_group_needs_a_group_label(): void
    {
        $html = '<form>'
            .'<label><input type="radio" name="size" value="s"> S</label><label><input type="radio" name="size" value="m"> M</label>'
            .'<fieldset><legend>Colour</legend><label><input type="radio" name="colour"> Red</label><label><input type="radio" name="colour"> Blue</label></fieldset>'
            .'<div role="radiogroup" aria-label="Shipping"><label><input type="radio" name="ship"> Std</label><label><input type="radio" name="ship"> Exp</label></div>'
            .'<label><input type="radio" name="single"> Only one</label>'
            .'</form>';

        $violations = $this->analyze($html);

        $violation = $this->assertHasViolation($violations, 'forms.radio_group_missing_legend', element: 'input', severity: Severity::Warning);
        $this->assertSame('1.3.1', $violation->rule);
        $this->assertSame(['name' => 'size'], $violation->params);
        $this->assertViolationCount($violations, 'forms.radio_group_missing_legend', 1);
    }

    public function test_required_field_without_visible_indication(): void
    {
        $html = '<form><label for="a">Email</label><input type="email" id="a" name="email" required>'
            .'<label for="b">Name <span aria-hidden="true">*</span></label><input id="b" name="name" required>'
            .'<label for="c">Telefon (Pflichtfeld)</label><input id="c" name="tel" aria-required="TRUE">'
            .'</form>';

        $violations = $this->analyze($html);

        $violation = $this->assertHasViolation($violations, 'forms.required_not_indicated', element: 'input#a', severity: Severity::Notice);
        $this->assertSame('3.3.2', $violation->rule);
        $this->assertSame(['name' => 'email'], $violation->params);
        $this->assertViolationCount($violations, 'forms.required_not_indicated', 1);
    }

    public function test_form_level_required_hint_counts(): void
    {
        $html = '<form aria-describedby="hint"><p id="hint">Fields marked * are required.</p><label for="a">Email</label><input id="a" required></form>'
            .'<form><fieldset><legend>Alle Felder sind erforderlich</legend><label for="b">Ort</label><input id="b" required></fieldset></form>';

        $this->assertNoViolation($this->analyze($html), 'forms.required_not_indicated');
    }

    public function test_unnamed_form_and_required_without_aria_required_are_not_findings(): void
    {
        $this->assertSame([], $this->analyze('<form><label for="e">E-Mail *</label><input id="e" required></form>'));
    }

    public function test_radix_checkbox_with_label_for_has_no_button_missing_name(): void
    {
        $html = '<button type="button" role="checkbox" aria-checked="false" data-state="unchecked" value="on" id="remember"></button><label for="remember">Remember me</label>';

        $this->assertNoViolation($this->analyze($html), 'forms.button_missing_name');
    }

    public function test_labelledby_names_from_the_referenced_aria_label_and_alt(): void
    {
        $html = '<form><span id="lbl" aria-label="Search the site"></span><input type="text" name="q" aria-labelledby="lbl">'
            .'<img id="logo" src="l.png" alt="Acme"><button type="button" aria-labelledby="logo"></button></form>';

        $violations = $this->analyze($html);

        $this->assertNoViolation($violations, 'forms.control_missing_label');
        $this->assertNoViolation($violations, 'forms.button_missing_name');
    }

    /**
     * The controls reported as forms.control_missing_label, by their name param.
     *
     * @param  list<Violation>  $violations
     * @return list<string>
     */
    private function unlabelled(array $violations): array
    {
        return array_values(array_map(
            fn (Violation $violation) => (string) $violation->params['name'],
            array_filter($violations, fn (Violation $violation) => $violation->key === 'forms.control_missing_label'),
        ));
    }

    // The labeled control (D6) controls: they pass before and after the change.
    public function test_controls_labelled_by_their_own_label_are_not_missing_one(): void
    {
        $html = '<form><label>One <input name="one"></label><label for="two">Two <input name="two" id="two"></label>'
            .'<label><input type="checkbox" name="three"> Three</label><label :for="id">Four <input name="four"><input name="five"></label></form>';

        $this->assertSame([], $this->unlabelled($this->analyze($html)));
    }

    /** @return array<string, array{0: string, 1: list<string>}> markup and the names of the unlabelled controls: the table of D6 */
    public static function wrappingLabels(): array
    {
        return [
            'two controls' => ['<label>Name <input name="a"><input name="b"></label>', ['b']],
            'for another control' => ['<label for="b">Name <input name="a"></label><input name="b" id="b">', ['a']],
            'for the second control' => ['<label for="b">Name <input name="a"><input name="b" id="b"></label>', ['a']],
            'for a missing id' => ['<label for="zz">Name <input name="a"></label>', ['a']],
            'an empty for' => ['<label for="">Name <input name="a"></label>', ['a']],
            'a hidden input first' => ['<label>Name <input type="hidden" name="h"><input name="a"></label>', []],
            'a custom element first' => ['<label>Name <my-x></my-x><input name="a"></label>', []],
            'a button first' => ['<label>Name <button>Go</button><input name="a"></label>', ['a']],
            'nested labels' => ['<label>Outer <label>Inner <input name="a"></label></label>', []],
        ];
    }

    /** @param  list<string>  $unlabelled */
    #[DataProvider('wrappingLabels')]
    public function test_a_wrapping_label_labels_only_its_labeled_control(string $html, array $unlabelled): void
    {
        $this->assertSame($unlabelled, $this->unlabelled($this->analyze('<form>'.$html.'</form>')));
    }

    // The marker in a label is a visual hint, not a name: it is next to every control the label wraps, as in 3.2.0.
    public function test_the_marker_of_a_wrapping_label_indicates_required_for_every_control_in_it(): void
    {
        $html = '<form><label>Date * <input name="day" aria-label="Day" required><input name="month" aria-label="Month" required></label>'
            .'<label for="z">Ort (Pflichtfeld) <input name="city" aria-label="Ort" required></label>'
            .'<label>Outer * <label for="z">Inner <input name="nested" aria-label="Nested" required></label></label>'
            .'<label>Period <input name="from" aria-label="From" required><input name="to" aria-label="To" required></label>'
            .'<input name="alone" aria-label="Alone" required></form>';

        $violations = array_values(array_filter($this->analyze($html), fn (Violation $violation) => $violation->key === 'forms.required_not_indicated'));

        $this->assertSame(['from', 'to', 'alone'], array_map(fn (Violation $violation) => $violation->params['name'], $violations));
    }

    // Flux (finding A2, D3) controls: they pass before and after the change.

    public function test_second_control_in_a_flux_field_gets_no_name_from_the_label(): void
    {
        $violations = $this->analyze('<form><ui-field><ui-label>Name</ui-label><input name="first"><input name="last"></ui-field></form>');

        $this->assertContains('last', $this->unlabelled($violations));
    }

    public function test_control_in_a_nested_flux_field_without_label_is_still_unlabelled(): void
    {
        $violations = $this->analyze('<form><ui-field><ui-label>Address</ui-label><ui-field><input type="text" name="street"></ui-field></ui-field></form>');

        $this->assertSame(['street'], $this->unlabelled($violations));
    }

    public function test_ui_label_outside_a_field_names_nothing(): void
    {
        $html = '<form><div><ui-label>Email</ui-label><input type="email" name="email"></div>'
            .'<ui-label>Phone</ui-label><ui-field><input type="tel" name="phone"></ui-field></form>';

        $this->assertSame(['email', 'phone'], $this->unlabelled($this->analyze($html)));
    }

    public function test_flux_field_without_a_label_is_still_unlabelled(): void
    {
        $html = '<form><ui-field><input type="email" name="email"></ui-field>'
            .'<ui-field><ui-description>Where the invoice goes</ui-description><input type="email" name="billing"></ui-field></form>';

        $this->assertSame(['email', 'billing'], $this->unlabelled($this->analyze($html)));
    }

    // Flux's script matches the tag names ui-field and ui-label; data-flux-* attributes on other elements name nothing.
    public function test_custom_element_wrapper_that_is_not_flux_names_nothing(): void
    {
        $html = '<form><my-field><my-label>Email</my-label><input name="email"></my-field>'
            .'<div data-flux-field><span data-flux-label>Phone</span><input type="tel" name="phone" data-flux-control></div></form>';

        $this->assertSame(['email', 'phone'], $this->unlabelled($this->analyze($html)));
    }

    // Flux's isControl() matches an input of any type: a hidden input that comes first takes the label, as in the browser.
    public function test_hidden_input_first_in_a_flux_field_takes_the_label(): void
    {
        $violations = $this->analyze('<form><ui-field><ui-label>Email</ui-label><input type="hidden" name="_token" value="t"><input type="email" name="email"></ui-field></form>');

        $this->assertSame(['email'], $this->unlabelled($violations));
    }

    public function test_flux_control_before_an_input_takes_the_label(): void
    {
        $violations = $this->analyze('<form><ui-field><ui-label>Country</ui-label><ui-select data-flux-control></ui-select><input type="text" name="other"></ui-field></form>');

        $this->assertSame(['other'], $this->unlabelled($violations));
    }

    // Template content and the children of a ui-editor are not walked by Flux's ui-field.
    public function test_flux_label_does_not_reach_into_templates_or_a_ui_editor(): void
    {
        $html = '<form><ui-field><template><ui-label>Email</ui-label></template><input type="email" name="email"></ui-field>'
            .'<ui-field><ui-label>Notes</ui-label><ui-editor><input type="text" name="link"></ui-editor></ui-field></form>';

        $this->assertSame(['email', 'link'], $this->unlabelled($this->analyze($html)));
    }

    public function test_flux_legend_names_only_its_closest_fieldset(): void
    {
        $radios = fn (string $name) => '<input type="radio" name="'.$name.'" aria-label="A"><input type="radio" name="'.$name.'" aria-label="B">';
        $html = '<form><fieldset><fieldset><ui-legend>Inner</ui-legend></fieldset>'.$radios('a').'</fieldset>'
            .'<div role="radiogroup"><ui-legend>Shipping</ui-legend>'.$radios('b').'</div>'
            .'<ui-legend>Payment</ui-legend>'.$radios('c').'</form>';

        $violations = $this->analyze($html);

        $this->assertSame(['a', 'b', 'c'], array_map(fn (Violation $violation) => $violation->params['name'], $violations));
        $this->assertViolationCount($violations, 'forms.radio_group_missing_legend', 3);
    }

    /** @return array<string, array{0: string}> Flux group controls, rendered without data-flux-control (ruling R15) */
    public static function fluxGroups(): array
    {
        return [
            'radio group' => ['<ui-radio-group data-flux-radio-group><ui-field><ui-radio data-flux-control></ui-radio><ui-label>Free</ui-label></ui-field></ui-radio-group>'],
            'checkbox group' => ['<ui-checkbox-group data-flux-checkbox-group><ui-field><ui-checkbox data-flux-control></ui-checkbox><ui-label>Free</ui-label></ui-field></ui-checkbox-group>'],
        ];
    }

    // The group element is the outer field's control: the outer label does not reach a native control after it.
    #[DataProvider('fluxGroups')]
    public function test_flux_group_takes_the_label_of_its_field(string $group): void
    {
        $violations = $this->analyze('<form><ui-field><ui-label>Plan</ui-label>'.$group.'<input type="text" name="other"></ui-field></form>');

        $this->assertSame(['other'], $this->unlabelled($violations));
    }

    // Flux writes aria-labelledby on the first child of a ui-* control only when that child is a button.
    public function test_only_the_first_child_button_of_a_flux_control_takes_the_label(): void
    {
        $html = '<form><ui-field><ui-label>Country</ui-label><ui-select data-flux-control><span></span><button type="button" id="later"></button></ui-select></ui-field>'
            .'<ui-field><ui-label>Menu</ui-label><ui-dropdown><button type="button" id="plain"></button></ui-dropdown></ui-field></form>';

        $violations = $this->analyze($html);

        $this->assertHasViolation($violations, 'forms.button_missing_name', element: 'button#later');
        $this->assertHasViolation($violations, 'forms.button_missing_name', element: 'button#plain');
    }

    /** Finding A2, repro verbatim: a Flux input as the Livewire starter kit renders it. */
    private const FLUX_EMAIL = '<ui-field data-flux-field><ui-label data-flux-label>Email address</ui-label><div data-flux-input><input type="email" name="email" required autocomplete="email" data-flux-control wire:model="email"></div></ui-field>';

    public function test_flux_field_label_names_its_first_control(): void
    {
        $this->assertNoViolation($this->analyze(self::FLUX_EMAIL), 'forms.control_missing_label');

        $document = HtmlDocument::fromHtml(self::FLUX_EMAIL);
        $this->assertSame('Email address', AccessibleName::of($document->query('//input')[0], $document));
    }

    public function test_flux_legend_names_its_fieldset(): void
    {
        $html = '<fieldset><ui-legend>Shipping</ui-legend><input type="radio" name="s" aria-label="A"><input type="radio" name="s" aria-label="B"></fieldset>';

        $this->assertNoViolation($this->analyze($html), 'forms.radio_group_missing_legend');
    }

    // A named Flux control goes on to the required check; the label's aria-hidden asterisk or badge (label:badge) counts.
    public function test_flux_label_text_counts_for_the_required_indication(): void
    {
        $html = '<form><ui-field><ui-label>Email</ui-label><input type="email" name="email" required></ui-field>'
            .'<ui-field><ui-label>Name <span aria-hidden="true">*</span></ui-label><input name="name" required></ui-field>'
            .'<ui-field><ui-label>Phone <span class="ms-1.5" aria-hidden="true">Required</span></ui-label><input type="tel" name="phone" required></ui-field></form>';

        $violations = $this->analyze($html);

        $this->assertSame(['name' => 'email'], $this->assertHasViolation($violations, 'forms.required_not_indicated')->params);
        $this->assertCount(1, $violations);
    }

    /** Ruling R16: the two-factor form of the starter kit, flux:otp with a label and six flux:otp.input (the stubs otp/index and otp/input). */
    private static function twoFactor(string $template = 'Character {current} of {total}'): string
    {
        $input = '<div class="w-8! grow-0 has-focus-within:z-10 w-full relative block group/input" data-flux-input>'
            .'<input type="text" class="w-full border block px-0! py-3 text-center" inputmode="numeric" data-flux-otp-input data-flux-control data-flux-group-target></div>';

        return '<form method="POST" wire:submit="verify"><ui-field class="min-w-0 block" data-flux-field>'
            .'<ui-label class="sr-only inline-flex items-center text-sm font-medium" data-flux-label>Authentication code</ui-label>'
            .'<ui-otp x-model="code" name="code" class="flex items-center gap-2 isolate w-fit" data-flux-otp data-flux-control role="group" data-flux-input-aria-label="'.$template.'">'
            .str_repeat($input, 6).'</ui-otp>'
            .'<div role="alert" aria-live="polite" aria-atomic="true" class="mt-3 text-sm font-medium text-red-500 hidden" data-flux-error></div></ui-field>'
            .'<button type="submit" data-flux-button>Continue</button></form>';
    }

    public function test_flux_otp_inputs_are_named_as_the_script_names_them(): void
    {
        $this->assertSame([], $this->unlabelled($this->analyze(self::twoFactor())));

        $document = HtmlDocument::fromHtml(self::twoFactor());
        $this->assertSame('Character 3 of 6', AccessibleName::of($document->query('//input')[2], $document));
        $this->assertSame('Authentication code', AccessibleName::of($document->query('//ui-otp')[0], $document), 'the field label names the ui-otp');

        $document = HtmlDocument::fromHtml(self::twoFactor('Zeichen {current} von {total}'));
        $this->assertSame('Zeichen 6 von 6', AccessibleName::of($document->query('//input')[5], $document));
    }

    public function test_otp_input_outside_a_ui_otp_is_still_unlabelled(): void
    {
        $violations = $this->analyze('<form><div data-flux-otp role="group"><input type="text" name="digit" data-flux-otp-input></div></form>');

        $this->assertSame(['digit'], $this->unlabelled($violations));
    }

    public function test_flux_otp_inputs_keep_their_errors_in_a_rendered_document(): void
    {
        $this->assertViolationCount($this->analyze(self::twoFactor(), ['rendered' => true]), 'forms.control_missing_label', 6);
    }

    // Flux keeps an id the author gave the label or legend and writes that value into aria-labelledby (R()).
    public function test_a_flux_label_or_legend_names_through_its_own_id(): void
    {
        $html = '<form><ui-field><ui-label id="">Email</ui-label><input type="email" name="email"></ui-field>'
            .'<ui-field><ui-label id="phone-label">Phone</ui-label><input type="tel" name="phone"></ui-field>'
            .'<span id="lg"></span><fieldset><ui-legend id="lg">Shipping</ui-legend><input type="radio" name="s" aria-label="A"><input type="radio" name="s" aria-label="B"></fieldset></form>';

        $violations = $this->analyze($html);

        $this->assertSame(['email'], $this->unlabelled($violations));
        $this->assertSame(['name' => 's'], $this->assertHasViolation($violations, 'forms.radio_group_missing_legend')->params);
    }

    // The control that passes the name to its button never gets aria-labelledby, so each label overwrites the button's.
    public function test_with_the_button_redirect_the_last_flux_label_names_the_button(): void
    {
        $html = '<form><ui-field><ui-label>Country</ui-label><ui-select data-flux-control><button type="button" id="b"></button></ui-select><ui-label></ui-label></ui-field></form>';

        $this->assertHasViolation($this->analyze($html), 'forms.button_missing_name', element: 'button#b');
    }

    // In a rendered document Flux has run: its aria-labelledby is in the DOM or the control has no name.
    public function test_flux_label_does_not_count_in_a_rendered_document(): void
    {
        $violations = $this->analyze(self::FLUX_EMAIL, ['rendered' => true]);

        $this->assertSame(['email'], $this->unlabelled($violations));
    }
}
