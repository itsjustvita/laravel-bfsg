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

/** D2: AccessibleName::isDynamic() and the per-document lookup of labels that bind `for` stay linear. */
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
}
