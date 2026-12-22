<?php

namespace ItsJustVita\LaravelBfsg\Dom;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use ItsJustVita\LaravelBfsg\Css\CssParser;
use Symfony\Component\CssSelector\CssSelectorConverter;
use Throwable;

final class HtmlDocument
{
    private const ENCODING_HINT = '<?xml encoding="UTF-8">';

    /** The first markup of a document (after whitespace, comments and processing instructions) is a doctype, html, head or body tag. */
    private const DOCUMENT_START = '~\G<(?:!doctype|html|head|body)(?![\w-])~i';

    /** LIBXML_PARSEHUGE lifts libxml's safety limits, so it is only used for inputs up to this size… */
    private const MAX_HUGE_PARSE_BYTES = 1048576;

    /** …whose markup nests at most this deep (MarkupScanner's bound); deeper input is cut off by libxml at 256 levels. */
    private const MAX_HUGE_PARSE_DEPTH = 2048;

    /** Elements nested deeper than this are unwrapped after parsing, so the recursive analyzers stay bounded. */
    public const MAX_DEPTH = 256;

    /** Whitespace around media queries and their tokens: trim()'s set plus the form feed, which CSS also treats as whitespace. */
    private const MEDIA_TRIM = " \t\n\r\0\x0B\f";

    /** Characters that end a media type (PCRE \s and the opening parenthesis of a feature). */
    private const MEDIA_TYPE_END = " \t\n\r\f\x0B(";

    private const IDENTIFIER_CHARACTERS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-_';

    /** Longest media feature name or value compared; longer ones cannot be a preference feature or its default. */
    private const MAX_FEATURE_NAME_BYTES = 32;

    /** Nesting levels of parentheses a media condition is evaluated through; deeper conditions are unknown (viewport). */
    private const MAX_MEDIA_DEPTH = 16;

    /**
     * The elements of Flux's control classes: the classes that extend the control base class in flux-lite.min.js (checked
     * 2026-12-20), registered as ui-checkbox, ui-checkbox-group, ui-otp, ui-radio, ui-radio-group, ui-select and
     * ui-switch. ui-field.isControl() takes them by class, so they count without data-flux-control (the groups are
     * rendered without it); another ui-* element counts when it carries data-flux-control (Flux Pro's controls, whose
     * script is not public).
     */
    private const FLUX_CONTROLS = ['ui-checkbox', 'ui-checkbox-group', 'ui-otp', 'ui-radio', 'ui-radio-group', 'ui-select', 'ui-switch'];

    /** Characters of a ui-otp label template that are read; one template is shared by every input of the element. */
    private const MAX_FLUX_LABEL_TEMPLATE = 200;

    private ?DOMXPath $xpath = null;

    private ?CssParser $cssParser = null;

    /** @var array<string, DOMElement>|null */
    private ?array $byId = null;

    /** @var array<string, int> */
    private array $duplicateIds = [];

    /** @var array<string, list<DOMElement>>|null */
    private ?array $labelsByFor = null;

    /** @var array<int, array{0: DOMElement, 1: ?DOMElement, 2: ?DOMElement, 3: bool}>|null label object id => [the label, its first labelable descendant, the first one with template and noscript content, whether it binds `for` in server HTML]; the elements are kept, so no object id can be reused while the entry lives */
    private ?array $labels = null;

    /** @var array<string, DOMElement>|null id => the first element with it outside template and noscript content; built when a label points at an id that occurs more than once */
    private ?array $labelTargets = null;

    /** @var array<string, array<int, array{0: DOMElement, 1: mixed}>> what is read => label object id => [the label, the reading] (oncePerLabel()) */
    private array $labelReadings = [];

    /** @var array<string, ?DOMElement>|null scope key => the scope holding a label that binds `for` (kept, so its object id stays unique) */
    private ?array $labelBindingForScopes = null;

    /** @var array<int, array{0: DOMNode, 1: array<int, int>, 2: list<DOMElement>}> parent object id => [the parent, child object id => 1-based index among its same-name siblings, the children]; parent and children are kept so no object id can be reused while the entry lives */
    private array $siblingIndexes = [];

    /** @var array<int, array{0: DOMElement, 1: DOMElement}>|null named element object id => [the element, the ui-label or ui-legend that names it]; both are kept, so no object id can be reused while the entry lives */
    private ?array $fluxNames = null;

    /** @var array<int, array{0: DOMElement, 1: string, 2: int, 3: int}> one-time-code input object id => [the input, the bounded label template of its ui-otp (one string shared by all its inputs), its position, the number of inputs]; built together with the label lookup (buildFlux()), the label text is made on request */
    private array $fluxAriaLabels = [];

    private function __construct(
        private DOMDocument $dom,
        private bool $fragment,
        private bool $empty,
        /** @var list<string> */
        private array $warnings = [],
        private bool $rendered = false,
    ) {}

    /**
     * `rendered`: the HTML is the DOM a browser produced after running the page's scripts (bfsg:check --browser), so
     * attributes and text that Alpine, Vue or Livewire bind are already evaluated (isRendered()).
     *
     * @param  array{fragment?: ?bool, ignoredSelectors?: list<string>, rendered?: bool}  $options
     */
    public static function fromHtml(string $html, array $options = []): self
    {
        $dom = new DOMDocument;
        $bounded = strlen($html) <= self::MAX_HUGE_PARSE_BYTES;
        $rendered = (bool) ($options['rendered'] ?? false);

        if (str_starts_with($html, "\xEF\xBB\xBF")) {
            $html = substr($html, 3);
        }

        if (trim($html) === '') {
            return new self($dom, false, true, rendered: $rendered);
        }

        $fragment = $options['fragment'] ?? ! (self::startsLikeDocument($html) || preg_match('/<html[\s>]/i', $html) === 1);
        $html = MarkupScanner::normalize($html, $depthBound);
        $huge = $bounded && $depthBound <= self::MAX_HUGE_PARSE_DEPTH;
        $hinted = self::needsEncodingHint($html);

        if ($hinted) {
            $html = self::ENCODING_HINT.$html;
        }

        $flags = LIBXML_HTML_NODEFDTD | ($huge ? LIBXML_PARSEHUGE : 0) | ($fragment ? LIBXML_HTML_NOIMPLIED : 0);
        $previous = libxml_use_internal_errors(true);
        $warnings = [];

        try {
            libxml_clear_errors();
            $dom->loadHTML($html, $flags);

            if (self::hitDepthLimit()) {
                $warnings[] = 'The document is nested too deeply for the parser; content after that point was not analyzed.';
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($hinted) {
            self::removeEncodingHint($dom);
        }

        $document = new self($dom, $fragment, false, $warnings, $rendered);

        // Before flattening, so ignored elements below the cap are removed too; both detach deepest first.
        if (! empty($options['ignoredSelectors'])) {
            $document->removeMatching($options['ignoredSelectors']);
        }

        if (self::flattenDeepNesting($dom)) {
            array_unshift($document->warnings, 'Nesting deeper than '.self::MAX_DEPTH.' levels was flattened; the structure below that depth is approximate.');
        }

        return $document;
    }

    public function dom(): DOMDocument
    {
        return $this->dom;
    }

    public function xpath(): DOMXPath
    {
        return $this->xpath ??= new DOMXPath($this->dom);
    }

    /** The document's stylesheets, parsed once and shared by every analyzer; the element index is built lazily. */
    public function cssParser(): CssParser
    {
        return $this->cssParser ??= (new CssParser)->parse($this);
    }

    /** @return list<DOMElement> */
    public function query(string $expression, ?DOMNode $context = null): array
    {
        set_error_handler(fn () => true);

        try {
            $list = $context === null ? $this->xpath()->query($expression) : $this->xpath()->query($expression, $context);
        } catch (Throwable) {
            $list = false;
        } finally {
            restore_error_handler();
        }

        if ($list === false) {
            return [];
        }

        $elements = [];

        foreach ($list as $node) {
            if ($node instanceof DOMElement) {
                $elements[] = $node;
            }
        }

        return $elements;
    }

    /** @return list<string> Plain-English notes on input the parser could only handle approximately. */
    public function warnings(): array
    {
        return $this->warnings;
    }

    public function isFragment(): bool
    {
        return $this->fragment;
    }

    public function isEmpty(): bool
    {
        return $this->empty;
    }

    /** Rendered by a browser: bindings are evaluated, the DOM is the truth (fromHtml() option `rendered`, default false). */
    public function isRendered(): bool
    {
        return $this->rendered;
    }

    public function root(): ?DOMElement
    {
        return $this->dom->documentElement;
    }

    public function head(): ?DOMElement
    {
        return $this->query('/html/head')[0] ?? null;
    }

    public function body(): ?DOMElement
    {
        return $this->query('/html/body')[0] ?? null;
    }

    /** @return array<string, DOMElement> */
    public function elementsById(): array
    {
        if ($this->byId !== null) {
            return $this->byId;
        }

        $this->byId = [];
        $this->duplicateIds = [];

        foreach ($this->query('//*[@id]') as $element) {
            $id = $element->getAttribute('id');

            if ($id === '') {
                continue;
            }

            if (isset($this->byId[$id])) {
                $this->duplicateIds[$id] = ($this->duplicateIds[$id] ?? 1) + 1;

                continue;
            }

            $this->byId[$id] = $element;
        }

        return $this->byId;
    }

    /**
     * The <label for="…"> elements pointing at an id, in document order. The for-value is matched
     * exactly (like the XPath //label[@for=…] it replaces); the map is built once per document.
     *
     * @return list<DOMElement>
     */
    public function labelsFor(string $id): array
    {
        if ($this->labelsByFor === null) {
            $this->labelsByFor = [];

            foreach ($this->query('//label[@for]') as $label) {
                $this->labelsByFor[$label->getAttribute('for')][] = $label;
            }
        }

        return $this->labelsByFor[$id] ?? [];
    }

    /**
     * The labels that name $control. A label names exactly one control: with a `for` attribute the element with that id
     * (labelTarget(); no control when the id is missing, `for` is empty or that element is not labelable), without one its
     * first labelable descendant. In a document that is not rendered the target of a wrapping label is unknown when its
     * static `for` finds no element and $control binds id: it then counts for every input, select and textarea it wraps,
     * and for another control when that is its first. When a label around $control binds `for`, any of the controls it
     * wraps may be the target: the closest label counts by the same rule, and so does a label that binds `for` and has the
     * id of $control as its static one. `for` holds the other labels that point at $control, in document order, `wrapping`
     * the labels around it from the inside out, each with false when its target is unknown and $control is not the first
     * one it wraps: such a label may count for many controls. A lookup walks the ancestors of $control only.
     *
     * @internal used by AccessibleName and FormAnalyzer, not part of the public API
     *
     * @return array{for: list<DOMElement>, wrapping: list<array{0: DOMElement, 1: bool}>}
     */
    public function labelsOf(DOMElement $control): array
    {
        $this->buildLabels();

        if ($this->labels === [] || ! Element::isLabelable($control)) {
            return ['for' => [], 'wrapping' => []];
        }

        $wrapping = [];
        $closest = null;
        $bindsFor = false;

        for ($node = $control->parentNode; $node instanceof DOMElement; $node = $node->parentNode) {
            // The labels are kept, so the object id of another element is never one of their keys.
            $key = spl_object_id($node);

            if (! isset($this->labels[$key])) {
                continue;
            }

            $closest ??= $key;
            $bindsFor = $bindsFor || $this->labels[$key][3];
            $own = $this->labelNames($this->labels[$key], $control);

            if ($own !== null) {
                $wrapping[$key] = [$node, $own];
            }
        }

        if ($bindsFor && ! isset($wrapping[$closest])) {
            // A control in a template counts here: x-if or v-if may render it as the target of the bound `for`.
            $first = $this->labels[$closest][2] === $control;

            if ($first || self::takesTextOfAnyLabel($control)) {
                $wrapping = [$closest => [$this->labels[$closest][0], $first]] + $wrapping;
            }
        }

        $id = $control->getAttribute('id');
        $for = $id !== '' && $this->labelTarget($id) === $control ? $this->labelsFor($id) : [];

        return [
            'for' => array_values(array_filter($for, fn (DOMElement $label): bool => ! isset($wrapping[spl_object_id($label)]))),
            'wrapping' => array_values($wrapping),
        ];
    }

    /**
     * The labeled control of $label by its static attributes: with `for` the element with that id if it is labelable, else
     * its first labelable descendant. A control in a template, which x-if or v-if may render, counts only when there is no
     * other and the document is not rendered.
     *
     * @internal used by ContrastAnalyzer, not part of the public API
     */
    public function labeledControl(DOMElement $label): ?DOMElement
    {
        $this->buildLabels();

        if ($label->hasAttribute('for')) {
            $target = $this->labelTarget($label->getAttribute('for'));

            return $target !== null && Element::isLabelable($target) ? $target : null;
        }

        [, $first, $templated] = $this->labels[spl_object_id($label)] ?? [null, null, null];

        return $first ?? ($this->rendered ? null : $templated);
    }

    /**
     * $read(), asked once per $label and $what and kept for the document: a label whose target is unknown (labelsOf()) may
     * count for every control it wraps, and one reading serves them all.
     *
     * @internal used by AccessibleName and FormAnalyzer, not part of the public API
     *
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     */
    public function oncePerLabel(DOMElement $label, string $what, callable $read): mixed
    {
        return ($this->labelReadings[$what][spl_object_id($label)] ??= [$label, $read()])[1];
    }

    /**
     * Whether a label around $control names it by its own attributes (labelsOf()): null when it does not; else true for its
     * labeled control and, when the target is unknown, for the first control it wraps, false for the others an unknown
     * target may be.
     *
     * @param  array{0: DOMElement, 1: ?DOMElement, 2: ?DOMElement, 3: bool}  $entry  the label's entry in $labels
     */
    private function labelNames(array $entry, DOMElement $control): ?bool
    {
        [$label, $first, , $bindsFor] = $entry;

        $id = $label->getAttribute('for');

        if ($bindsFor) {
            return $id !== '' && $id === $control->getAttribute('id') ? $first === $control : null;
        }

        $labeled = $label->hasAttribute('for') ? $this->labelTarget($id) : $first;
        $unknown = $labeled === null && $id !== '' && ! $this->rendered && Element::binds($control, 'id');

        return match (true) {
            $labeled === $control, $unknown && $first === $control => true,
            $unknown && self::takesTextOfAnyLabel($control) => false,
            default => null,
        };
    }

    /** The controls a label around them counts for when its target is unknown; another one has to be its first. */
    private static function takesTextOfAnyLabel(DOMElement $control): bool
    {
        return in_array(Element::tag($control), ['input', 'select', 'textarea'], true);
    }

    /**
     * Every label with its first labelable descendant in tree order: one pass over the controls inside labels, each of
     * which walks up to the first label that has its control (the labels around that one have theirs too). Template and
     * noscript content is not in the browser's DOM, so nothing in it is a descendant of a label around it; the first
     * control with that content is kept as well, for labels that bind `for` (labelsOf()).
     */
    private function buildLabels(): void
    {
        if ($this->labels !== null) {
            return;
        }

        $this->labels = [];

        foreach ($this->query('//label') as $label) {
            $this->labels[spl_object_id($label)] = [$label, null, null, ! $this->rendered && Element::binds($label, 'for')];
        }

        if ($this->labels === []) {
            return;
        }

        foreach ($this->query('//*[(self::button or self::input or self::meter or self::output or self::progress or self::select or self::textarea) and ancestor::label]') as $control) {
            if (! Element::isLabelable($control)) {
                continue;
            }

            $slot = 1;

            for ($node = $control->parentNode; $node instanceof DOMElement; $node = $node->parentNode) {
                $key = spl_object_id($node);

                if (! isset($this->labels[$key])) {
                    $slot = in_array(Element::tag($node), ['template', 'noscript'], true) ? 2 : $slot;

                    continue;
                }

                if ($this->labels[$key][$slot] !== null) {
                    break;
                }

                $this->labels[$key][$slot] = $control;
                $this->labels[$key][2] ??= $control;
            }
        }
    }

    /**
     * The element a label's `for` points at: the first one with exactly that id. Template and noscript content is not in
     * the browser's DOM, so an element there counts only when the id occurs nowhere else.
     */
    private function labelTarget(string $id): ?DOMElement
    {
        $first = $this->elementsById()[$id] ?? null;

        if (! isset($this->duplicateIds[$id])) {
            return $first;
        }

        if ($this->labelTargets === null) {
            $this->labelTargets = [];

            foreach ($this->query('//*[@id and not(ancestor::template) and not(ancestor::noscript)]') as $element) {
                $this->labelTargets[$element->getAttribute('id')] ??= $element;
            }
        }

        return $this->labelTargets[$id] ?? $first;
    }

    /**
     * Whether a `<label>` that binds `for` (Element::binds()) and that $counts accepts sits in the Alpine scope of
     * $element: its nearest ancestor-or-self with x-data or x-id, or the document when there is none. The scopes are
     * collected in one pass over the labels, once per document: $counts is asked at most once per label, while the
     * lookup is built (the first call decides); a lookup walks the ancestors of $element only.
     *
     * @internal used by AccessibleName::isDynamic(), not part of the public API
     *
     * @param  callable(DOMElement): bool  $counts  whether a label that binds `for` could name a control
     */
    public function scopeHasLabelBindingFor(DOMElement $element, callable $counts): bool
    {
        if ($this->labelBindingForScopes === null) {
            $this->labelBindingForScopes = [];

            foreach ($this->query('//label') as $label) {
                if (! Element::binds($label, 'for')) {
                    continue;
                }

                $scope = self::bindingScope($label);
                $key = self::scopeKey($scope);

                if (! array_key_exists($key, $this->labelBindingForScopes) && $counts($label)) {
                    $this->labelBindingForScopes[$key] = $scope;
                }
            }
        }

        return array_key_exists(self::scopeKey(self::bindingScope($element)), $this->labelBindingForScopes);
    }

    /**
     * Flux (D3): in a document that is not rendered, the `ui-label` or `ui-legend` that Flux's script
     * (flux-lite.min.js) puts into the aria-labelledby of $element in the browser; null when there is none, and in a
     * rendered document (Flux has run there). The attribute holds the label's own id when it has one (R(), an IDREF
     * list the caller resolves), else an id Flux makes up for the label. A `ui-field` names its control (fluxField()),
     * unless the control has aria-labelledby, static or bound; a Flux control whose first element child is a button
     * passes the name on to that button (ui-field.elOrButton()). A `ui-legend` names its closest fieldset, unless that
     * has aria-labelledby, static or bound; each legend overwrites the attribute, so the last one wins. Built with
     * fluxAriaLabelFor() once per document (buildFlux()).
     *
     * @internal used by AccessibleName, not part of the public API
     */
    public function fluxLabelFor(DOMElement $element): ?DOMElement
    {
        if ($this->rendered) {
            return null;
        }

        $this->buildFlux();
        $entry = $this->fluxNames[spl_object_id($element)] ?? null;

        return $entry !== null && $entry[0] === $element ? $entry[1] : null;
    }

    /**
     * Flux (R16): in a document that is not rendered, the aria-label ui-otp.mount() sets on a one-time-code input
     * (fluxOtp()); it replaces the input's own aria-label. Null when there is none, and in a rendered document.
     *
     * @internal used by AccessibleName, not part of the public API
     */
    public function fluxAriaLabelFor(DOMElement $element): ?string
    {
        if ($this->rendered) {
            return null;
        }

        $this->buildFlux();
        $entry = $this->fluxAriaLabels[spl_object_id($element)] ?? null;

        if ($entry === null || $entry[0] !== $element) {
            return null;
        }

        // Built on request from the bounded template its ui-otp shares with every input (read once in fluxOtp()).
        [, $template, $position, $total] = $entry;
        $label = self::replaceFirst($template !== '' ? $template : 'Character {current} of {total}', '{current}', (string) $position);

        return self::replaceFirst($label, '{total}', (string) $total);
    }

    /**
     * The Flux lookups, once per document: one query in document order (the order Flux's elements mount in), one walk
     * per field that does not enter nested fields, one walk per outermost ui-otp, and ancestor walks from the legends
     * that stop at an ancestor already passed. Linear in the document.
     */
    private function buildFlux(): void
    {
        if ($this->fluxNames !== null) {
            return;
        }

        $this->fluxNames = [];
        $this->fluxAriaLabels = [];
        /** @var array<int, array{0: DOMElement, 1: ?DOMElement}> $fieldsets */
        $fieldsets = [];
        /** @var array<int, DOMElement> $walkedOtps */
        $walkedOtps = [];

        foreach ($this->query('//ui-field|//ui-legend|//ui-otp') as $flux) {
            $tag = Element::tag($flux);

            if ($tag === 'ui-otp') {
                $this->fluxOtp($flux, $walkedOtps);

                continue;
            }

            // $owner: the element whose own aria-labelledby keeps Flux's out (the control, or the fieldset).
            if ($tag === 'ui-field') {
                [$owner, $named, $label] = self::fluxField($flux);
            } else {
                $owner = $named = self::fluxFieldset($flux, $fieldsets);
                $label = $flux;
            }

            if ($owner !== null && $named !== null && $label !== null && ! Element::declares($owner, 'aria-labelledby')) {
                $this->fluxNames[spl_object_id($named)] = [$named, $label];
            }
        }
    }

    /**
     * The control of a `ui-field`, the element it names and its label. ui-field.fieldWalker() visits its subtree in
     * tree order without entering a nested ui-field or the children of a ui-editor; isControl() takes the first input
     * (of any type), textarea or select, or Flux control element (FLUX_CONTROLS, or another `ui-*` element with
     * data-flux-control). The labels are the `ui-label` elements whose closest ui-field this is (one inside a ui-editor
     * too). The first one names the control: the next ones find its aria-labelledby set. A control that passes the
     * name on to its button (fluxNamedElement()) never gets the attribute itself, so every label overwrites the
     * button's and the last one names it. Template and noscript content is not in the browser's DOM. The walk stops
     * once the control and the label that names it are known.
     *
     * @return array{0: ?DOMElement, 1: ?DOMElement, 2: ?DOMElement} the control, the element it names, the label
     */
    private static function fluxField(DOMElement $field): array
    {
        $control = $named = $first = $last = null;
        /** @var list<array{0: DOMElement, 1: bool}> $stack elements still to visit, the next one last, and whether they sit in a ui-editor */
        $stack = [];
        self::pushChildren($stack, $field, false);

        while ($stack !== [] && ($control === null || $first === null || $named !== $control)) {
            [$element, $inEditor] = array_pop($stack);
            $tag = Element::tag($element);

            if ($tag === 'ui-field' || $tag === 'template' || $tag === 'noscript') {
                continue;
            }

            if ($tag === 'ui-label') {
                $first ??= $element;
                $last = $element;
            } elseif ($control === null && ! $inEditor && (in_array($tag, ['input', 'textarea', 'select'], true) || in_array($tag, self::FLUX_CONTROLS, true)
                || (str_starts_with($tag, 'ui-') && $element->hasAttribute('data-flux-control')))) {
                $control = $element;
                $named = self::fluxNamedElement($element);
            }

            self::pushChildren($stack, $element, $inEditor || $tag === 'ui-editor');
        }

        return [$control, $named, $named !== $control ? $last : $first];
    }

    /**
     * ui-otp.mount(): every `[data-flux-otp-input]` descendant of the ui-otp, in tree order (querySelectorAll, which
     * does not see template content; noscript content is text), gets the aria-label of the template in the ui-otp's
     * data-flux-input-aria-label, or "Character {current} of {total}" when that is missing or empty, with the first
     * {current} replaced by the input's position and the first {total} by the number of inputs (String.replace()). A
     * nested ui-otp mounts after the outer one and overwrites the labels of its own inputs: an input takes its label from
     * its closest ui-otp, counted among all inputs of that one. One walk per outermost ui-otp: the nested ones are walked
     * with it and recorded in $walked.
     *
     * @param  array<int, DOMElement>  $walked
     */
    private function fluxOtp(DOMElement $otp, array &$walked): void
    {
        if (isset($walked[spl_object_id($otp)])) {
            return;
        }

        /** @var list<array{0: DOMElement, 1: bool}> $stack elements still to visit, the next one last, and whether this is the end of a ui-otp */
        $stack = [[$otp, false]];
        /** @var list<array{0: DOMElement, 1: int, 2: int}> $otps each ui-otp, the number of inputs before it and up to its end */
        $otps = [];
        /** @var list<int> $open the ui-otp elements around the walk, as keys of $otps */
        $open = [];
        /** @var list<array{0: DOMElement, 1: int, 2: int}> $inputs each input, its number in the walk, its closest ui-otp as a key of $otps */
        $inputs = [];
        $count = 0;

        while ($stack !== []) {
            [$element, $end] = array_pop($stack);

            if ($end) {
                $otps[array_pop($open)][2] = $count;

                continue;
            }

            $tag = Element::tag($element);

            if ($tag === 'template' || $tag === 'noscript') {
                continue;
            }

            if ($element !== $otp && $element->hasAttribute('data-flux-otp-input')) {
                $inputs[] = [$element, ++$count, $open[count($open) - 1]];
            }

            if ($tag === 'ui-otp') {
                $walked[spl_object_id($element)] = $element;
                $open[] = count($otps);
                $otps[] = [$element, $count, $count];
                $stack[] = [$element, true];
            }

            for ($child = $element->lastChild; $child !== null; $child = $child->previousSibling) {
                if ($child instanceof DOMElement) {
                    $stack[] = [$child, false];
                }
            }
        }

        $templates = [];

        foreach ($inputs as [$input, $number, $key]) {
            [$owner, $before, $after] = $otps[$key];
            // One bounded copy per ui-otp: reading the attribute per input would cost inputs × template length.
            $templates[$key] ??= mb_substr($owner->getAttribute('data-flux-input-aria-label'), 0, self::MAX_FLUX_LABEL_TEMPLATE, 'UTF-8');
            $this->fluxAriaLabels[spl_object_id($input)] = [$input, $templates[$key], $number - $before, $after - $before];
        }
    }

    /** String.prototype.replace() with a string pattern: the first occurrence only. */
    private static function replaceFirst(string $subject, string $search, string $replace): string
    {
        $position = strpos($subject, $search);

        return $position === false ? $subject : substr_replace($subject, $replace, $position, strlen($search));
    }

    /** @param  list<array{0: DOMElement, 1: bool}>  $stack */
    private static function pushChildren(array &$stack, DOMElement $parent, bool $inEditor): void
    {
        for ($child = $parent->lastChild; $child !== null; $child = $child->previousSibling) {
            if ($child instanceof DOMElement) {
                $stack[] = [$child, $inEditor];
            }
        }
    }

    /** ui-field.elOrButton(): a Flux element whose first element child is a button gets the label on that button. */
    private static function fluxNamedElement(DOMElement $control): DOMElement
    {
        if (! str_starts_with(Element::tag($control), 'ui-')) {
            return $control;
        }

        for ($child = $control->firstChild; $child !== null; $child = $child->nextSibling) {
            if ($child instanceof DOMElement) {
                return Element::tag($child) === 'button' ? $child : $control;
            }
        }

        return $control;
    }

    /**
     * ui-legend: its closest fieldset ancestor; null when there is none or the legend is template or noscript content.
     * $memo holds the answer for every ancestor a walk has passed (it is the answer for the children of that ancestor
     * too), so the walks of all legends together visit each element once.
     *
     * @param  array<int, array{0: DOMElement, 1: ?DOMElement}>  $memo  element object id => [the element, the closest fieldset of its children]
     */
    private static function fluxFieldset(DOMElement $legend, array &$memo): ?DOMElement
    {
        $passed = [];
        $fieldset = null;

        for ($node = $legend->parentNode; $node instanceof DOMElement; $node = $node->parentNode) {
            $known = $memo[spl_object_id($node)] ?? null;

            if ($known !== null) {
                $fieldset = $known[1];

                break;
            }

            $tag = Element::tag($node);

            if ($tag === 'fieldset') {
                $fieldset = $node;

                break;
            }

            if ($tag === 'template' || $tag === 'noscript') {
                break;
            }

            $passed[] = $node;
        }

        foreach ($passed as $node) {
            $memo[spl_object_id($node)] = [$node, $fieldset];
        }

        return $fieldset;
    }

    /** The nearest ancestor-or-self with x-data or x-id; null for the document. */
    private static function bindingScope(DOMElement $element): ?DOMElement
    {
        for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
            if ($node->hasAttribute('x-data') || $node->hasAttribute('x-id')) {
                return $node;
            }
        }

        return null;
    }

    private static function scopeKey(?DOMElement $scope): string
    {
        return $scope === null ? 'document' : '#'.spl_object_id($scope);
    }

    /** @return array<string, int> id => number of occurrences (only ids that occur more than once) */
    public function duplicateIds(): array
    {
        $this->elementsById();

        return $this->duplicateIds;
    }

    /**
     * <style> elements whose media attribute applies to screen (absent, all, screen, feature-only queries);
     * styles inside <template> or <noscript> never apply.
     *
     * @return list<DOMElement>
     */
    public function styleElements(): array
    {
        return array_values(array_filter(
            $this->query('//style[not(ancestor::template) and not(ancestor::noscript)]'),
            fn (DOMElement $style): bool => self::mediaAppliesToScreen($style->getAttribute('media')),
        ));
    }

    /**
     * `<link>` elements a browser loads as a screen stylesheet: the `rel` token list (ASCII case-insensitive) contains
     * `stylesheet` and not `alternate`, the `href` is not empty, there is no `disabled` attribute, and the media attribute
     * applies to screen with the default preferences (mediaCondition() neither false nor 'preference': a dark-theme
     * sheet is not in the base cascade); outside <template> and <noscript>, as styleElements(). Their rules are not in
     * styleSheets() (CssParser::missingStylesheets()).
     *
     * @return list<DOMElement>
     */
    public function stylesheetLinks(): array
    {
        return array_values(array_filter(
            $this->query('//link[@rel and not(@disabled) and not(ancestor::template) and not(ancestor::noscript)]'),
            function (DOMElement $link): bool {
                $rel = preg_split('/[\t\n\f\r ]++/', strtolower($link->getAttribute('rel')), -1, PREG_SPLIT_NO_EMPTY) ?: [];

                $condition = self::mediaCondition($link->getAttribute('media'));

                return in_array('stylesheet', $rel, true) && ! in_array('alternate', $rel, true)
                    && trim($link->getAttribute('href'), " \t\n\f\r") !== '' && $condition !== false && $condition !== 'preference';
            },
        ));
    }

    /** @return list<string> text of every screen stylesheet, in document order */
    public function styleSheets(): array
    {
        return array_map(fn (DOMElement $style): string => $style->textContent, $this->styleElements());
    }

    /** @return list<string> the media attribute of every screen stylesheet ('' when absent), in the order of styleSheets() */
    public function styleSheetMedia(): array
    {
        return array_map(fn (DOMElement $style): string => $style->getAttribute('media'), $this->styleElements());
    }

    /**
     * Whether a media query list (a media attribute or an @media prelude) applies to a screen: a query for the media
     * type all or screen (not negated), or a media condition without a type (`(…)`, `not (…)`). Media features
     * decide the condition (mediaCondition()), not whether the list applies.
     */
    public static function mediaAppliesToScreen(string $media): bool
    {
        return self::mediaCondition($media) !== false;
    }

    /**
     * The condition a media query list puts on the rules it guards: false when no query applies to a screen (see
     * mediaAppliesToScreen()), else the weakest condition among the queries that apply. A query's media condition is
     * evaluated with the default user preferences (CssParser::PREFERENCE_DEFAULTS) and every other media feature
     * unknown: null when it holds (or there is none, or the list is empty), 'preference' when it fails (another theme),
     * 'viewport' when it depends on another feature or cannot be parsed. One linear pass: strspn()/strcspn() bounded by
     * the query, parentheses followed at most MAX_MEDIA_DEPTH levels deep, no regular expression, and only tokens of at
     * most MAX_FEATURE_NAME_BYTES are copied.
     *
     * @return 'preference'|'viewport'|false|null
     */
    public static function mediaCondition(string $media): string|false|null
    {
        $length = strlen($media);

        if (strspn($media, self::MEDIA_TRIM) === $length) {
            return null;
        }

        $result = false;

        for ($position = 0; $position <= $length; $position = $end + 1) {
            $end = $position + strcspn($media, ',', $position);
            $condition = self::queryCondition($media, $position, $end);

            if ($condition === null) {
                return null;
            }

            if ($condition !== false && ($result === false || $condition === 'viewport')) {
                $result = $condition;
            }
        }

        return $result;
    }

    /**
     * The condition of the media query between $start and $end: false when it is empty or does not apply to a screen.
     * `[only|not] <type> [and <condition>]` keeps 3.0's reading (`not` negates the type); a query that starts with a
     * parenthesis, `not (` or `only (` is a media condition for every media type.
     *
     * @return 'preference'|'viewport'|false|null
     */
    private static function queryCondition(string $media, int $start, int $end): string|false|null
    {
        $position = $start + strspn($media, self::MEDIA_TRIM, $start, $end - $start);
        $last = $end;

        while ($last > $position && str_contains(self::MEDIA_TRIM, $media[$last - 1])) {
            $last--;
        }

        if ($position >= $last) {
            return false;
        }

        $word = self::mediaKeyword($media, $position, $last);
        $next = $position + strlen($word);
        $next += strspn($media, self::MEDIA_TRIM, $next, $last - $next);

        if ($media[$position] === '(' || (($word === 'not' || $word === 'only') && $next < $last && $media[$next] === '(')) {
            $position = $word === 'only' ? $next : $position;

            return self::conditionFrom($media, $position, $last, true);
        }

        $negated = false;
        $prefix = strtolower(substr($media, $position, 5));

        if ($prefix === 'only ' && $position + 5 < $last) {
            $position += 5;
        } elseif (str_starts_with($prefix, 'not ') && $position + 4 < $last) {
            $negated = true;
            $position += 4;
        }

        $position += strspn($media, self::MEDIA_TRIM, $position, $last - $position);
        $typeLength = strcspn($media, self::MEDIA_TYPE_END, $position, $last - $position);
        $type = $typeLength > 0 && $typeLength <= 6 ? strtolower(substr($media, $position, $typeLength)) : '';

        if (in_array($type, ['all', 'screen'], true) === $negated) {
            return false;
        }

        $position += $typeLength;
        $position += strspn($media, self::MEDIA_TRIM, $position, $last - $position);

        if ($position >= $last) {
            return null; // a media type alone
        }

        if (self::mediaKeyword($media, $position, $last) !== 'and') {
            return 'viewport'; // not a valid query: unknown
        }

        $position += 3;

        return self::conditionFrom($media, $position, $last, false);
    }

    /**
     * The condition of the media condition from $position to the end of its query: null when it holds, 'preference'
     * when it fails, 'viewport' when it is unknown or cannot be parsed.
     *
     * @return 'preference'|'viewport'|null
     */
    private static function conditionFrom(string $media, int $position, int $last, bool $allowOr): ?string
    {
        $failed = false;
        $value = self::evaluateCondition($media, $position, $last, 0, $allowOr, $failed);
        $position += strspn($media, self::MEDIA_TRIM, $position, $last - $position);

        return match (true) {
            $failed || $position < $last, $value === null => 'viewport',
            $value => null,
            default => 'preference',
        };
    }

    /**
     * Evaluate `not <in-parens>` or `<in-parens> [and|or <in-parens>]*` (one operator kind; `or` only where $allowOr),
     * three-valued: true, false, or null (unknown). Stops before a `)` or the end; sets $failed on a syntax error.
     */
    private static function evaluateCondition(string $media, int &$position, int $last, int $depth, bool $allowOr, bool &$failed): ?bool
    {
        $position += strspn($media, self::MEDIA_TRIM, $position, $last - $position);

        if (self::mediaKeyword($media, $position, $last) === 'not') {
            $position += 3;
            $value = self::evaluateInParens($media, $position, $last, $depth, $failed);

            return $value === null ? null : ! $value;
        }

        $value = self::evaluateInParens($media, $position, $last, $depth, $failed);
        $operator = null;

        while (! $failed) {
            $position += strspn($media, self::MEDIA_TRIM, $position, $last - $position);

            if ($position >= $last || $media[$position] === ')') {
                break;
            }

            $word = self::mediaKeyword($media, $position, $last);

            if (! ($word === 'and' || ($word === 'or' && $allowOr)) || ($operator !== null && $word !== $operator)) {
                $failed = true;

                break;
            }

            $operator = $word;
            $position += strlen($word);
            $operand = self::evaluateInParens($media, $position, $last, $depth, $failed);
            $value = $word === 'and'
                ? ($value === false || $operand === false ? false : ($value === true && $operand === true ? true : null))
                : ($value === true || $operand === true ? true : ($value === false && $operand === false ? false : null));
        }

        return $value;
    }

    /** Evaluate `( <condition> )` or `( <feature> )` (anything else in parentheses is unknown), advancing past the `)`. */
    private static function evaluateInParens(string $media, int &$position, int $last, int $depth, bool &$failed): ?bool
    {
        $position += strspn($media, self::MEDIA_TRIM, $position, $last - $position);

        if ($failed || $position >= $last || $media[$position] !== '(' || $depth >= self::MAX_MEDIA_DEPTH) {
            $failed = true;

            return null;
        }

        $position++;
        $position += strspn($media, self::MEDIA_TRIM, $position, $last - $position);

        if ($position < $last && ($media[$position] === '(' || self::mediaKeyword($media, $position, $last) === 'not')) {
            $value = self::evaluateCondition($media, $position, $last, $depth + 1, true, $failed);

            if ($failed || $position >= $last || $media[$position] !== ')') {
                $failed = true;

                return null;
            }

            $position++;

            return $value;
        }

        $start = $position;

        for ($nesting = 0; ; $position++) { // to the matching parenthesis: values may hold functions such as calc()
            $position += strcspn($media, '()', $position, $last - $position);

            if ($position >= $last) {
                $failed = true;

                return null;
            }

            if ($media[$position] === '(') {
                $nesting++;
            } elseif ($nesting-- === 0) {
                break;
            }
        }

        $value = self::evaluateFeature($media, $start, $position);
        $position++;

        return $value;
    }

    /**
     * A media feature between its parentheses: a preference feature compared with its default value (in a boolean
     * context true unless the default is `none` or `no-preference`); every other feature, a range and general-enclosed
     * text are unknown (null).
     */
    private static function evaluateFeature(string $media, int $start, int $end): ?bool
    {
        $colon = $start + strcspn($media, ':', $start, $end - $start);
        $name = self::mediaToken($media, $start, $colon);
        $default = $name === null ? null : CssParser::PREFERENCE_DEFAULTS[$name] ?? null;

        if ($default === null) {
            return null;
        }

        if ($colon === $end) {
            return ! in_array($default, ['none', 'no-preference'], true);
        }

        return self::mediaToken($media, $colon + 1, $end) === $default;
    }

    /** The lowercased identifier between $start and $end (whitespace trimmed), or null when it is none or longer than MAX_FEATURE_NAME_BYTES. */
    private static function mediaToken(string $media, int $start, int $end): ?string
    {
        $start += strspn($media, self::MEDIA_TRIM, $start, $end - $start);

        while ($end > $start && str_contains(self::MEDIA_TRIM, $media[$end - 1])) {
            $end--;
        }

        $length = $end - $start;

        if ($length === 0 || $length > self::MAX_FEATURE_NAME_BYTES || strspn($media, self::IDENTIFIER_CHARACTERS, $start, $length) !== $length) {
            return null;
        }

        return strtolower(substr($media, $start, $length));
    }

    /** The keyword (an identifier of at most four bytes, lowercased) at $position, else ''. */
    private static function mediaKeyword(string $media, int $position, int $last): string
    {
        $length = strspn($media, self::IDENTIFIER_CHARACTERS, $position, $last - $position);

        return $length > 0 && $length <= 4 ? strtolower(substr($media, $position, $length)) : '';
    }

    /**
     * Remove every element matching one of the CSS selectors. Invalid selectors are ignored.
     *
     * @param  list<string>  $cssSelectors
     * @return int number of removed elements
     */
    public function removeMatching(array $cssSelectors): int
    {
        $converter = new CssSelectorConverter;
        $victims = [];

        foreach ($cssSelectors as $selector) {
            try {
                $expression = $converter->toXPath($selector);
            } catch (Throwable) {
                continue;
            }

            foreach ($this->query($expression) as $element) {
                $victims[spl_object_id($element)] = $element;
            }
        }

        foreach ($victims as $element) {
            self::detach($element);
        }

        $this->byId = null;
        $this->duplicateIds = [];
        $this->labelsByFor = null;
        $this->labels = null;
        $this->labelTargets = null;
        $this->labelReadings = [];
        $this->labelBindingForScopes = null;
        $this->siblingIndexes = [];
        $this->fluxNames = null;
        $this->fluxAriaLabels = [];
        $this->cssParser = null;

        return count($victims);
    }

    /** Absolute, indexed XPath such as /html[1]/body[1]/main[1]/img[2]. */
    public function selectorFor(DOMElement $element): string
    {
        $parts = [];

        for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
            $parts[] = $node->nodeName.'['.$this->siblingIndex($node).']';
        }

        return '/'.implode('/', array_reverse($parts));
    }

    /** 1-based position of the element among the element siblings of the same name; one pass over the parent's children serves all of them. */
    private function siblingIndex(DOMElement $node): int
    {
        $parent = $node->parentNode;

        if ($parent === null) {
            return 1;
        }

        $parentId = spl_object_id($parent);

        if (! isset($this->siblingIndexes[$parentId])) {
            $seen = [];
            $indexes = [];
            $children = [];

            foreach ($parent->childNodes as $child) {
                if ($child instanceof DOMElement) {
                    $children[] = $child;
                    $indexes[spl_object_id($child)] = $seen[$child->nodeName] = ($seen[$child->nodeName] ?? 0) + 1;
                }
            }

            $this->siblingIndexes[$parentId] = [$parent, $indexes, $children];
        }

        return $this->siblingIndexes[$parentId][1][spl_object_id($node)] ?? 1;
    }

    /** Quote a value for safe use inside an XPath expression; static so CssParser can use it without a document. */
    public static function xpathLiteral(string $value): string
    {
        if (! str_contains($value, "'")) {
            return "'".$value."'";
        }

        if (! str_contains($value, '"')) {
            return '"'.$value.'"';
        }

        return "concat('".str_replace("'", "', \"'\", '", $value)."')";
    }

    private static function hitDepthLimit(): bool
    {
        foreach (libxml_get_errors() as $error) {
            if (str_contains($error->message, 'Excessive depth')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Unwraps container elements nested deeper than MAX_DEPTH into the element at the cap, iteratively and in linear
     * time. Leaf elements and text are kept in document order; only the container wrappers disappear.
     */
    private static function flattenDeepNesting(DOMDocument $dom): bool
    {
        $xpath = new DOMXPath($dom);
        $probe = $xpath->query('/'.implode('/', array_fill(0, self::MAX_DEPTH + 1, '*')));

        if ($probe === false || $probe->length === 0) {
            return false;
        }

        $anchors = $xpath->query('/'.implode('/', array_fill(0, self::MAX_DEPTH - 1, '*')));

        foreach ($anchors === false ? [] : iterator_to_array($anchors) as $anchor) {
            if (! self::hasContainerChild($anchor)) {
                continue;
            }

            $kept = [];
            $tops = [];
            $stack = array_reverse(iterator_to_array($anchor->childNodes));

            while ($stack !== []) {
                $node = array_pop($stack);
                $children = $node instanceof DOMElement ? iterator_to_array($node->childNodes) : [];

                if (! self::hasElement($children)) {
                    $kept[] = $node;
                } else {
                    array_push($stack, ...array_reverse($children));

                    if ($node->parentNode === $anchor) {
                        $tops[] = $node;
                    }
                }
            }

            // Moving the kept nodes behind the containers leaves nothing but containers below them.
            foreach ($kept as $node) {
                $anchor->appendChild($node);
            }

            foreach ($tops as $top) {
                self::detach($top);
            }
        }

        return true;
    }

    /**
     * Detaches $node after removing its descendants deepest first. ext/libxml frees a detached subtree recursively,
     * which overflows the C stack at tens of thousands of levels; this way no node is detached with children.
     */
    private static function detach(DOMNode $node): void
    {
        $current = $node;

        while (true) {
            while ($current->lastChild !== null) {
                $current = $current->lastChild;
            }

            if ($current === $node) {
                break;
            }

            $parent = $current->parentNode;
            $parent->removeChild($current);
            $current = $parent;
        }

        $node->parentNode?->removeChild($node);
    }

    private static function hasContainerChild(DOMNode $node): bool
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && self::hasElement(iterator_to_array($child->childNodes))) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<int, DOMNode>  $nodes */
    private static function hasElement(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof DOMElement) {
                return true;
            }
        }

        return false;
    }

    private static function startsLikeDocument(string $html): bool
    {
        $offset = 0;

        while (true) {
            $offset += strspn($html, " \t\n\r\f\v", $offset);

            if (substr_compare($html, '<!--', $offset, 4) === 0) {
                $end = strpos($html, '-->', $offset + 4);
            } elseif (substr_compare($html, '<?', $offset, 2) === 0) {
                $end = strpos($html, '?>', $offset + 2);
            } else {
                break;
            }

            if ($end === false) {
                return false;
            }

            $offset = $end + ($html[$end] === '-' ? 3 : 2);
        }

        return preg_match(self::DOCUMENT_START, $html, $m, 0, $offset) === 1;
    }

    /** libxml < 2.14 parses the hint as a processing instruction, >= 2.14 as a comment; neither may stay in the DOM. */
    private static function removeEncodingHint(DOMDocument $dom): void
    {
        foreach (iterator_to_array($dom->childNodes) as $node) {
            if ($node->nodeType === XML_PI_NODE) {
                $dom->removeChild($node);
            }
        }

        $comment = (new DOMXPath($dom))->query('(//comment())[1]')->item(0);

        if ($comment !== null && trim($comment->data) === trim(self::ENCODING_HINT, '<>')) {
            $comment->parentNode?->removeChild($comment);
        }
    }

    private static function needsEncodingHint(string $html): bool
    {
        if (str_starts_with(ltrim($html), '<?xml')) {
            return false;
        }

        if (! mb_check_encoding($html, 'UTF-8')) {
            return false;
        }

        $head = substr($html, 0, strspn($html, implode('', array_map('chr', range(0, 127)))));

        $offset = 0;

        while (($start = stripos($head, '<meta', $offset)) !== false && ($end = strpos($head, '>', $start)) !== false) {
            $offset = $end + 1;
            $charset = self::metaCharset(substr($head, $start + 5, $end - $start - 5));

            if ($charset !== null) {
                return preg_match('/^utf-?8$/i', $charset) === 1;
            }
        }

        return true;
    }

    /** The charset a meta tag declares: its charset attribute, or the content of an http-equiv="content-type" one. */
    private static function metaCharset(string $attributes): ?string
    {
        preg_match_all('~([^\s"\'<>/=]++)(?:\s*+=\s*+(?:"([^"]*+)"|\'([^\']*+)\'|([^\s"\'>]++)))?~', $attributes, $m, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);

        $values = [];

        foreach ($m as $attribute) {
            $values[strtolower($attribute[1])] ??= trim($attribute[2] ?? $attribute[3] ?? $attribute[4] ?? '');
        }

        if (($values['charset'] ?? '') !== '') {
            return $values['charset'];
        }

        if (strtolower($values['http-equiv'] ?? '') === 'content-type'
            && preg_match('/charset\s*+=\s*+["\']?+\s*+([\w:.-]++)/i', $values['content'] ?? '', $c) === 1) {
            return $c[1];
        }

        return null;
    }
}
