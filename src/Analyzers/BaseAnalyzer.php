<?php

namespace ItsJustVita\LaravelBfsg\Analyzers;

use DOMElement;
use DOMNode;
use ItsJustVita\LaravelBfsg\Contracts\Analyzer;
use ItsJustVita\LaravelBfsg\Dom\AccessibleName;
use ItsJustVita\LaravelBfsg\Dom\Element;
use ItsJustVita\LaravelBfsg\Dom\HtmlDocument;
use ItsJustVita\LaravelBfsg\Severity;
use ItsJustVita\LaravelBfsg\Violation;

abstract class BaseAnalyzer implements Analyzer
{
    /** Registry key; every subclass sets it. */
    protected string $key = '';

    /** One-line description and the success criteria this analyzer covers (for list output). */
    protected string $description = '';

    /** @var list<string> */
    protected array $rules = [];

    protected HtmlDocument $document;

    /** @var list<Violation> */
    private array $violations = [];

    final public function key(): string
    {
        return $this->key;
    }

    /** @return list<Violation> */
    final public function analyze(HtmlDocument $document): array
    {
        $this->document = $document;
        $this->violations = [];

        if (! $document->isEmpty()) {
            $this->inspect();
        }

        $violations = $this->violations;
        $this->violations = [];

        return $violations;
    }

    /** @return array{key: string, description: string, rules: list<string>} */
    public function describe(): array
    {
        return ['key' => $this->key, 'description' => $this->description, 'rules' => $this->rules];
    }

    abstract protected function inspect(): void;

    /**
     * @param  string  $key  check name without the analyzer prefix, e.g. "missing_alt"
     * @param  array<string, scalar|null>  $params
     * @param  array<string, mixed>  $meta
     * @param  list<string>  $related
     * @param  list<string>  $tags
     */
    protected function report(
        string $key,
        Severity $severity,
        ?string $rule,
        ?DOMElement $element = null,
        array $params = [],
        array $meta = [],
        array $related = [],
        array $tags = [],
        bool $autoFixable = false,
    ): void {
        $this->violations[] = new Violation(
            analyzer: $this->key,
            key: $this->key.'.'.$key,
            severity: $severity,
            rule: $rule,
            params: $params,
            element: $element === null ? null : Element::describe($element),
            selector: $element === null ? null : $this->document->selectorFor($element),
            snippet: $element === null ? null : Element::snippet($element),
            meta: $meta,
            related: $related,
            tags: $tags,
            autoFixable: $autoFixable,
        );
    }

    /** @return list<DOMElement> */
    protected function query(string $expression, ?DOMNode $context = null): array
    {
        return $this->document->query($expression, $context);
    }

    /**
     * query() without elements that are hidden (Element::isHidden) — the default for every check (§13 rule 1).
     *
     * @return list<DOMElement>
     */
    protected function queryVisible(string $expression, ?DOMNode $context = null): array
    {
        return array_values(array_filter(
            $this->document->query($expression, $context),
            fn (DOMElement $element): bool => ! Element::isHidden($element),
        ));
    }

    protected function isHidden(DOMElement $element): bool
    {
        return Element::isHidden($element);
    }

    protected function name(DOMElement $element): string
    {
        return AccessibleName::of($element, $this->document);
    }

    /** Author-supplied name only (aria-labelledby → aria-label → title). */
    protected function authoredName(DOMElement $element): string
    {
        return AccessibleName::authored($element, $this->document);
    }

    /*
     * Bindings (D2). In a document that is not rendered, an attribute that Alpine, Vue or Livewire bind counts as present
     * with an unknown value and bound content as non-empty with unknown text: a check for a MISSING or EMPTY name,
     * attribute or content asks these helpers. In a rendered document (bfsg:check --browser) the bindings are evaluated
     * and the helpers see the DOM only. Analyzers never read isRendered() or the binding attributes themselves.
     */

    /** The accessible name is empty and, in a document that is not rendered, no binding could supply it (AccessibleName::isDynamic()). */
    protected function nameMissing(DOMElement $element): bool
    {
        return $this->name($element) === ''
            && ($this->document->isRendered() || ! AccessibleName::isDynamic($element, $this->document));
    }

    /** The author-supplied name is empty and, in a document that is not rendered, no binding could supply it. */
    protected function authoredNameMissing(DOMElement $element): bool
    {
        return $this->authoredName($element) === ''
            && ($this->document->isRendered() || ! AccessibleName::isAuthoredDynamic($element, $this->document));
    }

    /** The attribute is absent and, in a document that is not rendered, not bound (Element::declares()). */
    protected function attributeMissing(DOMElement $element, string $attribute): bool
    {
        return $this->document->isRendered() ? ! $element->hasAttribute($attribute) : ! Element::declares($element, $attribute);
    }

    /**
     * Present with an unknown value: no static attribute, and a binding sets it, in a document that is not rendered. A
     * static value is judged as it is, also when a binding would replace it.
     */
    protected function valueIsBound(DOMElement $element, string $attribute): bool
    {
        return ! $this->document->isRendered() && ! $element->hasAttribute($attribute) && Element::binds($element, $attribute);
    }

    /** Bound content (Element::hasBoundContent()), in a document that is not rendered. */
    protected function hasBoundContent(DOMElement $element): bool
    {
        return ! $this->document->isRendered() && Element::hasBoundContent($element);
    }

    /** A `template` child, whose content a script renders into the element, in a document that is not rendered. */
    protected function hasTemplateChild(DOMElement $element): bool
    {
        if ($this->document->isRendered()) {
            return false;
        }

        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && Element::tag($child) === 'template') {
                return true;
            }
        }

        return false;
    }

    protected function ownText(DOMElement $element): string
    {
        return Element::ownText($element);
    }

    protected function text(DOMElement $element): string
    {
        return Element::text($element);
    }

    /** @return list<string> */
    protected function roles(DOMElement $element): array
    {
        return Element::roles($element);
    }

    protected function isFragment(): bool
    {
        return $this->document->isFragment();
    }
}
