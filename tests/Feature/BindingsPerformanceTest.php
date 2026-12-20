<?php

namespace ItsJustVita\LaravelBfsg\Tests\Feature;

use ItsJustVita\LaravelBfsg\Analyzers\FormAnalyzer;
use ItsJustVita\LaravelBfsg\Analyzers\ImageAnalyzer;
use ItsJustVita\LaravelBfsg\Dom\HtmlDocument;
use ItsJustVita\LaravelBfsg\Tests\Support\PerformanceBudget;
use ItsJustVita\LaravelBfsg\Tests\TestCase;
use ItsJustVita\LaravelBfsg\Violation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** D2: AccessibleName::isDynamic() and the per-document lookup of labels that bind `for` stay linear; D3: so does the Flux field lookup. */
class BindingsPerformanceTest extends TestCase
{
    private const PAIRS = 20000;

    private static function page(string $body): HtmlDocument
    {
        return HtmlDocument::fromHtml('<!DOCTYPE html><html lang="en"><head><title>Bindings</title></head><body><main>'.$body.'</main></body></html>');
    }

    /** @param  list<Violation>  $violations */
    private static function keys(array $violations): array
    {
        return array_values(array_unique(array_map(fn (Violation $violation) => $violation->key, $violations)));
    }

    #[Group('performance')]
    public function test_many_bound_attributes_stay_in_budget(): void
    {
        $document = self::page(str_repeat('<button type="button" :aria-label="label"><svg viewBox="0 0 20 20"><path d="M3 5h14"/></svg></button>', self::PAIRS));

        $start = microtime(true);
        $violations = [...(new FormAnalyzer)->analyze($document), ...(new ImageAnalyzer)->analyze($document)];
        $elapsed = microtime(true) - $start;

        $this->assertSame([], self::keys($violations));
        $this->assertLessThan(PerformanceBudget::seconds(2.0), $elapsed, sprintf('forms and images took %.2f s for %d bound buttons', $elapsed, self::PAIRS));
    }

    /** @return array<string, array{0: int}> pairs per x-data scope */
    public static function scopes(): array
    {
        return ['one scope' => [self::PAIRS], '2 000 scopes' => [10]];
    }

    #[Group('performance')]
    #[DataProvider('scopes')]
    public function test_many_bound_for_labels_stay_in_budget(int $perScope): void
    {
        $scope = '<div x-data="{}">'.str_repeat('<label :for="id">Field</label><input type="text" :id="id">', $perScope).'</div>';
        $document = self::page('<form>'.str_repeat($scope, intdiv(self::PAIRS, $perScope)).'</form>');

        $start = microtime(true);
        $violations = (new FormAnalyzer)->analyze($document);
        $elapsed = microtime(true) - $start;

        $this->assertSame([], self::keys($violations));
        $this->assertLessThan(PerformanceBudget::seconds(2.0), $elapsed, sprintf('forms took %.2f s for %d bound label pairs', $elapsed, self::PAIRS));
    }

    /** 120 levels of $open, each holding 40 empty spans: nested elements whose name walks used to cost O(subtree × depth). */
    private static function nested(string $open, string $close, string $after = ''): HtmlDocument
    {
        $page = self::page(str_repeat($open.str_repeat('<span></span>', 40), 120).str_repeat($close, 120).$after);
        self::assertLessThan(300 * 1024, strlen($page->dom()->saveHTML() ?: ''));

        return $page;
    }

    // Each label that binds `for` is judged once while the scope lookup is built; its walks stop at a nested label.
    #[Group('performance')]
    public function test_nested_labels_that_bind_for_stay_in_budget(): void
    {
        $document = self::nested('<label :for="a">', '</label>', '<input type="text" :id="a">');

        $start = microtime(true);
        $violations = (new FormAnalyzer)->analyze($document);
        $elapsed = microtime(true) - $start;

        $this->assertSame(['forms.control_missing_label'], self::keys($violations), 'no label names anything');
        $this->assertLessThan(PerformanceBudget::seconds(1.0), $elapsed, sprintf('forms took %.2f s for 120 nested labels', $elapsed));
    }

    // One content walk costs O(subtree): only the walk root's rendered state is looked up through its ancestors.
    #[Group('performance')]
    public function test_nested_nameless_buttons_stay_in_budget(): void
    {
        $document = self::nested('<div role="button" tabindex="0">', '</div>');

        $start = microtime(true);
        $violations = (new FormAnalyzer)->analyze($document);
        $elapsed = microtime(true) - $start;

        $this->assertCount(120, $violations);
        $this->assertSame(['forms.button_missing_name'], self::keys($violations));
        // Each of the 120 nameless buttons still reads its whole subtree (twice: the name and isDynamic()), about 0.5 s here.
        $this->assertLessThan(PerformanceBudget::seconds(2.0), $elapsed, sprintf('forms took %.2f s for 120 nested nameless buttons', $elapsed));
    }

    /** @return array<string, array{0: string, 1: float}> Flux fields (D3), one-time-code inputs (R16) and legends, with the budget in seconds */
    public static function fluxFields(): array
    {
        $radios = '<input type="radio" name="s" aria-label="A"><input type="radio" name="s" aria-label="B">';

        return [
            '5 000 fields' => [str_repeat('<ui-field><ui-label>Email</ui-label><input type="email"></ui-field>', 5000), 1.0],
            // Each field holds the next one before its own input: a walk that entered the nested fields would cost O(fields × depth).
            '200 nested fields' => [str_repeat('<ui-field><ui-label>Level</ui-label>'.str_repeat('<span></span>', 100), 200).str_repeat('<input type="text"></ui-field>', 200), 1.0],
            '5 000 OTP inputs' => ['<ui-field><ui-label>Code</ui-label><ui-otp>'.str_repeat('<input data-flux-otp-input>', 5000).'</ui-otp></ui-field>', 1.0],
            // The template is read once per ui-otp: reading it for every input would cost inputs × template length.
            '5 000 OTP inputs with a 150 KB label template' => ['<ui-otp data-flux-input-aria-label="'.str_repeat('a', 150000).' {current}">'.str_repeat('<input data-flux-otp-input>', 5000).'</ui-otp>', 0.1],
            // Sibling legends share their ancestors: one walk per legend up to the fieldset would cost O(legends × depth).
            '10 000 legends at depth 248' => ['<fieldset>'.str_repeat('<div>', 243).str_repeat('<ui-legend>Shipping</ui-legend>', 10000).$radios.str_repeat('</div>', 243).'</fieldset>', 0.2],
        ];
    }

    // The Flux lookups are built once per document: one walk per field that skips nested fields, one walk per outermost
    // ui-otp, and ancestor walks that stop at an ancestor already passed.
    #[Group('performance')]
    #[DataProvider('fluxFields')]
    public function test_many_flux_fields_stay_in_budget(string $fields, float $budget): void
    {
        $document = self::page('<form>'.$fields.'</form>');

        $start = microtime(true);
        $violations = (new FormAnalyzer)->analyze($document);
        $elapsed = microtime(true) - $start;

        $this->assertSame([], self::keys($violations));
        $this->assertLessThan(PerformanceBudget::seconds($budget), $elapsed, sprintf('forms took %.2f s for the Flux elements', $elapsed));
    }
}
