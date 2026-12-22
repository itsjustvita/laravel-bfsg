<?php

namespace ItsJustVita\LaravelBfsg\Dom;

use DOMElement;
use DOMNode;
use DOMText;

/**
 * Subset of the accessible-name computation: aria-labelledby → aria-label → native → title. In server HTML the Flux
 * `ui-label` or `ui-legend` that Flux's script puts into an element's aria-labelledby counts as that reference (D3),
 * and the aria-label Flux's `ui-otp` sets on its one-time-code inputs as their aria-label (R16).
 */
final class AccessibleName
{
    public static function of(DOMElement $element, HtmlDocument $document): string
    {
        $name = self::fromLabelledBy($element, $document);

        if ($name !== '') {
            return $name;
        }

        $label = self::ariaLabel($element, $document);

        if ($label !== '') {
            return $label;
        }

        $native = self::native($element, $document);

        if ($native !== '') {
            return $native;
        }

        return Text::normalize($element->getAttribute('title'));
    }

    /**
     * Name from author-supplied attributes only (aria-labelledby → aria-label → title), for elements
     * that never take their name from content: dialogs, regions, groups, iframes.
     */
    public static function authored(DOMElement $element, HtmlDocument $document): string
    {
        $name = self::fromLabelledBy($element, $document);

        if ($name !== '') {
            return $name;
        }

        $label = self::ariaLabel($element, $document);

        return $label !== '' ? $label : Text::normalize($element->getAttribute('title'));
    }

    /**
     * Whether a binding (Element::binds(), Element::hasBoundContent()) could supply the name of an element whose static
     * name of() is empty: it binds aria-label, aria-labelledby or title; an element its static aria-labelledby
     * references, or the Flux label or legend that names it, has bound content; it binds the attribute its native name
     * comes from (alt, value); content that names it is bound (the element or a descendant the content walk reads; a
     * caption, legend, figcaption or svg title); a label that names it has bound content; or it binds id while a label
     * that binds `for` sits in its scope (HtmlDocument::scopeHasLabelBindingFor()). The walks follow those of of(), at
     * the same cost; asked only after of() came out empty (BaseAnalyzer::nameMissing()), and a bound name never changes
     * what of() returns.
     */
    public static function isDynamic(DOMElement $element, HtmlDocument $document): bool
    {
        return self::isAuthoredDynamic($element, $document) || self::nativeIsDynamic($element, $document);
    }

    /**
     * isDynamic() for the author-supplied name of authored(): a bound aria-label, aria-labelledby or title, or a bound reference.
     *
     * @internal used by BaseAnalyzer::authoredNameMissing(), not part of the public API
     */
    public static function isAuthoredDynamic(DOMElement $element, HtmlDocument $document): bool
    {
        if (Element::binds($element, 'aria-label') || Element::binds($element, 'aria-labelledby') || Element::binds($element, 'title')) {
            return true;
        }

        $flux = $document->fluxLabelFor($element);

        if ($flux !== null && ! $flux->hasAttribute('id')) {
            return self::referenceIsDynamic($flux);
        }

        foreach (self::labelledByIds($element, $flux) as $id) {
            $reference = $document->elementsById()[$id] ?? null;

            if ($reference !== null && ($reference === $element ? self::nativeIsDynamic($element, $document) : self::referenceIsDynamic($reference))) {
                return true;
            }
        }

        return false;
    }

    /**
     * accname 2B. In a document that is not rendered, the Flux label or legend whose id Flux's script writes into the
     * element's aria-labelledby takes the place of that attribute (HtmlDocument::fluxLabelFor()): the label itself, or,
     * when it has an id attribute, that id, which Flux keeps and the browser resolves as an IDREF list.
     */
    private static function fromLabelledBy(DOMElement $element, HtmlDocument $document): string
    {
        $flux = $document->fluxLabelFor($element);

        if ($flux !== null && ! $flux->hasAttribute('id')) {
            return self::referenced($flux);
        }

        $parts = [];

        foreach (self::labelledByIds($element, $flux) as $id) {
            $reference = $document->elementsById()[$id] ?? null;

            if ($reference !== null) {
                $parts[] = $reference === $element ? self::native($element, $document) : self::referenced($reference);
            }
        }

        return Text::normalize(implode(' ', $parts));
    }

    /**
     * The IDREFs of the element's aria-labelledby, or of the id of the Flux label or legend that takes its place.
     *
     * @return list<string>
     */
    private static function labelledByIds(DOMElement $element, ?DOMElement $flux): array
    {
        return $flux === null ? Element::idrefs($element, 'aria-labelledby') : Element::idrefs($flux, 'id');
    }

    /** aria-label; in a document that is not rendered, the one Flux's ui-otp sets on a one-time-code input replaces it (R16). */
    private static function ariaLabel(DOMElement $element, HtmlDocument $document): string
    {
        return Text::normalize($document->fluxAriaLabelFor($element) ?? $element->getAttribute('aria-label'));
    }

    /** accname 2B: a referenced node contributes its aria-label, then its image alt, then its content (hidden included, no further aria-labelledby). */
    private static function referenced(DOMElement $reference): string
    {
        $label = Text::normalize($reference->getAttribute('aria-label'));

        if ($label !== '') {
            return $label;
        }

        if (self::isImage($reference)) {
            $alt = Text::normalize($reference->getAttribute('alt'));

            if ($alt !== '') {
                return $alt;
            }
        }

        return self::content($reference, true);
    }

    /** referenced() with bindings: a bound aria-label, a bound alt of an image, or bound content (hidden included). */
    private static function referenceIsDynamic(DOMElement $reference): bool
    {
        return Element::binds($reference, 'aria-label')
            || (self::isImage($reference) && Element::binds($reference, 'alt'))
            || self::contentIsDynamic($reference, true);
    }

    private static function isImage(DOMElement $element): bool
    {
        $tag = Element::tag($element);

        return $tag === 'img' || $tag === 'area' || ($tag === 'input' && Element::enumAttr($element, 'type') === 'image');
    }

    private static function native(DOMElement $element, HtmlDocument $document): string
    {
        switch (Element::tag($element)) {
            case 'img':
            case 'area':
                return Text::normalize($element->getAttribute('alt'));

            case 'input':
                $type = Element::enumAttr($element, 'type') ?: 'text';

                if ($type === 'image') {
                    return Text::normalize($element->getAttribute('alt')) ?: Text::normalize($element->getAttribute('value'));
                }

                if (in_array($type, ['submit', 'reset', 'button'], true)) {
                    return Text::normalize($element->getAttribute('value'));
                }

                return self::fromLabel($element, $document);

            case 'select':
            case 'textarea':
                return self::fromLabel($element, $document);

            case 'button':
            case 'meter':
            case 'output':
            case 'progress':
                // HTML-AAM: the label element comes before the subtree.
                return self::fromLabel($element, $document) ?: self::content($element, false);

            case 'svg':
                return self::childText($element, 'title');

            case 'table':
                return self::childText($element, 'caption');

            case 'figure':
                return self::childText($element, 'figcaption');

            case 'fieldset':
                return self::childText($element, 'legend');

            default:
                return self::content($element, false);
        }
    }

    /** native() with bindings: the same source per tag. */
    private static function nativeIsDynamic(DOMElement $element, HtmlDocument $document): bool
    {
        switch (Element::tag($element)) {
            case 'img':
            case 'area':
                return Element::binds($element, 'alt');

            case 'input':
                $type = Element::enumAttr($element, 'type') ?: 'text';

                if ($type === 'image') {
                    return Element::binds($element, 'alt') || Element::binds($element, 'value');
                }

                if (in_array($type, ['submit', 'reset', 'button'], true)) {
                    return Element::binds($element, 'value');
                }

                return self::labelIsDynamic($element, $document);

            case 'select':
            case 'textarea':
                return self::labelIsDynamic($element, $document);

            case 'button':
            case 'meter':
            case 'output':
            case 'progress':
                return self::labelIsDynamic($element, $document) || self::contentIsDynamic($element, false);

            case 'svg':
                return self::childIsDynamic($element, 'title');

            case 'table':
                return self::childIsDynamic($element, 'caption');

            case 'figure':
                return self::childIsDynamic($element, 'figcaption');

            case 'fieldset':
                return self::childIsDynamic($element, 'legend');

            default:
                return self::contentIsDynamic($element, false);
        }
    }

    /**
     * fromLabel() with bindings: the control binds id while a label that binds `for` and could name it sits in its scope,
     * or a label that names it (HtmlDocument::labelsOf()) has bound content. The labels are read as in fromLabel().
     */
    private static function labelIsDynamic(DOMElement $control, HtmlDocument $document): bool
    {
        if (Element::binds($control, 'id') && $document->scopeHasLabelBindingFor($control, self::labelCanName(...))) {
            return true;
        }

        $labels = $document->labelsOf($control);

        foreach ($labels['for'] as $label) {
            if (self::contentIsDynamic($label, false, $control)) {
                return true;
            }
        }

        if ($labels['wrapping'] === []) {
            return false;
        }

        $bound = self::contentIsDynamic($control, false);
        $empty = null;

        foreach ($labels['wrapping'] as [$label]) {
            $read = fn (): bool => self::contentIsDynamic($label, false, $empty ?? $control);

            // Controls that add no bound content share one reading; the others are bound content for each other, so only
            // the first of them needs a reading without itself.
            if ($bound
                ? $document->oncePerLabel($label, 'bound control', fn (): DOMElement => $control) !== $control || $read()
                : $document->oncePerLabel($label, 'bound', $read)) {
                return true;
            }

            $empty = Element::binds($label, 'aria-label') ? null : $label;
        }

        return false;
    }

    /**
     * Whether a label that binds `for` could name the control it points at: its content as content() reads it is
     * non-empty or bound, without the controls it wraps that bind id (the likely targets) and without nested labels
     * (they name their own controls; stopping there also reads each element in at most one label walk). An empty label,
     * or one that holds only an aria-hidden icon, names nothing.
     */
    private static function labelCanName(DOMElement $label): bool
    {
        return self::content($label, false, null, true) !== '' || self::contentIsDynamic($label, false, null, true);
    }

    /** In a label walk (labelCanName()): a nested label, or a wrapped control that binds id, is not read. */
    private static function endsLabelWalk(DOMElement $element): bool
    {
        return Element::tag($element) === 'label' || (Element::isLabelable($element) && Element::binds($element, 'id'));
    }

    /**
     * childText() with bindings: the first $tag child has bound content. $elementHidden is Element::isNotRendered() of
     * $element when the caller's walk already knows it (null: looked up through the ancestors once).
     */
    private static function childIsDynamic(DOMElement $element, string $tag, ?bool $elementHidden = null): bool
    {
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && Element::tag($child) === $tag) {
                return self::contentIsDynamic($child, false, null, false, $elementHidden === null ? null : $elementHidden || Element::hidesItself($child));
            }
        }

        return false;
    }

    /**
     * content() with bindings: $root, or an element the walk reads, binds its content (Element::bindsContent()), binds
     * aria-label, or is an image that binds alt (an svg: its title). A template with x-for, x-if, v-for or v-if renders
     * its content into its parent (Element::hasBoundContent()), so the walk reads that content as rendered: there
     * anything that names the element once rendered counts (text, an alt, an aria-label, an svg title, a button value),
     * and content that names nothing, such as an aria-hidden icon, does not. Otherwise the walk skips what content()
     * skips, in a label walk also what endsLabelWalk() names; it is iterative and, like content(), linear in the
     * subtree: the rendered state of each element follows from its parent's ($hidden: of $root, null to look it up).
     */
    private static function contentIsDynamic(DOMElement $root, bool $includeHidden, ?DOMElement $skip = null, bool $labelWalk = false, ?bool $hidden = null): bool
    {
        /** @var list<array{0: DOMElement, 1: bool, 2: bool}> $stack elements whose children the walk reads, whether a template renders them, and whether they are not rendered */
        $stack = [[$root, false, $hidden ?? Element::isNotRendered($root)]];

        while ($stack !== []) {
            [$node, $templated, $nodeHidden] = array_pop($stack);

            if (Element::bindsContent($node)) {
                return true;
            }

            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMText) {
                    if ($templated && Text::normalize($child->wholeText) !== '') {
                        return true;
                    }

                    continue;
                }

                if (! $child instanceof DOMElement || $child === $skip || ($labelWalk && self::endsLabelWalk($child))) {
                    continue;
                }

                if (Element::isRenderingTemplate($child)) {
                    $stack[] = [$child, true, true];

                    continue;
                }

                // Element::isNotRendered($child), one step from its parent's state.
                $childHidden = $nodeHidden || Element::hidesItself($child);

                // Inside a template every element is not rendered; once rendered, only the element's own state counts.
                if (! $includeHidden && (Element::enumAttr($child, 'aria-hidden') === 'true'
                    || ($templated ? Element::hidesItself($child) : $childHidden))) {
                    continue;
                }

                if (Element::binds($child, 'aria-label')) {
                    return true;
                }

                if ($child->hasAttribute('aria-label') && Text::normalize($child->getAttribute('aria-label')) !== '') {
                    if ($templated) {
                        return true;
                    }

                    continue;
                }

                if (self::childIsNamed($child, $templated, $childHidden)) {
                    return true;
                }

                if (! in_array(Element::tag($child), ['img', 'area', 'svg', 'input', 'script', 'style', 'template', 'noscript'], true)) {
                    $stack[] = [$child, $templated, $childHidden];
                }
            }
        }

        return false;
    }

    /**
     * The leaves of content(): an image that binds alt, an svg whose title is bound, a submit, reset or button input that
     * binds value; inside a template also the static alt, svg title or button value it renders. $hidden is
     * Element::isNotRendered($child).
     */
    private static function childIsNamed(DOMElement $child, bool $templated, bool $hidden): bool
    {
        return match (Element::tag($child)) {
            'img', 'area' => Element::binds($child, 'alt') || ($templated && Text::normalize($child->getAttribute('alt')) !== ''),
            'svg' => self::childIsDynamic($child, 'title', $hidden) || ($templated && self::childText($child, 'title', $hidden) !== ''),
            'input' => in_array(Element::enumAttr($child, 'type'), ['submit', 'reset', 'button'], true)
                && (Element::binds($child, 'value') || ($templated && Text::normalize($child->getAttribute('value')) !== '')),
            default => false,
        };
    }

    /**
     * The text of the first label that names the control and has any (HtmlDocument::labelsOf()): the labels that point at
     * it, then those around it from the inside out, without the control itself. A label that may count for many controls
     * is read once for all of them: its whole text is the name, unless that is only what the control adds to it. An inner
     * label without text ($empty) is not read again as part of the next one, unless its aria-label is text there, so the
     * labels around a control cost one walk together.
     */
    private static function fromLabel(DOMElement $control, HtmlDocument $document): string
    {
        $labels = $document->labelsOf($control);

        foreach ($labels['for'] as $label) {
            $name = self::content($label, false, $control);

            if ($name !== '') {
                return $name;
            }
        }

        if ($labels['wrapping'] === []) {
            return '';
        }

        $own = Text::normalize($control->getAttribute('aria-label')) ?: self::content($control, false);
        $empty = null;

        foreach ($labels['wrapping'] as [$label, $alone]) {
            if ($alone) {
                $name = self::content($label, false, $empty ?? $control);
            } else {
                $text = $document->oncePerLabel($label, 'text', fn (): string => self::content($label, false, $own === '' ? $empty : null));
                $name = $text === $own ? '' : $text;
            }

            if ($name !== '') {
                return $name;
            }

            $empty = ($alone || $own === '') && Text::normalize($label->getAttribute('aria-label')) === '' ? $label : null;
        }

        return '';
    }

    /**
     * content() of the first $tag child, hidden content skipped. $elementHidden is Element::isNotRendered() of $element
     * when the caller's walk already knows it (null: looked up through the ancestors once).
     */
    private static function childText(DOMElement $element, string $tag, ?bool $elementHidden = null): string
    {
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && Element::tag($child) === $tag) {
                $hidden = $elementHidden === null ? Element::isNotRendered($child) : $elementHidden || Element::hidesItself($child);

                return self::read($child, false, null, $hidden, false);
            }
        }

        return '';
    }

    /**
     * Text of a subtree as assistive technology would read it: text nodes, alt of images,
     * svg titles, aria-label of descendants; aria-hidden and unrendered subtrees (hidden attribute,
     * inline display:none / visibility:hidden) are skipped unless the subtree was reached through aria-labelledby.
     * In a label walk (labelCanName()) nested labels and wrapped controls that bind id are not read either.
     */
    private static function content(DOMNode $node, bool $includeHidden, ?DOMElement $skip = null, bool $labelWalk = false): string
    {
        return self::read($node, $includeHidden, $skip, $node instanceof DOMElement && Element::isNotRendered($node), $labelWalk);
    }

    /**
     * content() below $node, whose rendered state the caller knows ($hidden = Element::isNotRendered($node)): an element
     * is not rendered when its parent is not or it hides itself, so one walk costs O(subtree), not O(subtree × depth).
     */
    private static function read(DOMNode $node, bool $includeHidden, ?DOMElement $skip, bool $hidden, bool $labelWalk): string
    {
        $text = '';

        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $text .= $child->wholeText.' ';

                continue;
            }

            if (! $child instanceof DOMElement || $child === $skip || ($labelWalk && self::endsLabelWalk($child))) {
                continue;
            }

            // Element::isNotRendered($child), one step from its parent's state.
            $childHidden = $hidden || Element::hidesItself($child);

            if (! $includeHidden && (Element::enumAttr($child, 'aria-hidden') === 'true' || $childHidden)) {
                continue;
            }

            $label = $child->hasAttribute('aria-label') ? Text::normalize($child->getAttribute('aria-label')) : '';

            if ($label !== '') {
                $text .= $label.' ';

                continue;
            }

            $text .= match (Element::tag($child)) {
                'img', 'area' => Text::normalize($child->getAttribute('alt')),
                'svg' => self::childText($child, 'title', $childHidden),
                'input' => in_array(Element::enumAttr($child, 'type'), ['submit', 'reset', 'button'], true) ? Text::normalize($child->getAttribute('value')) : '',
                'script', 'style', 'template', 'noscript' => '',
                default => self::read($child, $includeHidden, $skip, $childHidden, $labelWalk),
            };

            $text .= ' ';
        }

        return Text::normalize($text);
    }
}
