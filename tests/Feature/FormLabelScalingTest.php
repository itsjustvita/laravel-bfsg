<?php

namespace ItsJustVita\LaravelBfsg\Tests\Feature;

use ItsJustVita\LaravelBfsg\Analyzers\FormAnalyzer;
use ItsJustVita\LaravelBfsg\Dom\HtmlDocument;
use ItsJustVita\LaravelBfsg\Tests\Support\PerformanceBudget;
use ItsJustVita\LaravelBfsg\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

class FormLabelScalingTest extends TestCase
{
    private function labelledForm(): HtmlDocument
    {
        $body = '';

        for ($i = 0; $i < 4000; $i++) {
            $body .= sprintf('<label for="f%d">Field %d *</label><input type="text" id="f%d" name="f%d" required>', $i, $i, $i, $i);
        }

        return HtmlDocument::fromHtml('<html lang="en"><head><title>Forms</title></head><body><main><form>'.$body.'</form></main></body></html>');
    }

    public function test_many_labelled_controls_are_analyzed_without_violations(): void
    {
        $violations = (new FormAnalyzer)->analyze($this->labelledForm());

        $this->assertSame([], array_map(fn ($v) => $v->key, $violations));
    }

    #[Group('performance')]
    public function test_many_labelled_controls_are_analyzed_within_the_time_budget(): void
    {
        $document = $this->labelledForm();

        $start = microtime(true);
        (new FormAnalyzer)->analyze($document);
        $elapsed = microtime(true) - $start;

        $this->assertLessThan(PerformanceBudget::seconds(1.0), $elapsed, sprintf('forms took %.2f s for 4000 labelled controls', $elapsed));
    }

    /** @return array<string, array{0: string, 1: array<string, int>}> labels around many controls or labels, with the findings */
    public static function wrappingLabels(): array
    {
        $depth = 230;

        return [
            '3 000 inputs in a label' => ['<label>Name '.str_repeat('<input type="text">', 3000).'</label>', ['forms.control_missing_label' => 2999]],
            '3 000 inputs in a label that binds for' => ['<label :for="id">Name '.str_repeat('<input type="text">', 3000).'</label>', []],
            '3 000 inputs in an empty label that binds for' => ['<label :for="id">'.str_repeat('<input type="text">', 3000).'</label>', ['forms.control_missing_label' => 3000]],
            '3 000 required inputs in a label' => ['<label>'.str_repeat('Name ', 20000).str_repeat('<input type="text" aria-label="A" required>', 3000).'</label>', ['forms.required_not_indicated' => 3000]],
            '3 000 selects in a label that binds for' => ['<label :for="id">Name '.str_repeat('<select><option>A</option></select>', 3000).'</label>', []],
            '3 000 inputs with one id and 3 000 labels for it' => [str_repeat('<label for="a"></label><input type="text" id="a">', 3000), ['forms.control_missing_label' => 3000]],
            // All labels name the one input: each element between them is read once, not once per label around it.
            '2 000 nested labels' => [str_repeat('<label><b></b>', 2000).'<input type="text">'.str_repeat('</label>', 2000), ['forms.control_missing_label' => 1]],
            '230 nested labels around 20 000 elements' => [str_repeat('<label>', $depth).str_repeat('<b></b>', 20000).'<input type="text">'.str_repeat('</label>', $depth), ['forms.control_missing_label' => 1]],
            '230 nested labels around 3 000 inputs' => [str_repeat('<label>', $depth).str_repeat('<input type="text">', 3000).str_repeat('</label>', $depth), ['forms.control_missing_label' => 3000]],
        ];
    }

    /** @param  array<string, int>  $findings */
    #[Group('performance')]
    #[DataProvider('wrappingLabels')]
    public function test_wrapping_labels_are_read_once(string $body, array $findings): void
    {
        $document = HtmlDocument::fromHtml('<html lang="en"><head><title>Forms</title></head><body><main><form>'.$body.'</form></main></body></html>');

        $start = microtime(true);
        $violations = (new FormAnalyzer)->analyze($document);
        $elapsed = microtime(true) - $start;

        $this->assertSame($findings, array_count_values(array_map(fn ($violation) => $violation->key, $violations)));
        $this->assertLessThan(PerformanceBudget::seconds(1.5), $elapsed, sprintf('forms took %.2f s', $elapsed));
    }

    public function test_labels_for_returns_every_label_for_an_id_in_document_order(): void
    {
        $document = HtmlDocument::fromHtml('<body><label for="a">One</label><label for="b">Other</label><input id="a"><label for="a">Two</label><label for=" a">Spaced</label></body>');

        $this->assertSame(['One', 'Two'], array_map(fn ($label) => $label->textContent, $document->labelsFor('a')));
        $this->assertSame(['Other'], array_map(fn ($label) => $label->textContent, $document->labelsFor('b')));
        $this->assertSame([], $document->labelsFor('missing'));
    }

    public function test_label_map_is_rebuilt_after_elements_are_removed(): void
    {
        $document = HtmlDocument::fromHtml('<body><label for="a" class="gone">One</label><label for="a">Two</label><input id="a"></body>');

        $this->assertCount(2, $document->labelsFor('a'));

        $document->removeMatching(['.gone']);

        $this->assertSame(['Two'], array_map(fn ($label) => $label->textContent, $document->labelsFor('a')));
    }
}
