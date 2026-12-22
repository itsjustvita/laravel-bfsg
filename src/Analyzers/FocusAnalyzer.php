<?php

namespace ItsJustVita\LaravelBfsg\Analyzers;

use DOMElement;
use ItsJustVita\LaravelBfsg\Css\CssParser;
use ItsJustVita\LaravelBfsg\Dom\Element;
use ItsJustVita\LaravelBfsg\Severity;

class FocusAnalyzer extends BaseAnalyzer
{
    /** Values that do not paint anything. */
    private const NOTHING = ['none', 'hidden', '0', 'transparent', 'inherit', 'initial', 'unset'];

    /** border-* / background-* properties that do not produce a visible indicator. */
    private const NON_INDICATOR_PROPERTIES = [
        'border-radius', 'border-collapse', 'border-spacing', 'border-image', 'background-image', 'background-size',
        'background-position', 'background-repeat', 'background-clip', 'background-origin', 'background-attachment',
        'background-blend-mode',
    ];

    /** Outline style keywords (none and hidden are handled separately). */
    private const OUTLINE_STYLES = ['auto', 'solid', 'dashed', 'dotted', 'double', 'groove', 'ridge', 'inset', 'outset'];

    /** User-action pseudo-classes outside strings and escapes. */
    private const USER_ACTION_STATE = '/(?:\\\\.|"[^"]*+"|\'[^\']*+\')(*SKIP)(*FAIL)|:(?:hover|focus-visible|focus-within|focus|active|visited)(?![\w-])/is';

    /** A string; like the brackets below it may stay open to the end, so that no part of a selector is read twice. */
    private const QUOTED = '"(?:[^"\\\\]++|\\\\.)*+(?:"|$)|\'(?:[^\'\\\\]++|\\\\.)*+(?:\'|$)';

    /** Escapes and attribute selectors: the patterns below skip them. */
    private const OPAQUE = '(?:\\\\(?:[0-9a-f]{1,6}\s?|.)|\[(?:[^\]"\'\\\\]++|\\\\.|'.self::QUOTED.')*+(?:\]|$))(*SKIP)(*FAIL)';

    /** The arguments of a pseudo-class, with nested ones. */
    private const ARGUMENTS = '(\((?:[^()"\'\\\\]++|\\\\.|'.self::QUOTED.'|(?1))*+(?:\)|$))';

    private const PSEUDO = '/'.self::OPAQUE.'|::?[\w-]++'.self::ARGUMENTS.'?+/is';

    private const COMBINATOR = '/'.self::OPAQUE.'|[\s>+~]++/is';

    /** A state outside arguments that does not hold just because the element has keyboard focus. */
    private const OTHER_STATE = '/'.self::OPAQUE.'|'.self::ARGUMENTS.'(*SKIP)(*FAIL)|:(?:hover|active|visited)(?![\w-])/is';

    protected string $key = 'focus';

    protected string $description = 'Visible keyboard focus';

    protected array $rules = ['2.4.7'];

    /** When checkStylesheets() stops asking for elements (microtime(true) value): an XPath query per focus rule can take long on a hostile page. */
    private float $deadline = INF;

    public function __construct(private ?CssParser $cssParser = null) {}

    protected function inspect(): void
    {
        $parser = $this->cssParser?->parse($this->document) ?? $this->document->cssParser();

        $this->checkInlineStyles($parser);
        $this->checkStylesheets($parser);
    }

    protected function checkInlineStyles(CssParser $parser): void
    {
        foreach ($this->queryVisible('//*[@style]') as $element) {
            if (! Element::isFocusable($element)) {
                continue;
            }

            $declarations = $this->values($parser->inlineStyle($element));

            if ($this->removesOutline($declarations) && ! $this->hasAlternative($declarations)) {
                $this->report('outline_removed_inline', Severity::Error, '2.4.7', $element, ['tag' => Element::tag($element)]);
            }
        }
    }

    /**
     * Global resets (*:focus, :focus, :focus-visible) and per-selector resets (S:focus, S:focus-visible),
     * reported once per <style> element with the first offending selector as the parameter. A per-selector
     * reset is fine when a global rule, a rule with the same base selector, or — element by element — any
     * focus rule matching the same elements (utility classes: .focus\:outline-none + .focus\:ring-2)
     * paints an indicator. Resets whose base selector matches no element on the page are ignored. A per-selector
     * reset that could not be decided (uncoveredSeverity()) is a Warning tagged `approximate`.
     */
    protected function checkStylesheets(CssParser $parser): void
    {
        $this->deadline = microtime(true) + CssParser::INDEX_TIME_BUDGET_SECONDS;

        $removals = [];
        $indicators = [];
        $outlines = [];

        foreach ($parser->rules() as $rule) {
            $parsed = $this->focusSelector($rule['selector']);

            if ($parsed === null) {
                continue;
            }

            $declarations = $this->values($rule['properties']);
            $parts = $this->outlineParts($declarations);

            if ($parts !== null) {
                $outlines[] = ['base' => $parsed['base'], 'parts' => $parts];
            }

            if ($this->hasIndicator($declarations)) {
                $indicators[] = $parsed['base'];
            } elseif (! $parsed['within'] && $this->removesOutline($declarations)) {
                $removals[] = ['base' => $parsed['base'], 'selector' => $parsed['selector'], 'sheet' => $rule['sheet']];
            }
        }

        if (in_array('', $indicators, true)) {
            return;
        }

        $matches = [];
        $globalVisible = $this->outlineVisible($this->mergeParts(array_column(array_filter($outlines, fn (array $o) => $o['base'] === ''), 'parts')));

        $styles = $this->document->styleElements();
        $reported = [];

        foreach ($removals as $removal) {
            $global = $removal['base'] === '';

            if ($global) {
                $severity = $globalVisible ? null : Severity::Error;
            } else {
                $severity = $this->uncoveredSeverity($parser, $removal['base'], $indicators, $outlines, $matches);
            }

            if ($severity === null) {
                continue;
            }

            $style = $styles[$removal['sheet']] ?? null;
            $slot = ($global ? 'global' : 'specific').'|'.$severity->value.'|'.$removal['sheet'];

            if ($style === null || isset($reported[$slot])) {
                continue;
            }

            $reported[$slot] = true;

            if ($global) {
                $this->report('outline_removed_global', Severity::Error, '2.4.7', $style, ['selector' => $removal['selector']]);
            } else {
                $this->report('outline_removed', $severity, '2.4.7', $style, ['selector' => $removal['selector']], tags: $severity === Severity::Warning ? ['approximate'] : []);
            }
        }
    }

    /**
     * Error when a focusable element matching $base has no indicator, Notice when only elements that take
     * focus by script (tabindex="-1") are uncovered, null when nothing keyboard-reachable is left uncovered.
     * Warning when that is not certain: $base, or a rule that may paint an indicator on the element, cannot be
     * evaluated or was not reached before the deadline. A selector that needs a name the page does not have
     * (CssParser::cannotMatch()) matches nothing.
     *
     * @param  list<string>  $indicators  base selectors of focus rules that paint an indicator
     * @param  list<array{base: string, parts: array{style: ?string, width: ?string, color: ?string}}>  $outlines
     * @param  array<string, mixed>  $matches  what these rules paint (painted(); a cache, empty in the first call)
     */
    protected function uncoveredSeverity(CssParser $parser, string $base, array $indicators, array $outlines, array &$matches): ?Severity
    {
        if (in_array($base, $indicators, true) || $parser->cannotMatch($base)) {
            return null;
        }

        if (microtime(true) > $this->deadline) {
            return Severity::Warning;
        }

        $expression = $this->expressionDuringFocus($parser, $base);
        $elements = $this->query($expression ?? $this->widestExpression($parser, $base));

        if ($elements === []) {
            return null;
        }

        $matches = $matches ?: $this->painted($parser, $indicators, $outlines);
        $severity = null;

        foreach ($elements as $element) {
            $id = spl_object_id($element);

            if (isset($matches['covered'][$id])) {
                continue;
            }

            $focusable = Element::isFocusable($element);

            if (! $focusable && ! Element::isFocusableOnlyByScript($element)) {
                continue;
            }

            $parts = $this->mergeParts(array_filter([$matches['parts'][$id] ?? null, $matches['bases'][$base] ?? null, $matches['bases'][''] ?? null]));

            if ($this->outlineVisible($parts)) {
                continue;
            }

            if (! $focusable) {
                $severity ??= Severity::Notice;

                continue;
            }

            if ($expression !== null && $matches['complete'] && ! isset($matches['maybeCovered'][$id])
                && ! $this->outlineVisible($this->mergeParts([$parts, $matches['maybeParts'][$id] ?? $parts]))) {
                return Severity::Error;
            }

            $severity = Severity::Warning;
        }

        return $severity;
    }

    /**
     * What the focus rules paint, by the object id of the element: `covered` by an indicator, and the outline `parts`;
     * `maybeCovered` and `maybeParts` the same for the rules that cannot be evaluated. `bases` holds the parts per base
     * selector. A rule that needs another state as well (OTHER_STATE) paints nothing for the keyboard. Not `complete`
     * when the deadline passed before every rule that can match was read.
     *
     * @param  list<string>  $indicators
     * @param  list<array{base: string, parts: array{style: ?string, width: ?string, color: ?string}}>  $outlines
     * @return array{complete: bool, elements: array<int, DOMElement>, covered: array<int, true>, maybeCovered: array<int, true>, parts: array<int, array{style: ?string, width: ?string, color: ?string}>, maybeParts: array<int, array{style: ?string, width: ?string, color: ?string}>, bases: array<string, array{style: ?string, width: ?string, color: ?string}>}
     */
    private function painted(CssParser $parser, array $indicators, array $outlines): array
    {
        $painted = ['complete' => true, 'elements' => [], 'covered' => [], 'maybeCovered' => [], 'parts' => [], 'maybeParts' => [], 'bases' => []];

        foreach ($outlines as $outline) {
            $painted['bases'][$outline['base']] = $this->mergeParts([$painted['bases'][$outline['base']] ?? $outline['parts'], $outline['parts']]);
        }

        foreach (array_fill_keys($indicators, true) + $painted['bases'] as $base => $parts) {
            if ($base === '' || preg_match(self::OTHER_STATE, $base) === 1 || $parser->cannotMatch($base)) {
                continue;
            }

            if (microtime(true) > $this->deadline) {
                $painted['complete'] = false;

                break;
            }

            // A state in its arguments (`:is(:hover, :focus)`) never holds for the parser, but may while the element has focus.
            $expression = preg_match(self::USER_ACTION_STATE, $base) === 1 ? null : $parser->simpleSelectorToXpath($base);
            $maybe = $expression === null;

            if ($maybe && $parts !== true) {
                $parts = array_map(fn (?string $value) => $value === 'set' ? $value : null, $parts); // what it takes away is a reset of its own
            }

            foreach ($this->query($expression ?? $this->widestExpression($parser, $base)) as $element) {
                $id = spl_object_id($element);
                $painted['elements'][$id] = $element; // kept alive so the object id stays this node's

                if ($parts === true) {
                    $painted[$maybe ? 'maybeCovered' : 'covered'][$id] = true;
                } else {
                    $of = $maybe ? 'maybeParts' : 'parts';
                    $painted[$of][$id] = $this->mergeParts([$parts, $painted[$of][$id] ?? $parts]);
                }
            }
        }

        return $painted;
    }

    /**
     * The elements a selector that cannot be evaluated matches at most: those with the type, classes, ids and attributes
     * of its last compound, every element when that has none or they cannot be evaluated either.
     */
    private function widestExpression(CssParser $parser, string $selector): string
    {
        $compounds = preg_split(self::COMBINATOR, preg_replace(self::PSEUDO, '', $selector) ?? '') ?: [''];
        $subject = end($compounds);

        return ($subject === '' ? null : $parser->simpleSelectorToXpath($subject)) ?? '//*';
    }

    /**
     * The elements a base selector can match while they have focus: a user-action state in it (`:is(:focus, :hover)`) may
     * hold then, while the parser evaluates selectors at rest, where it never does. Null when that cannot be evaluated,
     * as with a state next to a :not().
     */
    private function expressionDuringFocus(CssParser $parser, string $base): ?string
    {
        $stateless = preg_replace(self::USER_ACTION_STATE, ':where(*)', $base);

        return $stateless === null || ($stateless !== $base && stripos($base, ':not(') !== false) ? null : $parser->simpleSelectorToXpath($stateless);
    }

    /**
     * What a rule says about the outline, per longhand: 'set' (paints), 'off' (none/hidden, zero, transparent)
     * or null (silent). Null when the rule does not mention the outline at all.
     *
     * @param  array<string, string>  $declarations
     * @return array{style: ?string, width: ?string, color: ?string}|null
     */
    protected function outlineParts(array $declarations): ?array
    {
        $parts = ['style' => null, 'width' => null, 'color' => null];
        $found = false;

        if (isset($declarations['outline'])) {
            $found = true;

            foreach (preg_split('/\s+/', $declarations['outline'], -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
                if (in_array($token, ['none', 'hidden'], true)) {
                    $parts['style'] = 'off';
                } elseif (in_array($token, self::OUTLINE_STYLES, true)) {
                    $parts['style'] = 'set';
                } elseif ($this->isZero($token)) {
                    $parts['width'] = 'off';
                } elseif ($token === 'transparent') {
                    $parts['color'] = 'off';
                } elseif (preg_match('/^(\d|\.\d)/', $token) === 1 || in_array($token, ['thin', 'medium', 'thick'], true)) {
                    $parts['width'] = 'set';
                } elseif (! in_array($token, self::NOTHING, true) && ! str_starts_with($token, 'var(')) {
                    $parts['color'] = 'set';
                }
            }
        }

        if (isset($declarations['outline-style'])) {
            $found = true;
            $parts['style'] = in_array($declarations['outline-style'], ['none', 'hidden'], true) ? 'off' : 'set';
        }

        if (isset($declarations['outline-width'])) {
            $found = true;
            $parts['width'] = $this->isZero($declarations['outline-width']) ? 'off' : 'set';
        }

        if (isset($declarations['outline-color'])) {
            $found = true;
            $parts['color'] = $declarations['outline-color'] === 'transparent' ? 'off' : 'set';
        }

        return $found ? $parts : null;
    }

    /**
     * Per longhand a value that paints wins over one that does not (utility classes are separate rules).
     *
     * @param  list<array{style: ?string, width: ?string, color: ?string}>  $parts
     * @return array{style: ?string, width: ?string, color: ?string}
     */
    protected function mergeParts(array $parts): array
    {
        $merged = ['style' => null, 'width' => null, 'color' => null];

        foreach ($parts as $part) {
            foreach ($merged as $longhand => $value) {
                if ($part[$longhand] === 'set' || ($part[$longhand] !== null && $value === null)) {
                    $merged[$longhand] = $part[$longhand];
                }
            }
        }

        return $merged;
    }

    /**
     * Visible when no longhand is switched off and the style was set: a lone outline-color or outline-width
     * does not paint over a removed (none) style. A rule set that never mentions a style cannot add one.
     *
     * @param  array{style: ?string, width: ?string, color: ?string}  $merged
     */
    protected function outlineVisible(array $merged): bool
    {
        return $merged['style'] === 'set' && $merged['width'] !== 'off' && $merged['color'] !== 'off';
    }

    /**
     * Split "S:focus" / "S:focus-visible" / "S:focus-within" into base S ('' for *, :focus, :focus-visible).
     * Selectors where :focus is not on the subject, or :focus:not(:focus-visible) (mouse-only reset), are ignored.
     *
     * @return array{base: string, selector: string, within: bool}|null
     */
    protected function focusSelector(string $selector): ?array
    {
        $normalized = trim(preg_replace('/\s+/', ' ', $selector) ?? $selector); // its case is kept: class names and ids are case-sensitive

        if (stripos($normalized, ':not(:focus-visible)') !== false) {
            return null;
        }

        if (preg_match('/^(.*?):(focus(?:-visible|-within)?)$/i', $normalized, $m) !== 1) {
            return null;
        }

        $base = trim($m[1]);

        return ['base' => $base === '*' ? '' : $base, 'selector' => $normalized, 'within' => strtolower($m[2]) === 'focus-within'];
    }

    /**
     * @param  array<string, string>  $declarations
     */
    protected function removesOutline(array $declarations): bool
    {
        if (isset($declarations['outline']) && $this->paintsNothing($declarations['outline'], true)) {
            return true;
        }

        return (isset($declarations['outline-style']) && in_array($declarations['outline-style'], ['none', 'hidden'], true))
            || (isset($declarations['outline-width']) && $this->isZero($declarations['outline-width']))
            || (isset($declarations['outline-color']) && $declarations['outline-color'] === 'transparent');
    }

    /**
     * box-shadow other than none, or a border-* / background-* declaration that paints something.
     *
     * @param  array<string, string>  $declarations
     */
    protected function hasAlternative(array $declarations): bool
    {
        foreach ($declarations as $property => $value) {
            if ($property === 'box-shadow' && ! $this->paintsNothing($value)) {
                return true;
            }

            if ((str_starts_with($property, 'border') || str_starts_with($property, 'background'))
                && ! in_array($property, self::NON_INDICATOR_PROPERTIES, true)
                && ! $this->paintsNothing($value)) {
                return true;
            }
        }

        return false;
    }

    /** A real indicator: an outline that paints, or an alternative. @param  array<string, string>  $declarations */
    protected function hasIndicator(array $declarations): bool
    {
        if (isset($declarations['outline']) && ! $this->paintsNothing($declarations['outline'], true)) {
            return true;
        }

        return $this->hasAlternative($declarations);
    }

    /** Every token is none/0/transparent/… — or, for outlines, any token removes the outline. */
    protected function paintsNothing(string $value, bool $anyToken = false): bool
    {
        $tokens = preg_split('/\s+/', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($tokens === []) {
            return true;
        }

        $nothing = array_filter($tokens, fn (string $token) => in_array($token, self::NOTHING, true) || $this->isZero($token));

        return $anyToken ? $nothing !== [] : count($nothing) === count($tokens);
    }

    protected function isZero(string $value): bool
    {
        return preg_match('/^0*\.?0+(px|em|rem|%)?$/', trim($value)) === 1;
    }

    /**
     * @param  array<string, array{value: string, important: bool}>  $properties
     * @return array<string, string> lower-cased values
     */
    protected function values(array $properties): array
    {
        return array_map(fn (array $declaration) => strtolower(trim($declaration['value'])), $properties);
    }
}
