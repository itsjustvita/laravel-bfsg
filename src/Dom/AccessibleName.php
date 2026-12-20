<?php

namespace ItsJustVita\LaravelBfsg\Dom;

use DOMElement;
use DOMNode;
use DOMText;

/**
 * Subset of the accessible-name computation: aria-labelledby → aria-label → native → title.
 */
final class AccessibleName
{
    public static function of(DOMElement $element, HtmlDocument $document): string
    {
        $name = self::fromLabelledBy($element, $document);

        if ($name !== '') {
            return $name;
        }

        $label = Text::normalize($element->getAttribute('aria-label'));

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

        $label = Text::normalize($element->getAttribute('aria-label'));

        return $label !== '' ? $label : Text::normalize($element->getAttribute('title'));
    }

    /**
     * Whether a binding (Element::binds(), Element::hasBoundContent()) could supply the name of an element whose static
     * name of() is empty: it binds aria-label, aria-labelledby or title; an element its static aria-labelledby
     * references has bound content; it binds the attribute its native name comes from (alt, value); content that names
     * it is bound (the element or a descendant the content walk reads; a caption, legend, figcaption or svg title); a
     * label that names it has bound content; or it binds id while a label that binds `for` sits in its scope
     * (HtmlDocument::scopeHasLabelBindingFor()). The walks follow those of of(), at the same cost; asked only after of()
     * came out empty (BaseAnalyzer::nameMissing()), and a bound name never changes what of() returns.
     */
    public static function isDynamic(DOMElement $element, HtmlDocument $document): bool
    {
        return self::isAuthoredDynamic($element, $document) || self::nativeIsDynamic($element, $document);
    }

    /** isDynamic() for the author-supplied name of authored(): a bound aria-label, aria-labelledby or title, or a bound reference. */
    public static function isAuthoredDynamic(DOMElement $element, HtmlDocument $document): bool
    {
        if (Element::binds($element, 'aria-label') || Element::binds($element, 'aria-labelledby') || Element::binds($element, 'title')) {
            return true;
        }

        foreach (Element::idrefs($element, 'aria-labelledby') as $id) {
            $reference = $document->elementsById()[$id] ?? null;

            if ($reference !== null && ($reference === $element ? self::nativeIsDynamic($element, $document) : self::referenceIsDynamic($reference))) {
                return true;
            }
        }

        return false;
    }

    private static function fromLabelledBy(DOMElement $element, HtmlDocument $document): string
    {
        $parts = [];

        foreach (Element::idrefs($element, 'aria-labelledby') as $id) {
            $reference = $document->elementsById()[$id] ?? null;

            if ($reference !== null) {
                $parts[] = $reference === $element ? self::native($element, $document) : self::referenced($reference);
            }
        }

        return Text::normalize(implode(' ', $parts));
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
                return self::fromLabel($element, $document, true) ?: self::content($element, false);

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
                return self::labelIsDynamic($element, $document, true) || self::contentIsDynamic($element, false);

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
     * or a label that names it (by a static `for` or by wrapping) has bound content.
     */
    private static function labelIsDynamic(DOMElement $control, HtmlDocument $document, bool $firstLabelableOnly = false): bool
    {
        if (Element::binds($control, 'id') && $document->scopeHasLabelBindingFor($control, self::labelCanName(...))) {
            return true;
        }

        $id = trim($control->getAttribute('id'));

        if ($id !== '') {
            foreach ($document->labelsFor($id) as $label) {
                if (self::contentIsDynamic($label, false, $control)) {
                    return true;
                }
            }
        }

        $ancestor = Element::closest($control, 'label');

        return $ancestor !== null
            && (! $firstLabelableOnly || self::firstLabelable($ancestor) === $control)
            && self::contentIsDynamic($ancestor, false, $control);
    }

    /**
     * Whether a label that binds `for` could name the control it points at: its content as content() reads it, without
     * the control it wraps when that control binds id (the likely target), is non-empty or bound. An empty label, or one
     * that holds only an aria-hidden icon, names nothing.
     */
    private static function labelCanName(DOMElement $label): bool
    {
        $wrapped = self::firstLabelable($label);
        $skip = $wrapped !== null && Element::binds($wrapped, 'id') ? $wrapped : null;

        return self::content($label, false, $skip) !== '' || self::contentIsDynamic($label, false, $skip);
    }

    /** childText() with bindings: the first $tag child has bound content. */
    private static function childIsDynamic(DOMElement $element, string $tag): bool
    {
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && Element::tag($child) === $tag) {
                return self::contentIsDynamic($child, false);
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
     * skips; it is iterative.
     */
    private static function contentIsDynamic(DOMElement $root, bool $includeHidden, ?DOMElement $skip = null): bool
    {
        /** @var list<array{0: DOMElement, 1: bool}> $stack elements whose children the walk reads, and whether a template renders them */
        $stack = [[$root, false]];

        while ($stack !== []) {
            [$node, $templated] = array_pop($stack);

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

                if (! $child instanceof DOMElement || $child === $skip) {
                    continue;
                }

                if (Element::isRenderingTemplate($child)) {
                    $stack[] = [$child, true];

                    continue;
                }

                // Inside a template isNotRendered() holds for every element; once rendered, only the element's own state counts.
                if (! $includeHidden && (Element::enumAttr($child, 'aria-hidden') === 'true'
                    || ($templated ? Element::hidesItself($child) : Element::isNotRendered($child)))) {
                    continue;
                }

                if (Element::binds($child, 'aria-label')) {
                    return true;
                }

                if (Text::normalize($child->getAttribute('aria-label')) !== '') {
                    if ($templated) {
                        return true;
                    }

                    continue;
                }

                if (self::childIsNamed($child, $templated)) {
                    return true;
                }

                if (! in_array(Element::tag($child), ['img', 'area', 'svg', 'input', 'script', 'style', 'template', 'noscript'], true)) {
                    $stack[] = [$child, $templated];
                }
            }
        }

        return false;
    }

    /**
     * The leaves of content(): an image that binds alt, an svg whose title is bound, a submit, reset or button input that
     * binds value; inside a template also the static alt, svg title or button value it renders.
     */
    private static function childIsNamed(DOMElement $child, bool $templated): bool
    {
        return match (Element::tag($child)) {
            'img', 'area' => Element::binds($child, 'alt') || ($templated && Text::normalize($child->getAttribute('alt')) !== ''),
            'svg' => self::childIsDynamic($child, 'title') || ($templated && self::childText($child, 'title') !== ''),
            'input' => in_array(Element::enumAttr($child, 'type'), ['submit', 'reset', 'button'], true)
                && (Element::binds($child, 'value') || ($templated && Text::normalize($child->getAttribute('value')) !== '')),
            default => false,
        };
    }

    private static function fromLabel(DOMElement $element, HtmlDocument $document, bool $firstLabelableOnly = false): string
    {
        $id = trim($element->getAttribute('id'));

        if ($id !== '') {
            foreach ($document->labelsFor($id) as $label) {
                $name = self::content($label, false, $element);

                if ($name !== '') {
                    return $name;
                }
            }
        }

        $ancestor = Element::closest($element, 'label');

        if ($ancestor === null || ($firstLabelableOnly && self::firstLabelable($ancestor) !== $element)) {
            return '';
        }

        return self::content($ancestor, false, $element);
    }

    /** The labeled control of a wrapping label: its first labelable descendant in tree order (iterative, no recursion). */
    private static function firstLabelable(DOMElement $label): ?DOMElement
    {
        $stack = [];

        for ($child = $label->lastChild; $child !== null; $child = $child->previousSibling) {
            $stack[] = $child;
        }

        while ($stack !== []) {
            $node = array_pop($stack);

            if (! $node instanceof DOMElement) {
                continue;
            }

            $tag = Element::tag($node);

            if (in_array($tag, ['button', 'meter', 'output', 'progress', 'select', 'textarea'], true)
                || ($tag === 'input' && Element::enumAttr($node, 'type') !== 'hidden')) {
                return $node;
            }

            for ($child = $node->lastChild; $child !== null; $child = $child->previousSibling) {
                $stack[] = $child;
            }
        }

        return null;
    }

    private static function childText(DOMElement $element, string $tag): string
    {
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && Element::tag($child) === $tag) {
                return self::content($child, false);
            }
        }

        return '';
    }

    /**
     * Text of a subtree as assistive technology would read it: text nodes, alt of images,
     * svg titles, aria-label of descendants; aria-hidden and unrendered subtrees (hidden attribute,
     * inline display:none / visibility:hidden) are skipped unless the subtree was reached through aria-labelledby.
     */
    private static function content(DOMNode $node, bool $includeHidden, ?DOMElement $skip = null): string
    {
        $text = '';

        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $text .= $child->wholeText.' ';

                continue;
            }

            if (! $child instanceof DOMElement || $child === $skip) {
                continue;
            }

            if (! $includeHidden && (Element::enumAttr($child, 'aria-hidden') === 'true' || Element::isNotRendered($child))) {
                continue;
            }

            $label = Text::normalize($child->getAttribute('aria-label'));

            if ($label !== '') {
                $text .= $label.' ';

                continue;
            }

            $text .= match (Element::tag($child)) {
                'img', 'area' => Text::normalize($child->getAttribute('alt')),
                'svg' => self::childText($child, 'title'),
                'input' => in_array(Element::enumAttr($child, 'type'), ['submit', 'reset', 'button'], true) ? Text::normalize($child->getAttribute('value')) : '',
                'script', 'style', 'template', 'noscript' => '',
                default => self::content($child, $includeHidden, $skip),
            };

            $text .= ' ';
        }

        return Text::normalize($text);
    }
}
