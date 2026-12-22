<?php

namespace ItsJustVita\LaravelBfsg\Css;

use DOMElement;
use DOMText;
use ItsJustVita\LaravelBfsg\Dom\Element;
use ItsJustVita\LaravelBfsg\Dom\HtmlDocument;
use Throwable;

/**
 * Small CSS engine for static analysis: tokenizes stylesheets, resolves the cascade for a
 * supported selector subset, and computes text/background colours and font metrics.
 *
 * The subset (simpleSelectorToXpath()): type, *, .class, #id, attribute selectors, :root, :link, :first-child, :last-child,
 * :is(), :where() and :not() with lists of such selectors, joined by descendant and child combinators. A rule behind any
 * other selector (`+`, `~`, :has(), :nth-child(), a list beyond the MAX_LIST_* bounds) is a maybe rule.
 *
 * A rule is an array{selector: string, properties: array<string, array{value: string, important: bool}>,
 * specificity: array{0: int, 1: int, 2: int}, order: int, layer: int, sheet: int, conditional: bool, condition: 'preference'|'viewport'|null, maybe: bool}.
 * `layer`: the rank of its cascade layer (CSS Cascade 5), PHP_INT_MAX for an unlayered rule (see cascadeWeight()).
 * `conditional`: the rule sits behind a media feature, @supports or @container. `condition` (from @media, <style media>
 * or an inlined <link media>; see HtmlDocument::mediaCondition()): 'preference' behind a media query that fails with the
 * default user preferences (PREFERENCE_DEFAULTS), else 'viewport' behind one that depends on another media feature and
 * behind @container, else null. Preference rules are not part of the base cascade. `maybe`: the rule sits behind
 * an @supports condition SupportsCondition cannot decide, so it may or may not apply: it is a maybe rule (as one whose
 * selector cannot be evaluated, see indexMaybeRule()), never part of the base cascade. Rules behind a false @supports
 * condition, @document and @-moz-document are dropped.
 */
class CssParser
{
    /** Upper bound of indexed rules; only rules carrying one of INDEXED_PROPERTIES count (Filament's stylesheet has about 2,400 of them). */
    public const MAX_INDEXED_RULES = 8000;

    /** Upper bound of rules indexed only for their custom properties (no INDEXED_PROPERTIES); a separate budget, so they never push colour rules out. */
    public const MAX_CUSTOM_PROPERTY_RULES = 4000;

    /** var() references followed per value; a value with more is unresolvable (approximate). */
    public const MAX_VAR_REFERENCES = 64;

    /** Seconds an index build may take when the caller passes no deadline; ContrastAnalyzer uses the same budget. */
    public const INDEX_TIME_BUDGET_SECONDS = 5.0;

    /**
     * Index entries (matched element × rule) of the rules with INDEXED_PROPERTIES, about 40 MB. A rule that would start
     * beyond them is skipped without matching (truncated); large real pages have some thousand.
     */
    private const MAX_INDEX_ENTRIES = 1000000;

    /**
     * Index entries (matched element × rule) of custom-property-only rules and maybe rules. The first rule that does not
     * fit fills the index: it and every later such rule are skipped without matching (truncated).
     */
    private const MAX_CUSTOM_INDEX_ENTRIES = 200000;

    /**
     * Index entries of maybe rules without custom properties (MAYBE_PROPERTIES only): a budget equal to and separate from
     * MAX_CUSTOM_INDEX_ENTRIES, so they never push a custom-property rule out. The first rule that does not fit fills it:
     * it and every later such rule are skipped without matching (truncated, `limit`).
     */
    private const MAX_MAYBE_INDEX_ENTRIES = 200000;

    /**
     * The properties that make a rule whose selector cannot be evaluated a maybe rule (spec C1): the ones that decide the
     * text colour, the backdrop, the text alpha and the size and weight (resolveColors(), fontSizeLowerBoundPx(),
     * boldness(); color-scheme decides the defaults, see colorScheme()), and CLIPPING_PROPERTIES for isVisuallyHidden().
     * Custom properties make one too (R20/R21).
     */
    private const MAYBE_PROPERTIES = [
        'color' => true, 'background' => true, 'background-color' => true, 'background-image' => true, 'opacity' => true,
        'font' => true, 'font-size' => true, 'font-weight' => true, 'color-scheme' => true,
    ];

    /**
     * The properties whose hiding values (display:none, visibility:hidden|collapse, content-visibility:hidden) make a maybe
     * rule a possible hider (maybeHidden()): it may hide the text, so the measurement is approximate (`limit`).
     */
    private const HIDING_PROPERTIES = ['display' => true, 'visibility' => true, 'content-visibility' => true];

    /** Nesting levels of :is(), :where() and :has() argument lists cannotMatch() looks into; deeper ones may match. */
    private const MAX_MATCH_NESTING = 8;

    /** Argument lists (:is(), :where(), :not()) nested in each other that are evaluated; a selector beyond one of the list bounds is unsupported. */
    private const MAX_LIST_NESTING = 4;

    /** Arguments of one evaluated list. */
    private const MAX_LIST_ARGUMENTS = 16;

    /** Arguments of all lists of a selector. A lone :not(<compound>) is a simple selector, not a list. */
    private const MAX_SELECTOR_ARGUMENTS = 64;

    /** Longest argument list that is read. */
    private const MAX_LIST_BYTES = 4096;

    /** Descendant combinators inside the lists of a selector: each one walks up the ancestors of every candidate. */
    private const MAX_LIST_DESCENDANTS = 4;

    /**
     * What testing a class, id, attribute or pseudo-class costs in comparison with a type (1), for the two bounds below;
     * some attribute values cost more (simplePredicate()).
     */
    private const SIMPLE_SELECTOR_WEIGHT = 3;

    /**
     * Weight of what is tested on every ancestor of a candidate, in a selector with lists: the heaviest walked part of
     * each complex selector, summed (6 classes or 18 types). With MAX_LIST_DESCENDANTS it bounds one uninterruptible XPath
     * query: a class costs about 0.2 s with 5 000 elements 200 levels deep.
     */
    private const MAX_WALKED_WEIGHT = 18;

    /** Weight of all simple selectors of a selector with lists, each tested once per candidate (128 classes: about 0.6 s with 5 000 candidates). */
    private const MAX_LIST_WEIGHT = 384;

    /** Compounds up to which a selector without lists is read from the subject upwards; more of them that need an ancestor are not decided. */
    private const MAX_WALKED_COMPOUNDS = 64;

    /**
     * What a selector uses of the list bounds (compounds()); `lists`: whether it has an argument list, else none applies;
     * `tbody`: whether its result depends on a <tbody> that a browser inserts and the parsed document lacks.
     */
    private const NO_LISTS = ['lists' => false, 'tbody' => false, 'arguments' => 0, 'descendants' => 0, 'walked' => 0, 'weight' => 0];

    /** Distinct class names, ids and attribute names documentTokens() keeps; beyond it every selector may match. */
    private const MAX_DOCUMENT_TOKENS = 100000;

    /**
     * Pseudo-classes cannotMatch() treats as impossible when no element passes the XPath test: :checked needs a checked
     * or selected attribute or an option (a select selects its first by default), :disabled a disabled attribute (on the
     * element, a fieldset or an optgroup), :placeholder-shown a placeholder and :required a required attribute (R12).
     */
    private const STATE_ATTRIBUTES = [
        'checked' => '@checked or @selected or self::option',
        'disabled' => '@disabled',
        'placeholder-shown' => '@placeholder',
        'required' => '@required',
    ];

    /** The background properties the backdrop reads (background()): a maybe rule that could win one makes it uncertain. */
    private const BACKGROUND_PROPERTIES = ['background', 'background-color', 'background-image'];

    /** User-action pseudo-classes: a selector that needs one outside parentheses never matches the base state that is measured. */
    private const USER_ACTION_STATE = '/:(?:hover|focus-visible|focus-within|focus|active|visited)(?![\w-])/Ai';

    /** Functional pseudo-classes that count by their arguments in calculateSpecificity(). */
    private const SPECIFICITY_LISTS = ['is', 'where', 'not', 'has'];

    /**
     * What specificity() reads of a selector without attribute values and escapes: simple selectors, functions up to their
     * `(`, `(`, `)`, `,` and `&`. A run of name characters is one token whatever it is, so that no run is scanned twice.
     */
    private const SPECIFICITY_TOKEN = '/[#.][\w\x80-\xFF-]++|\[\]|(?:::?+[\w-]++)?+\(|::?+[\w-]++|[\w\x80-\xFF-]++(?:\|(?!\|))?+|[),&]/';

    /** Attributes of HTML elements whose value a selector compares ASCII case-insensitively (HTML, "Case-sensitivity of selectors"). */
    private const CASE_INSENSITIVE_ATTRIBUTES = [
        'accept', 'accept-charset', 'align', 'alink', 'axis', 'bgcolor', 'charset', 'checked', 'clear', 'codetype', 'color', 'compact',
        'declare', 'defer', 'dir', 'direction', 'disabled', 'enctype', 'face', 'frame', 'hreflang', 'http-equiv', 'lang', 'language',
        'link', 'media', 'method', 'multiple', 'nohref', 'noresize', 'noshade', 'nowrap', 'readonly', 'rel', 'rev', 'rules', 'scope',
        'scrolling', 'selected', 'shape', 'target', 'text', 'type', 'valign', 'valuetype', 'vlink',
    ];

    /** Pseudo-elements, the four with a legacy single colon included. */
    private const PSEUDO_ELEMENT = '/::|:(?:before|after|first-line|first-letter)(?![\w-])/Ai';

    /** Functional pseudo-classes whose selector-list arguments a maybe rule's reduction looks into. */
    private const MATCHES_ANY = ['is', 'where', 'matches', '-webkit-any', '-moz-any'];

    /** Longest rightmost compound a maybe rule's reduction looks into; a longer one covers every element. */
    private const MAX_REDUCED_COMPOUND_BYTES = 4096;

    /**
     * Colour and font properties (spec §6.1), display/visibility for CSS-hidden detection, and background-image, position,
     * opacity and color-scheme for the backdrop, the text alpha and the default colours (resolveColors()).
     */
    public const INDEXED_PROPERTIES = [
        'color', 'background', 'background-color', 'background-image', 'font', 'font-size', 'font-weight', 'display', 'visibility',
        'position', 'opacity', 'color-scheme',
    ];

    /**
     * A `color-scheme` value (CSS Color Adjust 1): a CSS-wide keyword, `normal`, or names separated by whitespace with at
     * most one `only`, before or after them. A browser drops any other declaration without var(). Linear: the runs are possessive.
     */
    private const COLOR_SCHEME = '/^\s*+(?:(?:normal|inherit|initial|unset|revert|revert-layer)|(?:only\s++)?+'.self::SCHEME_NAME.'(?:\s++'.self::SCHEME_NAME.')*+|'
        .self::SCHEME_NAME.'(?:\s++'.self::SCHEME_NAME.')*+\s++only)\s*+$/iD';

    /** A name in a `color-scheme` list: an identifier other than the keywords. */
    private const SCHEME_NAME = '(?!(?:only|normal|inherit|initial|unset|revert|revert-layer|default)(?:\s|$))(?!-?(?:\d|\s|$))(?:[\w\x80-\xFF-]|\\\\.)++';

    /** Longest `color-scheme` value that is read; a longer one leaves the scheme uncertain. */
    private const MAX_COLOR_SCHEME_BYTES = 256;

    /** The canvas of a page whose colour scheme is dark, in rgb (Chromium's); the default text colour on it is white. */
    private const DARK_CANVAS = [18, 18, 18];

    /**
     * The text colour and background Chromium's stylesheet gives the elements it colours itself (ownColours(); null: none),
     * for a light and a dark scheme. In a light one other browsers paint the same or nearly so; in a dark one they differ
     * and these are estimates, except the system colours of `canvas`.
     */
    private const OWN_COLOURS = [
        'link' => ['light' => ['#0000ee', null], 'dark' => ['#9e9eff', null]],
        'button' => ['light' => ['#000000', '#efefef'], 'dark' => ['#ffffff', '#6b6b6b']],
        'field' => ['light' => ['#000000', '#ffffff'], 'dark' => ['#ffffff', '#3b3b3b']],
        'canvas' => ['light' => ['#000000', '#ffffff'], 'dark' => ['#ffffff', '#121212']],
        'mark' => ['light' => ['#000000', '#ffff00'], 'dark' => ['#000000', '#ffff00']],
    ];

    /** Elements whose content a browser reads as text or does not add to the document: a <meta> in them is none. */
    private const INERT_CONTENT = ['template', 'noscript', 'textarea', 'title', 'iframe', 'noembed', 'noframes', 'xmp', 'plaintext'];

    /**
     * The properties that decide whether an element is clipped to nothing (isVisuallyHidden()): `position` (one of
     * INDEXED_PROPERTIES), the clips, the box size and padding, and `all`. A rule that carries these but none of
     * INDEXED_PROPERTIES and no custom property is indexed against MAX_CLIPPING_RULES, so it never pushes a colour rule
     * out of MAX_INDEXED_RULES.
     */
    private const CLIPPING_PROPERTIES = [
        'position' => true, 'clip' => true, 'clip-path' => true, 'overflow' => true, 'overflow-x' => true, 'overflow-y' => true,
        'width' => true, 'height' => true, 'min-width' => true, 'min-height' => true, 'all' => true,
        'padding' => true, 'padding-top' => true, 'padding-right' => true, 'padding-bottom' => true, 'padding-left' => true,
        'padding-inline' => true, 'padding-inline-start' => true, 'padding-inline-end' => true,
        'padding-block' => true, 'padding-block-start' => true, 'padding-block-end' => true,
    ];

    /** Upper bound of rules that carry only CLIPPING_PROPERTIES; beyond it none is indexed and isVisuallyHidden() is false for every element. */
    public const MAX_CLIPPING_RULES = 2000;

    /** Clipping states of isVisuallyHidden(), ordered: an element takes the larger of its own and its parent's. */
    private const NOT_CLIPPED = 0;

    private const OVERFLOW_CLIPPED = 1;

    private const CLIPPED = 2;

    /** Bytes of the isVisuallyHidden() memo: the node paths plus CLIPPED_ENTRY_BYTES each; it starts over when full. */
    private const MAX_CLIPPED_CACHE_BYTES = 8 * 1024 * 1024;

    /** PHP bookkeeping counted per isVisuallyHidden() memo entry on top of its key: hash bucket and slot at power-of-two capacity, key header (estimated about 100 bytes). */
    private const CLIPPED_ENTRY_BYTES = 128;

    /** Why a resolveColors() measurement is uncertain, in the order they are listed (see resolveColors()). */
    private const UNCERTAINTIES = ['backdrop', 'colour', 'limit', 'stylesheets'];

    /** Levels of @import followed from a fetched stylesheet (StylesheetInliner); deeper ones are not loaded. */
    public const MAX_IMPORT_DEPTH = 3;

    /**
     * A function in a background layer that paints an image: url(), image(), image-set(), cross-fade(), element(),
     * paint() and every *-gradient(), with an optional vendor prefix. Possessive runs and the lookbehind keep it linear.
     */
    private const IMAGE_FUNCTION = '/(?<![\w-])(?:-[a-z]++-)?(?:url|image-set|image|cross-fade|element|paint|(?:[a-z]++-)*+gradient)\(/i';

    /**
     * The selector tokens selectorAttributes() reads: escapes and quoted strings (skipped), `#` (an id selector), an
     * attribute selector's name (after an optional namespace) and operator, and :link (href).
     */
    private const SELECTOR_ATTRIBUTE_TOKEN = '/\\\\.|"(?:[^"\\\\]|\\\\.)*+"|\'(?:[^\'\\\\]|\\\\.)*+\'|#|\[\s*+(?:(?:[\w-]*+|\*)\|(?!=))?(?<name>(?:[\w:.-]|\\\\.|[^\x00-\x7F])++)?\s*+(?<operator>[~|^$*]?=)?|:link(?![\w-])/si';

    /** The first gradient function of a background value (see IMAGE_FUNCTION). */
    private const GRADIENT_FUNCTION = '/(?<![\w-])(?:-[a-z]++-)?(?:[a-z]++-)*+gradient\(/i';

    /** Elements that may cover a later sibling's backdrop when they are positioned out of flow (absolute or fixed). */
    private const COVERING_MEDIA = ['img', 'picture', 'video', 'canvas', 'svg'];

    /** SVG children that draw nothing themselves: an svg with only these (a sprite sheet) paints nothing (R38). */
    private const NON_PAINTING_SVG_CHILDREN = ['defs', 'symbol', 'title', 'desc', 'metadata', 'style', 'script', 'lineargradient', 'radialgradient', 'pattern', 'clippath', 'mask', 'filter'];

    /** Media that make an out-of-flow element containing them cover a later sibling's backdrop (an icon svg does not). */
    private const CONTAINED_MEDIA = ['img', 'picture', 'video', 'canvas'];

    /** Candidate siblings of one element that are looked up (see coveringSiblingIndex()); the next one counts as covering (never silent). */
    private const MAX_EXAMINED_SIBLINGS = 64;

    /** Nodes of an out-of-flow sibling searched for media and text (isImageLayer()); beyond them, a sibling without text so far counts (never silent). */
    private const MAX_MEDIA_DESCENDANTS = 1024;

    /** Elements whose content is not rendered text: isImageLayer() does not look into them. */
    private const UNRENDERED_CONTENT = ['script', 'style', 'template'];

    /** A layer whose alpha is at least this paints opaquely: the elements behind it do not show through. */
    private const OPAQUE_ALPHA = 1.0 - 1e-9;

    /** Bytes of the background-value memo (layers()): the values plus LAYER_ENTRY_BYTES each; it starts over when full. */
    private const MAX_LAYER_CACHE_BYTES = 8 * 1024 * 1024;

    /** Bookkeeping counted per memo entry on top of its value: the bucket and the nested result arrays with their colours. */
    private const LAYER_ENTRY_BYTES = 1024;

    /**
     * At-rules whose body is unwrapped (their rules apply unconditionally for static analysis); @layer is unwrapped into
     * its layer and @supports by its condition (groupRule()).
     */
    private const UNWRAPPED_AT_RULES = ['container', 'scope'];

    /**
     * Distinct layer names of a parse (each segment of a dotted name and each anonymous layer counts). Beyond it a new
     * name joins its parent's overflow sub-layer, ranked as the parent's last sub-layer (at the top level: the last
     * layer), and the results are marked truncated (`limit`).
     */
    public const MAX_LAYER_NAMES = 4096;

    /**
     * Whether the rules of a group rule apply in the base cascade (baseCascadeApplies()), which decides whether a layer
     * they declare takes its place in the base layer order: always, only at some viewports or in some browsers (an
     * undecidable @supports condition), or never (a preference media query that fails with PREFERENCE_DEFAULTS, a
     * false @supports condition). Ordered: a nested group takes the stronger of its own and its parent's.
     */
    private const IN_BASE = 0;

    private const IN_BASE_AT_SOME_VIEWPORTS = 1;

    private const NOT_IN_BASE = 2;

    /** Media features of user preferences: rules behind a query that fails with their defaults are not part of the base cascade (another theme). */
    public const PREFERENCE_FEATURES = ['prefers-color-scheme', 'prefers-contrast', 'forced-colors', 'inverted-colors', 'prefers-reduced-transparency'];

    /** The default value of each of PREFERENCE_FEATURES: the base cascade is the page as a user with these preferences sees it. */
    public const PREFERENCE_DEFAULTS = [
        'prefers-color-scheme' => 'light', 'prefers-contrast' => 'no-preference', 'forced-colors' => 'none',
        'inverted-colors' => 'none', 'prefers-reduced-transparency' => 'no-preference',
    ];

    /** Nesting levels of @media, unwrapped at-rules and nested style rules followed (one count); deeper blocks are dropped and the results marked truncated. */
    private const MAX_AT_RULE_DEPTH = 16;

    /** Selectors a nested style rule may expand to (each `&` once per parent selector); a rule with more is skipped (truncated). */
    public const MAX_NESTED_SELECTOR_COMBINATIONS = 32;

    /** Longest selector a nested style rule may expand to; a rule with a longer one is skipped (truncated). */
    private const MAX_NESTED_SELECTOR_BYTES = 4096;

    /**
     * What nesting may add per parse: the bytes of the selectors nested style rules expand to, and per rule entry of a
     * nested block (or of declarations after one, which repeat each selector of their rule) its selector bytes plus
     * NESTED_ENTRY_BYTES. A block that does not fit fills the budget; it and every later nested block are skipped (truncated).
     */
    private const MAX_NESTED_RULE_BYTES = 16 * 1024 * 1024;

    /** Memory of one rule entry besides its selector: the rule and specificity arrays and its properties (measured about 1.7 KB with one declaration). */
    private const NESTED_ENTRY_BYTES = 2048;

    private const FONT_KEYWORDS = [
        'xx-small' => 9.0, 'x-small' => 10.0, 'small' => 13.0, 'medium' => 16.0,
        'large' => 18.0, 'x-large' => 24.0, 'xx-large' => 32.0, 'xxx-large' => 48.0,
    ];

    /** Default font-size factor relative to the parent, per UA stylesheet. */
    private const TAG_FONT_FACTORS = ['h1' => 2.0, 'h2' => 1.5, 'h3' => 1.17, 'h4' => 1.0, 'h5' => 0.83, 'h6' => 0.67, 'small' => 0.83, 'sub' => 0.83, 'sup' => 0.83];

    /** Form controls: the UA font (-webkit-small-control, -moz-field) is 13.333px whatever the parent's size. */
    private const FORM_CONTROL_FONT_SIZES = ['button' => 13.333, 'input' => 13.333, 'select' => 13.333, 'textarea' => 13.333];

    /** Elements the UA stylesheet makes bold (700). */
    private const BOLD_TAGS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'th'];

    /** Elements the UA stylesheet makes `bolder` than their parent. */
    private const BOLDER_TAGS = ['b', 'strong'];

    /** Nesting levels of math functions and parentheses a font-size lower bound follows; deeper is unknown. */
    private const MAX_CALC_DEPTH = 32;

    /** Absolute length units in px. */
    private const ABSOLUTE_UNITS = ['px' => 1.0, 'pt' => 4 / 3, 'pc' => 16.0, 'in' => 96.0, 'cm' => 96 / 2.54, 'mm' => 96 / 25.4, 'q' => 96 / 101.6];

    /** Viewport and container units: no bound, but at least 0 with a non-negative coefficient (a floor for sums). */
    private const VIEWPORT_UNITS = '/^(?:[sld]?v(?:w|h|i|b|min|max)|cq(?:w|h|i|b|min|max))$/';

    /** Font-relative units other than em and rem: valid, but without a bound. */
    private const FONT_RELATIVE_UNITS = '/^r?(?:ex|ch|lh|cap|ic)$/';

    /** larger / smaller as factors of the parent size: engines use 1.2 and 1 / 1.2, so both are lower bounds. */
    private const RELATIVE_FONT_SIZES = ['larger' => 1.2, 'smaller' => 0.83];

    /** System fonts of the `font` shorthand: their size and weight are platform-dependent. */
    private const SYSTEM_FONTS = ['caption', 'icon', 'menu', 'message-box', 'small-caption', 'status-bar'];

    /** Keywords that may precede the size in the `font` shorthand besides weights: font-style, font-variant-css2, font-width-css3. */
    private const FONT_PREFIX_KEYWORDS = [
        'normal', 'italic', 'oblique', 'small-caps', 'ultra-condensed', 'extra-condensed', 'condensed', 'semi-condensed',
        'semi-expanded', 'expanded', 'extra-expanded', 'ultra-expanded',
    ];

    /** `bolder` and `lighter` (CSS Fonts): [parent weight below, bolder, lighter] per row; null keeps the parent's weight. */
    private const RELATIVE_WEIGHTS = [[100, 400, null], [350, 400, 100], [550, 700, 100], [750, 900, 400], [900, 900, 700], [PHP_FLOAT_MAX, null, 700]];

    /** @var list<array{selector: string, properties: array<string, array{value: string, important: bool}>, specificity: array{0: int, 1: int, 2: int}, order: int, layer: int, sheet: int, conditional: bool, condition: 'preference'|'viewport'|null, maybe: bool}> */
    protected array $rules = [];

    /** @var array<string, list<int>> node path => positions in rules() of the matching rules that carry one of INDEXED_PROPERTIES */
    protected array $index = [];

    /** @var array<string, list<int>> node path => positions in rules() of the matching rules that carry custom properties but none of INDEXED_PROPERTIES */
    protected array $customIndex = [];

    /** @var list<int> custom-property-only rules with the selector `*`: they match every element, so they are not indexed per element */
    private array $universalCustomRules = [];

    /** @var list<int> every rule with the selector `*` that declares custom properties (both indexes) */
    private array $universalRules = [];

    /** @var array<string, true> node path => true for elements whose non-universal matching rules, maybe rules or style attribute declare custom properties */
    private array $customOwners = [];

    /**
     * @var array<string, list<int>> node path => positions of the "maybe" rules covering the element: rules with custom properties whose
     *                               selector cannot be evaluated, matched by the supported simple selectors of their rightmost compound
     */
    private array $maybeIndex = [];

    /** @var list<int> maybe rules whose reduced rightmost compound is empty: they may match every element */
    private array $universalMaybeRules = [];

    /** Entries in customIndex and maybeIndex, counted against MAX_CUSTOM_INDEX_ENTRIES. */
    private int $customIndexEntries = 0;

    /** Entries in maybeIndex of maybe rules without custom properties, counted against MAX_MAYBE_INDEX_ENTRIES. */
    private int $maybeIndexEntries = 0;

    /**
     * @var array<string, list<int>>|null property of MAYBE_PROPERTIES => heaviest cascade weight among the universal maybe rules that declare it,
     *                                    and of HIDING_PROPERTIES among those that declare a hiding value outside a viewport rule; null until prepareMaybeWeights()
     */
    private ?array $universalMaybeWeights = null;

    /** @var array{class: array<string, true>, id: array<string, true>, attribute: array<string, true>, all: bool, checked?: bool, disabled?: bool, placeholder-shown?: bool, required?: bool}|null see documentTokens(); null until then */
    private ?array $documentTokens = null;

    /** @var array<string, bool> node path => whether a maybe rule may hide the element or an ancestor (maybeHidden()) */
    private array $maybeHidingCache = [];

    /** @var array<string, string> longhand => a hiding clipping value some universal maybe rule outside a viewport rule declares (hidingClippingValues()) */
    private array $universalMaybeHiding = [];

    /** @var array<int, array<string, string>> rule position => hidingClippingValues(), one entry per maybe rule looked at */
    private array $hidingClippingCache = [];

    /** Bytes counted for the rule entries nesting added, against MAX_NESTED_RULE_BYTES. */
    private int $nestedRuleBytes = 0;

    /** @var array<string, int> "<parent layer id>\0<name>" => layer id (ids from 1 in order of first appearance; 0 is the unlayered top level) */
    private array $layerIds = [];

    /** @var array<int, int> layer id => id of its parent layer (0: top level), overflow layers included */
    private array $layerParents = [];

    /** @var array<int, int> layer id (0: top level) => id of its overflow sub-layer, beyond MAX_LAYER_NAMES */
    private array $overflowLayers = [];

    /** @var array<int, true> the ids of the overflow layers: every name below one is that layer */
    private array $isOverflowLayer = [];

    /** Names counted against MAX_LAYER_NAMES. */
    private int $layerNames = 0;

    /** Id of the layer the rules being parsed belong to (0: unlayered). */
    private int $currentLayer = 0;

    /** Whether the rules being parsed apply in the base cascade (IN_BASE, IN_BASE_AT_SOME_VIEWPORTS, NOT_IN_BASE). */
    private int $layerContext = self::IN_BASE;

    /** Appearances of layers counted so far (layerAppears()). */
    private int $layerAppearances = 0;

    /** @var array<int, int> layer id => number of its first appearance where its rules apply in the base cascade (IN_BASE) */
    private array $baseAppearance = [];

    /** @var array<int, int> layer id => number of its first appearance where its rules may apply (IN_BASE or IN_BASE_AT_SOME_VIEWPORTS) */
    private array $anyAppearance = [];

    /** @var array<int, string> layer id => conditionKey of its first appearance where its rules may apply */
    private array $firstCondition = [];

    /** @var array<int, int> layer id => number of its last appearance under another condition than its first (rankLayers()) */
    private array $otherConditionAppearance = [];

    /**
     * Identifies the conditions the rules being parsed sit behind that hold only at some viewports or in some browsers
     * (the preludes of the enclosing viewport media queries and undecidable @supports rules, hashed): two appearances of a
     * layer under the same key apply together. '' outside such conditions; each sheet with a viewport media attribute
     * gets a key of its own.
     */
    private string $conditionKey = '';

    /** Sheets with a viewport media attribute read so far: the number makes their conditionKey. */
    private int $viewportSheets = 0;

    /** Whether the layer order is ambiguous (rankLayers(), isEscapedLayerName()): the winning colour is unknown (`colour`, R15). */
    private bool $layerOrderUnknown = false;

    /** Whether the rules being parsed sit behind an @supports condition SupportsCondition cannot decide (their `maybe`). */
    private bool $undecided = false;

    /** Stylesheets of the document the parser did not read: stylesheet links and leading @import rules that apply (missingStylesheets()). */
    private int $missingStylesheets = 0;

    /** Default of `bfsg.fetch.font_stylesheet_hosts`: web-font services whose stylesheets hold @font-face rules only. */
    public const FONT_STYLESHEET_HOSTS = ['fonts.googleapis.com', 'fonts.bunny.net', 'use.typekit.net', 'fonts.cdnfonts.com'];

    /** @var array<string, true> lowercase hosts of fontStylesheetHosts(), read once per parse() */
    private array $fontHosts = [];

    protected bool $indexed = false;

    protected bool $truncated = false;

    /** Number of times the element index was built (test probe; stays 1 per parse). */
    protected int $indexBuilds = 0;

    protected ?HtmlDocument $document = null;

    /** @var array<string, array{0: Color, 1: list<string>, 2: ?Color, 3: list<string>, 4: array{0: bool, 1: ?Color}}> node path => background() */
    private array $backgroundCache = [];

    /** @var array<string, array{0: Color, 1: list<string>}> node path => foreground() */
    private array $foregroundCache = [];

    /** @var array<string, array{0: bool, 1: bool}> node path => colorScheme(), only for the root and the ancestors of elements with `color: initial` */
    private array $colorSchemeCache = [];

    /** Whether the page's own scheme is dark (pageIsDark()); null until read. */
    private ?bool $pageDark = null;

    /** @var array<string, array{0: float, 1: list<string>, 2: float}> node path => opacity product, its uncertainty, the element's own opacity */
    private array $opacityCache = [];

    /** @var array<string, int> node path => clipping state (clippingState()), within MAX_CLIPPED_CACHE_BYTES */
    private array $clippedCache = [];

    /** @var list<int> clipping-only rules with the selector `*`: they weigh the same on every element, so they are not indexed per element */
    private array $universalClippingRules = [];

    /** @var array{0: array<string, array{declaration: array{value: string, important: bool}, weight: list<int>}>, 1: array<string, bool>}|null the universal rules' clipping cascade and flags (foldClipping()), where every element's starts; null until prepareClipping() */
    private ?array $clippingUniversals = null;

    /** Whether a universal maybe rule declares a clipping property: it may reveal any element, so nothing is visually hidden. */
    private bool $universalMaybeClipping = false;

    /** Bytes counted for clippedCache. */
    private int $clippedCacheBytes = 0;

    /** Whether more than MAX_CLIPPING_RULES clipping-only rules exist: a skipped one might reveal, so nothing is visually hidden. */
    private bool $clippingTruncated = false;

    /** @var array<int, true>|null positions of the rules that declare `all` (declaresAll()) */
    private ?array $allRules = null;

    /** Whether one of them may apply to every element. */
    private bool $universalAll = false;

    /** @var array<string, ?int> node path of a parent => element-child index of its first covering child (see coveringSiblingIndex()) */
    private array $coveringMedia = [];

    /** @var array<string, true> node path => true for the elements an indexed rule declaring `position` matches */
    private array $positioned = [];

    /** @var array{id: bool, all: bool, attributes: array<string, bool>}|null what the selectors see of an element (selectorAttributes()) */
    private ?array $selectorAttributes = null;

    /** @var array<string, array<'image'|'colour'|'final', array{0: mixed, 1: mixed}>> background value => its analysis (see layers()) */
    private array $layerCache = [];

    /** Bytes counted for layerCache. */
    private int $layerCacheBytes = 0;

    /** @var array<string, float> */
    private array $fontSizeCache = [];

    /** @var array<string, ?float> node path => lower bound of the font size in px (null: unknown) */
    private array $fontSizeBoundCache = [];

    /** @var array<string, ?float> node path => computed font weight (null: unknown) */
    private array $fontWeightCache = [];

    /** Whether a viewport rule declares display:none, visibility:hidden|collapse or opacity 0 (hidingDeclarations()). */
    private bool $viewportHiding = false;

    /** @var array<string, array<string, array{value: string, important: bool}>> node path => display and visibility without hiding viewport declarations */
    private array $visibilityCache = [];

    /** @var array<string, array<string, array{value: string, important: bool}>> */
    private array $declarationCache = [];

    /** @var array<string, array<string, list<int>>> node path => property => cascade weight of the winner */
    private array $weightCache = [];

    /** @var array<string, string>|null custom property name => value, from :root / html / :host */
    private ?array $customProperties = null;

    /** @var array<string, true> custom property names also declared by non-root rules of the base cascade (substitution is approximate) */
    private array $overriddenProperties = [];

    /** @var array<string, array{0: ?string, 1: bool}> "depth:name" => substituted value (null: unresolvable) and whether it is approximate */
    private array $resolvedProperties = [];

    /** Substituted values longer than this are given up (approximate): guards against exponential var() nesting. */
    private const MAX_RESOLVED_LENGTH = 4096;

    /** Nesting levels of var() references followed before a value counts as unresolvable. */
    private const MAX_VAR_DEPTH = 8;

    /** CSS-wide keywords that make a custom property take its parent's value (custom properties inherit). */
    private const INHERITING_KEYWORDS = ['inherit', 'unset', 'revert', 'revert-layer'];

    /** Entries of the custom-property cache; a lookup that would add one beyond it is unresolvable (approximate). */
    private const MAX_CACHED_CUSTOM_PROPERTIES = 200000;

    /** Bytes of the custom-property cache (keys, values and CACHE_ENTRY_BYTES per entry); beyond it a lookup that would add an entry is unresolvable. */
    private const MAX_CACHED_CUSTOM_PROPERTY_BYTES = 16 * 1024 * 1024;

    /** PHP bookkeeping counted per cache entry on top of its key and value bytes: hash bucket and slot at power-of-two capacity, key string, approximate flag (measured about 150 bytes). */
    private const CACHE_ENTRY_BYTES = 160;

    /** An identifier as in CSS selectors: escapes and non-ASCII characters allowed. */
    private const IDENTIFIER = '-?(?:[a-zA-Z_]|\\\\.|[^\x00-\x7F])(?:[\w-]|\\\\.|[^\x00-\x7F])*';

    /** @var array<string, true>|null every custom property name a rule or a style attribute declares; null until prepared */
    private ?array $declaredNames = null;

    /** @var array<string, list<int>> name => positions of the rules that declare it, ascending */
    private array $declarers = [];

    /** @var array<string, list<int>> name => positions of the custom-property-only universal rules that declare it */
    private array $universalDeclarers = [];

    /** @var array<string, list<int>> name => positions of the universal maybe rules that declare it */
    private array $universalMaybe = [];

    /** @var array<string, true> names every element may declare (a universal value or a universal maybe rule): looked up from the element itself */
    private array $universalNames = [];

    /** @var array<string, int> name => compact id used in cache keys */
    private array $nameIds = [];

    /** @var array<string, int> node path => compact id of the element, for the elements the custom-property lookups visit */
    private array $elementIds = [];

    /** @var array<int, array{0: DOMElement, 1: string, 2: ?int, 3: ?int}> id => element, node path, id of the next owner above and of the parent (0: none, null: not known yet) */
    private array $elements = [];

    /** @var array<string, int> node path => id of the nearest custom-property owner (the element or an ancestor), 0 for none */
    private array $ownerOf = [];

    /**
     * @var array<string, string|null|false> "d|i<element id>:<depth>:<name id>" => a declared value with var() substituted (d) or the value an owner
     *                                       inherits (i); null: invalid at computed-value time, false: unresolvable
     */
    private array $customPropertyCache = [];

    /** @var array<string, true> customPropertyCache keys whose value is approximate */
    private array $approximateProperties = [];

    /** Bytes counted for the custom-property cache. */
    private int $cachedBytes = 0;

    /** @var array<string, array<string, array{value: string, important: bool}>> node path => custom properties of its style attribute */
    private array $inlineCustomProperties = [];

    /** @var array<string, bool> "<element id>:<name id>" of the declarations being substituted (cycle detection) => false once a cycle came back to it */
    private array $computingProperties = [];

    /** @var array{0: ?DOMElement, 1: string}|null the document element and its node path */
    private ?array $rootContext = null;

    /**
     * The `syntax` of an @property rule: a string with `*` (group 2) or a list of data types and keywords, as CSS
     * Properties and Values 1 defines them. A keyword is no CSS-wide one, and a <transform-list> is not repeated.
     */
    private const PROPERTY_SYNTAX = '/^(["\'])\s*+(?:(\*)|'.self::SYNTAX_COMPONENT.'(?:\s*+\|\s*+'.self::SYNTAX_COMPONENT.')*+)\s*+\1$/D';

    private const SYNTAX_COMPONENT = '(?:<(?:length|number|percentage|length-percentage|string|color|image|url|integer|angle|time|resolution|transform-function|custom-ident)>[+#]?+|<transform-list>|(?!(?i:initial|inherit|unset|revert|revert-layer|default)(?![\w-]))-?[a-zA-Z_][\w-]*+)';

    /** @var array<string, array{0: bool, 1: ?string, 2: bool}> custom property name => whether it inherits, its initial value (null: none) and whether its syntax is another than `*`, by its @property rule (registerProperty()) */
    private array $registeredProperties = [];

    /** @var array<string, int|false> name => the cascade layer whose @property rule registeredProperties holds (false: several with the same) */
    private array $registrationLayers = [];

    /**
     * @var array<string, int|false> custom properties whose registration the parser cannot decide, so what they come to is
     *                               approximate => the layer of the undecided rule (false: no later rule settles it)
     */
    private array $undecidedRegistrations = [];

    /** Selectors whose custom properties are resolved globally (Tailwind v4 and most design systems declare them here). */
    private const ROOT_SELECTORS = [':root', 'html', ':host'];

    /**
     * Parse every screen stylesheet of the document. Only tokenizes and collects rules: the element index
     * is built lazily by the first call that needs it (declarationsFor, colour/font resolution, hidesElement).
     */
    public function parse(HtmlDocument $document): static
    {
        $this->document = $document;
        $this->rules = [];
        $this->index = $this->customIndex = $this->universalCustomRules = $this->universalRules = $this->customOwners = $this->maybeIndex = $this->universalMaybeRules = $this->positioned = [];
        $this->customIndexEntries = $this->maybeIndexEntries = $this->nestedRuleBytes = $this->layerNames = $this->layerAppearances = 0;
        $this->universalMaybeWeights = $this->documentTokens = null;
        $this->maybeHidingCache = $this->hidingClippingCache = [];
        $this->universalMaybeHiding = [];
        $this->layerIds = $this->layerParents = $this->overflowLayers = $this->isOverflowLayer = $this->baseAppearance = $this->anyAppearance = $this->firstCondition = $this->otherConditionAppearance = [];
        $this->layerOrderUnknown = false;
        $this->viewportSheets = 0;
        $this->indexed = false;
        $this->indexBuilds = 0;
        $this->truncated = false;
        $this->backgroundCache = $this->foregroundCache = $this->fontSizeCache = $this->declarationCache = $this->weightCache = [];
        $this->fontSizeBoundCache = $this->fontWeightCache = $this->visibilityCache = $this->opacityCache = $this->coveringMedia = $this->layerCache = [];
        $this->colorSchemeCache = [];
        $this->pageDark = null;
        $this->layerCacheBytes = $this->clippedCacheBytes = 0;
        $this->clippedCache = [];
        $this->clippingUniversals = null;
        $this->universalClippingRules = [];
        $this->allRules = null;
        $this->viewportHiding = $this->clippingTruncated = $this->universalMaybeClipping = false;
        $this->selectorAttributes = null;
        $this->customProperties = null;
        $this->overriddenProperties = $this->resolvedProperties = [];
        $this->declaredNames = $this->rootContext = null;
        $this->declarers = $this->universalDeclarers = $this->universalMaybe = $this->universalNames = $this->nameIds = [];
        $this->elementIds = $this->elements = $this->ownerOf = $this->customPropertyCache = $this->approximateProperties = [];
        $this->inlineCustomProperties = $this->computingProperties = $this->registeredProperties = $this->registrationLayers = $this->undecidedRegistrations = [];
        $this->cachedBytes = 0;

        $media = $document->styleSheetMedia();
        $this->fontHosts = self::fontStylesheetHosts();
        $this->missingStylesheets = 0;

        foreach ($document->stylesheetLinks() as $link) {
            $this->missingStylesheets += self::isFontStylesheet($link->getAttribute('href'), $this->fontHosts) ? 0 : 1;
        }

        foreach ($this->stylesheetsFor($document) as $sheet => $css) {
            $condition = HtmlDocument::mediaCondition($media[$sheet] ?? '');
            $this->missingStylesheets += $this->unresolvedImports($css);

            foreach ($this->sheetRules($css, count($this->rules), $condition === false ? null : $condition) as $rule) {
                $rule['sheet'] = $sheet;
                $this->rules[] = $rule;
            }
        }

        // Layers are ranked once all sheets are read: a later sheet may add a sub-layer to an earlier layer.
        $this->rules = $this->rankLayers($this->rules);

        $counts = ['rule' => 0, 'custom' => 0, 'clipping' => 0];

        foreach ($this->rules as $rule) {
            $kind = $this->indexKind($rule);

            if ($kind !== null && $this->inBaseCascade($rule)) {
                $counts[$kind]++;
            }

            if ($rule['condition'] === 'viewport' && ! $rule['maybe'] && $this->hidingDeclarations($rule['properties']) !== []) {
                $this->viewportHiding = true;
            }
        }

        // parseStylesheet() may already have marked the rules truncated (at-rules nested too deep).
        $this->truncated = $this->truncated || $counts['rule'] > self::MAX_INDEXED_RULES || $counts['custom'] > self::MAX_CUSTOM_PROPERTY_RULES;
        // Clipping-only rules decide no colour: beyond their budget none is indexed and only isVisuallyHidden() gives up.
        $this->clippingTruncated = $counts['clipping'] > self::MAX_CLIPPING_RULES;

        return $this;
    }

    /**
     * Build the element index unless it exists. Rules carrying one of INDEXED_PROPERTIES and rules carrying only
     * custom properties have separate budgets (MAX_INDEXED_RULES with MAX_INDEX_ENTRIES matches, MAX_CUSTOM_PROPERTY_RULES),
     * and custom-property and maybe rules together index at most MAX_CUSTOM_INDEX_ENTRIES matches (maybe rules without
     * custom properties MAX_MAYBE_INDEX_ENTRIES of their own): rules beyond a budget are skipped. The build
     * stops when the deadline (microtime(true) value; INDEX_TIME_BUDGET_SECONDS from the call when none is given)
     * passes. Each of these marks the results truncated (approximate).
     */
    public function buildIndex(?float $deadline = null): static
    {
        if ($this->indexed) {
            return $this;
        }

        $this->indexBuilds++;
        $deadline ??= microtime(true) + self::INDEX_TIME_BUDGET_SECONDS;
        $counts = ['rule' => 0, 'custom' => 0, 'clipping' => 0];
        $limits = ['rule' => self::MAX_INDEXED_RULES, 'custom' => self::MAX_CUSTOM_PROPERTY_RULES, 'clipping' => PHP_INT_MAX]; // see clippingTruncated
        $entries = 0;
        $tokens = null;
        $keys = []; // spl_object_id => [element, node path] of the elements custom-property and maybe rules matched

        // The two indexes are the one cascade that declarationsFor() and the custom properties share.
        foreach ($this->rules as $position => $rule) {
            $kind = $this->indexKind($rule);

            if ($this->undecidedRule($rule)) {
                // C5: behind an undecidable @supports condition the rule may apply; within the maybe budgets.
                $custom = $this->declaresCustomProperties($rule);

                if ($this->document !== null && ($custom || $this->declaresMaybeProperties($rule)) && ! $this->cannotMatch($rule['selector'])) {
                    if (microtime(true) > $deadline) {
                        $this->truncated = true;

                        break;
                    }

                    // A root selector covers the document element (:host included, which resolves through the root custom properties).
                    $selector = in_array(strtolower($rule['selector']), self::ROOT_SELECTORS, true) ? ':root' : $rule['selector'];
                    $this->indexMaybeRule($position, $rule, $custom, $tokens, $keys, $this->simpleSelectorToXpath($selector), $selector);
                }

                continue;
            }

            if ($kind === null && strtolower(trim($rule['properties']['content-visibility']['value'] ?? '')) === 'hidden' && $this->inBaseCascade($rule) && $this->document !== null) {
                // Read only from maybe rules, and only `hidden` (maybeHidden()): within the subset it changes nothing and counts against no budget.
                if (microtime(true) > $deadline) {
                    $this->truncated = true;

                    break;
                }

                $expression = $this->simpleSelectorToXpath($rule['selector']);

                // Behind an argument list it stays a maybe rule: one that covers exactly the elements it matches.
                if (($expression === null || str_contains($rule['selector'], '(')) && ! $this->cannotMatch($rule['selector'])) {
                    $this->indexMaybeRule($position, $rule, false, $tokens, $keys, $expression);
                }

                continue;
            }

            if ($kind === null || ! $this->inBaseCascade($rule) || ($kind === 'clipping' && $this->clippingTruncated)) {
                continue;
            }

            if (++$counts[$kind] > $limits[$kind]) {
                $this->truncated = true;

                continue;
            }

            if (microtime(true) > $deadline) {
                $this->truncated = true;

                break;
            }

            $custom = $kind === 'custom' || $this->declaresCustomProperties($rule);

            if ($kind === 'custom' && $this->customIndexEntries >= self::MAX_CUSTOM_INDEX_ENTRIES) {
                $this->truncated = true; // the custom-property index is full: skip without matching

                continue;
            }

            if ($kind !== 'custom' && $entries >= self::MAX_INDEX_ENTRIES) {
                $this->truncated = true; // the index is full

                continue;
            }

            $expression = $this->document === null ? null : $this->simpleSelectorToXpath($rule['selector']);

            if ($expression === null) {
                // A rule that provably matches nothing here is dropped, as a rule of the supported subset that matches nothing.
                if (($custom || $this->declaresMaybeProperties($rule)) && ! $this->cannotMatch($rule['selector'])) {
                    $this->indexMaybeRule($position, $rule, $custom, $tokens, $keys);
                }

                continue;
            }

            if (str_contains($rule['selector'], '(') && $this->cannotMatch($rule['selector'])) {
                continue; // `:where(.dark, .dark *)` on a page without .dark: nothing to look for
            }

            if ($custom && $expression === '//*') {
                $this->universalRules[] = $position;

                if ($kind === 'custom') {
                    $this->universalCustomRules[] = $position;

                    continue;
                }

                $custom = false; // every element declares these: no element is their owner
            }

            if ($kind === 'clipping' && $expression === '//*') {
                $this->universalClippingRules[] = $position; // folded once for every element (prepareClipping())

                continue;
            }

            if ($kind === 'custom') {
                $this->indexCustomMatches('customIndex', $position, $this->elementsMatching($rule['selector'], $expression, $tokens), $keys);

                continue;
            }

            $positioning = isset($rule['properties']['position']);

            foreach ($this->elementsMatching($rule['selector'], $expression, $tokens) as $element) {
                $key = $this->nodeKey($element);
                $this->index[$key][] = $position;
                $entries++;

                if ($custom) {
                    $this->customOwners[$key] = true;
                }

                if ($positioning) {
                    $this->positioned[$key] = true;
                }
            }
        }

        $this->indexed = true;

        return $this;
    }

    public function indexBuilds(): int
    {
        return $this->indexBuilds;
    }

    /**
     * The number of stylesheets of the parsed document the parser did not read (C3): `<link>` stylesheets still in the
     * document (HtmlDocument::stylesheetLinks(); StylesheetInliner replaces the ones it loads) and the leading @import
     * rules of its <style> elements that apply to a screen (unresolvedImports()), except stylesheets of a web-font
     * service (isFontStylesheet()). When it is not 0 the cascade is incomplete: every resolveColors() is uncertain
     * (`stylesheets`) and every element possibly hidden (possiblyHidden()).
     */
    public function missingStylesheets(): int
    {
        return $this->missingStylesheets;
    }

    /**
     * `bfsg.fetch.font_stylesheet_hosts` as a set of lowercase hosts; the built-in FONT_STYLESHEET_HOSTS when there is
     * no Laravel configuration (the parser used on its own) or the setting is not a list.
     *
     * @internal shared with StylesheetInliner, not part of the public API
     *
     * @return array<string, true>
     */
    public static function fontStylesheetHosts(): array
    {
        $hosts = self::FONT_STYLESHEET_HOSTS;

        if (function_exists('config')) {
            try {
                $configured = config('bfsg.fetch.font_stylesheet_hosts', $hosts);
                $hosts = is_array($configured) ? $configured : $hosts;
            } catch (Throwable) {
                // no application container: the built-in list
            }
        }

        $set = [];

        foreach ($hosts as $host) {
            if (is_string($host) && ($host = rtrim(strtolower(trim($host)), '.')) !== '') {
                $set[$host] = true;
            }
        }

        return $set;
    }

    /**
     * Whether $url (as written, or resolved) loads a stylesheet of a web-font service: an http(s) or scheme-relative
     * URL whose host is exactly one of $hosts (fontStylesheetHosts(); ASCII case-insensitive, a trailing dot ignored).
     * Such a sheet holds only @font-face rules, so it is neither a missing stylesheet nor loaded. A relative URL never is.
     *
     * @internal shared with StylesheetInliner, not part of the public API
     *
     * @param  array<string, true>  $hosts
     */
    public static function isFontStylesheet(string $url, array $hosts): bool
    {
        if ($hosts === []) {
            return false;
        }

        $url = trim($url, " \t\n\f\r");
        // A backslash, an inner tab or newline or user info: a browser may read another host than parse_url() does.
        $parts = strpbrk($url, "\\\t\n\r\f") === false ? parse_url($url) : false;

        if (! is_array($parts) || ! isset($parts['host']) || isset($parts['user']) || ! in_array(strtolower($parts['scheme'] ?? 'https'), ['http', 'https'], true)) {
            return false;
        }

        return isset($hosts[rtrim(strtolower($parts['host']), '.')]);
    }

    /**
     * The @import rules of a stylesheet that a browser would load for the screen: the leading ones (leadingStatements()),
     * with a URL (importRule()), whose conditions do not rule out the screen (importApplies()), except those whose media
     * hold only for other user preferences (HtmlDocument::mediaCondition() 'preference') and those of a web-font
     * service (isFontStylesheet()).
     */
    private function unresolvedImports(string $css): int
    {
        if (stripos($css, '@import') === false) {
            return 0;
        }

        $count = 0;

        foreach (self::leadingStatements($css) as [$name, $prelude]) {
            $import = $name === 'import' ? self::importRule($prelude) : null;

            // A sheet only for another user preference (a dark theme) is not in the base cascade either way.
            if ($import !== null && self::importApplies($import) && HtmlDocument::mediaCondition($import['media']) !== 'preference'
                && ! self::isFontStylesheet($import['url'], $this->fontHosts)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * The statements at the start of a stylesheet, before which an @import may stand (CSS Cascade 5): `@charset`,
     * `@import`, `@layer` statements and unknown statement at-rules (browsers drop those), with whitespace, comments and
     * `<!--` / `-->` between them (and a byte order mark first). Each is [lowercase name, prelude, offset of its `@`, offset after its `;`]; the end of the
     * input also ends a statement. The list ends before the first other token: a style rule, an at-rule with a block or
     * `@namespace` (after which an @import is invalid). One linear pass: strings and parentheses are skipped by strcspn().
     *
     * @internal shared with StylesheetInliner, not part of the public API
     *
     * @return list<array{0: string, 1: string, 2: int, 3: int}>
     */
    public static function leadingStatements(string $css): array
    {
        $statements = [];
        $length = strlen($css);
        $position = str_starts_with($css, "\xEF\xBB\xBF") ? 3 : 0; // a byte order mark is not a token

        while (true) {
            while ($position < $length) {
                $position += strspn($css, " \t\n\r\f", $position);

                if (substr_compare($css, '/*', $position, 2) === 0) {
                    $end = strpos($css, '*/', $position + 2);
                    $position = $end === false ? $length : $end + 2;
                } elseif (substr_compare($css, '<!--', $position, 4) === 0) {
                    $position += 4;
                } elseif (substr_compare($css, '-->', $position, 3) === 0) {
                    $position += 3;
                } else {
                    break;
                }
            }

            if ($position >= $length || $css[$position] !== '@' || preg_match('/@([\w-]++)/A', $css, $m, 0, $position) !== 1) {
                return $statements;
            }

            $name = strtolower($m[1]);
            $end = self::statementEnd($css, $position + strlen($m[0]));

            if ($name === 'namespace' || $end === null) {
                return $statements;
            }

            $statements[] = [$name, substr($css, $position + strlen($m[0]), $end - $position - strlen($m[0])), $position, min($end + 1, $length)];
            $position = $end + 1;
        }
    }

    /**
     * Offset of the `;` that ends the statement from $position (the length at the end of the input), null at a brace
     * first; strings, parentheses and unquoted `url(…)` tokens (which may hold braces) respected.
     */
    private static function statementEnd(string $css, int $position): ?int
    {
        $length = strlen($css);
        $depth = 0;

        while (($position += strcspn($css, ';{}()"\'\\', $position)) < $length) {
            $char = $css[$position];

            if ($char === '{' || $char === '}') {
                return null;
            }

            if ($char === ';' && $depth === 0) {
                return $position;
            }

            if ($char === '(' && ($end = self::unquotedUrlEnd($css, $position)) !== null) {
                $position = $end;
            } elseif ($char === '"' || $char === "'") {
                $position = self::stringEnd($css, $position);
            } elseif ($char === '\\') {
                $position++;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')' && $depth > 0) {
                $depth--;
            }

            $position++;
        }

        return $length;
    }

    /**
     * When the parenthesis at $open opens an unquoted url() token (`url(` after no identifier character, its first
     * non-space character no quote): the offset of its closing parenthesis (escapes respected), or of the last
     * character when it is not closed. Null otherwise.
     *
     * @internal shared with StylesheetInliner, not part of the public API
     */
    public static function unquotedUrlEnd(string $css, int $open): ?int
    {
        if ($open < 3 || strncasecmp(substr($css, $open - 3, 3), 'url', 3) !== 0 || ($open > 3 && preg_match('/[\w\\-]/A', $css, $m, 0, $open - 4) === 1)) {
            return null;
        }

        $length = strlen($css);
        $position = $open + 1 + strspn($css, " \t\n\r\f", $open + 1);

        if ($position < $length && ($css[$position] === '"' || $css[$position] === "'")) {
            return null;
        }

        while (($position += strcspn($css, ')\\', $position)) < $length && $css[$position] === '\\') {
            $position += 2;
        }

        return min($position, $length - 1);
    }

    /** Offset of the quote that closes the string opened at $open (escapes respected), or of the last character when it is not closed. */
    private static function stringEnd(string $value, int $open): int
    {
        $quote = $value[$open];
        $length = strlen($value);

        for ($position = $open + 1; ($position += strcspn($value, $quote.'\\', $position)) < $length; $position += 2) {
            if ($value[$position] === $quote) {
                return $position;
            }
        }

        return $length - 1;
    }

    /**
     * The parts of an @import prelude (CSS Cascade 5): the URL of a string or url(), the layer (null: none, '': the
     * anonymous `layer`), the condition of supports() (null: none) and the media query list; null without a URL or with
     * an unclosed url() or supports(). Linear in the prelude.
     *
     * @internal shared with StylesheetInliner, not part of the public API
     *
     * @return array{url: string, layer: ?string, supports: ?string, media: string}|null
     */
    public static function importRule(string $prelude): ?array
    {
        $length = strlen($prelude);
        $position = strspn($prelude, " \t\n\r\f");

        if ($position < $length && ($prelude[$position] === '"' || $prelude[$position] === "'")) {
            $end = self::stringEnd($prelude, $position);
            $url = substr($prelude, $position + 1, $end - $position - 1);
            $position = $end + 1;
        } elseif (strncasecmp(substr($prelude, $position, 4), 'url(', 4) === 0) {
            $position += 4 + strspn($prelude, " \t\n\r\f", $position + 4);
            $quoted = $position < $length && ($prelude[$position] === '"' || $prelude[$position] === "'");
            $end = $quoted ? self::stringEnd($prelude, $position) : $position + strcspn($prelude, ')', $position);
            $url = $quoted ? substr($prelude, $position + 1, $end - $position - 1) : rtrim(substr($prelude, $position, $end - $position), " \t\n\r\f");
            $position = $quoted ? $end + 1 + strspn($prelude, " \t\n\r\f", $end + 1) : $end;

            if ($position >= $length || $prelude[$position] !== ')') {
                return null;
            }

            $position++;
        } else {
            return null;
        }

        $url = preg_replace('/\\\\(.)/s', '$1', $url) ?? $url;
        $layer = $supports = null;
        $position += strspn($prelude, " \t\n\r\f", $position);

        if (strncasecmp(substr($prelude, $position, 5), 'layer', 5) === 0) {
            $next = $prelude[$position + 5] ?? ' ';

            if ($next === '(') {
                $close = self::closingParenthesis($prelude, $position + 5);

                if ($close === null) {
                    return null;
                }

                $layer = trim(substr($prelude, $position + 6, $close - $position - 6), " \t\n\r\f");
                $position = $close + 1;
            } elseif (ctype_space($next)) {
                $layer = '';
                $position += 5;
            }
        }

        $position += strspn($prelude, " \t\n\r\f", $position);

        if (strncasecmp(substr($prelude, $position, 9), 'supports(', 9) === 0) {
            $close = self::closingParenthesis($prelude, $position + 8);

            if ($close === null) {
                return null;
            }

            $supports = trim(substr($prelude, $position + 9, $close - $position - 9), " \t\n\r\f");
            $position = $close + 1;
        }

        return ['url' => $url, 'layer' => $layer, 'supports' => $supports, 'media' => trim(substr($prelude, $position), " \t\n\r\f")];
    }

    /**
     * Whether a browser applies the sheet of an @import (importRule()) to the screen: its media query list applies
     * (HtmlDocument::mediaAppliesToScreen()) and its supports() condition is not false (SupportsCondition::evaluate(),
     * a declaration as `(declaration)`).
     *
     * @internal shared with StylesheetInliner, not part of the public API
     *
     * @param  array{url: string, layer: ?string, supports: ?string, media: string}  $import
     */
    public static function importApplies(array $import): bool
    {
        return HtmlDocument::mediaAppliesToScreen($import['media'])
            && ($import['supports'] === null || SupportsCondition::evaluate('('.$import['supports'].')') !== false);
    }

    /** @return list<string> */
    public function stylesheetsFor(HtmlDocument $document): array
    {
        return $document->styleSheets();
    }

    /** @return list<array{selector: string, properties: array<string, array{value: string, important: bool}>, specificity: array{0: int, 1: int, 2: int}, order: int, layer: int, sheet: int, conditional: bool, condition: 'preference'|'viewport'|null, maybe: bool}> */
    public function rules(): array
    {
        return $this->rules;
    }

    /**
     * What the selectors of the parsed stylesheets see of an element besides its tag, `class`, `style` and position: `id`
     * when any selector has an id selector; `attributes` by lower-case name, true when a selector compares the value and
     * false when only its presence counts ([attr], and href for :link); `all` when an attribute selector's name cannot be
     * read. Every rule counts, also the ones the index skips or cannot evaluate (maybe, conditional and nested rules), so
     * an attribute outside this cannot change a match. Escapes and quoted strings are skipped. Computed once per parse().
     *
     * @return array{id: bool, all: bool, attributes: array<string, bool>}
     */
    public function selectorAttributes(): array
    {
        if ($this->selectorAttributes !== null) {
            return $this->selectorAttributes;
        }

        $seen = ['id' => false, 'all' => false, 'attributes' => []];

        foreach ($this->rules as $rule) {
            if (strpbrk($rule['selector'], '#[:') === false) {
                continue;
            }

            preg_match_all(self::SELECTOR_ATTRIBUTE_TOKEN, $rule['selector'], $tokens, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);

            foreach ($tokens as $token) {
                if ($token[0] === '#') {
                    $seen['id'] = true;
                } elseif ($token[0][0] === '[') {
                    if ($token['name'] === null) {
                        $seen['all'] = true;

                        continue;
                    }

                    $name = strtolower($this->unescape($token['name']));
                    $seen['attributes'][$name] = ($seen['attributes'][$name] ?? false) || $token['operator'] !== null;
                } elseif ($token[0][0] === ':') {
                    $seen['attributes']['href'] ??= false;
                }
            }
        }

        return $this->selectorAttributes = $seen;
    }

    public function isIndexed(): bool
    {
        return $this->indexed;
    }

    /** True when more than MAX_INDEXED_RULES colour/font rules or MAX_CUSTOM_PROPERTY_RULES custom-property rules exist, or the index build hit its deadline; results are approximate. */
    public function isTruncated(): bool
    {
        return $this->truncated;
    }

    /**
     * Tokenize one stylesheet into qualified rules. Comments are stripped; @media is kept for
     * all/screen only; @container and @scope are unwrapped, @layer into its cascade layer, @supports by its condition (a
     * false one is dropped, an undecidable one gives maybe rules); every other at-rule is dropped (the @property rules of
     * the document register custom properties when parse() reads them, those of $css do not).
     * Nested style rules are flattened (see parseRuleBody()). Each rule carries the rank of its cascade layer
     * (rankLayers()); the layer names are shared with the sheets parse() read and earlier calls since.
     * $condition is the condition of the whole sheet (its media attribute, see HtmlDocument::mediaCondition());
     * blocks nested more than MAX_AT_RULE_DEPTH levels deep are dropped and mark the parser truncated.
     *
     * @param  'preference'|'viewport'|null  $condition
     * @return list<array{selector: string, properties: array<string, array{value: string, important: bool}>, specificity: array{0: int, 1: int, 2: int}, order: int, layer: int, sheet: int, conditional: bool, condition: 'preference'|'viewport'|null, maybe: bool}>
     */
    public function parseStylesheet(string $css, int $orderOffset = 0, ?string $condition = null): array
    {
        $registered = [$this->registeredProperties, $this->registrationLayers, $this->undecidedRegistrations];
        $rules = $this->rankLayers($this->sheetRules($css, $orderOffset, $condition));
        [$this->registeredProperties, $this->registrationLayers, $this->undecidedRegistrations] = $registered;

        return $rules;
    }

    /**
     * parseStylesheet() with the layer ids in `layer` (0: unlayered), before rankLayers().
     *
     * @param  'preference'|'viewport'|null  $condition
     * @return list<array{selector: string, properties: array<string, array{value: string, important: bool}>, specificity: array{0: int, 1: int, 2: int}, order: int, layer: int, sheet: int, conditional: bool, condition: 'preference'|'viewport'|null, maybe: bool}>
     */
    private function sheetRules(string $css, int $orderOffset, ?string $condition): array
    {
        $rules = [];
        $position = 0;
        $this->currentLayer = 0;
        $this->undecided = false;
        $this->conditionKey = $condition === 'viewport' ? 'sheet '.++$this->viewportSheets : '';
        $this->layerContext = match ($condition) {
            'preference' => self::NOT_IN_BASE,
            'viewport' => self::IN_BASE_AT_SOME_VIEWPORTS,
            default => self::IN_BASE,
        };
        $this->parseBlock(self::stripComments($css), $position, $rules, $orderOffset, $condition !== null, $condition);

        return $rules;
    }

    /**
     * Replace the layer id of each rule by its rank (CSS Cascade 5): layers in order of first appearance, a sub-layer
     * inside its parent and below the parent's own rules (a post-order walk of the layer tree), unlayered rules
     * PHP_INT_MAX. Iterative: a dotted name may nest any number of levels. The appearance that counts is the first where
     * the layer's rules apply in the base cascade (CSS Cascade 5: a layer under a false condition is not declared); a
     * layer that appears only at some viewports takes its first such appearance, one that appears only under a false
     * condition (whose rules are not in the base cascade) comes last. When the appearances at some viewports (or behind
     * an undecidable @supports) would order siblings differently, the order depends on the viewport: truncated (`limit`).
     * So does a layer without a base appearance that appears under another condition than its first after the next
     * sibling's appearance (it may rank either side of the sibling); the same condition again is determinate. An
     * ambiguous order leaves the winning colour unknown (`colour`, R15) besides truncating (`limit`).
     *
     * @param  list<array{selector: string, properties: array<string, array{value: string, important: bool}>, specificity: array{0: int, 1: int, 2: int}, order: int, layer: int, sheet: int, conditional: bool, condition: 'preference'|'viewport'|null, maybe: bool}>  $rules
     * @return list<array{selector: string, properties: array<string, array{value: string, important: bool}>, specificity: array{0: int, 1: int, 2: int}, order: int, layer: int, sheet: int, conditional: bool, condition: 'preference'|'viewport'|null, maybe: bool}>
     */
    private function rankLayers(array $rules): array
    {
        $children = [];

        foreach ($this->layerParents as $id => $parent) {
            $children[$parent][] = $id;
        }

        foreach ($children as $parent => $siblings) {
            $keys = [];

            foreach ($siblings as $id) {
                $keys[$id] = [$this->baseAppearance[$id] ?? $this->anyAppearance[$id] ?? PHP_INT_MAX, $id];
            }

            usort($siblings, fn (int $a, int $b): int => $keys[$a] <=> $keys[$b]);
            $children[$parent] = $siblings;
            $previous = 0;

            foreach ($siblings as $i => $id) {
                $any = $this->anyAppearance[$id] ?? PHP_INT_MAX;
                $next = isset($siblings[$i + 1]) ? $keys[$siblings[$i + 1]][0] : PHP_INT_MAX;
                $straddles = ! isset($this->baseAppearance[$id]) && ($this->otherConditionAppearance[$id] ?? 0) > $next;

                if ($any < $previous || $straddles) {
                    $this->truncated = $this->layerOrderUnknown = true;
                }

                $previous = $any;
            }
        }

        $ranks = [0 => PHP_INT_MAX];
        $rank = 0;
        $stack = [[0, 0]]; // layer id, index of its next child

        while ($stack !== []) {
            $top = count($stack) - 1;
            [$layer, $next] = $stack[$top];

            if (isset($children[$layer][$next])) {
                $stack[$top][1]++;
                $stack[] = [$children[$layer][$next], 0];

                continue;
            }

            array_pop($stack);

            if ($layer !== 0) {
                $ranks[$layer] = $rank++;
            }
        }

        foreach ($rules as $i => $rule) {
            $rules[$i]['layer'] = $ranks[$rule['layer']];
        }

        return $rules;
    }

    /**
     * Declare the layers of an `@layer a, b.c;` statement in the current layer; an invalid list declares nothing.
     * Two linear passes: the names are checked before any is declared.
     */
    private function declareLayers(string $list): void
    {
        foreach ([false, true] as $declare) {
            for ($start = 0; ; $start = $comma + 1) {
                $comma = strpos($list, ',', $start);
                $name = trim($comma === false ? substr($list, $start) : substr($list, $start, $comma - $start));

                if (! $declare && ! $this->isLayerName($name)) {
                    if ($this->isEscapedLayerName($name)) {
                        $this->truncated = $this->layerOrderUnknown = true;
                    }

                    return;
                }

                if ($declare) {
                    $this->layerNamed($name);
                }

                if ($comma === false) {
                    break;
                }
            }
        }
    }

    /** The layer of an `@layer` block with this prelude in the current layer: a new anonymous layer when it is empty, null when it is not one valid name. */
    private function blockLayer(string $prelude): ?int
    {
        $name = trim($prelude);

        if ($name === '') {
            return $this->layerNode($this->currentLayer, null);
        }

        if ($this->isLayerName($name)) {
            return $this->layerNamed($name);
        }

        if ($this->isEscapedLayerName($name)) {
            $this->truncated = $this->layerOrderUnknown = true;
        }

        return null;
    }

    /**
     * Whether the text is a (dotted) layer name: identifier segments without whitespace, brackets, quotes or other
     * delimiters, none starting with a digit or being a lone `-`. Escapes are not supported: a backslash makes it invalid.
     */
    private function isLayerName(string $name): bool
    {
        foreach (explode('.', $name) as $segment) {
            $digit = ltrim($segment, '-');

            if ($segment === '' || $segment === '-' || strcspn($segment, " \t\r\n\f,;:!\"'()[]{}<>+~*=/|#$%&?@^`\\") !== strlen($segment) || ($digit !== '' && ctype_digit($digit[0]) && strlen($segment) - strlen($digit) < 2)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a name isLayerName() rejects would be a layer name with its escapes read (`x\.y` is the one name `x.y` to a
     * browser): the layer order is then unknown (R9). Each escape (a hex escape with its optional whitespace, or a
     * backslash and the character after it) counts as one letter; bounded quantifiers only, linear.
     */
    private function isEscapedLayerName(string $name): bool
    {
        return str_contains($name, '\\') && $this->isLayerName((string) preg_replace('/\\\\(?:[0-9a-fA-F]{1,6}[ \t\r\n\f]?|[\s\S])/', 'e', $name));
    }

    /** The id of a (dotted) layer name in the current layer, declaring each segment that is new. */
    private function layerNamed(string $name): int
    {
        $layer = $this->currentLayer;

        for ($start = 0; ; $start = $dot + 1) {
            $dot = strpos($name, '.', $start);
            $layer = $this->layerNode($layer, $dot === false ? substr($name, $start) : substr($name, $start, $dot - $start));

            if ($dot === false) {
                return $layer;
            }
        }
    }

    /**
     * The id of the sub-layer $name of a layer (null: a new anonymous one), declared on first appearance, which is
     * counted (see rankLayers()) unless its rules are not in the base cascade. Beyond MAX_LAYER_NAMES a new name is the
     * parent's overflow layer (truncated); a name below an overflow layer is that layer.
     */
    private function layerNode(int $parent, ?string $name): int
    {
        $id = $this->internLayer($parent, $name);

        if ($this->layerContext !== self::NOT_IN_BASE) {
            $this->layerAppearances++;
            $this->anyAppearance[$id] ??= $this->layerAppearances;

            if (! isset($this->firstCondition[$id])) {
                $this->firstCondition[$id] = $this->conditionKey;
            } elseif ($this->firstCondition[$id] !== $this->conditionKey) {
                $this->otherConditionAppearance[$id] = $this->layerAppearances;
            }

            if ($this->layerContext === self::IN_BASE) {
                $this->baseAppearance[$id] ??= $this->layerAppearances;
            }
        }

        return $id;
    }

    /** layerNode() without counting the appearance. */
    private function internLayer(int $parent, ?string $name): int
    {
        if (isset($this->isOverflowLayer[$parent])) {
            return $parent;
        }

        $key = $parent."\0".$name;

        if ($name !== null && isset($this->layerIds[$key])) {
            return $this->layerIds[$key];
        }

        if ($this->layerNames >= self::MAX_LAYER_NAMES) {
            $this->truncated = true;

            if (! isset($this->overflowLayers[$parent])) {
                // At most one per declared layer; no name is declared after it.
                $this->overflowLayers[$parent] = $this->newLayer($parent);
                $this->isOverflowLayer[$this->overflowLayers[$parent]] = true;
            }

            return $this->overflowLayers[$parent];
        }

        $this->layerNames++;
        $id = $this->newLayer($parent);

        if ($name !== null) {
            $this->layerIds[$key] = $id;
        }

        return $id;
    }

    /** A new layer below $parent; ids count from 1 in order of creation. */
    private function newLayer(int $parent): int
    {
        $id = count($this->layerParents) + 1;
        $this->layerParents[$id] = $parent;

        return $id;
    }

    /**
     * The cascade weight of a declaration of a rule (null: the style attribute), compared as a list: [important, layer,
     * style attribute, specificity (3), order]. The layer is the rule's rank (rankLayers(); PHP_INT_MAX unlayered),
     * negated for !important, so normal declarations of later layers win and unlayered ones beat every layer, while for
     * !important earlier layers win and every layer beats unlayered. The style attribute is unlayered and sits above
     * every rule, for !important too.
     *
     * @param  array{specificity: array{0: int, 1: int, 2: int}, order: int, layer: int}|null  $rule
     * @return list<int>
     */
    private function cascadeWeight(?array $rule, bool $important): array
    {
        if ($rule === null) {
            return [$important ? 1 : 0, PHP_INT_MAX, 1, 0, 0, 0, PHP_INT_MAX];
        }

        return [$important ? 1 : 0, $important ? -$rule['layer'] : $rule['layer'], 0, ...$rule['specificity'], $rule['order']];
    }

    public static function stripComments(string $css): string
    {
        $result = '';
        $position = 0;

        // No regular expression: one comment beyond pcre.backtrack_limit (an inlined source map) would keep them all.
        while (($open = strpos($css, '/*', $position)) !== false) {
            $result .= substr($css, $position, $open - $position);
            $close = strpos($css, '*/', $open + 2);

            if ($close === false) {
                return $result;
            }

            $position = $close + 2;
        }

        return $position === 0 ? $css : $result.substr($css, $position);
    }

    /**
     * Declarations of a block (or style attribute): names lowercased, `!important` detected and stripped,
     * `;` inside parentheses or quotes (data URIs, url()) does not split, nested blocks are skipped. An invalid
     * `color-scheme` is dropped, as in a browser: an earlier or lighter declaration applies.
     *
     * @return array<string, array{value: string, important: bool}>
     */
    public function parseProperties(string $block): array
    {
        $properties = [];

        foreach ($this->splitTopLevel(self::stripComments($block), ';', true) as $declaration) {
            $colon = strpos($declaration, ':');

            if ($colon === false) {
                continue;
            }

            $name = trim(substr($declaration, 0, $colon));
            $name = str_starts_with($name, '--') ? $name : strtolower($name); // custom properties are case-sensitive
            $value = trim(substr($declaration, $colon + 1));
            $important = false;

            if (preg_match('/!\s*important\s*$/i', $value) === 1) {
                $important = true;
                $value = trim(preg_replace('/!\s*important\s*$/i', '', $value) ?? $value);
            }

            if ($name === '' || $value === '' || preg_match('/^(?:--[\w-]+|-?[a-z_][a-z0-9_-]*)$/', $name) !== 1) {
                continue;
            }

            if ($name === 'color-scheme' && strlen($value) <= self::MAX_COLOR_SCHEME_BYTES && ! str_contains($value, '(') && preg_match(self::COLOR_SCHEME, $value) !== 1) {
                continue;
            }

            if (isset($properties[$name]) && $properties[$name]['important'] && ! $important) {
                continue;
            }

            $properties[$name] = ['value' => $value, 'important' => $important];
        }

        return $properties;
    }

    /** @return array<string, array{value: string, important: bool}> */
    public function inlineStyle(DOMElement $element): array
    {
        return $this->parseProperties($element->getAttribute('style'));
    }

    /**
     * Specificity as [ids, classes/attributes/pseudo-classes, types/pseudo-elements]: :where() counts nothing; :is(),
     * :not() and :has() count their heaviest argument and nothing for themselves; `:nth-child(… of S)` counts one
     * pseudo-class and its heaviest S; a type inside other parentheses (`:nth-child(odd)`) is none. One pass: parentheses
     * nested deeper than MAX_MATCH_NESTING count flat.
     *
     * @return array{0: int, 1: int, 2: int}
     */
    public function calculateSpecificity(string $selector): array
    {
        return $this->specificity($selector, [0, 0, 0]);
    }

    /**
     * calculateSpecificity() of a selector whose nesting selectors `&` count $parent each.
     *
     * @param  array{0: int, 1: int, 2: int}  $parent
     * @return array{0: int, 1: int, 2: int}
     */
    private function specificity(string $selector, array $parent): array
    {
        $selector = $this->withoutAttributeValues($selector);
        $selector = preg_replace('/\\\\./', 'x', $selector) ?? $selector;
        $position = $deeper = 0;
        $open = [['', [0, 0, 0], [0, 0, 0]]]; // the parentheses around $position: function, counts of the argument, heaviest argument before it

        while (true) {
            $level = array_key_last($open);

            if (preg_match(self::SPECIFICITY_TOKEN, $selector, $m, PREG_OFFSET_CAPTURE, $position) === 1) {
                [$token, $offset] = $m[0];
                $position = $offset + strlen($token);
            } elseif ($level > 0) {
                [$token, $deeper] = [')', 0]; // the end of the selector closes what is open
            } else {
                return $open[0][1];
            }

            [$function, $argument, $heaviest] = $open[$level];
            $isList = in_array($function, self::SPECIFICITY_LISTS, true);

            if ($token === ')') {
                if ($deeper > 0) {
                    $deeper--;
                } elseif ($level > 0) {
                    array_pop($open);

                    foreach ($isList ? max($argument, $heaviest) : [$argument[0], $argument[1], 0] as $index => $count) {
                        $open[$level - 1][1][$index] += $function === 'where' ? 0 : $count;
                    }
                }

                continue;
            }

            if ($token === ',') {
                if ($isList && $deeper === 0) {
                    $open[$level] = [$function, [0, 0, 0], max($argument, $heaviest)];
                }

                continue;
            }

            if ($token === '&') {
                $open[$level][1] = [$argument[0] + $parent[0], $argument[1] + $parent[1], $argument[2] + $parent[2]];

                continue;
            }

            if ($deeper === 0 && in_array($function, ['nth-child', 'nth-last-child'], true) && strtolower($token) === 'of') {
                $open[$level] = ['is', [0, 0, 0], [0, 0, 0]]; // from here on a list that counts as :is() does

                continue;
            }

            if (preg_match('/^(?:-?\d|-+$|.*\|$)/s', $token) === 1) {
                continue; // a number, a lone hyphen or a namespace prefix
            }

            $called = str_ends_with($token, '(') ? strtolower(rtrim(ltrim($token, ':'), '(')) : null;

            if ($called !== '' && ! in_array($called, self::SPECIFICITY_LISTS, true)) {
                $open[$level][1][match (true) {
                    $token[0] === '#' => 0,
                    $token[0] === '.' || $token[0] === '[' || ($token[0] === ':' && $token[1] !== ':') => 1,
                    default => 2,
                }]++;
            }

            if ($function === 'is' && preg_match(self::PSEUDO_ELEMENT, $token) === 1) {
                $open[$level][1][0] = PHP_INT_MIN; // invalid in :is(), a browser drops the argument: it never is the heaviest
            }

            if ($called !== null && $level < self::MAX_MATCH_NESTING) {
                $open[] = [$called, [0, 0, 0], [0, 0, 0]];
            } elseif ($called !== null) {
                $deeper++;
            }
        }
    }

    /** Every attribute selector [...] reduced to an empty `[]` (quotes and escapes respected, an unclosed one runs to the end), so its value cannot count as an id or class. Linear. */
    private function withoutAttributeValues(string $selector): string
    {
        $length = strlen($selector);
        $result = '';
        $position = 0;

        while (($open = $position + strcspn($selector, '[\\', $position)) < $length) {
            if ($selector[$open] === '\\') {
                $result .= substr($selector, $position, $open + 2 - $position);
                $position = $open + 2;

                continue;
            }

            $result .= substr($selector, $position, $open - $position).'[]';
            $close = $this->closingBracket($selector, $open, true);

            if ($close === null) {
                return $result;
            }

            $position = $close + 1;
        }

        return $result.substr($selector, $position);
    }

    /**
     * Convert a selector of the supported subset to an absolute XPath, or null when any part is unsupported.
     * Supported: type, *, .class, #id, [attr], [attr=|~=|^=|$=|*=||=value], :root, :link, :first-child,
     * :last-child, :is(), :where() and :not() with a list of selectors of this subset (argumentList(), within the
     * MAX_LIST_* bounds), descendant and child combinators (isDecidable()).
     */
    public function simpleSelectorToXpath(string $selector): ?string
    {
        $usage = self::NO_LISTS;
        $compounds = $this->compounds($selector, 0, $usage);

        if ($compounds === null) {
            return null;
        }

        $subject = $this->subjectConditions($compounds, 0, $usage);

        if ($subject === null || ! $this->isDecidable($compounds, $usage)) {
            return null;
        }

        if ($usage['lists'] || $this->hasAncestors($compounds)) {
            // Read from the subject upwards: `//a//b` collects every b once per a above it, quadratic on a deep document.
            return '//'.$this->compoundXpath($subject);
        }

        // Parents only: from the root downwards every condition is tested once per element, and nothing nests.
        $xpath = '';

        foreach ($compounds as $compound) {
            $xpath .= ($compound['combinator'] === '>' ? '/' : '//').$this->compoundXpath($compound);
        }

        return $xpath;
    }

    /** @param  list<array{combinator: string}>  $compounds */
    private function hasAncestors(array $compounds): bool
    {
        return in_array(' ', array_column($compounds, 'combinator'), true);
    }

    /**
     * The compounds of a supported selector (compoundAt()), left to right; `combinator` joins a compound to the previous
     * one ('' for the first, ' ' descendant, '>' child). Null when any part is unsupported. $nesting is the number of
     * argument lists around the selector, $usage what the whole selector uses of the list bounds so far.
     *
     * @param  array{lists: bool, tbody: bool, arguments: int, descendants: int, walked: int, weight: int}  $usage
     * @return non-empty-list<array{combinator: string, name: string, tests: list<string>, walks: list<string>, closed: bool, weight: int, tokens: array{id?: string, class?: string}}>|null
     */
    private function compounds(string $selector, int $nesting, array &$usage): ?array
    {
        $selector = trim($selector);

        if ($selector === '') {
            return null;
        }

        $compounds = [];
        $position = 0;
        $length = strlen($selector);
        $combinator = '';

        while (true) {
            $compound = $this->compoundAt($selector, $position, $nesting, $usage);

            if ($compound === null) {
                return null; // also after a trailing combinator
            }

            $usage['tbody'] = $usage['tbody'] || $compound['name'] === 'tbody'
                || ($combinator === '>' && in_array([end($compounds)['name'], $compound['name']], [['table', 'tr'], ['table', '*'], ['*', 'tr']], true));
            $compounds[] = ['combinator' => $combinator, ...$compound];
            $whitespace = $this->skipWhitespace($selector, $position);

            if ($position >= $length) {
                return $compounds;
            }

            if ($selector[$position] === '>') {
                $position++;
                $this->skipWhitespace($selector, $position);
                $combinator = '>';
            } elseif ($whitespace) {
                $combinator = ' ';
            } else {
                return null;
            }
        }
    }

    /**
     * What the subject of a complex selector must fulfil, as one compound: its own conditions plus those on its parents
     * (`tests`: up to the first descendant combinator) and on its ancestors (`walks`). A descendant combinator goes to the
     * nearest ancestor that passes the tests of its compound and the parents joined to it: whatever is required further up
     * lies above that one too if it lies above any. So each combinator is one walk and the walks never nest. A walk of an
     * ancestor's own lists is checked there once, which is only the same when it is `closed`; otherwise the selector is
     * unsupported (null).
     *
     * @param  non-empty-list<array{combinator: string, name: string, tests: list<string>, walks: list<string>, closed: bool, weight: int, tokens: array{id?: string, class?: string}}>  $compounds
     * @param  array{lists: bool, tbody: bool, arguments: int, descendants: int, walked: int, weight: int}  $usage
     * @return array{name: string, tests: list<string>, walks: list<string>, closed: bool, weight: int, tokens: array{id?: string, class?: string}}|null
     */
    private function subjectConditions(array $compounds, int $nesting, array &$usage): ?array
    {
        $groups = [[]]; // compounds joined by child combinators, from the subject upwards

        foreach (array_reverse($compounds) as $compound) {
            $groups[array_key_last($groups)][] = $compound;

            if ($compound['combinator'] === ' ') {
                $groups[] = [];
            }
        }

        $steps = [];
        $decisive = $heaviest = 0; // steps up to the last one that decides something
        $closed = true;

        foreach ($groups as $index => $group) {
            if ($index > 0) {
                $steps[] = 'ancestor::'.$this->groupXpath($group).'[1]';
                $decisive = count($steps);
                $heaviest = max($heaviest, $this->groupWeight($group));
            }

            foreach ($group as $level => $compound) {
                if ($level > 0) {
                    $steps[] = 'parent::*';
                }

                $closed = $closed && $compound['closed'];

                if ($compound['walks'] !== [] && $index + $level > 0) {
                    if ($index > 0 && ! $compound['closed']) {
                        return null;
                    }

                    $steps[] = 'self::*['.implode(' and ', $compound['walks']).']';
                    $decisive = count($steps);
                }
            }
        }

        $usage['walked'] += $heaviest;
        $usage['descendants'] += $nesting > 0 ? count($groups) - 1 : 0;
        $subject = $groups[0][0];
        $parents = array_slice($groups[0], 1);

        return [
            'name' => $subject['name'],
            'tests' => $parents === [] ? $subject['tests'] : [...$subject['tests'], 'parent::'.$this->groupXpath($parents)],
            'walks' => $decisive === 0 ? $subject['walks'] : [...$subject['walks'], implode('/', array_slice($steps, 0, $decisive))],
            'closed' => $closed,
            'weight' => $this->groupWeight($groups[0]),
            'tokens' => $subject['tokens'],
        ];
    }

    /**
     * A compound with the parents joined to it by child combinators (nearest first) as an XPath node test with the
     * `tests` of each.
     *
     * @param  list<array{name: string, tests: list<string>}>  $group
     */
    private function groupXpath(array $group): string
    {
        $xpath = '';
        $last = array_key_last($group);

        foreach ($group as $level => $compound) {
            $tests = implode(' and ', $compound['tests']);
            $xpath .= $compound['name'];

            if ($level !== $last) {
                $xpath .= '['.($tests === '' ? '' : $tests.' and ').'parent::';
            } elseif ($tests !== '') {
                $xpath .= '['.$tests.']';
            }
        }

        return $xpath.str_repeat(']', count($group) - 1);
    }

    /**
     * The weight of one test of the group, at least one per compound.
     *
     * @param  list<array{weight: int}>  $group
     */
    private function groupWeight(array $group): int
    {
        return array_sum(array_map(fn (array $compound): int => max(1, $compound['weight']), $group));
    }

    /** @param  array{name: string, tests: list<string>, walks: list<string>}  $compound */
    private function compoundXpath(array $compound): string
    {
        $conditions = [...$compound['tests'], ...$compound['walks']]; // the walks last: they cost the most

        return $compound['name'].($conditions === [] ? '' : '['.implode(' and ', $conditions).']');
    }

    /**
     * Whether a selector may be evaluated: one with a list only within the bounds, and not when an implied <tbody>
     * matters; one without lists that walks up the ancestors only when that is short and cheap for each of them (an XPath
     * query cannot be interrupted).
     *
     * @param  list<array{combinator: string}>  $compounds
     * @param  array{lists: bool, tbody: bool, arguments: int, descendants: int, walked: int, weight: int}  $usage
     */
    private function isDecidable(array $compounds, array $usage): bool
    {
        if ($usage['lists']) {
            return ! $usage['tbody'] && $usage['arguments'] <= self::MAX_SELECTOR_ARGUMENTS
                && $usage['descendants'] <= self::MAX_LIST_DESCENDANTS && $usage['walked'] <= self::MAX_WALKED_WEIGHT && $usage['weight'] <= self::MAX_LIST_WEIGHT;
        }

        return ! $this->hasAncestors($compounds) || (count($compounds) <= self::MAX_WALKED_COMPOUNDS && $usage['walked'] <= self::MAX_WALKED_WEIGHT);
    }

    /** @return array<string, array{value: string, important: bool}> cascaded declarations of the element itself */
    public function declarationsFor(DOMElement $element): array
    {
        return $this->declarations($element, $this->nodeKey($element));
    }

    /**
     * declarationsFor() with the element's node key.
     *
     * @return array<string, array{value: string, important: bool}>
     */
    private function declarations(DOMElement $element, string $key): array
    {
        if (isset($this->declarationCache[$key])) {
            return $this->declarationCache[$key];
        }

        $winners = [];

        foreach ($this->matchingRules($element, $key) as $rule) {
            foreach ($rule['properties'] as $name => $declaration) {
                $this->keepHeavier($winners, $name, $declaration, $this->cascadeWeight($rule, $declaration['important']));
            }
        }

        foreach ($this->inlineStyle($element) as $name => $declaration) {
            $this->keepHeavier($winners, $name, $declaration, $this->cascadeWeight(null, $declaration['important']));
        }

        $this->weightCache[$key] = array_map(fn (array $winner) => $winner['weight'], $winners);

        return $this->declarationCache[$key] = array_map(fn (array $winner) => $winner['declaration'], $winners);
    }

    /**
     * Effective text and background colour of an element. The text colour's alpha is scaled by opacity() before it is
     * composited over the background. `uncertainty` lists why the measurement is not exact, in this order:
     * - `backdrop`: from the element up to the element that supplies the opaque background used, a background layer
     *   (`background-image` or `background`) paints an image (IMAGE_FUNCTION: url(), image-set(), *-gradient(), …), or a
     *   rendered previous element sibling of one of these elements is positioned absolute or fixed and is an img,
     *   picture, video, canvas or svg, or an image layer: one that contains an img, picture, video or canvas and no
     *   text (coveringSiblingIndex()). Gradients
     *   are estimated by their first stop; a url() without a colour by the backdrop behind it. Also when the canvas shows
     *   through and the root's colour scheme is uncertain (rootScheme());
     * - `colour`: an unresolvable or approximate var() substitution (substituteFor()), or a colour value Color can only
     *   approximate, in the text colour, the background or the opacity; or an element of that range paints its own
     *   background inside an opacity group (opacity() below 1), whose compositing is not modelled; or a maybe rule could
     *   win the colour, a background property of that range or the opacity of the element or an ancestor (maybeDeclares());
     *   or the cascade layer order is ambiguous (a viewport or undecidable @supports condition or an escaped layer name
     *   could change it, see rankLayers()), so the winning declarations are unknown; or the text has the default colour
     *   and the colour scheme that decides it is uncertain (colorScheme()); or the text colour or a background of that
     *   range is the browser's own for the element in a dark or uncertain scheme (ownColours());
     * - `limit`: the index is truncated (isTruncated()), or a maybe rule may hide the text: by display, visibility or
     *   content-visibility on the element or an ancestor (maybeHidden()), or by clipping it to nothing or keeping it from
     *   being clipped (clippingUncertain()).
     * - `stylesheets`: the document has stylesheets the parser did not read (missingStylesheets()), so any rule may be
     *   missing from the cascade. Like `limit` it leaves no colour unknown: the measurement is an estimate.
     * `approximate` is true exactly when `uncertainty` is not empty.
     *
     * @return array{foreground: Color, background: Color, approximate: bool, uncertainty: list<'backdrop'|'colour'|'limit'|'stylesheets'>}
     */
    public function resolveColors(DOMElement $element): array
    {
        $key = $this->nodeKey($element);
        [$background, $backgroundUncertainty] = $this->background($element, $key);
        [$foreground, $foregroundUncertainty] = $this->foreground($element, $key);
        [$opacity, $opacityUncertainty] = $this->opacityOf($element, $key);

        if ($opacity < 1) {
            $foreground = new Color($foreground->r, $foreground->g, $foreground->b, $foreground->a * $opacity);
        }

        if ($foreground->a < 1) {
            $foreground = $foreground->over($background);
        }

        $limit = $this->truncated || $this->maybeHidden($element, $key) || $this->clippingUncertain($element);
        $uncertainty = $this->uncertainty($backgroundUncertainty, $foregroundUncertainty, $opacityUncertainty, $this->layerOrderUnknown ? ['colour'] : [], $limit ? ['limit'] : [], $this->missingStylesheets > 0 ? ['stylesheets'] : []);

        return [
            'foreground' => $foreground,
            'background' => $background,
            'approximate' => $uncertainty !== [],
            'uncertainty' => $uncertainty,
        ];
    }

    /**
     * The product of the cascaded `opacity` of the element and its ancestors, clamped to 0..1. Numbers and percentages
     * count, var() substituted; inherit takes the parent's own opacity; initial, unset, revert and revert-layer are 1. Any
     * other value counts as 1 and makes resolveColors() uncertain (`colour`). A zero holds only where it holds at every
     * viewport, like display:none in hidesElement(): a zero from a viewport rule or from var() never wins
     * (revealingVisibility()), so `md:opacity-0` text is measured.
     */
    public function opacity(DOMElement $element): float
    {
        return $this->opacityOf($element, $this->nodeKey($element))[0];
    }

    /**
     * opacity() with its uncertainty and the element's own opacity.
     *
     * @return array{0: float, 1: list<string>, 2: float}
     */
    private function opacityOf(DOMElement $element, string $key): array
    {
        if (isset($this->opacityCache[$key])) {
            return $this->opacityCache[$key];
        }

        $node = $element->parentNode;
        [$parent, $inherited, $parentOwn] = $node instanceof DOMElement ? $this->opacityOf($node, $this->parentKey($key, $node)) : [1.0, [], 1.0];
        $declared = $this->declarations($element, $key)['opacity']['value'] ?? null;
        $maybe = $this->maybeWins($element, $key, ['opacity']) ? ['colour'] : [];

        if ($declared === null) {
            return $this->opacityCache[$key] = [$parent, $this->uncertainty($inherited, $maybe), 1.0];
        }

        [$own, $approximate] = $this->ownOpacity($element, $key, $declared, $parentOwn);

        if ($own !== null && $own <= 0.0) {
            $declared = $this->revealingVisibility($element, $key)['opacity']['value'] ?? null;
            [$own, $approximate] = $declared === null ? [1.0, false] : $this->ownOpacity($element, $key, $declared, $parentOwn);
        }

        $uncertainty = $this->uncertainty($inherited, $approximate || $own === null ? ['colour'] : [], $maybe);
        $own ??= 1.0;

        return $this->opacityCache[$key] = [max(0.0, min(1.0, $parent * $own)), $uncertainty, $own];
    }

    /**
     * Whether a maybe rule (a rule whose selector cannot be evaluated, see indexMaybeRule()) could win $property in the
     * element's cascade: one that covers the element declares it with more weight (cascadeWeight(), its layer included)
     * than the element's winning declaration, or the element declares none, and with another value. Where one could,
     * resolveColors() is uncertain (`colour`) and the size or weight unknown. One look-up per maybe rule covering the
     * element; the universal maybe rules are folded once per index build (prepareMaybeWeights()).
     */
    public function maybeDeclares(DOMElement $element, string $property): bool
    {
        return $this->maybeWins($element, $this->nodeKey($element), [strtolower($property)]);
    }

    /**
     * maybeDeclares() for any of $properties, with the element's node key.
     *
     * @param  list<string>  $properties
     */
    private function maybeWins(DOMElement $element, string $key, array $properties): bool
    {
        $this->buildIndex();
        $universal = $this->universalMaybeWeights ?? $this->prepareMaybeWeights();

        if ($universal === [] && ! isset($this->maybeIndex[$key])) {
            return false;
        }

        $declarations = $this->declarations($element, $key);
        $weights = $this->weightCache[$key] ?? [];

        foreach ($properties as $name) {
            if (isset($universal[$name]) && (! isset($weights[$name]) || $universal[$name] > $weights[$name])) {
                return true;
            }
        }

        foreach ($this->maybeIndex[$key] ?? [] as $position) {
            $rule = $this->rules[$position];

            foreach ($properties as $name) {
                $declaration = $rule['properties'][$name] ?? null;

                if ($declaration !== null && (! isset($weights[$name])
                    || ($declaration['value'] !== $declarations[$name]['value'] && $this->cascadeWeight($rule, $declaration['important']) > $weights[$name]))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Once per index build: the heaviest cascade weight per MAYBE_PROPERTIES property among the universal maybe rules,
     * which may match every element, and per HIDING_PROPERTIES property among those outside a viewport rule that declare
     * a hiding value.
     *
     * @return array<string, list<int>>
     */
    private function prepareMaybeWeights(): array
    {
        $weights = [];

        foreach ($this->universalMaybeRules as $position) {
            $rule = $this->rules[$position];

            $hiding = $rule['condition'] === 'viewport' ? [] : $this->hidingMaybeDeclarations($rule['properties']);

            foreach ([...array_intersect_key($rule['properties'], self::MAYBE_PROPERTIES), ...$hiding] as $name => $declaration) {
                $weight = $this->cascadeWeight($rule, $declaration['important']);

                if (! isset($weights[$name]) || $weight > $weights[$name]) {
                    $weights[$name] = $weight;
                }
            }
        }

        return $this->universalMaybeWeights = $weights;
    }

    /**
     * Whether a rule the parser did not decide may hide the element or an ancestor although the parsed CSS does not
     * (hidesElement()): a rule behind an undecidable @supports condition or one whose selector cannot be evaluated
     * (maybeHidden()), or any rule of a stylesheet the parser did not read (missingStylesheets(), A4). A finding that
     * holds only for rendered elements is then approximate (R14).
     */
    public function possiblyHidden(DOMElement $element): bool
    {
        return $this->missingStylesheets > 0 || $this->maybeHidden($element, $this->nodeKey($element));
    }

    /**
     * Whether a maybe rule outside a viewport rule may hide the element or an ancestor (R10): it declares display:none,
     * visibility:hidden|collapse or content-visibility:hidden and could win that property there (as in maybeWins()).
     * Memoised per element; each ancestor is looked at once.
     */
    private function maybeHidden(DOMElement $element, string $key): bool
    {
        $this->buildIndex();
        $universal = $this->universalMaybeWeights ?? $this->prepareMaybeWeights();

        if ($this->maybeIndex === [] && array_intersect_key($universal, self::HIDING_PROPERTIES) === []) {
            return false;
        }

        $unknown = [];
        $node = $element;

        while (! isset($this->maybeHidingCache[$key])) {
            $unknown[] = [$node, $key];
            $parent = $node->parentNode;

            if (! $parent instanceof DOMElement) {
                break;
            }

            [$node, $key] = [$parent, $this->parentKey($key, $parent)];
        }

        $hidden = $this->maybeHidingCache[$key] ?? false;

        foreach (array_reverse($unknown) as [$node, $key]) {
            $hidden = $this->maybeHidingCache[$key] = $hidden || $this->maybeHides($node, $key, $universal);
        }

        return $hidden;
    }

    /**
     * Whether a maybe rule could win a hiding declaration (hidingMaybeDeclarations()) on the element itself.
     *
     * @param  array<string, list<int>>  $universal
     */
    private function maybeHides(DOMElement $element, string $key, array $universal): bool
    {
        $declarations = $this->declarations($element, $key);
        $weights = $this->weightCache[$key] ?? [];

        foreach (array_keys(self::HIDING_PROPERTIES) as $name) {
            if (isset($universal[$name]) && (! isset($weights[$name]) || $universal[$name] > $weights[$name])) {
                return true;
            }
        }

        foreach ($this->maybeIndex[$key] ?? [] as $position) {
            $rule = $this->rules[$position];

            foreach ($rule['condition'] === 'viewport' ? [] : $this->hidingMaybeDeclarations($rule['properties']) as $name => $declaration) {
                if (! isset($weights[$name])
                    || ($declaration['value'] !== $declarations[$name]['value'] && $this->cascadeWeight($rule, $declaration['important']) > $weights[$name])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The declarations among a rule's properties that may hide the text: display:none, visibility:hidden|collapse and
     * content-visibility:hidden (hidingDeclarations() without opacity, which decides the colour).
     *
     * @param  array<string, array{value: string, important: bool}>  $properties
     * @return array<string, array{value: string, important: bool}>
     */
    private function hidingMaybeDeclarations(array $properties): array
    {
        $hiding = array_diff_key($this->hidingDeclarations($properties), ['opacity' => true]);

        if (strtolower(trim($properties['content-visibility']['value'] ?? '')) === 'hidden') {
            $hiding['content-visibility'] = $properties['content-visibility'];
        }

        return $hiding;
    }

    /**
     * Whether the element is fully transparent: its opacity() is 0 and certain.
     */
    public function isTransparent(DOMElement $element): bool
    {
        [$opacity, $uncertainty] = $this->opacityOf($element, $this->nodeKey($element));

        return $opacity <= 0.0 && $uncertainty === [];
    }

    /**
     * Whether the element or an ancestor is visually hidden (`.sr-only`, `.visually-hidden`): `position: absolute|fixed`
     * and clipped to nothing by `clip: rect()` with zero width or height, by `clip-path: inset()` of 50% or more, or by
     * `overflow: hidden|clip` on both axes of an unpadded box at most 1px wide and high (ownClipping()). Like an opacity
     * 0 (opacity()), it holds only in the base cascade at every viewport: the hiding declarations of viewport rules never
     * win, their revealing ones do. It does not hold when the clipping element or one between it and this element is
     * focusable (a skip link shows on focus, R7) or declares `all`, nor through an overflow clip for a `position: fixed`
     * element (it escapes). A maybe rule that declares one of the properties, a truncated index and more than
     * MAX_CLIPPING_RULES clipping-only rules leave it false (resolveColors() is then `limit`, see clippingUncertain()).
     * Memoised per element: each ancestor is looked at once.
     */
    public function isVisuallyHidden(DOMElement $element): bool
    {
        $this->buildIndex();
        $this->prepareClipping();

        if ($this->truncated || $this->clippingTruncated || $this->universalMaybeClipping) {
            return false; // a skipped rule or a maybe rule on every element might reveal
        }

        return ($this->clippingCode($element) & 3) !== self::NOT_CLIPPED;
    }

    /**
     * Whether a maybe rule leaves open whether the element is visually hidden (R10, rule D2): isVisuallyHidden() is false
     * (a maybe rule may reveal, or there are more than MAX_CLIPPING_RULES clipping-only rules), but the element or an
     * ancestor would be clipped to nothing with the hiding clipping values of the maybe rules covering it taken as
     * winning, or without the maybe rules. A truncated index is `limit` anyway.
     */
    private function clippingUncertain(DOMElement $element): bool
    {
        $this->buildIndex();
        $this->prepareClipping();

        if ($this->truncated || ($this->maybeIndex === [] && $this->universalMaybeRules === [] && ! $this->clippingTruncated)) {
            return false;
        }

        $code = $this->clippingCode($element);
        $hidden = ! $this->clippingTruncated && ! $this->universalMaybeClipping && ($code & 3) !== self::NOT_CLIPPED;

        // The state with the hiding maybe values clips at least as much as the one without maybe rules.
        return ! $hidden && (($code >> 4) & 3) !== self::NOT_CLIPPED;
    }

    /**
     * The element's clipping code (clippingState()): its clipping state in bits 0–1, the state without maybe rules in
     * bits 2–3, and in bits 4–5 the state with the hiding clipping values of the maybe rules taken as winning. Memoised
     * per element within MAX_CLIPPED_CACHE_BYTES.
     */
    private function clippingCode(DOMElement $element): int
    {
        $unknown = [];
        $node = $element;
        $key = $this->nodeKey($element);

        while (! isset($this->clippedCache[$key])) {
            $unknown[] = [$node, $key];
            $parent = $node->parentNode;

            if (! $parent instanceof DOMElement) {
                break;
            }

            [$node, $key] = [$parent, $this->parentKey($key, $parent)];
        }

        $state = $this->clippedCache[$key] ?? self::NOT_CLIPPED; // code: NOT_CLIPPED in every state

        foreach (array_reverse($unknown) as [$node, $key]) {
            $state = $this->clippingState($node, $key, $state);
            $bytes = strlen($key) + self::CLIPPED_ENTRY_BYTES;

            if ($this->clippedCacheBytes + $bytes > self::MAX_CLIPPED_CACHE_BYTES) {
                $this->clippedCache = [];
                $this->clippedCacheBytes = 0;
            }

            $this->clippedCache[$key] = $state;
            $this->clippedCacheBytes += $bytes;
        }

        return $state;
    }

    /**
     * Once per index build: the clipping cascade of the universal rules (custom-property and clipping-only rules with
     * the selector `*`), which weigh the same on every element, and whether a universal maybe rule declares a clipping
     * property.
     */
    private function prepareClipping(): void
    {
        if ($this->clippingUniversals !== null) {
            return;
        }

        $declares = fn (int $position): bool => array_intersect_key($this->rules[$position]['properties'], self::CLIPPING_PROPERTIES) !== [];
        $this->universalMaybeClipping = array_filter($this->universalMaybeRules, $declares) !== [];
        $this->universalMaybeHiding = [];

        foreach ($this->universalMaybeRules as $position) {
            $this->universalMaybeHiding = [...$this->universalMaybeHiding, ...$this->hidingClippingValues($position)]; // at most one entry per longhand
        }
        $this->clippingUniversals = $this->foldClipping(array_map(fn (int $position): array => $this->clippingRule($position), [...$this->universalCustomRules, ...$this->universalClippingRules]));
    }

    /**
     * A rule's clipping declarations, the rule (for cascadeWeight()) and whether it is a viewport rule (foldClipping()).
     *
     * @return array{0: array<string, array{value: string, important: bool}>, 1: array{specificity: array{0: int, 1: int, 2: int}, order: int, layer: int}, 2: bool}
     */
    private function clippingRule(int $position): array
    {
        $rule = $this->rules[$position];

        return [array_intersect_key($rule['properties'], self::CLIPPING_PROPERTIES), $rule, $rule['condition'] === 'viewport'];
    }

    /**
     * The clipping code of an element (clippingCode()) from its parent's: each state (NOT_CLIPPED, OVERFLOW_CLIPPED,
     * CLIPPED) is the element's own clipping or the inherited one, whichever clips more. An overflow clip does not reach
     * a `position: fixed` element; no state holds on a focusable element or one that declares `all`. In the state with
     * maybe rules a maybe rule may reveal (its clipping property cancels the element's own clipping, its `position` an
     * inherited overflow clip, its `all` both) and never hides; the state without them ignores them; the hiding state
     * takes the hiding clipping values of the maybe rules covering the element (hidingClippingValues(), the universal
     * ones included) as winning, so it is clipped exactly when the maybe rules may complete a clip. An element that is
     * not positioned in any of them and inherits nothing is decided without looking at its declarations.
     */
    private function clippingState(DOMElement $element, string $key, int $code): int
    {
        [$inherited, $base, $hiding] = [$code & 3, ($code >> 2) & 3, ($code >> 4) & 3];
        $maybe = [];
        $values = $this->universalMaybeHiding;

        foreach ($this->maybeIndex[$key] ?? [] as $position) {
            $maybe += array_intersect_key($this->rules[$position]['properties'], self::CLIPPING_PROPERTIES);
            $values = [...$values, ...$this->hidingClippingValues($position)];
        }

        $positioned = isset($this->positioned[$key]) || stripos($element->getAttribute('style'), 'position') !== false;

        if ($inherited === self::NOT_CLIPPED && $base === self::NOT_CLIPPED && $hiding === self::NOT_CLIPPED && ! $positioned && ! isset($values['position'])) {
            return self::NOT_CLIPPED;
        }

        [$winners, $flags] = $this->clippingDeclarations($element, $key);
        $own = $positioned ? $this->ownClipping($winners, $flags['logical padding']) : self::NOT_CLIPPED;
        $hidingWinners = $winners;

        foreach (array_diff_key($values, ['logical padding' => true]) as $name => $value) {
            $hidingWinners[$name] = ['declaration' => ['value' => $value, 'important' => false], 'weight' => []];
        }

        $hidingOwn = $positioned || isset($values['position']) ? $this->ownClipping($hidingWinners, $flags['logical padding'] && ! isset($values['logical padding'])) : self::NOT_CLIPPED;
        $focusable = null;
        $state = function (int $inherited, int $own, bool $escapes, bool $reset) use ($element, &$focusable): int {
            if ($inherited === self::OVERFLOW_CLIPPED && $escapes) {
                $inherited = self::NOT_CLIPPED; // it escapes the overflow clip of an ancestor that is not its containing block
            }

            $state = max($inherited, $own);

            if ($state === self::NOT_CLIPPED || $reset) {
                return self::NOT_CLIPPED;
            }

            $focusable ??= ($element->hasAttribute('tabindex') || Element::isNativelyInteractive($element)) && Element::isFocusable($element);

            return $focusable ? self::NOT_CLIPPED : $state;
        };

        return $state($inherited, $maybe === [] ? $own : self::NOT_CLIPPED, $flags['fixed'] || isset($maybe['position']), $flags['all'] || isset($maybe['all']))
            | $state($base, $own, $flags['fixed'], $flags['all']) << 2
            | $state($hiding, $hidingOwn, $flags['fixed'] && ! isset($values['position']), $flags['all']) << 4;
    }

    /**
     * The hiding clipping values of a maybe rule outside a viewport rule (a viewport rule never hides, R37): its
     * declarations that take part in clipping to nothing (clippingValue()), by longhand, the `overflow` and `padding`
     * shorthands split; `logical padding` for a zero logical padding.
     *
     * @return array<string, string>
     */
    private function hidingClippingValues(int $position): array
    {
        if (isset($this->hidingClippingCache[$position])) {
            return $this->hidingClippingCache[$position];
        }

        $rule = $this->rules[$position];

        if ($rule['condition'] === 'viewport') {
            return $this->hidingClippingCache[$position] = [];
        }

        $hiding = [];

        foreach (array_intersect_key($rule['properties'], self::CLIPPING_PROPERTIES) as $name => $declaration) {
            $value = strlen($declaration['value']) > 256 ? '' : strtolower(trim($declaration['value']));

            if (str_starts_with($name, 'padding-inline') || str_starts_with($name, 'padding-block')) {
                $hiding += $this->zeroBox($value) ? ['logical padding' => '0'] : [];

                continue;
            }

            $values = match ($name) {
                'overflow' => $this->overflowAxes($value),
                'padding' => array_combine(['padding-top', 'padding-right', 'padding-bottom', 'padding-left'], $this->boxSides($this->boxValues($value), '')),
                default => [$name => $value],
            };

            foreach ($values as $longhand => $part) {
                if ($this->clippingValue($longhand, $part)) {
                    $hiding[$longhand] = $part;
                }
            }
        }

        return $this->hidingClippingCache[$position] = $hiding;
    }

    /**
     * The element's cascade of the clipping properties: the universal rules' (prepareClipping()), the element index, the
     * custom-property index and the style attribute (foldClipping()).
     *
     * @return array{0: array<string, array{declaration: array{value: string, important: bool}, weight: list<int>}>, 1: array{fixed: bool, all: bool, 'logical padding': bool}}
     */
    private function clippingDeclarations(DOMElement $element, string $key): array
    {
        $declared = array_map(fn (int $position): array => $this->clippingRule($position), [...$this->index[$key] ?? [], ...$this->customIndex[$key] ?? []]);

        if ($element->hasAttribute('style')) {
            $declared[] = [array_intersect_key($this->inlineStyle($element), self::CLIPPING_PROPERTIES), null, false];
        }

        return $this->foldClipping($declared, ...($this->clippingUniversals ?? [[], []]));
    }

    /**
     * Fold clipping declarations into a cascade, from $winners and $flags: the `overflow` and `padding` shorthands are
     * split into their axes and sides, and a declaration of a viewport rule that would hide (clippingValue()) is left
     * out. The flags say whether any declaration sets `position: fixed` or `all`, or a non-zero logical padding
     * (unmapped sides).
     *
     * @param  list<array{0: array<string, array{value: string, important: bool}>, 1: array{specificity: array{0: int, 1: int, 2: int}, order: int, layer: int}|null, 2: bool}>  $declared  declarations, their rule (null: the style attribute), viewport
     * @param  array<string, array{declaration: array{value: string, important: bool}, weight: list<int>}>  $winners
     * @param  array{fixed?: bool, all?: bool, 'logical padding'?: bool}  $flags
     * @return array{0: array<string, array{declaration: array{value: string, important: bool}, weight: list<int>}>, 1: array{fixed: bool, all: bool, 'logical padding': bool}}
     */
    private function foldClipping(array $declared, array $winners = [], array $flags = []): array
    {
        $flags += ['fixed' => false, 'all' => false, 'logical padding' => false];

        foreach ($declared as [$declarations, $rule, $viewport]) {
            foreach ($declarations as $name => $declaration) {
                $value = strlen($declaration['value']) > 256 ? '' : strtolower(trim($declaration['value']));
                $flags['fixed'] = $flags['fixed'] || ($name === 'position' && $value === 'fixed');
                $flags['all'] = $flags['all'] || $name === 'all';

                if (str_starts_with($name, 'padding-inline') || str_starts_with($name, 'padding-block')) {
                    $flags['logical padding'] = $flags['logical padding'] || array_filter($this->boxValues($value), fn (string $side): bool => $this->clipAmount($side, 'px') !== 0.0) !== [];

                    continue;
                }

                $values = match ($name) {
                    'overflow' => $this->overflowAxes($value),
                    'padding' => array_combine(['padding-top', 'padding-right', 'padding-bottom', 'padding-left'], $this->boxSides($this->boxValues($value), '')),
                    default => [$name => $value],
                };

                foreach ($values as $longhand => $part) {
                    if (! $viewport || ! $this->clippingValue($longhand, $part)) {
                        $this->keepHeavier($winners, $longhand, ['value' => $part, 'important' => $declaration['important']], $this->cascadeWeight($rule, $declaration['important']));
                    }
                }
            }
        }

        return [$winners, $flags];
    }

    /**
     * How the element itself clips its content (isVisuallyHidden()): CLIPPED by `clip` or `clip-path` when positioned
     * absolute or fixed, OVERFLOW_CLIPPED by overflow on both axes when the box is at most 1px wide and high, has no
     * padding (absent or zero on every side, no non-zero logical padding) and no min-width or min-height above 1px.
     *
     * @param  array<string, array{declaration: array{value: string, important: bool}, weight: list<int>}>  $winners
     */
    private function ownClipping(array $winners, bool $logicalPadding): int
    {
        $hides = fn (string $name): bool => isset($winners[$name]) && $this->clippingValue($name, $winners[$name]['declaration']['value']);
        $allows = fn (string $name): bool => ! isset($winners[$name]) || $this->clippingValue($name, $winners[$name]['declaration']['value']);

        if (! $hides('position')) {
            return self::NOT_CLIPPED;
        }

        if ($hides('clip') || $hides('clip-path')) {
            return self::CLIPPED;
        }

        $box = ['overflow-x', 'overflow-y', 'width', 'height'];
        $unpadded = ['padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'min-width', 'min-height'];

        return ! $logicalPadding && array_filter($box, $hides) === $box && array_filter($unpadded, $allows) === $unpadded ? self::OVERFLOW_CLIPPED : self::NOT_CLIPPED;
    }

    /**
     * The axes of an `overflow` shorthand value: one keyword sets both, two set x and y; anything else is no clipping.
     *
     * @return array{overflow-x: string, overflow-y: string}
     */
    private function overflowAxes(string $value): array
    {
        $keywords = preg_split('/\s++/', $value, 3) ?: [];

        return count($keywords) > 2 ? ['overflow-x' => '', 'overflow-y' => ''] : ['overflow-x' => $keywords[0], 'overflow-y' => $keywords[1] ?? $keywords[0]];
    }

    /** @return list<string> the space-separated values of a box shorthand (at most five, so a sixth is not split off) */
    private function boxValues(string $value): array
    {
        return trim($value) === '' ? [] : (preg_split('/\s++/', trim($value), 5) ?: []);
    }

    /**
     * One to four values as in `margin`: top, right (= top), bottom (= top), left (= right); $invalid for every side when
     * there are none or more than four.
     *
     * @template T
     *
     * @param  list<T>  $values
     * @param  T  $invalid
     * @return array{0: T, 1: T, 2: T, 3: T}
     */
    private function boxSides(array $values, mixed $invalid): array
    {
        $last = count($values) - 1;

        if ($last < 0 || $last > 3) {
            return [$invalid, $invalid, $invalid, $invalid];
        }

        return [$values[0], $values[min(1, $last)], $values[$last >= 2 ? 2 : 0], $values[$last === 3 ? 3 : min(1, $last)]];
    }

    /**
     * Whether one declaration (lower-cased, trimmed, shorthands split) takes part in clipping to nothing: position
     * absolute or fixed; overflow hidden or clip; a width or height of at most 1px (or a zero); a zero padding side; a
     * min-width or min-height of at most 1px, auto, initial or unset; a clip rect() whose bottom is not below its top or
     * whose right is not right of its left (px edges and zeros only, auto and other units unknown); a clip-path inset()
     * whose top and bottom or left and right insets add up to 100% or more (percentages and zeros only; a `round` radius
     * is ignored). var() never clips.
     */
    private function clippingValue(string $name, string $value): bool
    {
        return match ($name) {
            'position' => $value === 'absolute' || $value === 'fixed',
            'overflow-x', 'overflow-y' => $value === 'hidden' || $value === 'clip',
            'width', 'height' => ($size = $this->clipAmount($value, 'px')) !== null && $size <= 1.0,
            'min-width', 'min-height' => in_array($value, ['auto', 'initial', 'unset'], true) || (($size = $this->clipAmount($value, 'px')) !== null && $size <= 1.0),
            'padding-top', 'padding-right', 'padding-bottom', 'padding-left' => $this->clipAmount($value, 'px') === 0.0,
            'clip' => preg_match('/^rect\(([^()]*+)\)$/D', $value, $m) === 1 && $this->emptyRect($m[1]),
            'clip-path' => preg_match('/^inset\(([^()]*+)\)$/D', $value, $m) === 1 && $this->emptyInset($m[1]),
            default => false,
        };
    }

    /** Whether clip: rect(top, right, bottom, left) (commas or spaces) has no area. */
    private function emptyRect(string $arguments): bool
    {
        $edges = preg_split('/[\s,]++/', trim($arguments), 5) ?: [];

        if (count($edges) !== 4) {
            return false;
        }

        [$top, $right, $bottom, $left] = array_map(fn (string $edge): ?float => $this->clipAmount($edge, 'px'), $edges);

        return ($top !== null && $bottom !== null && $bottom <= $top) || ($left !== null && $right !== null && $right <= $left);
    }

    /** Whether clip-path: inset(top right bottom left) leaves no area: opposite insets that add up to 100% or more. */
    private function emptyInset(string $arguments): bool
    {
        $insets = array_map(fn (string $inset): ?float => $this->clipAmount($inset, '%'), $this->boxValues(explode('round', $arguments, 2)[0]));
        [$top, $right, $bottom, $left] = $this->boxSides($insets, null);

        return ($top !== null && $bottom !== null && $top + $bottom >= 100.0) || ($left !== null && $right !== null && $left + $right >= 100.0);
    }

    /** Whether every value of a box shorthand (at least one) is a zero. */
    private function zeroBox(string $value): bool
    {
        $values = $this->boxValues($value);

        return $values !== [] && array_filter($values, fn (string $side): bool => $this->clipAmount($side, 'px') !== 0.0) === [];
    }

    /** A non-negative number in the unit, or a zero in any unit; null for anything else (lower-cased, trimmed input). */
    private function clipAmount(string $value, string $unit): ?float
    {
        if (preg_match('/^\+?+(\d++(?:\.\d*+)?+|\.\d++)([a-z%]*+)$/D', $value, $m) !== 1) {
            return null;
        }

        $number = (float) $m[1];

        return $number === 0.0 || $m[2] === $unit ? $number : null;
    }

    /**
     * The element's own opacity from a declared value, var() substituted, clamped to 0..1 (null: not an opacity), and
     * whether the substitution was approximate.
     *
     * @return array{0: ?float, 1: bool}
     */
    private function ownOpacity(DOMElement $element, string $key, string $declared, float $parentOwn): array
    {
        [$value, $approximate] = $this->substituteValue($element, $key, $declared);
        $value = $value === null || strlen($value) > 64 ? '' : strtolower(trim($value)); // longer is no opacity: unknown

        return [match (true) {
            $value === 'inherit' => $parentOwn,
            in_array($value, ['initial', 'unset', 'revert', 'revert-layer'], true) => 1.0,
            default => $this->opacityNumber($value),
        }, $approximate];
    }

    /** A number or percentage opacity clamped to 0..1; null for anything else (lower-cased, trimmed input). */
    private function opacityNumber(string $value): ?float
    {
        if (preg_match('/^[+-]?+(?:\d++(?:\.\d*+)?+|\.\d++)(?:e[+-]?+\d++)?+(%?+)$/D', $value, $m) !== 1) {
            return null;
        }

        $number = (float) $value / ($m[1] === '%' ? 100 : 1);

        return is_finite($number) ? max(0.0, min(1.0, $number)) : null;
    }

    /**
     * The uncertainties named in the lists, once each, in the order of UNCERTAINTIES.
     *
     * @param  list<string>  ...$lists
     * @return list<'backdrop'|'colour'|'limit'|'stylesheets'>
     */
    private function uncertainty(array ...$lists): array
    {
        return array_values(array_intersect(self::UNCERTAINTIES, array_merge(...$lists)));
    }

    /** Font size in px: the lower bound (fontSizeLowerBoundPx()) where there is one, else an estimate. */
    public function fontSizePx(DOMElement $element): float
    {
        $key = $this->nodeKey($element);

        if (isset($this->fontSizeCache[$key])) {
            return $this->fontSizeCache[$key];
        }

        $bound = $this->fontSizeLowerBoundPx($element);

        if ($bound !== null) {
            return $this->fontSizeCache[$key] = $bound;
        }

        $parent = $element->parentNode instanceof DOMElement ? $this->fontSizePx($element->parentNode) : 16.0;
        $value = strtolower($this->declarationsFor($element)['font-size']['value'] ?? '');
        $size = $this->fontSizeFrom($value, $parent);

        if ($size === null) {
            $size = $parent * (self::TAG_FONT_FACTORS[Element::tag($element)] ?? 1.0);
        }

        return $this->fontSizeCache[$key] = $size;
    }

    /**
     * A guaranteed lower bound of the element's font size in px, null when there is none (unknown size). The winning
     * `font-size` or `font` shorthand declaration, var() substituted, is evaluated: absolute units exactly, rem against
     * the root's bound (16px when the root has none), em and % against the parent's bound, keywords per FONT_KEYWORDS;
     * viewport, container and font-relative units have no bound. calc(), min(), max() and clamp() combine the bounds of
     * their arguments (sums, products with a positive number); any other form, nesting deeper than MAX_CALC_DEPTH, a value
     * longer than MAX_RESOLVED_LENGTH, a non-finite number and an approximate substitution have none. Without a
     * declaration the parent's bound applies, scaled for headings and <small> as in the UA stylesheet.
     */
    public function fontSizeLowerBoundPx(DOMElement $element): ?float
    {
        $key = $this->nodeKey($element);

        if (array_key_exists($key, $this->fontSizeBoundCache)) {
            return $this->fontSizeBoundCache[$key];
        }

        $parent = $element->parentNode instanceof DOMElement ? $this->fontSizeLowerBoundPx($element->parentNode) : 16.0;

        if ($this->maybeWins($element, $key, ['font-size', 'font'])) {
            return $this->fontSizeBoundCache[$key] = null; // a maybe rule may set another size
        }

        $declared = $this->winningDeclaration($element, $key, 'font-size', 'font');

        if ($declared === null) {
            return $this->fontSizeBoundCache[$key] = $this->defaultFontSize($element, $parent);
        }

        [$value, $approximate] = $this->substituteValue($element, $key, $declared[0]);

        if ($value === null || $approximate || strlen($value) > self::MAX_RESOLVED_LENGTH) {
            return $this->fontSizeBoundCache[$key] = null;
        }

        $value = $declared[1] ? $this->fontShorthand($value)['size'] ?? null : strtolower(trim($value));

        return $this->fontSizeBoundCache[$key] = $value === null ? null : $this->fontSizeBound($value, $parent, $element);
    }

    /**
     * Whether the stylesheets hide the element: cascaded display:none on self or an ancestor, or an inherited
     * visibility:hidden/collapse that no closer element resets to visible. The hiding declarations of viewport-conditional
     * rules never win, their revealing ones do (`md:hidden` is measured, and so is `hidden md:block lg:hidden`).
     */
    public function hidesElement(DOMElement $element): bool
    {
        // Leaving declarations out can only reveal: only a result hidden in declarationsFor()'s cascade is checked again.
        return $this->hiddenIn($element, false) && (! $this->viewportHiding || $this->hiddenIn($element, true));
    }

    /** hidesElement() in declarationsFor()'s cascade, or ($revealing) in the one without hiding viewport declarations. */
    private function hiddenIn(DOMElement $element, bool $revealing): bool
    {
        $visibility = null;

        for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
            $declarations = $revealing ? $this->revealingVisibility($node) : $this->declarationsFor($node);

            if (strtolower($declarations['display']['value'] ?? '') === 'none') {
                return true;
            }

            $own = strtolower($declarations['visibility']['value'] ?? '');

            if ($visibility === null && in_array($own, ['visible', 'hidden', 'collapse'], true)) {
                $visibility = $own;
            }
        }

        return $visibility === 'hidden' || $visibility === 'collapse';
    }

    /**
     * The element's cascaded display, visibility and opacity declarations without the ones that may hide it only at some
     * viewports: the hiding declarations of viewport rules (hidingDeclarations()), and an opacity that var() makes 0.
     *
     * @return array<string, array{value: string, important: bool}>
     */
    private function revealingVisibility(DOMElement $element, ?string $key = null): array
    {
        $key ??= $this->nodeKey($element);

        if (isset($this->visibilityCache[$key])) {
            return $this->visibilityCache[$key];
        }

        $winners = [];
        $revealing = function (array $declarations, bool $viewport) use ($element, $key): array {
            $declarations = array_intersect_key($declarations, ['display' => true, 'visibility' => true, 'opacity' => true]);
            $opacity = $declarations['opacity']['value'] ?? '';

            if (stripos($opacity, 'var(') !== false && ($this->ownOpacity($element, $key, $opacity, 1.0)[0] ?? 1.0) <= 0.0) {
                unset($declarations['opacity']);
            }

            return $viewport ? array_diff_key($declarations, $this->hidingDeclarations($declarations)) : $declarations;
        };

        foreach ($this->matchingRules($element, $key) as $rule) {
            foreach ($revealing($rule['properties'], $rule['condition'] === 'viewport') as $name => $declaration) {
                $this->keepHeavier($winners, $name, $declaration, $this->cascadeWeight($rule, $declaration['important']));
            }
        }

        foreach ($revealing($this->inlineStyle($element), false) as $name => $declaration) {
            $this->keepHeavier($winners, $name, $declaration, $this->cascadeWeight(null, $declaration['important']));
        }

        return $this->visibilityCache[$key] = array_map(fn (array $winner) => $winner['declaration'], $winners);
    }

    /**
     * The hiding declarations among a rule's properties: display:none, visibility:hidden or visibility:collapse, and an
     * opacity that is literally 0 (or less).
     *
     * @param  array<string, array{value: string, important: bool}>  $properties
     * @return array<string, array{value: string, important: bool}>
     */
    private function hidingDeclarations(array $properties): array
    {
        $display = strtolower(trim($properties['display']['value'] ?? ''));
        $visibility = strtolower(trim($properties['visibility']['value'] ?? ''));
        $opacity = $this->opacityNumber(strtolower(trim($properties['opacity']['value'] ?? '')));

        return array_intersect_key($properties, array_filter([
            'display' => $display === 'none',
            'visibility' => $visibility === 'hidden' || $visibility === 'collapse',
            'opacity' => $opacity !== null && $opacity <= 0.0,
        ]));
    }

    /** Whether the element's computed font weight is at least 700 (boldness() === true): an unknown weight is not bold. */
    public function isBold(DOMElement $element): bool
    {
        return $this->boldness($element) === true;
    }

    /**
     * Whether the element's computed font weight is at least 700; null when the weight is unknown. The winning
     * `font-weight` or `font` shorthand declaration (which sets `normal` unless it names a weight) counts, var()
     * substituted. inherit, unset, an undefined reference and no declaration take the parent's weight; without a
     * declaration h1–h6 and th are 700 and b and strong `bolder` than the parent (UA stylesheet); bolder and lighter
     * follow the CSS Fonts table. Unknown: an approximate substitution, a substitution limit, a system-font shorthand,
     * revert, revert-layer, and anything inheriting from or relative to an unknown weight.
     */
    public function boldness(DOMElement $element): ?bool
    {
        $weight = $this->fontWeight($element);

        return $weight === null ? null : $weight >= 700;
    }

    /** Computed font weight of the element (null: unknown); see boldness(). */
    private function fontWeight(DOMElement $element): ?float
    {
        $key = $this->nodeKey($element);

        if (array_key_exists($key, $this->fontWeightCache)) {
            return $this->fontWeightCache[$key];
        }

        $parent = fn (): ?float => $element->parentNode instanceof DOMElement ? $this->fontWeight($element->parentNode) : 400.0;

        if ($this->maybeWins($element, $key, ['font-weight', 'font'])) {
            return $this->fontWeightCache[$key] = null; // a maybe rule may set another weight
        }

        $declared = $this->winningDeclaration($element, $key, 'font-weight', 'font');

        if ($declared === null) {
            return $this->fontWeightCache[$key] = $this->defaultFontWeight($element, $parent);
        }

        [$value, $approximate] = $this->substituteIn($element, $key, $declared[0], 0);

        if ($value === false || $approximate || (is_string($value) && strlen($value) > self::MAX_RESOLVED_LENGTH)) {
            return $this->fontWeightCache[$key] = null; // a limit, a cycle, or a maybe rule could win
        }

        if ($value === null) {
            return $this->fontWeightCache[$key] = $parent(); // invalid at computed-value time: as unset, which inherits
        }

        $value = $declared[1] ? $this->fontShorthand($value)['weight'] ?? null : strtolower(trim($value));
        $weight = match (true) {
            $value === null, $value === 'revert', $value === 'revert-layer' => null,
            in_array($value, ['inherit', 'unset'], true) => $parent(),
            $value === 'initial', $value === 'normal' => 400.0,
            $value === 'bold' => 700.0,
            $value === 'bolder', $value === 'lighter' => $this->relativeWeight($parent(), $value),
            is_numeric($value) && (float) $value >= 1 && (float) $value <= 1000 => (float) $value,
            // Invalid: a literal is dropped at parse time (approximated by the UA weight), a substituted one is invalid at computed-value time.
            default => stripos($declared[0], 'var(') === false ? $this->defaultFontWeight($element, $parent) : $parent(),
        };

        return $this->fontWeightCache[$key] = $weight;
    }

    /**
     * The UA weight without a declaration: 700 for BOLD_TAGS, `bolder` than the parent for BOLDER_TAGS, else inherited.
     *
     * @param  callable(): ?float  $parent
     */
    private function defaultFontWeight(DOMElement $element, callable $parent): ?float
    {
        $tag = Element::tag($element);

        return match (true) {
            in_array($tag, self::BOLD_TAGS, true) => 700.0,
            in_array($tag, self::BOLDER_TAGS, true) => $this->relativeWeight($parent(), 'bolder'),
            default => $parent(),
        };
    }

    /** `bolder` or `lighter` of the parent's weight, per the CSS Fonts table. */
    private function relativeWeight(?float $parent, string $keyword): ?float
    {
        if ($parent === null) {
            return null;
        }

        foreach (self::RELATIVE_WEIGHTS as [$below, $bolder, $lighter]) {
            if ($parent < $below) {
                return (float) (($keyword === 'bolder' ? $bolder : $lighter) ?? $parent);
            }
        }

        return $parent;
    }

    /**
     * Parse the rules from $position to the end of $css or, inside a group rule ($depth > 0), through its closing brace.
     * One pass: every block is read by the level that parses it (or skips it), so nesting adds no re-reading.
     *
     * @param  list<array{selector: string, properties: array<string, array{value: string, important: bool}>, specificity: array{0: int, 1: int, 2: int}, order: int, layer: int, sheet: int, conditional: bool, condition: 'preference'|'viewport'|null, maybe: bool}>  $rules
     * @param  'preference'|'viewport'|null  $condition
     */
    private function parseBlock(string $css, int &$position, array &$rules, int $orderOffset, bool $conditional = false, ?string $condition = null, int $depth = 0): void
    {
        $length = strlen($css);

        while (true) {
            $this->skipWhitespace($css, $position);

            if ($position >= $length) {
                return;
            }

            if ($depth > 0 && $css[$position] === '}') {
                $position++;

                return;
            }

            if ($css[$position] === '@') {
                $group = $this->groupRule($css, $position, $conditional, $condition, $depth, $depth > 0);

                if ($group !== null) {
                    $outer = [$this->currentLayer, $this->layerContext, $this->undecided, $this->conditionKey];
                    [$this->currentLayer, $this->layerContext, $this->undecided, $this->conditionKey] = [$group[2], $group[3], $group[4], $group[5]];
                    $this->parseBlock($css, $position, $rules, $orderOffset, $group[0], $group[1], $depth + 1);
                    [$this->currentLayer, $this->layerContext, $this->undecided, $this->conditionKey] = $outer;
                }

                continue;
            }

            [$prelude, $terminator] = $this->readUntil($css, $position, $depth > 0 ? ['{', '}'] : ['{']);

            if ($terminator !== '{') {
                return; // the end of the input or of the group rule
            }

            $this->parseRuleBody($css, $position, $prelude, $rules, $orderOffset, $conditional, $condition, $depth, false);
        }
    }

    /**
     * Read the at-rule at $position. A group rule whose rules apply (@media for all/screen, @layer, @supports unless its
     * condition is false, UNWRAPPED_AT_RULES) leaves $position inside its block and returns its [conditional, condition,
     * layer id, layer context, undecided]; any other at-rule is skipped (@document, @-moz-document and an @supports
     * whose condition is false among them: a browser applies none of them), and so is a group rule nested
     * MAX_AT_RULE_DEPTH levels deep (truncated) and an @layer block whose prelude is not one layer name. An
     * `@layer a, b;` statement declares its layers. An @property rule registers its name (registerProperty()) where the
     * base cascade applies, but not inside a style rule ($inRule). Inside a block ($inBlock) a prelude ends at its
     * closing brace, which is left for the block's parser. The layer context is baseCascadeApplies() of the block, its
     * parent's included; `undecided` whether its rules are maybe rules (behind an undecidable @supports, its parent's
     * included); the last is the block's conditionKey.
     *
     * @param  'preference'|'viewport'|null  $condition
     * @return array{0: bool, 1: 'preference'|'viewport'|null, 2: int, 3: int, 4: bool, 5: string}|null
     */
    private function groupRule(string $css, int &$position, bool $conditional, ?string $condition, int $depth, bool $inBlock, bool $inRule = false): ?array
    {
        preg_match('/@([\w-]++)/A', $css, $m, 0, $position);
        $name = strtolower($m[1] ?? '');
        $position += strlen($m[0] ?? '@');
        [$prelude, $terminator] = $this->readUntil($css, $position, $inBlock ? ['{', ';', '}'] : ['{', ';']);

        if ($terminator === '}') {
            $position--;
        }

        if ($terminator !== '{') {
            if ($name === 'layer') {
                $this->declareLayers($prelude);
            }

            return null; // statement at-rule: @charset, @import, @layer a, b; @namespace
        }

        $media = $name === 'media' ? HtmlDocument::mediaCondition($prelude) : false;
        $supports = $name === 'supports' ? SupportsCondition::evaluate($prelude) : true;

        if ($supports === false || ($media === false && $name !== 'layer' && $name !== 'supports' && ! in_array($name, self::UNWRAPPED_AT_RULES, true))) {
            $start = $position;
            $this->skipBlock($css, $position);

            if ($name === 'property' && ! $inRule && $this->layerContext !== self::NOT_IN_BASE) {
                $this->registerProperty(trim($prelude), preg_replace('/\}$/D', '', substr($css, $start, $position - $start)) ?? '');
            }

            return null; // @font-face, @keyframes, @page, @starting-style, @document, print media, a false @supports, …
        }

        if ($depth >= self::MAX_AT_RULE_DEPTH) {
            $this->truncated = true;
            $this->skipBlock($css, $position);

            return null;
        }

        $layer = $name === 'layer' ? $this->blockLayer($prelude) : $this->currentLayer;

        if ($layer === null) {
            $this->skipBlock($css, $position);

            return null; // `@layer a, b { … }` or an invalid name: the browser drops the block
        }

        $own = $this->baseCascadeApplies($name, $media, $supports);
        $context = max($this->layerContext, $own);
        // A condition that holds only sometimes extends the key (linear in the prelude; a hash keeps the key short).
        $key = $own === self::IN_BASE_AT_SOME_VIEWPORTS ? md5($this->conditionKey."\0".$name.' '.self::conditionText($prelude)) : $this->conditionKey;

        // Rules behind a media feature, @supports or @container apply only sometimes (`conditional`); media
        // features and container queries also put a condition on them (see the class description).
        $inner = match (true) {
            $name === 'media' => $this->strongerCondition($condition, $media),
            $name === 'container' => $this->strongerCondition($condition, 'viewport'),
            default => $condition,
        };

        return [$conditional || ($name === 'media' ? str_contains($prelude, '(') : in_array($name, ['supports', 'container'], true)), $inner, $layer, $context, $this->undecided || $supports === null, $key];
    }

    /**
     * Register a custom property from the name and the block of an @property rule. As in a browser an invalid rule
     * registers nothing and an earlier valid one stays: it needs a `syntax` (PROPERTY_SYNTAX), `inherits`, and an
     * `initial-value` without var() that is no CSS-wide keyword, which only the syntax `*` may leave out. Invalid
     * descriptors are ignored. The last rule in document order wins. A rule that would change the registration makes the
     * name approximate (undecidedRegistrations) when it is in another cascade layer, whose order decides in a browser, and
     * instead of registering when it is behind an undecidable @supports or has a nested block, which takes the descriptor
     * after it along in a browser. Neither the initial value nor a declared value is checked against the
     * syntax or computed by it (`em` in a registered <length> stays relative to where it is used). Only names
     * parseProperties() reads are registered: a declaration of another one would be missed.
     */
    private function registerProperty(string $name, string $block): void
    {
        if (preg_match('/^--[\w-]+$/D', $name) !== 1) {
            return;
        }

        $descriptors = [];

        foreach ($this->splitTopLevel($block, ';', true) as $descriptor) {
            [$key, $value] = array_map('trim', [...explode(':', $descriptor, 2), '']);
            $key = strtolower($key);
            $valid = match ($key) {
                'syntax' => preg_match('/^(["\']).*\1$/Ds', $value) === 1,
                'inherits' => in_array(strtolower($value), ['true', 'false'], true),
                'initial-value' => preg_match('/!\s*+important$/Di', $value) !== 1,
                default => false,
            };

            if ($valid) {
                $descriptors[$key] = $value;
            }
        }

        $initial = $descriptors['initial-value'] ?? null;

        if (! isset($descriptors['syntax'], $descriptors['inherits']) || preg_match(self::PROPERTY_SYNTAX, $descriptors['syntax'], $m) !== 1
            || ($initial === null ? ! isset($m[2]) : stripos($initial, 'var(') !== false || self::isCssWideKeyword($initial))) {
            return;
        }

        $registration = [strtolower($descriptors['inherits']) === 'true', $initial, ! isset($m[2])];
        $before = $this->registeredProperties[$name] ?? null;
        $layer = $this->currentLayer;

        if ($this->undecided || str_contains($block, '{')) {
            if ($registration !== $before) {
                $this->undecidedRegistrations[$name] = ($this->undecidedRegistrations[$name] ?? $layer) === $layer ? $layer : false;
            } elseif ($this->registrationLayers[$name] !== $layer) {
                $this->registrationLayers[$name] = false;
            }

            return;
        }

        $sameLayer = ($this->registrationLayers[$name] ?? $layer) === $layer;

        if (! $sameLayer && $registration !== $before) {
            $this->undecidedRegistrations[$name] = false;
        } elseif (($this->undecidedRegistrations[$name] ?? null) === $layer) {
            unset($this->undecidedRegistrations[$name]);
        }

        $this->registeredProperties[$name] = $registration;
        $this->registrationLayers[$name] = $sameLayer || $registration !== $before ? $layer : false;
    }

    private static function isCssWideKeyword(string $value): bool
    {
        return in_array(strtolower(trim($value)), ['initial', ...self::INHERITING_KEYWORDS], true);
    }

    /**
     * A condition prelude in a form that compares equal for the same condition: lowercase, whitespace next to `(`, `)`,
     * `:` and `,` dropped, other runs collapsed to one space. Linear: every run is collapsed first, so each pattern
     * looks at most one space on either side of a character.
     */
    private static function conditionText(string $prelude): string
    {
        $text = preg_replace('/\s++/', ' ', strtolower(trim($prelude))) ?? $prelude;

        return preg_replace('/ ?([():,]) ?/', '$1', $text) ?? $text;
    }

    /**
     * Whether the rules of an applying group rule apply in the base cascade: a media query by its condition (null:
     * always, 'viewport': at some viewports, 'preference': never), an @supports rule by its condition (true: always,
     * null: in some browsers, which orders layers as 'viewport' does; a false one never applies, groupRule() drops it).
     * Container queries count as always (CSS Cascade 5 lets them declare layers whatever they match), and so do the
     * blocks of @layer and @scope.
     *
     * @param  'preference'|'viewport'|false|null  $media  HtmlDocument::mediaCondition() of an @media prelude, false for other at-rules
     * @param  ?bool  $supports  SupportsCondition::evaluate() of an @supports prelude (true or null), true for other at-rules
     */
    private function baseCascadeApplies(string $name, string|false|null $media, ?bool $supports = true): int
    {
        return match (true) {
            $supports === null => self::IN_BASE_AT_SOME_VIEWPORTS, // a false @supports block never gets here: groupRule() skips it
            $name !== 'media' => self::IN_BASE,
            $media === 'preference' => self::NOT_IN_BASE,
            $media === 'viewport' => self::IN_BASE_AT_SOME_VIEWPORTS,
            default => self::IN_BASE,
        };
    }

    /**
     * Parse a style rule's block from $position (after its opening brace) through its closing brace. Its declarations
     * apply to $selectors (a prelude is split only when they are used); a nested style rule applies to nestedSelectors(),
     * the declarations in a nested group rule (@media, @supports, …) to $selectors under the group's condition, and
     * declarations after a nested block form a later rule, as in browsers. The entries of nested blocks ($nested) and of
     * declarations after a nested block count against MAX_NESTED_RULE_BYTES.
     *
     * @param  list<array{0: string, 1: array{0: int, 1: int, 2: int}}>|string  $selectors  weightedSelectors() or a prelude
     * @param  list<array{selector: string, properties: array<string, array{value: string, important: bool}>, specificity: array{0: int, 1: int, 2: int}, order: int, layer: int, sheet: int, conditional: bool, condition: 'preference'|'viewport'|null, maybe: bool}>  $rules
     * @param  'preference'|'viewport'|null  $condition
     */
    private function parseRuleBody(string $css, int &$position, array|string $selectors, array &$rules, int $orderOffset, bool $conditional, ?string $condition, int $depth, bool $nested): void
    {
        $length = strlen($css);
        $stop = $position + strcspn($css, '{}"\'\\', $position);

        if ($stop >= $length || $css[$stop] === '}') { // declarations only
            $this->addRules(substr($css, $position, $stop - $position), $selectors, $rules, $orderOffset, $conditional, $condition, $nested);
            $position = min($stop + 1, $length);

            return;
        }

        $selectors = is_string($selectors) ? $this->weightedSelectors($selectors) : $selectors;
        $segment = $position; // the declarations not added yet start here

        while (true) {
            $this->skipWhitespace($css, $position);
            $begin = $position;

            if (($css[$position] ?? '') === '@') {
                $group = $this->groupRule($css, $position, $conditional, $condition, $depth, true, true);

                if ($group === null) {
                    continue; // a statement at-rule (parseProperties() ignores it) or a skipped block
                }

                $this->addRules(substr($css, $segment, $begin - $segment), $selectors, $rules, $orderOffset, $conditional, $condition, $nested);
                $nested = true;

                if ($this->nestedRuleBytes >= self::MAX_NESTED_RULE_BYTES) {
                    $this->truncated = true;
                    $this->skipBlock($css, $position);
                } else {
                    $outer = [$this->currentLayer, $this->layerContext, $this->undecided, $this->conditionKey];
                    [$this->currentLayer, $this->layerContext, $this->undecided, $this->conditionKey] = [$group[2], $group[3], $group[4], $group[5]];
                    $this->parseRuleBody($css, $position, $selectors, $rules, $orderOffset, $group[0], $group[1], $depth + 1, true);
                    [$this->currentLayer, $this->layerContext, $this->undecided, $this->conditionKey] = $outer;
                }

                $segment = $position;

                continue;
            }

            [$prelude, $terminator] = $this->readUntil($css, $position, ['{', ';', '}']);

            if ($terminator === ';') {
                continue;
            }

            if ($terminator !== '{') { // the closing brace or the end of the input
                $end = $terminator === '}' ? $position - 1 : $position;
                $this->addRules(substr($css, $segment, $end - $segment), $selectors, $rules, $orderOffset, $conditional, $condition, $nested);

                return;
            }

            $this->addRules(substr($css, $segment, $begin - $segment), $selectors, $rules, $orderOffset, $conditional, $condition, $nested);
            $nested = true;
            $inner = $depth < self::MAX_AT_RULE_DEPTH && $this->nestedRuleBytes < self::MAX_NESTED_RULE_BYTES ? $this->nestedSelectors($selectors, $prelude) : null;

            if ($inner === null) {
                $this->truncated = true;
                $this->skipBlock($css, $position);
            } else {
                $this->parseRuleBody($css, $position, $inner, $rules, $orderOffset, $conditional, $condition, $depth + 1, true);
            }

            $segment = $position;
        }
    }

    /**
     * Add a rule per selector for the declarations. Entries added for nesting ($nested) count against
     * MAX_NESTED_RULE_BYTES: the first block that does not fit fills the budget and is dropped (truncated).
     *
     * @param  list<array{0: string, 1: array{0: int, 1: int, 2: int}}>|string  $selectors  weightedSelectors(); a prelude is split only when there are declarations
     * @param  list<array{selector: string, properties: array<string, array{value: string, important: bool}>, specificity: array{0: int, 1: int, 2: int}, order: int, layer: int, sheet: int, conditional: bool, condition: 'preference'|'viewport'|null, maybe: bool}>  $rules
     * @param  'preference'|'viewport'|null  $condition
     */
    private function addRules(string $declarations, array|string $selectors, array &$rules, int $orderOffset, bool $conditional, ?string $condition, bool $nested): void
    {
        $properties = str_contains($declarations, ':') ? $this->parseProperties($declarations) : [];

        if ($properties === []) {
            return;
        }

        $selectors = is_string($selectors) ? $this->weightedSelectors($selectors) : $selectors;

        if ($nested) {
            $bytes = $this->nestedRuleBytes;

            foreach ($selectors as [$selector]) {
                $bytes += strlen($selector) + self::NESTED_ENTRY_BYTES;

                if ($bytes > self::MAX_NESTED_RULE_BYTES) {
                    $this->truncated = true;
                    $this->nestedRuleBytes = self::MAX_NESTED_RULE_BYTES;

                    return;
                }
            }

            $this->nestedRuleBytes = $bytes;
        }

        foreach ($selectors as [$selector, $specificity]) {
            $rules[] = [
                'selector' => $selector,
                'properties' => $properties,
                'specificity' => $specificity,
                'order' => $orderOffset + count($rules),
                'layer' => $this->currentLayer, // the id until rankLayers()
                'sheet' => 0,
                'conditional' => $conditional,
                'condition' => $condition,
                'maybe' => $this->undecided,
            ];
        }
    }

    /**
     * The selectors of a nested style rule: each selector of its list with every `&` replaced by a parent selector, in
     * every combination; an `&` inside parentheses (an argument such as :not(&)) stands for `:is()` of the whole parent
     * list instead. A parent is inserted as text where that means the same, else in `:is()`: one with a combinator after
     * the start of the selector (`.dark &` below `.card .title` is `.dark :is(.card .title)`, whose card may be the dark
     * element) and one with a type joined to a compound (`.x&` below `p` is `.x:is(p)`). A selector without `&`, or
     * starting with a combinator, is relative to the parent (`& .b`, `& > .b`). Whichever parent is inserted, `&` has the
     * specificity of the heaviest one. Null when they would be more than MAX_NESTED_SELECTOR_COMBINATIONS, one longer than
     * MAX_NESTED_SELECTOR_BYTES, or their bytes do not fit into MAX_NESTED_RULE_BYTES (which they count against; the
     * budget is then full): all three are known before any selector is built.
     *
     * @param  list<array{0: string, 1: array{0: int, 1: int, 2: int}}>  $parents  weightedSelectors()
     * @return list<array{0: string, 1: array{0: int, 1: int, 2: int}}>|null
     */
    private function nestedSelectors(array $parents, string $prelude): ?array
    {
        $count = count($parents);

        if ($count > self::MAX_NESTED_SELECTOR_COMBINATIONS) {
            return null; // each selector of the list expands to at least one per parent
        }

        if ($count === 0) {
            return [];
        }

        $heaviest = max(array_column($parents, 1));
        $parents = array_column($parents, 0);
        $lengths = array_map('strlen', $parents);
        $longest = max($lengths);
        $listBytes = array_sum($lengths) + 2 * $count + 3; // ":is(a, b)"
        $combinations = $cost = 0;
        $lists = [];

        foreach ($this->selectorList($prelude, self::MAX_NESTED_SELECTOR_COMBINATIONS) as $selector) {
            [$parts, $arguments] = $this->nestingParts($selector);

            if ($arguments === [] || str_contains('>+~', $selector[0])) {
                $selector = '& '.$selector;
                $parts[0] = ' '.$parts[0];
                array_unshift($parts, '');
                array_unshift($arguments, false);
            }

            $expansions = 1;
            $bytes = strlen(implode('', $parts));
            $places = [];

            foreach ($arguments as $index => $argument) {
                $places[] = $place = match (true) {
                    $argument => 'argument',
                    $index === 0 && $parts[0] === '' => 'start',
                    $parts[$index] !== '' && str_contains(' >+~', $parts[$index][-1]) => 'compound',
                    default => 'joined', // to the compound before it
                };
                $expansions *= $argument ? 1 : $count;
                $bytes += $argument ? $listBytes : $longest + ($place === 'start' ? 0 : 6); // ":is(*)"

                if ($combinations + $expansions > self::MAX_NESTED_SELECTOR_COMBINATIONS) {
                    return null;
                }
            }

            if ($bytes > self::MAX_NESTED_SELECTOR_BYTES) {
                return null;
            }

            $combinations += $expansions;
            $cost += $expansions * $bytes;
            $lists[] = [$parts, $places, $this->specificity($selector, $heaviest)];
        }

        if ($this->nestedRuleBytes + $cost > self::MAX_NESTED_RULE_BYTES) {
            $this->nestedRuleBytes = self::MAX_NESTED_RULE_BYTES;

            return null;
        }

        $this->nestedRuleBytes += $cost;
        $inserted = ['start' => $parents]; // what each `&` becomes, by its place
        $selectors = [];

        foreach ($lists as [$parts, $places, $specificity]) {
            $built = [array_shift($parts)];

            foreach ($parts as $index => $part) {
                $next = [];
                $place = $places[$index];
                $inserted[$place] ??= $place === 'argument' ? [':is('.implode(', ', $parents).')'] : array_map(
                    fn (string $parent): string => $this->hasCombinator($parent) || ($place === 'joined' && preg_match('/^[a-zA-Z_*\\\\\x80-\xFF-]/', $parent) === 1) ? $this->wrappedParent($parent) : $parent,
                    $parents,
                );

                foreach ($built as $prefix) {
                    foreach ($inserted[$place] as $parent) {
                        $next[] = $prefix.$parent.$part;
                    }
                }

                $built = $next;
            }

            foreach ($built as $selector) {
                $selectors[] = [$selector, $specificity];
            }
        }

        return $selectors;
    }

    /**
     * A parent selector as one compound. Its trailing user-action states stay behind the list (`:is(.card a):focus`), which
     * means the same and keeps the state readable at the end of the selector (FocusAnalyzer).
     */
    private function wrappedParent(string $parent): string
    {
        if (preg_match('/(?<![:\\\\])(?::(?:hover|focus-visible|focus-within|focus|active|visited))++$/i', $parent, $m) !== 1) {
            return ':is('.$parent.')';
        }

        $stateless = substr($parent, 0, -strlen($m[0]));

        return ':is('.$stateless.($stateless === '' || str_contains(' >+~', $stateless[-1]) ? '*' : '').')'.$m[0];
    }

    /** Whether a selector has a combinator outside parentheses, brackets, strings and escapes. */
    private function hasCombinator(string $selector): bool
    {
        $stops = " >+~\\([\"'";
        $length = strlen($selector);

        for ($i = strcspn($selector, $stops); $i < $length; $i += 1 + strcspn($selector, $stops, $i + 1)) {
            if (str_contains(' >+~', $selector[$i])) {
                return true;
            }

            $end = match ($selector[$i]) {
                '\\' => $i + 1,
                '(' => self::closingParenthesis($selector, $i, true),
                '[' => $this->closingBracket($selector, $i, true),
                default => null, // a string outside brackets: no selector
            };

            if ($end === null) {
                return false;
            }

            $i = $end;
        }

        return false;
    }

    /**
     * The text of a selector around each nesting selector `&` (outside strings, unescaped), and for each `&` whether it
     * is inside parentheses.
     *
     * @return array{0: non-empty-list<string>, 1: list<bool>}
     */
    private function nestingParts(string $selector): array
    {
        if (! str_contains($selector, '&')) {
            return [[$selector], []];
        }

        $parts = $arguments = [];
        $start = $depth = 0;
        $quote = null;
        $length = strlen($selector);

        for ($i = 0; $i < $length; $i++) {
            $char = $selector[$i];

            if ($char === '\\') {
                $i++;
            } elseif ($quote !== null) {
                if ($char === $quote) {
                    $quote = null;
                }
            } elseif ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth = max(0, $depth - 1);
            } elseif ($char === '&') {
                $parts[] = substr($selector, $start, $i - $start);
                $arguments[] = $depth > 0;
                $start = $i + 1;
            }
        }

        $parts[] = substr($selector, $start);

        return [$parts, $arguments];
    }

    /**
     * The selectors of a prelude (selectorList()), each with its specificity.
     *
     * @return list<array{0: string, 1: array{0: int, 1: int, 2: int}}>
     */
    private function weightedSelectors(string $prelude): array
    {
        return array_map(fn (string $selector): array => [$selector, $this->calculateSpecificity($selector)], $this->selectorList($prelude));
    }

    /**
     * The selectors of a prelude, whitespace collapsed; when the list is longer than $limit, only $limit + 1 of them.
     *
     * @return list<string>
     */
    private function selectorList(string $prelude, int $limit = PHP_INT_MAX): array
    {
        $selectors = [];

        foreach ($this->splitTopLevel($prelude, ',', false, $limit) as $selector) {
            $selector = trim(preg_replace('/\s+/', ' ', $selector) ?? $selector);

            if ($selector !== '') {
                $selectors[] = $selector;
            }
        }

        return $selectors;
    }

    /**
     * The stronger of two conditions: 'preference' over 'viewport' over none.
     *
     * @param  'preference'|'viewport'|null  $outer
     * @param  'preference'|'viewport'|null  $inner
     * @return 'preference'|'viewport'|null
     */
    private function strongerCondition(?string $outer, ?string $inner): ?string
    {
        return $outer === 'preference' || $inner === 'preference' ? 'preference' : ($outer ?? $inner);
    }

    /**
     * Elements a rule applies to. Rules are bucketed by their rightmost compound: a lone class is answered by the
     * class map; a selector whose rightmost compound names a class or an id only tests the elements carrying that
     * token, with a reverse (self::/ancestor::/parent::) expression; everything else is one document query.
     *
     * @param  array{class: array<string, list<DOMElement>>, id: array<string, list<DOMElement>>}|null  $tokens  built on first use
     * @return list<DOMElement>
     */
    private function elementsMatching(string $selector, string $expression, ?array &$tokens): array
    {
        if (preg_match('/^\.((?:[\w-]|\\\\.)+)$/', $selector, $m) === 1) {
            return ($tokens ??= $this->elementsByToken())['class'][$this->unescape($m[1])] ?? [];
        }

        $match = $this->matchExpression($selector);

        if ($match === null || $match['bucket'] === null) {
            return $this->document?->query($expression) ?? [];
        }

        [$type, $token] = $match['bucket'];
        $xpath = $this->document->xpath();

        return array_values(array_filter(
            ($tokens ??= $this->elementsByToken())[$type][$token] ?? [],
            fn (DOMElement $element): bool => $xpath->evaluate('boolean('.$match['expression'].')', $element) === true,
        ));
    }

    /** @return array{class: array<string, list<DOMElement>>, id: array<string, list<DOMElement>>} token => elements, in document order */
    private function elementsByToken(): array
    {
        $map = ['class' => [], 'id' => []];

        foreach ($this->document?->query('//*[@class or @id]') ?? [] as $element) {
            foreach (array_unique(preg_split('/[ \t\n\r]+/', $element->getAttribute('class'), -1, PREG_SPLIT_NO_EMPTY) ?: []) as $class) {
                $map['class'][$class][] = $element;
            }

            if ($element->getAttribute('id') !== '') {
                $map['id'][$element->getAttribute('id')][] = $element;
            }
        }

        return $map;
    }

    /**
     * A selector of the supported subset as an expression evaluated with the candidate element as context node
     * (`self::c[ancestor::b[parent::a][1]]` for `a > b c`, see subjectConditions()), plus the bucket of its rightmost
     * compound: its first id, else its first class, else null (also for a chain of more than MAX_WALKED_COMPOUNDS parents,
     * which would nest deeper than libxml's expression parser goes). A list with one argument that can match at rest
     * lends its compound the argument's bucket.
     *
     * @return array{expression: string, bucket: array{0: 'class'|'id', 1: string}|null}|null
     */
    public function matchExpression(string $selector): ?array
    {
        $usage = self::NO_LISTS;
        $compounds = $this->compounds($selector, 0, $usage);
        $subject = $compounds === null ? null : $this->subjectConditions($compounds, 0, $usage);

        if ($subject === null || ! $this->isDecidable($compounds, $usage)) {
            return null;
        }

        $bucket = match (true) {
            ! $usage['lists'] && count($compounds) > self::MAX_WALKED_COMPOUNDS => null, // simpleSelectorToXpath() does not nest it
            isset($subject['tokens']['id']) => ['id', $subject['tokens']['id']],
            isset($subject['tokens']['class']) => ['class', $subject['tokens']['class']],
            default => null,
        };

        return ['expression' => 'self::'.$this->compoundXpath($subject), 'bucket' => $bucket];
    }

    /**
     * Resolve every var(--name[, fallback]) in a value against the root custom properties (fallbacks used for
     * undefined names, nested references followed up to 8 levels). Null when a reference cannot be resolved or
     * the substituted value grows beyond MAX_RESOLVED_LENGTH.
     */
    public function resolveVariables(string $value, int $depth = 0): ?string
    {
        return $this->substitute($value, $depth)[0];
    }

    /**
     * resolveVariables() plus whether the result is approximate: a substituted name is also declared outside the root
     * rules (`.dark { --fg: … }`), so the element may see another value.
     *
     * @return array{0: ?string, 1: bool}
     */
    private function substitute(string $value, int $depth = 0): array
    {
        if (stripos($value, 'var(') === false) {
            return [$value, false];
        }

        if ($depth > 8) {
            return [null, true];
        }

        $properties = $this->customProperties();
        $resolved = '';
        $position = 0;
        $approximate = false;

        while (($start = stripos($value, 'var(', $position)) !== false) {
            $end = $this->closingParenthesis($value, $start + 3);

            if ($end === null) {
                return [null, true];
            }

            $inner = substr($value, $start + 4, $end - $start - 4);
            $parts = $this->splitTopLevel($inner, ',');
            $name = trim($parts[0] ?? '');
            $comma = strpos($inner, ',');
            $fallback = $comma === false ? null : trim(substr($inner, $comma + 1));

            if (isset($this->registeredProperties[$name])) {
                [$replacement, $nested] = $this->registeredOnRoot($name, $depth + 1);

                if ($replacement === null && $fallback !== null) {
                    [$replacement, $fallbackApproximate] = $this->substitute($fallback, $depth + 1);
                    $nested = $nested || $fallbackApproximate;
                }
            } elseif (isset($properties[$name])) {
                [$replacement, $nested] = $this->resolvedProperties[($depth + 1).':'.$name] ??= $this->substitute($properties[$name], $depth + 1);
            } else {
                [$replacement, $nested] = $fallback === null ? [null, true] : $this->substitute($fallback, $depth + 1);
            }

            if (! is_string($replacement)) {
                return [null, true];
            }

            $approximate = $approximate || $nested || isset($this->overriddenProperties[$name]) || isset($this->undecidedRegistrations[$name]);
            $resolved = self::joinTokens(self::joinTokens($resolved, substr($value, $position, $start - $position)), $replacement);
            $position = $end + 1;

            if (strlen($resolved) > self::MAX_RESOLVED_LENGTH) {
                return [null, true];
            }
        }

        $resolved = self::joinTokens($resolved, substr($value, $position));

        return strlen($resolved) > self::MAX_RESOLVED_LENGTH ? [null, true] : [$resolved, $approximate];
    }

    /**
     * Two parts of a value around the edge of a var(), with a space where their text would become one token: a browser
     * substitutes tokens, so `#000` and `0%` stay a colour and its position, and a number and `px` are no length.
     */
    private static function joinTokens(string $before, string $after): string
    {
        $merges = $before !== '' && $after !== '' && preg_match('/[\w#%.\x80-\xff-]/', $before[-1]) === 1 && preg_match('/[\w%(.\x80-\xff-]/', $after[0]) === 1;

        return $before.($merges ? ' ' : '').$after;
    }

    /**
     * Custom properties declared on :root, html or :host by rules of the base cascade (inBaseCascade(); cascade
     * winner), and on <html style>. Names that other rules of the base cascade also declare are recorded as overridden. A
     * registered name (registerProperty()) that is not declared there, or by a CSS-wide keyword, has its initial value.
     *
     * @return array<string, string>
     */
    public function customProperties(): array
    {
        if ($this->customProperties !== null) {
            return $this->customProperties;
        }

        $winners = [];
        $this->overriddenProperties = [];

        foreach ($this->rules as $rule) {
            if (! $this->inBaseCascade($rule)) {
                // A rule behind an undecidable @supports may override any of its names (C5).
                $this->overriddenProperties += $this->undecidedRule($rule) ? array_fill_keys(array_filter(array_keys($rule['properties']), fn ($name): bool => str_starts_with((string) $name, '--')), true) : [];

                continue;
            }

            $root = in_array(strtolower($rule['selector']), self::ROOT_SELECTORS, true);

            foreach ($rule['properties'] as $name => $declaration) {
                if (! str_starts_with($name, '--')) {
                    continue;
                }

                if (! $root) {
                    $this->overriddenProperties[$name] = true;
                } else {
                    $this->keepHeavier($winners, $name, $declaration, $this->cascadeWeight($rule, $declaration['important']));
                }
            }
        }

        $root = $this->document?->root();

        foreach ($root === null ? [] : $this->inlineStyle($root) as $name => $declaration) {
            if (str_starts_with($name, '--')) {
                $this->keepHeavier($winners, $name, $declaration, $this->cascadeWeight(null, $declaration['important']));
            }
        }

        $values = array_map(fn (array $winner) => $winner['declaration']['value'], $winners);

        foreach ($this->registeredProperties as $name => [, $initial]) {
            if ($initial !== null && (! isset($values[$name]) || self::isCssWideKeyword($values[$name]))) {
                $values[$name] = $initial;
            }
        }

        return $this->customProperties = $values;
    }

    /**
     * Computed value of the custom property $name on the element: the element's cascaded declaration (matching rules,
     * then its style attribute), else the parent's value, up to the root; :host declarations count for the root.
     * var() references inside the value are substituted where the winning declaration sits, as in the CSS computed
     * value. Null when the property is undefined, `initial` (the guaranteed-invalid value), invalid at computed-value
     * time (a reference without value or fallback, a cycle) or beyond a limit (nesting deeper than 8 levels,
     * MAX_VAR_REFERENCES, the cache budget). A name registered by @property (registerProperty()) has its initial value
     * instead of being undefined, inherits only when it is registered to, and counts as `unset` where it is invalid; with
     * the syntax `*` an invalid value stays undefined.
     */
    public function customProperty(DOMElement $element, string $name): ?string
    {
        $value = $this->customPropertyValue($element, $this->nodeKey($element), $name, 1)[0];

        return is_string($value) ? $value : null;
    }

    /**
     * Substitute every var(--name[, fallback]) in a value with the element's custom properties (customProperty()). The
     * fallback is used when the property is undefined, `initial` or invalid at computed-value time (approximate for a
     * cycle). Approximate where a rule whose selector cannot be evaluated could win the element's cascade for a
     * substituted name, or the element inherits from such an element. [null, true] when a reference cannot be
     * resolved: undefined without a fallback, a cycle without a fallback, nesting deeper than 8 levels, more than
     * MAX_VAR_REFERENCES references in one value, a result longer than MAX_RESOLVED_LENGTH, or a full cache.
     *
     * @return array{0: ?string, 1: bool}
     */
    public function substituteFor(DOMElement $element, string $value): array
    {
        return $this->substituteValue($element, $this->nodeKey($element), $value);
    }

    /**
     * substituteFor() with the element's node key.
     *
     * @return array{0: ?string, 1: bool}
     */
    private function substituteValue(DOMElement $element, string $key, string $value): array
    {
        [$resolved, $approximate] = $this->substituteIn($element, $key, $value, 0);

        return is_string($resolved) ? [$resolved, $approximate] : [null, true];
    }

    /**
     * Substitute the var() references of a value at nesting depth $depth in the element's context.
     *
     * @return array{0: string|null|false, 1: bool} the value (null: invalid at computed-value time, false: a limit
     *                                              was hit) and whether it is approximate
     */
    private function substituteIn(DOMElement $element, string $key, string $value, int $depth): array
    {
        if (stripos($value, 'var(') === false) {
            return [$value, false];
        }

        if ($depth > self::MAX_VAR_DEPTH) {
            return [false, true];
        }

        $resolved = '';
        $position = 0;
        $approximate = false;
        $references = 0;

        while (($start = stripos($value, 'var(', $position)) !== false) {
            $end = $this->closingParenthesis($value, $start + 3);

            if (++$references > self::MAX_VAR_REFERENCES || $end === null) {
                return [false, true];
            }

            $inner = substr($value, $start + 4, $end - $start - 4);
            $comma = strpos($inner, ',');
            $name = trim($comma === false ? $inner : substr($inner, 0, $comma));
            $fallback = $comma === false ? null : trim(substr($inner, $comma + 1));

            if (! str_starts_with($name, '--')) {
                return [false, true]; // invalid var(): the browser drops the declaration
            }

            [$replacement, $nested] = $this->customPropertyValue($element, $key, $name, $depth + 1);
            $nested = $nested || isset($this->undecidedRegistrations[$name]);

            if ($replacement === null && $fallback !== null) {
                [$replacement, $fallbackApproximate] = $this->substituteIn($element, $key, $fallback, $depth + 1);
                $nested = $nested || $fallbackApproximate;
            }

            if (! is_string($replacement)) {
                return [$replacement, $replacement === false || $approximate || $nested];
            }

            $approximate = $approximate || $nested;
            $resolved = self::joinTokens(self::joinTokens($resolved, substr($value, $position, $start - $position)), $replacement);
            $position = $end + 1;

            if (strlen($resolved) > self::MAX_RESOLVED_LENGTH) {
                return [false, true];
            }
        }

        $resolved = self::joinTokens($resolved, substr($value, $position));

        return strlen($resolved) > self::MAX_RESOLVED_LENGTH ? [false, true] : [$resolved, $approximate];
    }

    /**
     * The custom property $name on the element, its value substituted at nesting depth $depth. Names declared nowhere
     * are undefined at once. Names every element may declare are looked up from the element itself, other names from
     * the nearest owner (an element whose own rules, maybe rules or style attribute declare custom properties) upwards,
     * so elements that merely inherit add no cache entries. The result is cached at every element visited, keyed by
     * compact ids; a lookup that would grow the cache beyond MAX_CACHED_CUSTOM_PROPERTIES entries or
     * MAX_CACHED_CUSTOM_PROPERTY_BYTES is unresolvable. A registered name without inheritance is looked up on the element
     * itself and follows only `inherit` to the parent: an element that is no owner has the initial value, without an entry.
     *
     * @return array{0: string|null|false, 1: bool} value (null: undefined, `initial` or invalid at computed-value time,
     *                                              false: unresolvable) and whether it is approximate
     */
    private function customPropertyValue(DOMElement $element, string $key, string $name, int $depth): array
    {
        $this->prepareCustomProperties();
        [$inherits, $initial, $typed] = $this->registeredProperties[$name] ?? [true, null, false];

        if (! isset($this->declaredNames[$name])) {
            return [$initial, false];
        }

        $universal = isset($this->universalNames[$name]);

        // The root goes on: :host declarations count for it.
        if (! $inherits && ! $universal && ! isset($this->customOwners[$key]) && $element->parentNode instanceof DOMElement) {
            return [$initial, false];
        }

        $id = $universal || ! $inherits ? $this->elementId($element, $key) : $this->nearestOwner($element, $key);
        $suffix = ':'.$depth.':'.$this->nameId($name);
        $inheriting = []; // cache slots of the visited elements that take the value of the next one, with their own uncertainty
        $result = null;

        while ($id !== 0) {
            [$node, $nodeKey] = $this->elements[$id];
            $slot = 'i'.$id.$suffix;

            if (array_key_exists($slot, $this->customPropertyCache)) {
                $result = [$this->customPropertyCache[$slot], isset($this->approximateProperties[$slot])];

                break;
            }

            [$raw, $maybe] = $this->ownCustomProperty($node, $nodeKey, $name);
            $keyword = $raw === null ? null : strtolower(trim($raw));
            $maybe = $maybe || $keyword === 'revert-layer';

            if ($raw !== null && ! in_array($keyword, self::INHERITING_KEYWORDS, true)) {
                [$value, $nested] = $keyword === 'initial' ? [$initial, false] : $this->declaredCustomProperty($node, $nodeKey, $id, $name, $raw, $depth);
                $maybe = $maybe || $nested;

                if ($value === null && $typed && $keyword !== 'initial') {
                    $keyword = 'unset'; // invalid at computed-value time
                } elseif ($keyword !== 'initial' && is_string($value) && self::isCssWideKeyword($value)) {
                    $keyword = strtolower(trim($value)); // from the fallback of a var()
                    $value = $initial;
                    $maybe = $maybe || $keyword === 'revert-layer';
                }

                if (! in_array($keyword, self::INHERITING_KEYWORDS, true)) {
                    $result = [$value, $maybe];

                    break;
                }
            }

            // The root inherits the initial value; without an own declaration rootCustomProperty() decides (:host).
            if ($node->parentNode instanceof DOMElement ? ! $inherits && $keyword !== 'inherit' : $keyword !== null) {
                $result = [$initial, $maybe];

                break;
            }

            if ($this->cacheIsFull()) {
                return [false, true];
            }

            $inheriting[] = [$slot, $maybe];
            $id = $universal || ! $inherits ? $this->parentId($id) : $this->nextOwner($id);
        }

        [$value, $approximate] = $result ?? $this->rootCustomProperty($name, $depth);

        for ($i = count($inheriting) - 1; $i >= 0; $i--) {
            [$slot, $uncertain] = $inheriting[$i];
            $approximate = $approximate || $uncertain;

            if (! $this->remember($slot, $value, $approximate)) {
                return [false, true];
            }
        }

        return [$value, $approximate];
    }

    /**
     * The element's own cascaded declaration of $name among its matching rules (as in declarationsFor()) and its style
     * attribute, and whether a maybe rule covering the element declares $name with more weight; for a registered name only
     * one that comes to another value (registeredOutcome()).
     *
     * @return array{0: ?string, 1: bool}
     */
    private function ownCustomProperty(DOMElement $element, string $key, string $name): array
    {
        $declarers = $this->declarers[$name] ?? [];
        $value = $weight = null;
        $maybe = false;
        $registered = isset($this->registeredProperties[$name]);
        $definite = [
            ...$this->declaring($this->index[$key] ?? [], $declarers),
            ...$this->declaring($this->customIndex[$key] ?? [], $declarers),
            ...$this->universalDeclarers[$name] ?? [],
        ];

        foreach ($definite as $position) {
            $candidate = $this->declarationWeight($position, $name);

            if ($candidate !== null && ($weight === null || $candidate > $weight)) {
                [$value, $weight] = [$this->rules[$position]['properties'][$name]['value'], $candidate];
            }
        }

        $inline = $this->inlineCustomProperties[$key][$name] ?? null;

        $inlineWeight = $inline === null ? null : $this->cascadeWeight(null, $inline['important']);

        if ($inline !== null && ($weight === null || $inlineWeight > $weight)) {
            [$value, $weight] = [$inline['value'], $inlineWeight];
        }

        foreach ([...$this->declaring($this->maybeIndex[$key] ?? [], $declarers), ...$this->universalMaybe[$name] ?? []] as $position) {
            $candidate = $this->declarationWeight($position, $name);

            if ($candidate !== null && ($weight === null || $candidate > $weight)
                && (! $registered || $this->registeredOutcome($name, $this->rules[$position]['properties'][$name]['value']) !== $this->registeredOutcome($name, $value))) {
                $maybe = true;

                break;
            }
        }

        return [$value, $maybe];
    }

    /**
     * What a declaration of a registered name (null: none) comes to, in a form that compares equal for the same outcome on
     * the same element: `initial` also for the text of the initial value, for `unset` and for no declaration when the name
     * does not inherit; `inherit` for these two when it does. Tailwind v4 repeats its registrations as declarations for
     * browsers without @property, behind an @supports condition the parser cannot decide: they change nothing.
     */
    private function registeredOutcome(string $name, ?string $raw): string
    {
        [$inherits, $initial] = $this->registeredProperties[$name];
        $raw = trim($raw ?? 'unset');
        $keyword = strtolower($raw);

        return match (true) {
            $keyword === 'unset' || $keyword === 'revert' => $inherits ? 'inherit' : 'initial',
            $keyword === 'initial' || $keyword === 'inherit' => $keyword,
            default => $raw === $initial ? 'initial' : $raw,
        };
    }

    /** @return list<int>|null cascade weight of the rule's declaration of $name, null when it does not declare it */
    private function declarationWeight(int $position, string $name): ?array
    {
        $rule = $this->rules[$position];
        $declaration = $rule['properties'][$name] ?? null;

        return $declaration === null ? null : $this->cascadeWeight($rule, $declaration['important']);
    }

    /**
     * The element's rule positions that may declare the name: binary search of the declarers when they are few, else all
     * positions (the caller checks each declaration). Both lists are ascending.
     *
     * @param  list<int>  $positions
     * @param  list<int>  $declarers
     * @return list<int>
     */
    private function declaring(array $positions, array $declarers): array
    {
        if ($positions === [] || $declarers === []) {
            return [];
        }

        if (count($declarers) * 8 >= count($positions)) {
            return $positions;
        }

        $found = [];

        foreach ($declarers as $position) {
            for ($low = 0, $high = count($positions) - 1; $low <= $high;) {
                $middle = ($low + $high) >> 1;

                if ($positions[$middle] === $position) {
                    $found[] = $position;

                    break;
                }

                [$low, $high] = $positions[$middle] < $position ? [$middle + 1, $high] : [$low, $middle - 1];
            }
        }

        return $found;
    }

    /**
     * A declared custom property value with its var() references substituted in the declaring element's context;
     * $id names the declaring element in the cache and the cycle guard (-1: the root custom properties).
     *
     * @return array{0: string|null|false, 1: bool}
     */
    private function declaredCustomProperty(DOMElement $element, string $key, int $id, string $name, string $raw, int $depth): array
    {
        if (stripos($raw, 'var(') === false) {
            return [$raw, false];
        }

        $nameId = $this->nameId($name);
        $slot = 'd'.$id.':'.$depth.':'.$nameId;

        if (array_key_exists($slot, $this->customPropertyCache)) {
            return [$this->customPropertyCache[$slot], isset($this->approximateProperties[$slot])];
        }

        $guard = $id.':'.$nameId;

        if (isset($this->computingProperties[$guard])) {
            $this->computingProperties[$guard] = false;

            return [null, true]; // a cycle: invalid at computed-value time
        }

        if ($this->cacheIsFull()) {
            return [false, true];
        }

        $this->computingProperties[$guard] = true;
        [$value, $approximate] = $this->substituteIn($element, $key, $raw, $depth);

        if (! $this->computingProperties[$guard] && isset($this->registeredProperties[$name])) {
            $value = null; // also when a fallback or an initial value inside the cycle gave it one
        }

        unset($this->computingProperties[$guard]);

        return $this->remember($slot, $value, $approximate) ? [$value, $approximate] : [false, true];
    }

    /**
     * $name when no element declares it: the root custom properties (customProperties()), which add :host
     * declarations and :root rules beyond the index budget, substituted in the document element's context. The initial
     * value of a registered name where it has none.
     *
     * @return array{0: string|null|false, 1: bool}
     */
    private function rootCustomProperty(string $name, int $depth): array
    {
        $raw = $this->customProperties()[$name] ?? null;
        [, $initial, $typed] = $this->registeredProperties[$name] ?? [true, null, false];
        [$root, $rootKey] = $this->rootContext();

        if ($raw === null || $root === null || self::isCssWideKeyword($raw)) {
            return [$initial, false];
        }

        [$value, $approximate] = $this->declaredCustomProperty($root, $rootKey, -1, $name, $raw, $depth);

        return [($value === null && $typed) || (is_string($value) && self::isCssWideKeyword($value)) ? $initial : $value, $approximate];
    }

    /**
     * A registered name on the document element for the root-only substitute(): the value the element lookup gives it.
     *
     * @return array{0: string|null|false, 1: bool}
     */
    private function registeredOnRoot(string $name, int $depth): array
    {
        [$root, $rootKey] = $this->rootContext();

        return $root === null ? [$this->registeredProperties[$name][1], false] : $this->customPropertyValue($root, $rootKey, $name, $depth);
    }

    /** @return array{0: ?DOMElement, 1: string} the document element and its node path */
    private function rootContext(): array
    {
        $root = $this->document?->root();

        return $this->rootContext ??= [$root, $root === null ? '' : $this->nodeKey($root)];
    }

    /** Store a cache entry within MAX_CACHED_CUSTOM_PROPERTIES and MAX_CACHED_CUSTOM_PROPERTY_BYTES; false when it does not fit. */
    private function remember(string $slot, string|null|false $value, bool $approximate): bool
    {
        $length = is_string($value) ? strlen($value) : 0;
        // A string longer than 2048 bytes takes whole 4 KB allocator pages, its 24-byte header and terminator included.
        $bytes = strlen($slot) + ($length > 2048 ? (int) ceil(($length + 25) / 4096) * 4096 : $length) + self::CACHE_ENTRY_BYTES;

        if (count($this->customPropertyCache) >= self::MAX_CACHED_CUSTOM_PROPERTIES || $this->cachedBytes + $bytes > self::MAX_CACHED_CUSTOM_PROPERTY_BYTES) {
            return false;
        }

        $this->customPropertyCache[$slot] = $value;
        $this->cachedBytes += $bytes;

        if ($approximate) {
            $this->approximateProperties[$slot] = true;
        }

        return true;
    }

    private function cacheIsFull(): bool
    {
        return count($this->customPropertyCache) >= self::MAX_CACHED_CUSTOM_PROPERTIES || $this->cachedBytes >= self::MAX_CACHED_CUSTOM_PROPERTY_BYTES;
    }

    /** Collect the declared names and their rules, the style-attribute custom properties and the names every element may declare (once per parse). */
    private function prepareCustomProperties(): void
    {
        if ($this->declaredNames !== null) {
            return;
        }

        $this->buildIndex();
        $names = [];

        foreach ($this->rules as $position => $rule) {
            // The names of the maybe rules behind an undecidable @supports count too: they may be the only declarations (C5).
            foreach ($this->inBaseCascade($rule) || $this->undecidedRule($rule) ? $rule['properties'] : [] as $name => $declaration) {
                if (str_starts_with((string) $name, '--')) {
                    $names[$name] = true;
                    $this->declarers[$name][] = $position;
                }
            }
        }

        foreach ($this->document?->query('//*[contains(@style, "--")]') ?? [] as $element) {
            $properties = array_filter($this->parseProperties($element->getAttribute('style')), fn (string $name): bool => str_starts_with($name, '--'), ARRAY_FILTER_USE_KEY);

            if ($properties !== []) {
                $key = $this->nodeKey($element);
                $this->inlineCustomProperties[$key] = $properties;
                $this->customOwners[$key] = true;
                $names += array_fill_keys(array_keys($properties), true);
            }
        }

        $winners = [];

        foreach ($this->universalRules as $position) {
            foreach ($this->rules[$position]['properties'] as $name => $declaration) {
                if (str_starts_with((string) $name, '--')) {
                    $this->keepHeavier($winners, $name, $declaration, $this->declarationWeight($position, $name));
                }
            }
        }

        foreach ($winners as $name => ['declaration' => ['value' => $value, 'important' => $important], 'weight' => $weight]) {
            $keyword = strtolower(trim($value));

            // A universal inherit is the same as no declaration, except where it outweighs one and for a name registered without inheritance.
            if ($important || ! in_array($keyword, self::INHERITING_KEYWORDS, true) || ($keyword === 'inherit' && ! ($this->registeredProperties[$name][0] ?? true))) {
                $this->universalNames[$name] = true;

                continue;
            }

            foreach ($this->declarers[$name] as $position) {
                if ($this->declarationWeight($position, $name) < $weight) {
                    $this->universalNames[$name] = true;

                    break;
                }
            }
        }

        foreach (['universalDeclarers' => $this->universalCustomRules, 'universalMaybe' => $this->universalMaybeRules] as $map => $positions) {
            foreach ($positions as $position) {
                foreach ($this->rules[$position]['properties'] as $name => $declaration) {
                    if (str_starts_with((string) $name, '--')) {
                        $this->{$map}[$name][] = $position;
                    }
                }
            }
        }

        $this->universalNames += array_fill_keys(array_keys($this->universalMaybe), true);
        $this->declaredNames = $names;
    }

    /** Compact id of an element the lookups visit, assigned on first use. */
    private function elementId(DOMElement $element, string $key): int
    {
        if (! isset($this->elementIds[$key])) {
            $this->elementIds[$key] = count($this->elements) + 1;
            $this->elements[$this->elementIds[$key]] = [$element, $key, null, null];
        }

        return $this->elementIds[$key];
    }

    private function nameId(string $name): int
    {
        return $this->nameIds[$name] ??= count($this->nameIds) + 1;
    }

    /** Id of the nearest custom-property owner, the element itself or an ancestor; 0 for none. One entry per element. */
    private function nearestOwner(DOMElement $element, string $key): int
    {
        $pending = [];
        $node = $element;
        $nodeKey = $key;

        while (true) {
            if (isset($this->ownerOf[$nodeKey])) {
                $owner = $this->ownerOf[$nodeKey];

                break;
            }

            $pending[] = $nodeKey;

            if (isset($this->customOwners[$nodeKey])) {
                $owner = $this->elementId($node, $nodeKey);

                break;
            }

            $parent = $node->parentNode;

            if (! $parent instanceof DOMElement) {
                $owner = 0;

                break;
            }

            $node = $parent;
            $nodeKey = $this->nodeKey($parent);
        }

        foreach ($pending as $pendingKey) {
            $this->ownerOf[$pendingKey] = $owner;
        }

        return $owner;
    }

    /** The owner above an owner; 0 for none. */
    private function nextOwner(int $id): int
    {
        if ($this->elements[$id][2] === null) {
            $parent = $this->elements[$id][0]->parentNode;
            $this->elements[$id][2] = $parent instanceof DOMElement ? $this->nearestOwner($parent, $this->nodeKey($parent)) : 0;
        }

        return $this->elements[$id][2];
    }

    /** The parent of a visited element; 0 for none. */
    private function parentId(int $id): int
    {
        if ($this->elements[$id][3] === null) {
            $parent = $this->elements[$id][0]->parentNode;
            $this->elements[$id][3] = $parent instanceof DOMElement ? $this->elementId($parent, $this->nodeKey($parent)) : 0;
        }

        return $this->elements[$id][3];
    }

    /**
     * Whether a rule takes part in the base cascade, which declarationsFor(), the custom properties (per element and the
     * root map) and the index budgets share: every rule except those behind a user-preference media query (dark mode,
     * forced colours, …: another theme, not the default one) and those behind an undecidable @supports condition (maybe
     * rules, see undecidedRule()). Rules behind other media features, behind a true @supports condition and behind a
     * container query count as if their condition held.
     *
     * @param  array{condition?: 'preference'|'viewport'|null, maybe?: bool}  $rule
     */
    private function inBaseCascade(array $rule): bool
    {
        return ($rule['condition'] ?? null) !== 'preference' && ! ($rule['maybe'] ?? false);
    }

    /**
     * Whether a rule sits behind an undecidable @supports condition and outside a preference media query: it may apply
     * at rest, so it is a maybe rule (indexMaybeRule()) whatever its selector.
     *
     * @param  array{condition?: 'preference'|'viewport'|null, maybe?: bool}  $rule
     */
    private function undecidedRule(array $rule): bool
    {
        return ($rule['maybe'] ?? false) && ($rule['condition'] ?? null) !== 'preference';
    }

    /** @param  array{properties: array<string, array{value: string, important: bool}>}  $rule */
    private function declaresCustomProperties(array $rule): bool
    {
        foreach ($rule['properties'] as $name => $declaration) {
            if (str_starts_with((string) $name, '--')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Index the matches of a custom-property-only or maybe rule within its entry budget: MAX_CUSTOM_INDEX_ENTRIES for a
     * rule with custom properties ($custom; its elements become custom-property owners), else MAX_MAYBE_INDEX_ENTRIES. A
     * rule that does not fit is skipped, marks the index truncated and fills its budget, so later rules of that budget
     * are skipped before any matching. Node paths are computed once per element ($keys keeps the element alive, so its
     * object id stays unique).
     *
     * @param  'customIndex'|'maybeIndex'  $map
     * @param  list<DOMElement>  $elements
     * @param  array<int, array{0: DOMElement, 1: string}>  $keys
     */
    private function indexCustomMatches(string $map, int $position, array $elements, array &$keys, bool $custom = true): void
    {
        [$entries, $limit] = $custom ? ['customIndexEntries', self::MAX_CUSTOM_INDEX_ENTRIES] : ['maybeIndexEntries', self::MAX_MAYBE_INDEX_ENTRIES];

        if ($limit < $this->{$entries} + count($elements)) {
            $this->truncated = true;
            $this->{$entries} = $limit; // full: later rules of this budget are skipped unmatched

            return;
        }

        $this->{$entries} += count($elements);

        foreach ($elements as $element) {
            $key = ($keys[spl_object_id($element)] ??= [$element, $this->nodeKey($element)])[1];
            $this->{$map}[$key][] = $position;

            if ($custom) {
                $this->customOwners[$key] = true;
            }
        }
    }

    /**
     * Index a rule whose selector cannot be evaluated and that declares custom properties ($custom), MAYBE_PROPERTIES,
     * CLIPPING_PROPERTIES or HIDING_PROPERTIES as a "maybe" rule: it covers the elements matched by the supported simple selectors of its
     * rightmost compound, looking into :is() and :where() arguments (every element when nothing is left). Left out:
     * pseudo-element rules, which never style the element itself; selectors with a user-action state outside parentheses
     * (:hover, :focus, …), which never match the base state that is measured; and :host, which resolves through the root
     * custom properties. Its entries count against the budget of indexCustomMatches(). A rule whose selector can be
     * evaluated but whose @supports condition cannot ($expression: the XPath of $selector) covers exactly the elements it matches.
     *
     * @param  array{selector: string, properties: array<string, array{value: string, important: bool}>}  $rule
     * @param  array{class: array<string, list<DOMElement>>, id: array<string, list<DOMElement>>}|null  $tokens
     * @param  array<int, array{0: DOMElement, 1: string}>  $keys
     */
    private function indexMaybeRule(int $position, array $rule, bool $custom, ?array &$tokens, array &$keys, ?string $expression = null, ?string $selector = null): void
    {
        if ($expression !== null) {
            if ($custom ? $this->customIndexEntries >= self::MAX_CUSTOM_INDEX_ENTRIES : $this->maybeIndexEntries >= self::MAX_MAYBE_INDEX_ENTRIES) {
                $this->truncated = true;
            } elseif ($expression === '//*') {
                $this->universalMaybeRules[] = $position;
            } else {
                $this->indexCustomMatches('maybeIndex', $position, $this->elementsMatching($selector ?? $rule['selector'], $expression, $tokens), $keys, $custom);
            }

            return;
        }

        $selector = $rule['selector'];

        if (in_array(strtolower($selector), self::ROOT_SELECTORS, true)
            || str_contains($selector, '::')
            || preg_match('/:(?:before|after|first-line|first-letter)(?![\w-])/i', $selector) === 1
            || $this->hasUserActionState($selector)) {
            return;
        }

        if ($custom ? $this->customIndexEntries >= self::MAX_CUSTOM_INDEX_ENTRIES : $this->maybeIndexEntries >= self::MAX_MAYBE_INDEX_ENTRIES) {
            $this->truncated = true;

            return;
        }

        $elements = [];

        foreach ($this->reducedRightmostCompound($selector) as $compound) {
            $expression = $compound === '' ? null : $this->simpleSelectorToXpath($compound);

            if ($expression === null || $expression === '//*') {
                $this->universalMaybeRules[] = $position;

                return;
            }

            foreach ($this->elementsMatching($compound, $expression, $tokens) as $element) {
                $elements[spl_object_id($element)] = $element;
            }
        }

        $this->indexCustomMatches('maybeIndex', $position, array_values($elements), $keys, $custom);
    }

    /** @param  array{properties: array<string, array{value: string, important: bool}>}  $rule */
    private function declaresMaybeProperties(array $rule): bool
    {
        foreach ($rule['properties'] as $name => $declaration) {
            if (isset(self::MAYBE_PROPERTIES[$name]) || isset(self::CLIPPING_PROPERTIES[$name]) || isset(self::HIDING_PROPERTIES[$name])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a selector provably matches no element of the document (R10): a required compound names a class or an id
     * that no element carries (compared ASCII case-insensitively, as in quirks mode), an attribute selector whose
     * attribute no element carries (attributeNameAt(), I2), or needs a pseudo-class of STATE_ATTRIBUTES that no element
     * can match (R12). Beyond MAX_DOCUMENT_TOKENS every selector may match. Required are the compounds of the selector itself and
     * of the argument lists of :is(), :where(), :matches(), :-webkit-any(), :-moz-any() and :has(), a list counting only
     * when every argument cannot match; the arguments of :not() and of every other function never count. Lists nested
     * deeper than MAX_MATCH_NESTING may match. One escape-aware scan per nesting level, without backtracking.
     */
    public function cannotMatch(string $selector, int $nesting = 0): bool
    {
        $tokens = $this->documentTokens();

        if ($tokens['all']) {
            return false;
        }

        $length = strlen($selector);

        for ($i = 0; $i < $length; $i++) {
            $char = $selector[$i];

            if ($char === '\\') {
                $i++;
            } elseif ($char === '"' || $char === "'") {
                return false; // a string outside brackets and parentheses: not a selector this scan reads
            } elseif ($char === '[' || $char === '(') {
                $end = $char === '[' ? $this->closingBracket($selector, $i, true) : $this->closingParenthesis($selector, $i, true);

                if ($end === null) {
                    return false;
                }

                if ($char === '[' && ($name = $this->attributeNameAt($selector, $i + 1, $end)) !== null && ! isset($tokens['attribute'][$name])) {
                    return true;
                }

                $i = $end;
            } elseif ($char === '.' || $char === '#') {
                $name = $this->identifierAt($selector, $i + 1, $end);

                if ($name !== '' && ! isset($tokens[$char === '.' ? 'class' : 'id'][$name])) {
                    return true;
                }

                $i = $end - 1;
            } elseif ($char === ':') {
                $pseudoElement = ($selector[$i + 1] ?? '') === ':';
                $name = $this->identifierAt($selector, $i + ($pseudoElement ? 2 : 1), $end);
                $i = $end - 1;

                if (($selector[$end] ?? '') === '(') {
                    $close = $this->closingParenthesis($selector, $end, true);

                    if ($close === null) {
                        return false;
                    }

                    if (! $pseudoElement && $nesting < self::MAX_MATCH_NESTING && ($name === 'has' || in_array($name, self::MATCHES_ANY, true))
                        && $this->listCannotMatch(substr($selector, $end + 1, $close - $end - 1), $nesting + 1)) {
                        return true;
                    }

                    $i = $close;
                } elseif (! $pseudoElement && isset(self::STATE_ATTRIBUTES[$name]) && ! $tokens[$name]) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The attribute name of the attribute selector whose content runs from $from to the `]` at $close (I2): an
     * identifier (identifierAt(), lower-cased: HTML attribute names are ASCII case-insensitive) followed by the `]` or a
     * matcher (`=`, `~=`, `|=`, `^=`, `$=`, `*=`). Null for a namespace prefix (`*|a`, `|a`, `ns|a`), a name with a colon
     * and anything else this scan does not read: such a selector may match.
     */
    private function attributeNameAt(string $selector, int $from, int $close): ?string
    {
        $name = $this->identifierAt($selector, $from + strspn($selector, " \t\n\r\f", $from), $after);

        if ($name === '' || str_contains($name, ':') || $after > $close) {
            return null;
        }

        $after += strspn($selector, " \t\n\r\f", $after);
        $next = $selector[$after] ?? '';

        if ($after === $close || $next === '=' || (str_contains('~|^$*', $next) && ($selector[$after + 1] ?? '') === '=')) {
            return $name;
        }

        return null;
    }

    /** Whether no selector of a comma-separated list can match (cannotMatch()); an unclosed string or bracket may match. */
    private function listCannotMatch(string $list, int $nesting): bool
    {
        $start = $depth = 0;
        $quote = null;
        $length = strlen($list);

        for ($i = 0; $i < $length; $i++) {
            $char = $list[$i];

            if ($char === '\\') {
                $i++;
            } elseif ($quote !== null) {
                $quote = $char === $quote ? null : $quote;
            } elseif ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '(' || $char === '[') {
                $depth++;
            } elseif ($char === ')' || $char === ']') {
                $depth = max(0, $depth - 1);
            } elseif ($char === ',' && $depth === 0) {
                if (! $this->cannotMatch(substr($list, $start, $i - $start), $nesting)) {
                    return false;
                }

                $start = $i + 1;
            }
        }

        return $quote === null && $depth === 0 && $this->cannotMatch(substr($list, $start), $nesting);
    }

    /**
     * The CSS identifier from $position (name characters, non-ASCII and escapes, hex escapes with their optional
     * whitespace), unescaped and ASCII lower-cased; $end is the offset after it.
     */
    private function identifierAt(string $value, int $position, ?int &$end): string
    {
        $name = '';
        $length = strlen($value);

        while ($position < $length) {
            $char = $value[$position];

            if ($char === '\\') {
                if (preg_match('/[0-9a-fA-F]{1,6}/A', $value, $m, 0, $position + 1) === 1) {
                    $code = (int) hexdec($m[0]);
                    $position += 1 + strlen($m[0]);
                    $position += isset($value[$position]) && str_contains(" \t\n\r\f", $value[$position]) ? 1 : 0;
                    $name .= $code === 0 || $code > 0x10FFFF || ($code >= 0xD800 && $code <= 0xDFFF) ? "\u{FFFD}" : mb_chr($code, 'UTF-8');
                } else {
                    $name .= $value[$position + 1] ?? '';
                    $position += 2;
                }
            } elseif (ctype_alnum($char) || $char === '-' || $char === '_' || ord($char) >= 0x80) {
                $name .= $char;
                $position++;
            } else {
                break;
            }
        }

        $end = min($position, $length);

        return strtolower($name);
    }

    /**
     * Once per parse: the class names, ids and attribute names of the document (ASCII lower-cased) and, per
     * STATE_ATTRIBUTES pseudo-class, whether an element may match it. Beyond MAX_DOCUMENT_TOKENS distinct names `all` is
     * set and nothing else is kept.
     *
     * @return array{class: array<string, true>, id: array<string, true>, attribute: array<string, true>, all: bool, checked?: bool, disabled?: bool, placeholder-shown?: bool, required?: bool}
     */
    private function documentTokens(): array
    {
        if ($this->documentTokens !== null) {
            return $this->documentTokens;
        }

        $tokens = ['class' => [], 'id' => [], 'attribute' => [], 'all' => false];
        $everything = ['class' => [], 'id' => [], 'attribute' => [], 'all' => true]; // too many to keep: everything may match

        foreach ($this->document?->query('//*[@class or @id]') ?? [] as $element) {
            $tokens['class'] += array_fill_keys(preg_split('/[ \t\n\r\f]++/', strtolower($element->getAttribute('class')), -1, PREG_SPLIT_NO_EMPTY) ?: [], true);

            if ($element->getAttribute('id') !== '') {
                $tokens['id'][strtolower($element->getAttribute('id'))] = true;
            }

            if (count($tokens['class']) + count($tokens['id']) > self::MAX_DOCUMENT_TOKENS) {
                return $this->documentTokens = $everything;
            }
        }

        $xpath = $this->document?->xpath();

        foreach ($xpath?->query('//@*') ?: [] as $attribute) {
            // The qualified and the local name: a selector names either, and a name too many only keeps a rule.
            $tokens['attribute'][strtolower($attribute->nodeName)] = true;
            $tokens['attribute'][strtolower((string) $attribute->localName)] = true;

            if (count($tokens['class']) + count($tokens['id']) + count($tokens['attribute']) > self::MAX_DOCUMENT_TOKENS) {
                return $this->documentTokens = $everything;
            }
        }

        foreach (self::STATE_ATTRIBUTES as $state => $test) {
            $tokens[$state] = $xpath?->evaluate('boolean(//*['.$test.'])') === true;
        }

        return $this->documentTokens = $tokens;
    }

    /** Whether the selector needs a user-action state outside parentheses and brackets (it never matches at rest). */
    private function hasUserActionState(string $selector): bool
    {
        return $this->hasPseudo($selector, self::USER_ACTION_STATE);
    }

    /** Whether a pseudo-class or pseudo-element matching $pattern stands outside strings, escapes and (unless $nested) parentheses and brackets. */
    private function hasPseudo(string $selector, string $pattern, bool $nested = false): bool
    {
        $depth = 0;
        $quote = null;
        $length = strlen($selector);

        for ($i = 0; $i < $length; $i++) {
            $char = $selector[$i];

            if ($char === '\\') {
                $i++;
            } elseif ($quote !== null) {
                $quote = $char === $quote ? null : $quote;
            } elseif ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '(' || $char === '[') {
                $depth++;
            } elseif ($char === ')' || $char === ']') {
                $depth = max(0, $depth - 1);
            } elseif ($char === ':' && ($nested || $depth === 0) && preg_match($pattern, $selector, $m, 0, $i) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The rightmost compound of a selector reduced to the simple selectors the parser supports (type, class, id,
     * attribute, :root, :first-child, :last-child, :link, :not(compound)), as alternatives: :is() and :where()
     * contribute the reduced rightmost compound of each argument. [''] (every element) when an alternative is empty,
     * the compound is longer than MAX_REDUCED_COMPOUND_BYTES, the nesting is deeper than 4 levels, a list has more than
     * 16 arguments or there would be more than 16 alternatives (checked while they are built); [] when none can match at
     * rest.
     *
     * @return list<string>
     */
    private function reducedRightmostCompound(string $selector, int $nesting = 0): array
    {
        $start = 0;
        $depth = 0;
        $quote = null;
        $length = strlen($selector);

        for ($i = 0; $i < $length; $i++) {
            $char = $selector[$i];

            if ($quote !== null) {
                if ($char === '\\') {
                    $i++;
                } elseif ($char === $quote) {
                    $quote = null;
                }
            } elseif ($char === '\\') {
                $i++;
            } elseif ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '(' || $char === '[') {
                $depth++;
            } elseif ($char === ')' || $char === ']') {
                $depth = max(0, $depth - 1);
            } elseif ($depth === 0 && ($char === '>' || $char === '+' || $char === '~' || ctype_space($char))) {
                $start = $i + 1;
            }
        }

        $compound = substr($selector, $start);
        $length = strlen($compound);

        if ($length > self::MAX_REDUCED_COMPOUND_BYTES) {
            return [''];
        }

        $type = preg_match('/[a-zA-Z][a-zA-Z0-9-]*|\*/A', $compound, $m) === 1 ? $m[0] : '';
        $position = strlen($type);
        $alternatives = [[$type === '*' ? '' : strtolower($type), '']]; // [type, simple selectors]

        while ($position < $length) {
            $begin = $position;
            $char = $compound[$position];
            $arguments = null;

            if (($char === '.' || $char === '#') && preg_match('/'.self::IDENTIFIER.'/A', $compound, $m, 0, $position + 1) === 1) {
                $position += 1 + strlen($m[0]);
            } elseif ($char === '[' && ($end = $this->closingBracket($compound, $position)) !== null) {
                $position = $end + 1;
            } elseif ($char === ':' && preg_match('/::?(-?[\w-]+)/A', $compound, $m, 0, $position) === 1) {
                $position += strlen($m[0]);

                if (($compound[$position] ?? '') === '(') {
                    $end = $this->closingParenthesis($compound, $position);

                    if ($end === null) {
                        break;
                    }

                    if (in_array(strtolower($m[1]), self::MATCHES_ANY, true)) {
                        $arguments = $this->splitTopLevel(substr($compound, $position + 1, $end - $position - 1), ',');
                    }

                    $position = $end + 1;
                }
            } else {
                break;
            }

            if ($arguments === null) {
                $token = substr($compound, $begin, $position - $begin);

                $usage = self::NO_LISTS;

                // Supported: every alternative keeps it. A :not() list is left out, as the compound might exceed the list bounds.
                if ($this->compounds('*'.$token, self::MAX_LIST_NESTING, $usage) !== null) {
                    foreach (array_keys($alternatives) as $index) {
                        $alternatives[$index][1] .= $token;
                    }
                }

                continue;
            }

            if ($nesting >= 4 || count($arguments) > 16) {
                return [''];
            }

            $combined = []; // deduplicated while it is built, so it never holds more than 17 alternatives

            foreach ($arguments as $argument) {
                if ($this->hasUserActionState($argument)) {
                    continue; // this argument never matches at rest
                }

                foreach ($this->reducedRightmostCompound($argument, $nesting + 1) as $reduced) {
                    preg_match('/[a-zA-Z][a-zA-Z0-9-]*/A', $reduced, $m);
                    $reducedType = strtolower($m[0] ?? '');
                    $rest = substr($reduced, strlen($m[0] ?? ''));

                    foreach ($alternatives as [$alternativeType, $simple]) {
                        if ($alternativeType === '' || $reducedType === '' || $alternativeType === $reducedType) {
                            $type = $alternativeType === '' ? $reducedType : $alternativeType;
                            $simple .= $rest;
                            $combined[$type."\0".$simple] = [$type, $simple];

                            if (count($combined) > 16) {
                                return [''];
                            }
                        }
                    }
                }
            }

            $alternatives = array_values($combined);
        }

        $compounds = array_map(fn (array $alternative): string => $alternative[0].$alternative[1], $alternatives);

        return in_array('', $compounds, true) ? [''] : $compounds;
    }

    /** Index of the bracket closing the one at $open (quotes respected; with $escapes, backslash escapes outside them too), or null. */
    private function closingBracket(string $value, int $open, bool $escapes = false): ?int
    {
        $quote = null;
        $length = strlen($value);

        for ($i = $open + 1; $i < $length; $i++) {
            $char = $value[$i];

            if ($escapes && $quote === null && $char === '\\') {
                $i++;
            } elseif ($quote !== null) {
                if ($char === '\\') {
                    $i++;
                } elseif ($char === $quote) {
                    $quote = null;
                }
            } elseif ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === ']') {
                return $i;
            }
        }

        return null;
    }

    /**
     * Which index a rule belongs to: 'rule' when it carries one of INDEXED_PROPERTIES, 'custom' when it carries
     * custom properties but none of them, 'clipping' when it carries only CLIPPING_PROPERTIES among these (its own
     * budget, in the element index), null when it is not indexed.
     *
     * @param  array{properties: array<string, array{value: string, important: bool}>}  $rule
     * @return 'rule'|'custom'|'clipping'|null
     */
    private function indexKind(array $rule): ?string
    {
        $custom = $clipping = false;

        foreach ($rule['properties'] as $name => $declaration) {
            if (str_starts_with((string) $name, '--')) {
                $custom = true;
            } elseif (in_array($name, self::INDEXED_PROPERTIES, true)) {
                return 'rule';
            } elseif (isset(self::CLIPPING_PROPERTIES[$name])) {
                $clipping = true;
            }
        }

        return $custom ? 'custom' : ($clipping ? 'clipping' : null);
    }

    /** @return list<array{selector: string, properties: array<string, array{value: string, important: bool}>, specificity: array{0: int, 1: int, 2: int}, order: int, layer: int, sheet: int, conditional: bool, condition: 'preference'|'viewport'|null, maybe: bool}> */
    private function matchingRules(DOMElement $element, ?string $key = null): array
    {
        $this->buildIndex();

        return array_map(fn (int $position) => $this->rules[$position], $this->index[$key ?? $this->nodeKey($element)] ?? []);
    }

    /**
     * @param  array<string, array{declaration: array{value: string, important: bool}, weight: list<int>}>  $winners
     * @param  array{value: string, important: bool}  $declaration
     * @param  list<int>  $weight
     */
    private function keepHeavier(array &$winners, string $name, array $declaration, array $weight): void
    {
        if (! isset($winners[$name]) || $weight >= $winners[$name]['weight']) {
            $winners[$name] = ['declaration' => $declaration, 'weight' => $weight];
        }
    }

    /**
     * The backdrop of the element's text and its uncertainty (see resolveColors()). The element's own paint is the first
     * stop of its first gradient over its own background colour. When that paint is opaque the element supplies the
     * background used and nothing behind it counts; otherwise it is composited over the parent's backdrop (at the root
     * white, or DARK_CANVAS) and the parent's uncertainty carries over. Also returns the element's own background colour (null: none)
     * with its uncertainty and its own image layers, which inherit takes.
     *
     * @return array{0: Color, 1: list<string>, 2: ?Color, 3: list<string>, 4: array{0: bool, 1: ?Color}}
     */
    private function background(DOMElement $element, string $key): array
    {
        if (isset($this->backgroundCache[$key])) {
            return $this->backgroundCache[$key];
        }

        $node = $element->parentNode;

        if ($node instanceof DOMElement) {
            [$parent, $parentUncertainty, $parentColor, $parentColorUncertainty, $parentImage] = $this->background($node, $this->parentKey($key, $node));
        } else {
            [$dark, $uncertain] = $this->rootScheme($element, $key);
            [$parent, $parentUncertainty, $parentColor, $parentColorUncertainty, $parentImage] = [$dark ? new Color(...self::DARK_CANVAS) : new Color(255, 255, 255), $uncertain ? ['backdrop'] : [], null, [], [false, null]];
        }

        [$color, $colorUncertainty] = $this->backgroundColor($element, $key, $parentColor, $parentColorUncertainty);

        if ($this->maybeWins($element, $key, self::BACKGROUND_PROPERTIES)) {
            $colorUncertainty = $this->uncertainty($colorUncertainty, ['colour']); // a maybe rule may paint another background
        }

        [$image, $imageUncertainty] = $this->backgroundImage($element, $key, $parentImage);
        $backdrop = $image[0] || $this->hasCoveringSibling($element, $key) ? ['backdrop'] : [];
        $uncertainty = $this->uncertainty($backdrop, $colorUncertainty, $imageUncertainty);
        $paint = $color !== null && $color->a > 0 ? $color : null;

        if ($image[1] !== null && $image[1]->a > 0) {
            $paint = $paint === null ? $image[1] : $image[1]->over($paint);
        }

        // Paint inside an opacity group is composited with the group (not modelled): only the text alpha is scaled (R33).
        if ($paint !== null && $this->opacityOf($element, $key)[0] < 1) {
            $uncertainty = $this->uncertainty($uncertainty, ['colour']);
        }

        if ($paint === null || $paint->a < self::OPAQUE_ALPHA) {
            $paint = $paint === null ? $parent : $paint->over($parent);
            $uncertainty = $this->uncertainty($uncertainty, $parentUncertainty);
        }

        return $this->backgroundCache[$key] = [$paint, $uncertainty, $color, $colorUncertainty, $image];
    }

    /**
     * The element's own background colour: the winning `background-color`, or the colour in the final layer of a winning
     * `background` shorthand, var() substituted. inherit takes the parent's own colour, initial and unset none,
     * currentcolor the text colour; an unresolvable substitution is unknown. Without a declaration the estimate of
     * ownColours() counts.
     *
     * @param  list<string>  $parentUncertainty
     * @return array{0: ?Color, 1: list<string>} the colour (null: none or unknown) and its uncertainty
     */
    private function backgroundColor(DOMElement $element, string $key, ?Color $parentColor, array $parentUncertainty): array
    {
        $declared = $this->winningDeclaration($element, $key, 'background-color', 'background');

        // `revert` and `revert-layer` go back to the browser's own background, as no declaration does.
        if ($declared === null || in_array(strtolower(trim($declared[0])), ['revert', 'revert-layer'], true)) {
            [, $own, $uncertainty] = $this->ownColours($element, $key);

            if ($own !== null) {
                return [$own, strtolower(trim($declared[0] ?? '')) === 'revert-layer' ? ['colour'] : $uncertainty];
            }
        }

        if ($declared === null) {
            return [null, []];
        }

        [$value, $approximate] = $this->substituteValue($element, $key, $declared[0]);

        if ($value === null) {
            return [null, ['colour']];
        }

        $substitution = $approximate ? ['colour'] : [];
        [$color, $unparsed, $keyword] = $this->layers($value, $declared[1] ? 'final' : 'colour');

        // CSS-wide keywords and currentcolor.
        switch ($keyword) {
            case 'inherit':
                return [$parentColor, $this->uncertainty($parentUncertainty, $substitution)];
            case 'initial':
            case 'unset':
                return [null, $substitution];
            case 'currentcolor':
                [$foreground, $foregroundUncertainty] = $this->foreground($element, $key);

                return [$foreground, $this->uncertainty($foregroundUncertainty, $substitution)];
        }

        return [$color, $this->uncertainty($substitution, $unparsed ? ['colour'] : [])];
    }

    /**
     * The element's own image layers: whether the winning `background-image` or `background` paints an image
     * (IMAGE_FUNCTION) and the first stop of its first gradient (null: none), var() substituted; when the substitution
     * is unresolvable, the functions of the declared value still count. inherit takes the parent's layers.
     *
     * @param  array{0: bool, 1: ?Color}  $parentImage
     * @return array{0: array{0: bool, 1: ?Color}, 1: list<string>} the layers and their uncertainty
     */
    private function backgroundImage(DOMElement $element, string $key, array $parentImage): array
    {
        $declared = $this->winningDeclaration($element, $key, 'background-image', 'background');

        if ($declared === null) {
            return [[false, null], []];
        }

        [$value, $approximate] = $this->substituteValue($element, $key, $declared[0]);
        $uncertainty = $approximate ? ['colour'] : [];

        if ($value !== null && strlen($value) <= 32 && strtolower(trim($value)) === 'inherit') {
            return [$parentImage, $uncertainty];
        }

        return [$this->layers($value ?? $declared[0], 'image'), $uncertainty];
    }

    /**
     * The analysis of a background value, memoised by the value: 'image' is imageLayers(); 'colour' is the colour of a
     * `background-color` value and 'final' the colour in the final layer of a `background` shorthand (image functions
     * left out), each with whether Color only approximates it and the text lowercased when it may be a keyword (else '').
     * Elements that share a rule share its value, so a value is analysed about once. The memo holds at most
     * MAX_LAYER_CACHE_BYTES and starts over when full; a longer value is not kept.
     *
     * @param  'image'|'colour'|'final'  $part
     * @return array{0: mixed, 1: mixed, 2?: string}
     */
    private function layers(string $value, string $part): array
    {
        if (isset($this->layerCache[$value][$part])) {
            return $this->layerCache[$value][$part];
        }

        $text = $part === 'final' ? $this->withoutImages($this->finalLayer($value)) : $value;
        $result = $part === 'image' ? $this->imageLayers($value) : [...Color::fromBackground($text), strlen($text) > 64 ? '' : strtolower(trim($text))];

        if (! isset($this->layerCache[$value])) {
            $bytes = strlen($value) + self::LAYER_ENTRY_BYTES;

            if ($bytes > self::MAX_LAYER_CACHE_BYTES) {
                return $result;
            }

            if ($this->layerCacheBytes + $bytes > self::MAX_LAYER_CACHE_BYTES) {
                $this->layerCache = [];
                $this->layerCacheBytes = 0;
            }

            $this->layerCacheBytes += $bytes;
        }

        $this->layerCache[$value][$part] = $result;

        return $result;
    }

    /**
     * Whether a background value paints an image (IMAGE_FUNCTION), and the first stop of its first gradient (null: none,
     * or a gradient longer than MAX_RESOLVED_LENGTH). Two linear regex scans and one bounded parenthesis scan.
     *
     * @return array{0: bool, 1: ?Color}
     */
    private function imageLayers(string $value): array
    {
        if (preg_match(self::IMAGE_FUNCTION, $value) !== 1) {
            return [false, null];
        }

        if (preg_match(self::GRADIENT_FUNCTION, $value, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return [true, null];
        }

        $call = substr($value, $m[0][1], self::MAX_RESOLVED_LENGTH);
        $end = $this->closingParenthesis($call, strlen($m[0][0]) - 1);

        return [true, $end === null ? null : Color::fromBackground(substr($call, 0, $end + 1))[0]];
    }

    /** The final layer of a background value, the only one that may carry a colour: the text after its last comma outside parentheses and quotes (one backward scan). */
    private function finalLayer(string $value): string
    {
        if (! str_contains($value, ',')) {
            return $value;
        }

        $depth = 0;
        $quote = null;

        for ($i = strlen($value) - 1; $i >= 0; $i--) {
            $char = $value[$i];

            if ($quote !== null) {
                $quote = $char === $quote ? null : $quote;
            } elseif ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === ')') {
                $depth++;
            } elseif ($char === '(') {
                $depth = max(0, $depth - 1);
            } elseif ($char === ',' && $depth === 0) {
                return substr($value, $i + 1);
            }
        }

        return $value;
    }

    /** The value with every image function call (IMAGE_FUNCTION through its closing parenthesis) replaced by a space; linear. */
    private function withoutImages(string $value): string
    {
        $kept = '';
        $position = 0;

        while (preg_match(self::IMAGE_FUNCTION, $value, $m, PREG_OFFSET_CAPTURE, $position) === 1) {
            $start = $m[0][1];
            $end = $this->closingParenthesis($value, $start + strlen($m[0][0]) - 1);
            $kept .= substr($value, $position, $start - $position).' ';

            if ($end === null) {
                return $kept;
            }

            $position = $end + 1;
        }

        return $kept.substr($value, $position);
    }

    /**
     * Element-child index of the parent's first child that may cover the backdrop of the children after it
     * (coveringSiblingIndex(), the per-level `backdrop` test of resolveColors()); null when none does.
     */
    public function coveringChildIndex(DOMElement $parent): ?int
    {
        if ($this->document === null || ! $parent->ownerDocument?->isSameNode($this->document->dom())) {
            return null;
        }

        $key = $this->nodeKey($parent);

        if (! array_key_exists($key, $this->coveringMedia)) {
            $this->coveringMedia[$key] = $this->coveringSiblingIndex($parent, $key);
        }

        return $this->coveringMedia[$key];
    }

    /**
     * Whether a previous element sibling of the element may cover its backdrop (see coveringSiblingIndex()). The parent's
     * children are looked up once; the positional step then stops after that index.
     */
    private function hasCoveringSibling(DOMElement $element, string $key): bool
    {
        $parent = $element->parentNode;

        if (! $parent instanceof DOMElement || $this->document === null || ! $parent->ownerDocument?->isSameNode($this->document->dom())) {
            return false;
        }

        $parentKey = $this->parentKey($key, $parent);

        if (! array_key_exists($parentKey, $this->coveringMedia)) {
            $this->coveringMedia[$parentKey] = $this->coveringSiblingIndex($parent, $parentKey);
        }

        $index = $this->coveringMedia[$parentKey];

        return $index !== null && $this->document->xpath()->evaluate('boolean(preceding-sibling::*['.($index + 1).'])', $element) === true;
    }

    /**
     * Element-child index of the parent's first child that covers (covers()), in one pass over its children; null when
     * none does. The candidates are the media children (COVERING_MEDIA) and the children an indexed `position` rule or
     * their style attribute may position; after MAX_EXAMINED_SIBLINGS candidates the next one counts as covering.
     */
    private function coveringSiblingIndex(DOMElement $parent, string $parentKey): ?int
    {
        $examined = 0;

        foreach ($this->elementChildren($parent, $parentKey) as $index => [$child, $key]) {
            $media = in_array(Element::tag($child), self::COVERING_MEDIA, true);

            if (! $media && ! isset($this->positioned[$key]) && stripos($child->getAttribute('style'), 'position') === false) {
                continue;
            }

            if (++$examined > self::MAX_EXAMINED_SIBLINGS || $this->covers($child, $key, $media)) {
                return $index;
            }
        }

        return null;
    }

    /**
     * The element children of an element with their node keys, in order. The names are counted in a first pass, so each
     * key is the parent's node path plus the child's name, with `[n]` when the name occurs more than once: the format of
     * getNodePath(), at O(children) for all of them. Without a node path for the parent, or with namespaced children,
     * every key is nodeKey().
     *
     * @return \Generator<int, array{0: DOMElement, 1: string}>
     */
    private function elementChildren(DOMElement $parent, string $parentKey): \Generator
    {
        $derived = $parentKey !== '' && $parentKey[0] === '/';
        $names = [];

        for ($node = $parent->firstChild; $node !== null; $node = $node->nextSibling) {
            if ($node instanceof DOMElement) {
                $derived = $derived && $node->namespaceURI === null;
                $names[$node->nodeName] = ($names[$node->nodeName] ?? 0) + 1;
            }
        }

        $seen = [];
        $index = 0;

        for ($node = $parent->firstChild; $node !== null; $node = $node->nextSibling) {
            if ($node instanceof DOMElement) {
                $name = $node->nodeName;
                $seen[$name] = ($seen[$name] ?? 0) + 1;

                yield $index++ => [$node, $derived ? $parentKey.'/'.$name.($names[$name] > 1 ? '['.$seen[$name].']' : '') : $this->nodeKey($node)];
            }
        }
    }

    /**
     * Whether a previous sibling may cover the backdrop: it is rendered (its own display is not none and its visibility
     * not hidden or collapse; hiding viewport declarations never win, as in hidesElement()), positioned out of flow
     * (isOutOfFlow()), paints (paints(), R38), and a media element or an image layer (isImageLayer(), R34/R35).
     */
    private function covers(DOMElement $sibling, string $key, bool $media): bool
    {
        $visibility = $this->revealingVisibility($sibling, $key);

        if (strtolower(trim($visibility['display']['value'] ?? '')) === 'none'
            || in_array(strtolower(trim($visibility['visibility']['value'] ?? '')), ['hidden', 'collapse'], true)
            || ! $this->isOutOfFlow($sibling, $key)
            || ! $this->paints($sibling)) {
            return false;
        }

        return $media || $this->isImageLayer($sibling);
    }

    /**
     * Whether a covering candidate may paint (R38): not when its width or height attribute or style attribute makes it at
     * most 1px wide or high (a hidden sprite sheet, a tracking pixel), nor an svg whose element children all draw nothing
     * (NON_PAINTING_SVG_CHILDREN). An svg without element children still counts.
     */
    private function paints(DOMElement $element): bool
    {
        $style = $this->inlineStyle($element);

        foreach (['width', 'height'] as $name) {
            foreach ([$element->getAttribute($name), $style[$name]['value'] ?? ''] as $value) {
                if (preg_match('/^\s*+(\d++(?:\.\d*+)?+|\.\d++)\s*+(?:px)?+\s*+$/i', $value, $m) === 1 && (float) $m[1] <= 1.0) {
                    return false;
                }
            }
        }

        if (Element::tag($element) !== 'svg') {
            return true;
        }

        $children = 0;

        for ($child = $element->firstChild; $child !== null; $child = $child->nextSibling) {
            if ($child instanceof DOMElement) {
                if (! in_array(Element::tag($child), self::NON_PAINTING_SVG_CHILDREN, true)) {
                    return true;
                }

                $children++;
            }
        }

        return $children === 0;
    }

    /**
     * Whether an element is a decorative image layer (R34, R35): it contains an img, picture, video or canvas and no text
     * other than whitespace (script, style and template content is not looked into), so a positioned header or sidebar
     * with a logo is not one. At most MAX_MEDIA_DESCENDANTS nodes are searched; a larger subtree without text among
     * them counts (never silent).
     */
    private function isImageLayer(DOMElement $element): bool
    {
        $budget = self::MAX_MEDIA_DESCENDANTS;
        $media = false;
        $node = $element->firstChild;

        while ($node !== null) {
            if (--$budget < 0) {
                return true;
            }

            if ($node instanceof DOMText) {
                $text = $node->data;

                if (strspn($text, " \t\n\r\f") < strlen($text)) {
                    return false;
                }
            } elseif ($node instanceof DOMElement) {
                $tag = Element::tag($node);
                $media = $media || in_array($tag, self::CONTAINED_MEDIA, true);

                if ($node->firstChild !== null && ! in_array($tag, self::UNRENDERED_CONTENT, true)) {
                    $node = $node->firstChild;

                    continue;
                }
            }

            while ($node->nextSibling === null) {
                $node = $node->parentNode;

                if ($node === null || $node->isSameNode($element)) {
                    return $media;
                }
            }

            $node = $node->nextSibling;
        }

        return $media;
    }

    /** Whether the element's cascaded position is absolute or fixed, var() substituted; an unresolvable value counts. */
    private function isOutOfFlow(DOMElement $element, string $key): bool
    {
        $declared = $this->declarations($element, $key)['position']['value'] ?? null;

        if ($declared === null) {
            return false;
        }

        $value = $this->substituteValue($element, $key, $declared)[0];

        return $value === null || (strlen($value) <= 64 && in_array(strtolower(trim($value)), ['absolute', 'fixed'], true));
    }

    /**
     * The element's text colour: its winning `color` declaration, var() substituted, else the parent's (black at the
     * root), with its uncertainty: `colour` for an unresolvable or approximate substitution or a colour Color cannot
     * parse exactly (the parent's colour is then the estimate), or a maybe rule that could win `color` (maybeDeclares()),
     * or the estimate of ownColours() for an element without a declaration.
     * Only an inherited colour carries the parent's uncertainty.
     *
     * @return array{0: Color, 1: list<string>}
     */
    private function foreground(DOMElement $element, string $key): array
    {
        if (isset($this->foregroundCache[$key])) {
            return $this->foregroundCache[$key];
        }

        [$color, $uncertainty] = $this->cascadedForeground($element, $key);

        return $this->foregroundCache[$key] = [$color, $this->maybeWins($element, $key, ['color']) ? $this->uncertainty($uncertainty, ['colour']) : $uncertainty];
    }

    /**
     * foreground() from the element's cascade, before maybe rules.
     *
     * @return array{0: Color, 1: list<string>}
     */
    private function cascadedForeground(DOMElement $element, string $key): array
    {
        $node = $element->parentNode;

        if ($node instanceof DOMElement) {
            [$parent, $inherited] = $this->foreground($node, $this->parentKey($key, $node));
        } else {
            [$dark, $uncertain] = $this->rootScheme($element, $key);
            [$parent, $inherited] = [$dark ? new Color(255, 255, 255) : new Color(0, 0, 0), $uncertain ? ['colour'] : []];
        }

        $value = $this->declarations($element, $key)['color']['value'] ?? null;

        if ($value === null) {
            [$own, , $uncertainty] = $this->ownColours($element, $key);

            return $own === null ? [$parent, $inherited] : [$own, $uncertainty];
        }

        [$value, $approximate] = $this->substituteValue($element, $key, $value);
        $substitution = $approximate ? ['colour'] : [];
        $keyword = $value === null ? null : strtolower(trim($value));

        // inherit, unset (color inherits) and currentcolor (on `color` itself the inherited colour) are the parent's colour.
        if ($keyword === 'inherit' || $keyword === 'unset' || $keyword === 'currentcolor') {
            // A document element has nothing to inherit from: a browser takes black, whatever the scheme.
            return $node instanceof DOMElement || Element::tag($element) !== 'html'
                ? [$parent, $this->uncertainty($inherited, $substitution)]
                : [new Color(0, 0, 0), $substitution];
        }

        if ($keyword === 'initial') {
            [$dark, $uncertain] = $this->colorScheme($element, $key); // the element's own scheme, not the root's

            return [$dark ? new Color(255, 255, 255) : new Color(0, 0, 0), $uncertain ? ['colour'] : $substitution];
        }

        $own = $value === null || Color::isUnresolvable($value) ? null : Color::parse($value);

        if ($own === null) {
            return [$parent, $this->uncertainty($inherited, ['colour'])];
        }

        return [$own, $substitution];
    }

    /**
     * The text colour and background a browser gives the element where no rule of the page does (OWN_COLOURS; null: none):
     * a link, a button, a form field, a dialog, a popover and <mark> do not take the text colour of the page. With the
     * uncertainty of both: `colour` where the scheme is uncertain, or dark and the colours an estimate, or where a rule
     * that declares `all` may take them away. One that does (`all: unset`) leaves the element without colours of its own.
     *
     * @return array{0: ?Color, 1: ?Color, 2: list<string>}
     */
    private function ownColours(DOMElement $element, string $key): array
    {
        $kind = self::ownColourKind($element);

        if ($kind === null) {
            return [null, null, []];
        }

        $all = $this->declaresAll($element, $key) ? strtolower(trim($this->declarations($element, $key)['all']['value'] ?? '')) : 'revert';

        if ($all === 'unset' || $all === 'inherit') {
            return [null, null, []];
        }

        [$dark, $uncertain] = $this->colorScheme($element, $key);
        [$text, $background] = self::OWN_COLOURS[$all === 'initial' ? 'canvas' : $kind][$dark ? 'dark' : 'light'];
        $certain = ! $uncertain && ($all === 'initial' || ($all === 'revert' && (! $dark || $kind === 'canvas')));

        return [Color::parse($text), $background === null || $all === 'initial' ? null : Color::parse($background), $certain ? [] : ['colour']];
    }

    /**
     * The key of OWN_COLOURS for an element a browser colours itself, else null.
     *
     * @internal
     */
    public static function ownColourKind(DOMElement $element): ?string
    {
        $popover = $element->hasAttribute('popover') ? 'canvas' : null;

        return match (Element::tag($element)) {
            'a' => Element::declares($element, 'href') && ! self::isSvgContent($element) ? 'link' : $popover, // a link and a select keep their own as a popover
            'select' => $element->hasAttribute('multiple') || (int) $element->getAttribute('size') > 1 ? 'field' : 'button', // a list box or a drop-down
            'button' => $popover ?? 'button',
            'input', 'textarea' => $popover ?? 'field',
            'dialog' => 'canvas',
            'mark' => $popover ?? 'mark',
            default => $popover,
        };
    }

    /** Whether the element is part of an SVG image: below an <svg>, and not in the HTML of a <foreignObject>. */
    private static function isSvgContent(DOMElement $element): bool
    {
        for ($node = $element->parentNode; $node instanceof DOMElement; $node = $node->parentNode) {
            $tag = Element::tag($node);

            if ($tag === 'svg' || $tag === 'foreignobject') {
                return $tag === 'svg';
            }
        }

        return false;
    }

    /**
     * The colour scheme that decides the canvas and the default text colour: colorScheme() of the document element. The
     * root of a fragment is no document element, its declarations do not reach the canvas: there only the page's own scheme counts.
     *
     * @return array{0: bool, 1: bool}
     */
    private function rootScheme(DOMElement $root, string $key): array
    {
        return Element::tag($root) === 'html' ? $this->colorScheme($root, $key) : [$this->pageIsDark(), false];
    }

    /**
     * Whether the element's used colour scheme is dark, and whether that is uncertain: a maybe rule could win
     * `color-scheme`, a var() substitution is approximate, or the value is one the parser cannot decide (revert-layer, a
     * function, longer than MAX_COLOR_SCHEME_BYTES). `color-scheme` inherits. Dark is a list with `dark` and without
     * `light`: with both, a visitor without a preference sees the light one (PREFERENCE_DEFAULTS). `normal`, also the
     * initial value, is the page's own scheme (pageIsDark()). On the root `all`, which resets the scheme and the text
     * colour, makes it uncertain where one of the two is dark.
     *
     * @return array{0: bool, 1: bool}
     */
    private function colorScheme(DOMElement $element, string $key): array
    {
        if (isset($this->colorSchemeCache[$key])) {
            return $this->colorSchemeCache[$key];
        }

        $node = $element->parentNode;
        $inherited = $node instanceof DOMElement ? $this->colorScheme($node, $this->parentKey($key, $node)) : [$this->pageIsDark(), false];
        $declared = $this->declarations($element, $key)['color-scheme']['value'] ?? 'unset';
        [$value, $approximate] = strlen($declared) > self::MAX_COLOR_SCHEME_BYTES ? [false, true] : $this->substituteIn($element, $key, $declared, 0);
        $undecidable = $value === false || str_contains((string) $value, '(');
        // Null, or a list that is invalid only now: invalid at computed-value time, which is `unset`.
        $value = ! $undecidable && preg_match(self::COLOR_SCHEME, (string) $value) === 1 ? strtolower(trim((string) $value)) : 'unset';

        [$dark, $uncertain] = match ($value) {
            'unset', 'inherit', 'revert' => $inherited, // no UA stylesheet declares it
            'revert-layer' => [$inherited[0], true],
            'normal', 'initial' => [$this->pageIsDark(), false],
            default => [self::namesDarkOnly($value), false],
        };

        $uncertain = $uncertain || $undecidable || $approximate || $this->maybeWins($element, $key, ['color-scheme'])
            || (! $node instanceof DOMElement && ($dark || $this->pageIsDark()) && $this->declaresAll($element, $key));

        return $this->colorSchemeCache[$key] = [$dark, $uncertain];
    }

    /** Whether a rule that applies or may apply to the element, or its style attribute, declares `all`. */
    private function declaresAll(DOMElement $element, string $key): bool
    {
        if ($this->allRules === null) {
            $this->allRules = array_filter(array_map(fn (array $rule): bool => isset($rule['properties']['all']), $this->rules));
            $universal = array_flip([...$this->universalCustomRules, ...$this->universalClippingRules, ...$this->universalMaybeRules]);
            // Beyond MAX_CLIPPING_RULES no rule that only declares `all` is indexed.
            $this->universalAll = $this->allRules !== [] && ($this->clippingTruncated || array_intersect_key($this->allRules, $universal) !== []);
        }

        if ($this->universalAll) {
            return true;
        }

        foreach ($this->allRules === [] ? [] : [$this->index[$key] ?? [], $this->customIndex[$key] ?? [], $this->maybeIndex[$key] ?? []] as $positions) {
            foreach ($positions as $position) {
                if (isset($this->allRules[$position])) {
                    return true;
                }
            }
        }

        return isset($this->inlineStyle($element)['all']);
    }

    /**
     * Whether the page's own scheme is dark, which an element with `color-scheme: normal` uses: that of the first
     * `<meta name="color-scheme">` with a valid value, anywhere in the document outside INERT_CONTENT.
     */
    private function pageIsDark(): bool
    {
        if ($this->pageDark !== null) {
            return $this->pageDark;
        }

        foreach ($this->document?->query('//meta[@name and @content][not(ancestor::'.implode(' or ancestor::', self::INERT_CONTENT).')]') ?? [] as $meta) {
            $content = $meta->getAttribute('content');

            if (strtolower($meta->getAttribute('name')) === 'color-scheme' && preg_match(self::COLOR_SCHEME, $content) === 1) {
                return $this->pageDark = self::namesDarkOnly($content);
            }
        }

        return $this->pageDark = false;
    }

    /** Whether a COLOR_SCHEME value names `dark` and not `light`. */
    private static function namesDarkOnly(string $value): bool
    {
        $names = preg_split('/\s++/', strtolower($value)) ?: [];

        return in_array('dark', $names, true) && ! in_array('light', $names, true);
    }

    /**
     * The value of whichever of a longhand and its shorthand wins the cascade for the element (the longhand on a tie),
     * and whether it is the shorthand; null when neither is declared.
     *
     * @return array{0: string, 1: bool}|null
     */
    private function winningDeclaration(DOMElement $element, string $key, string $longhand, string $shorthand): ?array
    {
        $declarations = $this->declarations($element, $key);
        $long = $declarations[$longhand] ?? null;
        $short = $declarations[$shorthand] ?? null;

        if ($short === null) {
            return $long === null ? null : [$long['value'], false];
        }

        $weights = $this->weightCache[$key] ?? [];

        return $long !== null && $weights[$longhand] >= $weights[$shorthand] ? [$long['value'], false] : [$short['value'], true];
    }

    /**
     * Size and weight of a `font` shorthand value (lowercased): a CSS-wide keyword stands for both; the weight is
     * `normal` unless the value names one. Null for system fonts and values that are not a valid shorthand.
     *
     * @return array{size: string, weight: string}|null
     */
    private function fontShorthand(string $value): ?array
    {
        $value = strtolower(trim($value));

        if (strlen($value) > self::MAX_RESOLVED_LENGTH || in_array($value, self::SYSTEM_FONTS, true)) {
            return null;
        }

        if (in_array($value, ['inherit', 'initial', 'unset', 'revert', 'revert-layer'], true)) {
            return ['size' => $value, 'weight' => $value];
        }

        $tokens = $this->splitTopLevel(preg_replace('/\s+/', ' ', $value) ?? $value, ' ');
        $weight = 'normal';
        $count = count($tokens);

        // [ <font-style> || <font-variant-css2> || <font-weight> || <font-width-css3> ]? <font-size> [ / <line-height> ]? <font-family>
        for ($i = 0; $i < $count && $i < 5; $i++) {
            $token = $tokens[$i];

            if (in_array($token, ['bold', 'bolder', 'lighter'], true) || (is_numeric($token) && (float) $token >= 1 && (float) $token <= 1000)) {
                $weight = $token;
            } elseif ($token === 'oblique' && preg_match('/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)(?:deg|grad|rad|turn)$/', $tokens[$i + 1] ?? '') === 1) {
                $i++; // oblique <angle>
            } elseif (! in_array($token, self::FONT_PREFIX_KEYWORDS, true)) {
                break;
            }
        }

        // The size, an optional `/ <line-height>` (the slash may touch either side) and a family are required.
        $token = $tokens[$i] ?? '';
        $slash = $this->topLevelSlash($token);
        $size = $slash === null ? $token : substr($token, 0, $slash);
        $family = $i + 1;

        if ($slash !== null) {
            $family += $slash === strlen($token) - 1 ? 1 : 0; // `20px/ 1.2`: the line height is the next token
        } elseif (str_starts_with($tokens[$family] ?? '', '/')) {
            $family += $tokens[$family] === '/' ? 2 : 1;
        }

        return $size === '' || $family >= $count ? null : ['size' => $size, 'weight' => $weight];
    }

    /** Offset of the first `/` outside parentheses, or null. */
    private function topLevelSlash(string $token): ?int
    {
        $depth = 0;
        $length = strlen($token);

        for ($i = 0; $i < $length; $i++) {
            $char = $token[$i];

            if ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth = max(0, $depth - 1);
            } elseif ($char === '/' && $depth === 0) {
                return $i;
            }
        }

        return null;
    }

    /** The UA font size without a declaration: 13.333px for form controls, else the parent's (null: unknown), scaled for headings, <small>, <sub> and <sup>. */
    private function defaultFontSize(DOMElement $element, ?float $parent): ?float
    {
        $tag = Element::tag($element);

        if (isset(self::FORM_CONTROL_FONT_SIZES[$tag])) {
            return self::FORM_CONTROL_FONT_SIZES[$tag];
        }

        return $parent === null ? null : $parent * (self::TAG_FONT_FACTORS[$tag] ?? 1.0);
    }

    /** Lower bound in px of a lowercased font-size value, given the parent's bound (null: unknown). */
    private function fontSizeBound(string $value, ?float $parent, DOMElement $element): ?float
    {
        if (strlen($value) > self::MAX_RESOLVED_LENGTH) {
            return null;
        }

        if (isset(self::FONT_KEYWORDS[$value])) {
            return self::FONT_KEYWORDS[$value];
        }

        if (isset(self::RELATIVE_FONT_SIZES[$value])) {
            return $parent === null ? null : $parent * self::RELATIVE_FONT_SIZES[$value];
        }

        switch ($value) {
            case 'inherit':
            case 'unset':
                return $parent;
            case 'initial':
                return self::FONT_KEYWORDS['medium'];
            case 'revert':
                return $this->defaultFontSize($element, $parent);
        }

        if ($value === '' || $value[0] === '-') {
            return null; // empty, revert-layer, a negative length
        }

        $rem = str_contains($value, 'rem') ? $this->rootFontSize($element) : null;
        $position = 0;
        $result = $this->mathFactor($value, $position, 0, $rem, $parent);

        if ($result === null || $position !== strlen($value)) {
            return null;
        }

        [$length, $bound] = $result; // a floor alone (a lone viewport term) is no bound

        if (! $length) {
            return $value === '0' ? 0.0 : null; // a bare number is a length only when it is zero
        }

        return $bound === null ? null : max(0.0, $bound); // math results are clamped to the property's range
    }

    /**
     * The root's font-size bound for rem: 16px for the root itself and for a root without a font-size declaration,
     * null when the root's declared size has no bound.
     */
    private function rootFontSize(DOMElement $element): ?float
    {
        $root = $element->ownerDocument?->documentElement;

        if ($root === null || $root->isSameNode($element)) {
            return self::FONT_KEYWORDS['medium'];
        }

        return $this->fontSizeLowerBoundPx($root);
    }

    /**
     * One operand of a font-size expression at $position: a number, a dimension, a percentage, or calc(), min(), max(),
     * clamp() or a parenthesised sum (inside a function only). Recursive descent without backtracking; each call
     * consumes what it reads. A negative coefficient on rem, em, % or a viewport unit has no bound (its base is only a
     * lower bound, or unknown); a viewport or container term with a non-negative coefficient has the floor 0, which only
     * a sum uses.
     *
     * @return array{0: bool, 1: ?float, 2: ?float}|null whether it is a length (else a number), its lower bound in px
     *                                                   or exact number (null: unknown), and its floor as a sum term
     *                                                   (the bound where there is one); null when the expression is
     *                                                   invalid, nests deeper than MAX_CALC_DEPTH or overflows
     */
    private function mathFactor(string $value, int &$position, int $depth, ?float $rem, ?float $em): ?array
    {
        if (preg_match('/[+-]?(?:\d+(?:\.\d+)?|\.\d+)(?:e[+-]?\d+)?/A', $value, $m, 0, $position) === 1) {
            $position += strlen($m[0]);
            $number = (float) $m[0];

            if (! is_finite($number)) {
                return null;
            }

            $relative = fn (?float $base): array => $number < 0 || $base === null ? [true, null, null] : [true, $number * $base, $number * $base];

            if (($value[$position] ?? '') === '%') {
                $position++;

                return $relative($em === null ? null : $em / 100);
            }

            if (preg_match('/[a-z]+/A', $value, $unit, 0, $position) !== 1) {
                return [false, $number, $number];
            }

            $position += strlen($unit[0]);

            return match (true) {
                isset(self::ABSOLUTE_UNITS[$unit[0]]) => [true, $number * self::ABSOLUTE_UNITS[$unit[0]], $number * self::ABSOLUTE_UNITS[$unit[0]]],
                $unit[0] === 'rem' => $relative($rem),
                $unit[0] === 'em' => $relative($em),
                preg_match(self::VIEWPORT_UNITS, $unit[0]) === 1 => [true, null, $number < 0 ? null : 0.0],
                preg_match(self::FONT_RELATIVE_UNITS, $unit[0]) === 1 => [true, null, null],
                default => null,
            };
        }

        if ($depth >= self::MAX_CALC_DEPTH || preg_match('/(calc|min|max|clamp)?\(/A', $value, $m, 0, $position) !== 1) {
            return null;
        }

        $function = $m[1] ?? '';

        if ($function === '' && $depth === 0) {
            return null; // parentheses only group inside a math function
        }

        $position += strlen($m[0]);
        $arguments = [];

        do {
            $this->skipWhitespace($value, $position);
            $argument = $this->mathSum($value, $position, $depth + 1, $rem, $em);

            if ($argument === null) {
                return null;
            }

            $arguments[] = $argument;
            $this->skipWhitespace($value, $position);
            $separator = $value[$position++] ?? '';
        } while ($separator === ',');

        return $separator === ')' ? $this->mathFunction($function, $arguments) : null;
    }

    /**
     * Operands joined by + and - (surrounded by whitespace, as CSS requires). A sum of lengths is bounded by the sum of
     * its terms' bounds, or floors where a term has no bound; a difference has no bound.
     *
     * @return array{0: bool, 1: ?float, 2: ?float}|null
     */
    private function mathSum(string $value, int &$position, int $depth, ?float $rem, ?float $em): ?array
    {
        $left = $this->mathProduct($value, $position, $depth, $rem, $em);

        while ($left !== null) {
            $start = $position;
            $operator = $this->skipWhitespace($value, $position) ? $value[$position] ?? '' : '';

            if (($operator !== '+' && $operator !== '-') || ! ctype_space($value[$position + 1] ?? '')) {
                $position = $start;

                break;
            }

            $position++;
            $this->skipWhitespace($value, $position);
            $right = $this->mathProduct($value, $position, $depth, $rem, $em);

            if ($right === null || $right[0] !== $left[0]) {
                return null; // a length and a number cannot be added
            }

            $a = $left[1] ?? $left[2];
            $b = $right[1] ?? $right[2];
            $sum = $operator === '+' && $a !== null && $b !== null ? $a + $b : null;

            if ($sum !== null && ! is_finite($sum)) {
                return null;
            }

            $left = [$left[0], $sum, $sum];
        }

        return $left;
    }

    /**
     * Operands joined by * and /. A positive number times a length scales its bound and floor; a quotient has none.
     *
     * @return array{0: bool, 1: ?float, 2: ?float}|null
     */
    private function mathProduct(string $value, int &$position, int $depth, ?float $rem, ?float $em): ?array
    {
        $left = $this->mathFactor($value, $position, $depth, $rem, $em);

        while ($left !== null) {
            $start = $position;
            $this->skipWhitespace($value, $position);
            $operator = $value[$position] ?? '';

            if ($operator !== '*' && $operator !== '/') {
                $position = $start;

                break;
            }

            $position++;
            $this->skipWhitespace($value, $position);
            $right = $this->mathFactor($value, $position, $depth, $rem, $em);

            if ($right === null || ($right[0] && ($left[0] || $operator === '/'))) {
                return null; // a length times or divided by a length
            }

            if ($operator === '/') {
                $left = [$left[0], null, null];

                continue;
            }

            [$number, $operand] = $left[0] ? [$right[1], $left] : [$left[1], $right];
            $scale = $number !== null && ($number > 0 || ! $operand[0]);
            $left = [
                $operand[0],
                $scale && $operand[1] !== null ? $number * $operand[1] : null,
                $scale && $operand[2] !== null ? $number * $operand[2] : null,
            ];

            if (($left[1] !== null && ! is_finite($left[1])) || ($left[2] !== null && ! is_finite($left[2]))) {
                return null;
            }
        }

        return $left;
    }

    /**
     * calc() and parentheses (one argument, floor kept), min() (every bound known), max() (the known bounds) and
     * clamp(): at least its minimum, and at least the smaller of its value and maximum. Numbers are exact, so they need
     * every argument.
     *
     * @param  list<array{0: bool, 1: ?float, 2: ?float}>  $arguments
     * @return array{0: bool, 1: ?float, 2: ?float}|null
     */
    private function mathFunction(string $function, array $arguments): ?array
    {
        $length = $arguments[0][0];
        $bounds = [];

        foreach ($arguments as [$isLength, $bound]) {
            if ($isLength !== $length) {
                return null; // lengths and numbers mixed
            }

            $bounds[] = $bound;
        }

        $arity = match ($function) {
            '', 'calc' => count($bounds) === 1,
            'clamp' => count($bounds) === 3,
            default => true,
        };

        if (! $arity) {
            return null;
        }

        if ($function === '' || $function === 'calc') {
            return $arguments[0];
        }

        $known = array_values(array_filter($bounds, fn (?float $bound): bool => $bound !== null));

        if (! $length && count($known) !== count($bounds)) {
            return [false, null, null];
        }

        $bound = match ($function) {
            'min' => count($known) === count($bounds) ? min($known) : null,
            'max' => $known === [] ? null : max($known),
            'clamp' => match (true) {
                $bounds[1] !== null && $bounds[2] !== null => max($bounds[0] ?? -INF, min($bounds[1], $bounds[2])),
                default => $bounds[0],
            },
        };

        return [$length, $bound, $bound];
    }

    /** Today's estimate of a font-size value, used where there is no lower bound. */
    private function fontSizeFrom(string $value, float $parent): ?float
    {
        if ($value === '' || in_array($value, ['inherit', 'unset'], true)) {
            return $value === '' ? null : $parent;
        }

        if ($value === 'initial') {
            return 16.0;
        }

        if (isset(self::FONT_KEYWORDS[$value])) {
            return self::FONT_KEYWORDS[$value];
        }

        if ($value === 'larger' || $value === 'smaller') {
            return $parent * ($value === 'larger' ? 1.2 : 0.83);
        }

        if (preg_match('/^(\d+(?:\.\d+)?|\.\d+)(px|pt|em|rem|%)$/', $value, $m) !== 1) {
            return null;
        }

        $number = (float) $m[1];

        return match ($m[2]) {
            'px' => $number,
            'pt' => $number * 4 / 3,
            'em' => $number * $parent,
            'rem' => $number * 16,
            '%' => $number / 100 * $parent,
        };
    }

    /**
     * The compound at $position as XPath: its node test, the conditions that need no ancestor beyond its parents (`tests`)
     * and those of argument lists that walk up its ancestors (`walks`). `closed`: every walk that holds for an element
     * holds for its descendants too. `weight`: of the simple selectors in the tests (SIMPLE_SELECTOR_WEIGHT). `tokens`: its
     * first id and first class (decoded), not those inside [...] or :not(...). Null when a part is unsupported or there is
     * no compound.
     *
     * @param  array{lists: bool, tbody: bool, arguments: int, descendants: int, walked: int, weight: int}  $usage
     * @return array{name: string, tests: list<string>, walks: list<string>, closed: bool, weight: int, tokens: array{id?: string, class?: string}}|null
     */
    private function compoundAt(string $selector, int &$position, int $nesting, array &$usage): ?array
    {
        $start = $position;
        $length = strlen($selector);
        $compound = ['name' => '*', 'tests' => [], 'walks' => [], 'closed' => true, 'weight' => 0, 'tokens' => []];
        $repeated = [];

        if ($position < $length && $selector[$position] === '*') {
            $position++;
        } elseif (preg_match('/[a-zA-Z][a-zA-Z0-9-]*/A', $selector, $m, 0, $position) === 1) {
            $compound['name'] = strtolower($m[0]);
            $compound['weight']++;
            $usage['weight']++;
            $position += strlen($m[0]);
        }

        while ($position < $length && ! ctype_space($selector[$position]) && $selector[$position] !== '>') {
            $weight = self::SIMPLE_SELECTOR_WEIGHT;
            $predicate = $this->simplePredicate($selector, $position, $compound['tokens'], $weight);

            if ($predicate !== null) {
                if (! isset($repeated[$predicate])) {
                    $compound['tests'][] = $predicate;
                    $compound['weight'] += $weight;
                    $usage['weight'] += $weight;
                }

                if ($nesting === 0) {
                    $repeated[$predicate] = true; // `.a.a` only raises the specificity; the bounds of a list count what is written
                }

                continue;
            }

            $list = $this->argumentList($selector, $position, $nesting, $usage);

            if ($list === null) {
                return null;
            }

            array_push($compound['tests'], ...$list['tests']);
            array_push($compound['walks'], ...$list['walks']);
            $compound['closed'] = $compound['closed'] && $list['closed'];
            $compound['weight'] += $list['weight'];
            $compound['tokens'] += $list['tokens'];
        }

        if ($compound['weight'] === 0) {
            $usage['weight']++; // `*`: nothing to test, but still a step of the expression, whose depth is limited
        }

        return $position === $start ? null : $compound;
    }

    /**
     * The :is(), :where() or :not() list at $position as conditions of its compound (see compoundAt()). The element must
     * match one argument (none for :not()), each a complex selector of the supported subset. An argument that names a
     * pseudo-element or needs a user-action state matches nothing at rest and is left out; without any argument left the
     * list matches nothing. Null (unsupported) for any other argument, beyond the MAX_LIST_* bounds, and for :not() with
     * a user-action state anywhere (`a:not(:visited)` is not decided at rest) or an argument that makes the whole
     * selector invalid (:not() is not forgiving).
     *
     * @param  array{lists: bool, tbody: bool, arguments: int, descendants: int, walked: int, weight: int}  $usage
     * @return array{tests: list<string>, walks: list<string>, closed: bool, weight: int, tokens: array{id?: string, class?: string}}|null
     */
    private function argumentList(string $selector, int &$position, int $nesting, array &$usage): ?array
    {
        if ($nesting >= self::MAX_LIST_NESTING || preg_match('/:(is|where|not)\(/Ai', $selector, $m, 0, $position) !== 1) {
            return null;
        }

        $list = '('.substr($selector, $position + strlen($m[0]), self::MAX_LIST_BYTES + 1);
        $close = self::closingParenthesis($list, 0, true);
        $list = substr($list, 1, ($close ?? 1) - 1);

        if ($close === null || preg_match('/\\\\[0-9a-fA-F]/', $list) === 1) {
            return null; // unclosed, too long, or a hex escape, which unescape() does not decode
        }

        $negated = strtolower($m[1]) === 'not';
        $arguments = $this->splitTopLevel($list, ',', false, self::MAX_LIST_ARGUMENTS);
        $usage['lists'] = true;
        $usage['arguments'] += max(1, count($arguments));

        if (count($arguments) > self::MAX_LIST_ARGUMENTS || $usage['arguments'] > self::MAX_SELECTOR_ARGUMENTS
            || ($negated && ($arguments === [] || preg_match('/(?:^|,)\s*+(?:,|$)/D', $list) === 1 || $this->hasPseudo($list, self::USER_ACTION_STATE, true)))) {
            return null;
        }

        $alternatives = [];

        foreach ($arguments as $argument) {
            $pseudoElement = $this->hasPseudo($argument, self::PSEUDO_ELEMENT);

            if ($pseudoElement && $negated) {
                return null;
            }

            if ($pseudoElement || $this->hasUserActionState($argument)) {
                continue;
            }

            $compounds = $this->compounds($argument, $nesting + 1, $usage);
            $subject = $compounds === null ? null : $this->subjectConditions($compounds, $nesting + 1, $usage);

            if ($subject === null) {
                return null;
            }

            if ($subject['name'] !== '*') {
                array_unshift($subject['tests'], 'self::'.$subject['name']);
            }

            $alternatives[$argument] = $subject;
        }

        $position += strlen($m[0]) + $close;

        if ($alternatives === []) {
            return ['tests' => ['false()'], 'walks' => [], 'closed' => true, 'weight' => 1, 'tokens' => []];
        }

        if (! $negated && count($alternatives) === 1) {
            return reset($alternatives); // no alternative: its conditions are the compound's own
        }

        $conditions = [];
        $walking = false;
        $closed = ! $negated;

        foreach ($alternatives as $argument => $subject) {
            $conditions[] = implode(' and ', [...$subject['tests'], ...$subject['walks']]) ?: 'true()';
            $walking = $walking || $subject['walks'] !== [];
            // `.dark *` holds for everything below a match; `.dark` does so only together with it: `:where(.dark, .dark *)`.
            $closed = $closed && ($subject['tests'] === [] ? $subject['closed'] : isset($alternatives[$argument.' *']));
        }

        $condition = ($negated ? 'not(' : '(').implode(' or ', $conditions).')';

        return $walking
            ? ['tests' => [], 'walks' => [$condition], 'closed' => $closed, 'weight' => 0, 'tokens' => []]
            : ['tests' => [$condition], 'walks' => [], 'closed' => true, 'weight' => array_sum(array_column($alternatives, 'weight')), 'tokens' => []];
    }

    /**
     * The simple selector at $position as an XPath condition, null when it is unsupported or a list (argumentList()).
     *
     * @param  array{id?: string, class?: string}  $tokens  receives the compound's first id and first class (decoded)
     * @param  int  $weight  receives the weight when it is not SIMPLE_SELECTOR_WEIGHT
     */
    private function simplePredicate(string $selector, int &$position, array &$tokens, int &$weight): ?string
    {
        $char = $selector[$position];
        $ident = self::IDENTIFIER;

        if ($char === '#' || $char === '.') {
            if (preg_match('/'.$ident.'/A', $selector, $m, 0, $position + 1) !== 1) {
                return null;
            }

            $position += 1 + strlen($m[0]);
            $value = $this->unescape($m[0]);
            $tokens[$char === '#' ? 'id' : 'class'] ??= $value;

            return $char === '#'
                ? '@id='.HtmlDocument::xpathLiteral($value)
                : 'contains(concat(" ", normalize-space(@class), " "), '.HtmlDocument::xpathLiteral(' '.$value.' ').')';
        }

        if ($char === '[') {
            $pattern = '/\[\s*([a-zA-Z_:][\w:.-]*)\s*(?:([~|^$*]?=)\s*(?:"((?:[^"\\\\]|\\\\.)*+)"|\'((?:[^\'\\\\]|\\\\.)*+)\'|('.$ident.'))\s*)?\]/As';

            if (preg_match($pattern, $selector, $m, 0, $position) !== 1) {
                return null;
            }

            $position += strlen($m[0]);

            $attribute = strtolower($m[1]);
            $operator = $m[2] ?? '';
            $weight *= in_array($operator, ['', '='], true) ? 1 : 2; // searching a value and folding its case take longer
            $weight *= $operator !== '' && in_array($attribute, self::CASE_INSENSITIVE_ATTRIBUTES, true) ? 2 : 1;

            return $this->attributePredicate($attribute, $operator, $this->unescapeString(($m[3] ?? '').($m[4] ?? '')).$this->unescape($m[5] ?? ''));
        }

        if ($char !== ':' || ($selector[$position + 1] ?? '') === ':') {
            return null;
        }

        if (preg_match('/:(root|link|first-child|last-child)(?![\w(-])/Ai', $selector, $m, 0, $position) === 1) {
            $position += strlen($m[0]);

            return match (strtolower($m[1])) {
                'root' => 'not(parent::*)',
                'link' => '(local-name()="a" or local-name()="area") and @href',
                // The nearest sibling is enough; all of them are quadratic to collect in a long list.
                'first-child' => 'not(preceding-sibling::*[1])',
                'last-child' => 'not(following-sibling::*[1])',
            };
        }

        if (preg_match('/:not\(\s*([^()]*?)\s*\)/Ai', $selector, $m, 0, $position) === 1) {
            $innerPosition = 0;
            $usage = self::NO_LISTS;
            $compound = $this->compoundAt($m[1], $innerPosition, self::MAX_LIST_NESTING, $usage);

            if ($compound === null || $innerPosition !== strlen($m[1])) {
                return null;
            }

            $position += strlen($m[0]);
            $weight = max(1, $compound['weight']);

            return 'not(self::'.$this->compoundXpath($compound).')';
        }

        return null;
    }

    private function attributePredicate(string $attribute, string $operator, string $value): ?string
    {
        $attr = $raw = '@'.$attribute;

        if ($value !== '' && in_array($attribute, self::CASE_INSENSITIVE_ATTRIBUTES, true)) {
            $attr = 'translate('.$attr.', "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz")';
            $value = strtolower($value);
        }

        $literal = HtmlDocument::xpathLiteral($value);

        return match ($operator) {
            '' => $attr,
            '=' => $attr.'='.$literal,
            '~=' => $value === '' || preg_match('/\s/', $value) === 1 ? 'false()' : 'contains(concat(" ", normalize-space('.$attr.'), " "), '.HtmlDocument::xpathLiteral(' '.$value.' ').')',
            '^=' => $value === '' ? 'false()' : 'starts-with('.$attr.', '.$literal.')',
            '$=' => $value === '' ? 'false()' : 'substring('.$attr.', string-length('.$raw.') - '.mb_strlen($value, 'UTF-8').' + 1) = '.$literal,
            '*=' => $value === '' ? 'false()' : 'contains('.$attr.', '.$literal.')',
            '|=' => '('.$attr.'='.$literal.' or starts-with('.$attr.', '.HtmlDocument::xpathLiteral($value.'-').'))',
            default => null,
        };
    }

    /** Index of the parenthesis closing the one at $open (quotes respected; with $escapes, backslash escapes outside them too), or null. */
    private static function closingParenthesis(string $value, int $open, bool $escapes = false): ?int
    {
        $depth = 0;
        $quote = null;
        $length = strlen($value);

        for ($i = $open; $i < $length; $i++) {
            $char = $value[$i];

            if ($escapes && $quote === null && $char === '\\') {
                $i++;
            } elseif ($quote !== null) {
                if ($char === '\\') {
                    $i++;
                } elseif ($char === $quote) {
                    $quote = null;
                }
            } elseif ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')' && --$depth === 0) {
                return $i;
            }
        }

        return null;
    }

    private function unescape(string $identifier): string
    {
        return preg_replace('/\\\\(.)/s', '$1', $identifier) ?? $identifier;
    }

    /** The value of a quoted string: hex escapes with their optional whitespace, other escapes, and escaped line breaks, which are dropped. */
    private function unescapeString(string $string): string
    {
        return preg_replace_callback('/\\\\(?:([0-9a-fA-F]{1,6})[ \t\n\r\f]?|([\n\r\f])|(.))/s', function (array $m): string {
            $code = (int) hexdec($m[1]);

            return match (true) {
                isset($m[3]) => $m[3],
                isset($m[2]) => '',
                default => $code === 0 || $code > 0x10FFFF || ($code >= 0xD800 && $code <= 0xDFFF) ? "\u{FFFD}" : (string) mb_chr($code, 'UTF-8'),
            };
        }, $string) ?? $string;
    }

    private function skipWhitespace(string $css, int &$position): bool
    {
        $start = $position;
        $length = strlen($css);

        while ($position < $length && ctype_space($css[$position])) {
            $position++;
        }

        return $position > $start;
    }

    /**
     * Read up to (and consume) the first of $terminators outside strings: braces anywhere (as in skipBlock()), others
     * outside parentheses. An escaped character is none of these: `[data-x\=\"a\"]` in a class name opens no string.
     *
     * @param  list<string>  $terminators
     * @return array{0: string, 1: ?string} text before the terminator, the terminator (null at end of input)
     */
    private function readUntil(string $css, int &$position, array $terminators): array
    {
        $start = $position;
        $length = strlen($css);
        $depth = 0;
        $quote = null;

        for (; $position < $length; $position++) {
            $char = $css[$position];

            if ($char === '\\') {
                $position++;

                continue;
            }

            if ($quote !== null) {
                $quote = $char === $quote ? null : $quote;

                continue;
            }

            if ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth = max(0, $depth - 1);
            } elseif (($depth === 0 || $char === '{' || $char === '}') && in_array($char, $terminators, true)) {
                $text = substr($css, $start, $position - $start);
                $position++;

                return [$text, $char];
            }
        }

        return [substr($css, $start), null];
    }

    /** Skip a balanced block body; $position is just after the opening brace and ends after the closing one. */
    private function skipBlock(string $css, int &$position): void
    {
        $length = strlen($css);
        $depth = 1;
        $quote = null;

        for (; $position < $length; $position++) {
            $char = $css[$position];

            if ($char === '\\') {
                $position++;

                continue;
            }

            if ($quote !== null) {
                $quote = $char === $quote ? null : $quote;

                continue;
            }

            if ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '{') {
                $depth++;
            } elseif ($char === '}' && --$depth === 0) {
                $position++;

                return;
            }
        }

        $position = $length;
    }

    /**
     * Split on $separator outside strings, parentheses and brackets, unless it is escaped; optionally drop nested {…}
     * blocks. After $limit non-empty parts the rest is one more part.
     *
     * @return list<string>
     */
    private function splitTopLevel(string $text, string $separator, bool $skipBlocks = false, int $limit = PHP_INT_MAX): array
    {
        $parts = [];
        $current = '';
        $depth = 0;
        $braces = 0;
        $quote = null;
        $length = strlen($text);

        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];

            if ($char === '\\') {
                $current .= $braces === 0 ? substr($text, $i, 2) : '';
                $i++;

                continue;
            }

            if ($quote !== null) {
                $current .= $char;
                $quote = $char === $quote ? null : $quote;

                continue;
            }

            if ($skipBlocks && $char === '{') {
                $braces++;

                continue;
            }

            if ($skipBlocks && $char === '}') {
                $braces = max(0, $braces - 1);
                $current = '';

                continue;
            }

            if ($braces > 0) {
                continue;
            }

            if ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '(' || $char === '[') {
                $depth++;
            } elseif ($char === ')' || $char === ']') {
                $depth = max(0, $depth - 1);
            } elseif ($char === $separator && $depth === 0) {
                if (trim($current) !== '') {
                    $parts[] = $current;
                }

                $current = '';

                if (count($parts) >= $limit) {
                    $current = substr($text, $i + 1);

                    break;
                }

                continue;
            }

            $current .= $char;
        }

        $parts[] = $current;

        return array_values(array_filter(array_map('trim', $parts), fn (string $part) => $part !== ''));
    }

    /**
     * The node key of the element's parent. A node path is the parent's path plus one step without a slash, so the parent's
     * key is read off the element's own key; a key that is no node path falls back to nodeKey().
     */
    private function parentKey(string $key, DOMElement $parent): string
    {
        $slash = strrpos($key, '/');

        return $slash !== false && $slash > 0 && $key[0] === '/' ? substr($key, 0, $slash) : $this->nodeKey($parent);
    }

    private function nodeKey(DOMElement $element): string
    {
        try {
            return $element->getNodePath() ?? '#'.spl_object_id($element);
        } catch (Throwable) {
            return '#'.spl_object_id($element);
        }
    }
}
