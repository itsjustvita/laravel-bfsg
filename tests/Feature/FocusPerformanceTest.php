<?php

namespace ItsJustVita\LaravelBfsg\Tests\Feature;

use ItsJustVita\LaravelBfsg\Analyzers\FocusAnalyzer;
use ItsJustVita\LaravelBfsg\Dom\HtmlDocument;
use ItsJustVita\LaravelBfsg\Severity;
use ItsJustVita\LaravelBfsg\Tests\Support\PerformanceBudget;
use ItsJustVita\LaravelBfsg\Tests\TestCase;
use ItsJustVita\LaravelBfsg\Violation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** I3: the time FocusAnalyzer takes for many focus rules on a large, deeply nested page. */
class FocusPerformanceTest extends TestCase
{
    /** The 5 seconds of the stylesheet check and the query that runs when they are over. */
    private const BUDGET_SECONDS = 6.0;

    /** @return list<Violation> */
    private function analyzeWithin(float $seconds, string $css, string $body): array
    {
        $document = HtmlDocument::fromHtml('<html><head><style>'.$css.'</style></head><body><a href="/">Link</a>'.$body.'</body></html>');

        $start = microtime(true);
        $violations = (new FocusAnalyzer)->analyze($document);
        $elapsed = microtime(true) - $start;

        $this->assertLessThan(PerformanceBudget::seconds($seconds), $elapsed, sprintf('focus took %.2f s', $elapsed));

        return $violations;
    }

    /** 2 400 elements below 200 levels. */
    private function nested(): string
    {
        return str_repeat('<div class="a b">', 200).str_repeat('<p class=x><b class=a>t</b></p>', 2400).str_repeat('</div>', 200);
    }

    /** @param  string  $rule  with `$i` for the number of the rule */
    private function rules(string $rule, int $count): string
    {
        return implode("\n", array_map(fn (int $i) => str_replace('$i', (string) $i, $rule), range(1, $count)));
    }

    /** @return array<string, array{0: string}> */
    public static function rulesWithoutAMatch(): array
    {
        return [
            'an unknown ancestor' => ['.q$i .a .b b:focus{outline:none}'],
            'unknown names in every argument' => ['b:is(.q$i .a *, .r .a *):focus{outline:none}'],
            'an unknown attribute' => ['.a .b b[t$i]:focus{outline:none}'],
            'an unknown class' => ['.a .b b.q$i:focus{outline:none}'],
            'an unknown ancestor of an indicator' => ['.q$i .a .b a:focus{outline:2px solid #005fcc}'],
        ];
    }

    // A rule that needs a name the page does not have is skipped without a query.
    #[Group('performance')]
    #[DataProvider('rulesWithoutAMatch')]
    public function test_rules_for_names_the_page_does_not_have_need_no_query(string $rule): void
    {
        $violations = $this->analyzeWithin(1.0, $this->rules($rule, 200).' a:focus{outline:none}', $this->nested());

        $this->assertSame([[Severity::Error, 'a:focus', []]], array_map(fn (Violation $violation) => [$violation->severity, $violation->params['selector'], $violation->tags], $violations));
    }

    /** @return array<string, array{0: string}> */
    public static function rulesThatNeedAQuery(): array
    {
        return [
            'removals' => ['.a .b b:not(.q$i):focus{outline:none}'],
            'indicators' => ['.a .b b:not(.q$i):focus{outline:2px solid #005fcc}'],
            'outline longhands' => ['.a .b b:not(.q$i):focus{outline-style:solid}'],
        ];
    }

    // What the deadline does not reach is undecided: neither an error nor silent.
    #[Group('performance')]
    #[DataProvider('rulesThatNeedAQuery')]
    public function test_the_stylesheet_check_stops_at_its_deadline(string $rule): void
    {
        $violations = $this->analyzeWithin(self::BUDGET_SECONDS, $this->rules($rule, 1000).' a:focus{outline:none}', $this->nested());

        $this->assertSame([[Severity::Warning, ['approximate']]], array_map(fn (Violation $violation) => [$violation->severity, $violation->tags], $violations));
    }

    // The rules are read once for all resets, not once per reset.
    #[Group('performance')]
    public function test_many_resets_and_many_indicators_on_a_flat_page(): void
    {
        $css = $this->rules('a:not(.q$i):focus{outline:none}', 1000).$this->rules('p:not(.q$i):focus{outline:2px solid #005fcc}', 1000)
            .$this->rules('a:not(.r$i):focus{outline-width:2px}', 1000).$this->rules(':focus{outline-width:$ipx}', 1000).$this->rules(':focus{outline:none}', 5000);
        $violations = $this->analyzeWithin(3.0, $css, str_repeat('<p>Text</p>', 1000));

        $this->assertSame([[Severity::Error, 'focus.outline_removed'], [Severity::Error, 'focus.outline_removed_global']], array_map(fn (Violation $violation) => [$violation->severity, $violation->key], $violations));
    }
}
