<?php

namespace ItsJustVita\LaravelBfsg\Dom;

use DOMElement;
use DOMNode;
use DOMText;

final class Element
{
    private const HIDDEN_CONTAINERS = ['template', 'noscript', 'head'];

    /** display:none / visibility:hidden as a whole declaration of an inline style attribute. */
    private const HIDDEN_STYLE = '/(?:^|;)\s*(?:display\s*:\s*none|visibility\s*:\s*hidden)\s*(?:!\s*important\s*)?(?:;|$)/';

    private const INTERACTIVE_TAGS = ['button', 'select', 'textarea', 'summary', 'iframe'];

    /** Elements a label can name, besides input (isLabelable()). */
    private const LABELABLE_TAGS = ['button', 'meter', 'output', 'progress', 'select', 'textarea'];

    /** Prefixes of an attribute binding: Alpine's shorthand (Vue's too) and the long forms of Alpine and Vue. */
    private const BINDING_PREFIXES = [':', 'x-bind:', 'v-bind:'];

    /** Argument-less spread bindings: they may set any attribute. */
    private const SPREAD_BINDINGS = ['x-bind', 'v-bind'];

    /** Directives that set an element's text or markup in the browser. */
    private const CONTENT_BINDINGS = ['x-text', 'x-html', 'v-text', 'v-html', 'wire:text'];

    /** Directives of a `template` child that renders its content into the parent. */
    private const TEMPLATE_DIRECTIVES = ['x-for', 'x-if', 'v-for', 'v-if'];

    public static function tag(DOMElement $element): string
    {
        return strtolower($element->nodeName);
    }

    public static function describe(DOMElement $element): string
    {
        $description = self::tag($element);

        if (($id = trim($element->getAttribute('id'))) !== '') {
            $description .= '#'.$id;
        }

        foreach (array_slice(self::classTokens($element), 0, 2) as $class) {
            $description .= '.'.$class;
        }

        return $description;
    }

    /**
     * outerHTML, whitespace-collapsed and truncated to $max characters. Serialization stops once enough markup
     * exists for the snippet, so a finding on <html> or <body> does not serialize the whole page; a cut snippet
     * always ends with "…" and closes no element after the cut.
     */
    public static function snippet(DOMElement $element, int $max = 120): string
    {
        $truncated = false;
        $html = Text::normalize(self::boundedHtml($element, $max * 4, $truncated));

        if (! $truncated) {
            return Text::truncate($html, $max);
        }

        return mb_strlen($html) < $max ? $html.'…' : mb_strimwidth($html, 0, $max, '…', 'UTF-8');
    }

    /** @param  string[]  $tokens  class tokens, compared case-insensitively */
    public static function hasAnyClassToken(DOMElement $element, array $tokens): bool
    {
        return array_intersect(array_map('strtolower', self::classTokens($element)), array_map('strtolower', $tokens)) !== [];
    }

    /** Text of the element's own text nodes only. */
    public static function ownText(DOMElement $element): string
    {
        $text = '';

        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMText) {
                $text .= $child->wholeText.' ';
            }
        }

        return Text::normalize($text);
    }

    public static function text(DOMElement $element): string
    {
        return Text::normalize($element->textContent);
    }

    /**
     * Hidden from everyone: self or ancestor carries the hidden attribute, an inline display:none /
     * visibility:hidden declaration, or sits inside template/noscript/head.
     */
    public static function isNotRendered(DOMElement $element): bool
    {
        for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
            if (self::hidesItself($node)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Not rendered because of the element itself, whatever its ancestors: a template, noscript or head element, the
     * hidden attribute, or an inline display:none / visibility:hidden declaration. isNotRendered() asks this of the
     * element and each ancestor; a top-down walk asks it once per element.
     *
     * @internal shared with AccessibleName, not part of the public API
     */
    public static function hidesItself(DOMElement $element): bool
    {
        return in_array(self::tag($element), self::HIDDEN_CONTAINERS, true)
            || $element->hasAttribute('hidden')
            || ($element->hasAttribute('style') && preg_match(self::HIDDEN_STYLE, strtolower($element->getAttribute('style'))) === 1);
    }

    /** Not rendered, or removed from the accessibility tree by aria-hidden="true" on self or an ancestor. */
    public static function isHidden(DOMElement $element): bool
    {
        if (self::isNotRendered($element)) {
            return true;
        }

        for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
            if (self::enumAttr($node, 'aria-hidden') === 'true') {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> IDREF tokens of an attribute, split on any whitespace */
    public static function idrefs(DOMElement $element, string $attribute): array
    {
        return preg_split('/\s+/', trim($element->getAttribute($attribute)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** @return list<string> */
    public static function classTokens(DOMElement $element): array
    {
        return preg_split('/\s+/', trim($element->getAttribute('class')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    public static function hasClassToken(DOMElement $element, string $token): bool
    {
        return in_array($token, self::classTokens($element), true);
    }

    /** Enumerated attribute: trimmed and lower-cased, '' when absent. */
    public static function enumAttr(DOMElement $element, string $name): string
    {
        return strtolower(trim($element->getAttribute($name)));
    }

    public static function attr(DOMElement $element, string $name): ?string
    {
        return $element->hasAttribute($name) ? $element->getAttribute($name) : null;
    }

    /**
     * Whether Alpine or Vue sets $attribute in the browser: an attribute named `:A`, `x-bind:A` or `v-bind:A`, each
     * optionally followed by `.modifier` parts, or an argument-less spread binding (`x-bind`, `v-bind`), which may set
     * any attribute. Names are compared as the DOM returns them, lower-cased; colon names are never looked up through a
     * namespace, which libxml 2.9 and 2.15 resolve differently.
     */
    public static function binds(DOMElement $element, string $attribute): bool
    {
        $attribute = strtolower($attribute);

        foreach ($element->attributes as $node) {
            $name = strtolower($node->nodeName);

            if (in_array($name, self::SPREAD_BINDINGS, true)) {
                return true;
            }

            foreach (self::BINDING_PREFIXES as $prefix) {
                if (str_starts_with($name, $prefix)) {
                    $bound = substr($name, strlen($prefix));

                    if ($bound === $attribute || str_starts_with($bound, $attribute.'.')) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Whether a script fills the element's content in the browser: it carries x-text, x-html, v-text, v-html or
     * wire:text, or a `template` child with x-for, x-if, v-for or v-if renders into it.
     */
    public static function hasBoundContent(DOMElement $element): bool
    {
        if (self::bindsContent($element)) {
            return true;
        }

        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && self::isRenderingTemplate($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * x-text, x-html, v-text, v-html or wire:text: a script sets the element's text or markup.
     *
     * @internal shared with AccessibleName, not part of the public API
     */
    public static function bindsContent(DOMElement $element): bool
    {
        return self::hasAnyAttribute($element, self::CONTENT_BINDINGS);
    }

    /**
     * A `template` with x-for, x-if, v-for or v-if: a script renders its content into the template's parent.
     *
     * @internal shared with AccessibleName, not part of the public API
     */
    public static function isRenderingTemplate(DOMElement $element): bool
    {
        return self::tag($element) === 'template' && self::hasAnyAttribute($element, self::TEMPLATE_DIRECTIVES);
    }

    /** The element has the static attribute or binds it (binds()). */
    public static function declares(DOMElement $element, string $attribute): bool
    {
        return $element->hasAttribute($attribute) || self::binds($element, $attribute);
    }

    /** @param  list<string>  $names  lower-case attribute names, compared with the names the DOM returns */
    private static function hasAnyAttribute(DOMElement $element, array $names): bool
    {
        foreach ($element->attributes as $attribute) {
            if (in_array(strtolower($attribute->nodeName), $names, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> role tokens as written, lower-cased */
    public static function roles(DOMElement $element): array
    {
        return preg_split('/\s+/', self::enumAttr($element, 'role'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    public static function tabindex(DOMElement $element): ?int
    {
        if (! $element->hasAttribute('tabindex')) {
            return null;
        }

        $value = trim($element->getAttribute('tabindex'));

        return preg_match('/^-?\d+$/', $value) === 1 ? (int) $value : null;
    }

    public static function isDisabled(DOMElement $element): bool
    {
        for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
            if ($node->hasAttribute('disabled') && in_array(self::tag($node), ['button', 'input', 'select', 'textarea', 'fieldset', 'optgroup', 'option'], true)) {
                return true;
            }
        }

        return false;
    }

    public static function isNativelyInteractive(DOMElement $element): bool
    {
        $tag = self::tag($element);

        return match (true) {
            in_array($tag, self::INTERACTIVE_TAGS, true) => true,
            $tag === 'a', $tag === 'area' => $element->hasAttribute('href'),
            $tag === 'input' => self::enumAttr($element, 'type') !== 'hidden',
            $tag === 'audio', $tag === 'video' => $element->hasAttribute('controls'),
            default => $element->hasAttribute('contenteditable') && self::enumAttr($element, 'contenteditable') !== 'false',
        };
    }

    /**
     * Labelable (HTML): a button, meter, output, progress, select or textarea, or an input that is not hidden. Unknown
     * elements count as not labelable: whether a custom element is form-associated is not in the markup.
     *
     * @internal shared by AccessibleName and HtmlDocument, not part of the public API
     */
    public static function isLabelable(DOMElement $element): bool
    {
        $tag = self::tag($element);

        return in_array($tag, self::LABELABLE_TAGS, true) || ($tag === 'input' && self::enumAttr($element, 'type') !== 'hidden');
    }

    /** Reachable by Tab: natively interactive or tabindex >= 0, not disabled, not hidden, inert or inside a template. */
    public static function isFocusable(DOMElement $element): bool
    {
        $tabindex = self::tabindex($element);

        if ($tabindex !== null && $tabindex < 0) {
            return false;
        }

        return self::canTakeFocus($element) && ($tabindex !== null || self::isNativelyInteractive($element));
    }

    /** tabindex < 0 on an element that could take focus by script (not disabled, hidden, inert or in a template). */
    public static function isFocusableOnlyByScript(DOMElement $element): bool
    {
        $tabindex = self::tabindex($element);

        return $tabindex !== null && $tabindex < 0 && self::canTakeFocus($element);
    }

    private static function canTakeFocus(DOMElement $element): bool
    {
        if (self::isNotRendered($element) || self::isDisabled($element)) {
            return false;
        }

        for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
            if ($node->hasAttribute('inert')) {
                return false;
            }
        }

        if (self::tag($element) === 'summary' && self::tabindex($element) === null) {
            $parent = $element->parentNode;

            return $parent instanceof DOMElement && self::tag($parent) === 'details' && self::firstChildElement($parent) === $element;
        }

        return true;
    }

    private static function firstChildElement(DOMElement $parent): ?DOMElement
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement) {
                return $child;
            }
        }

        return null;
    }

    public static function previousElement(DOMElement $element): ?DOMElement
    {
        for ($node = $element->previousSibling; $node !== null; $node = $node->previousSibling) {
            if ($node instanceof DOMElement) {
                return $node;
            }
        }

        return null;
    }

    public static function closest(DOMElement $element, string $tag): ?DOMElement
    {
        for ($node = $element->parentNode; $node instanceof DOMElement; $node = $node->parentNode) {
            if (self::tag($node) === strtolower($tag)) {
                return $node;
            }
        }

        return null;
    }

    /**
     * Serialize a node like saveHTML(), but stop once $budget bytes are written: $truncated is then set and
     * neither the cut element nor any of its ancestors emits more content or a closing tag.
     */
    private static function boundedHtml(DOMNode $node, int $budget, bool &$truncated): string
    {
        $document = $node->ownerDocument;

        if ($document === null) {
            return '';
        }

        if (! $node instanceof DOMElement || ! $node->hasChildNodes()) {
            return $document->saveHTML($node) ?: '';
        }

        $shell = $document->saveHTML($node->cloneNode(false)) ?: '';
        $close = '</'.$node->nodeName.'>';
        $html = str_ends_with($shell, $close) ? substr($shell, 0, -strlen($close)) : $shell;

        foreach ($node->childNodes as $child) {
            if (strlen($html) >= $budget) {
                $truncated = true;
            }

            if ($truncated) {
                return $html;
            }

            $html .= self::boundedHtml($child, $budget - strlen($html), $truncated);
        }

        return $truncated ? $html : $html.$close;
    }

    public static function isElement(?DOMNode $node): bool
    {
        return $node instanceof DOMElement;
    }
}
