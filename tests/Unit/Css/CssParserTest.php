<?php

namespace ItsJustVita\LaravelBfsg\Tests\Unit\Css;

use DOMElement;
use Illuminate\Container\Container;
use ItsJustVita\LaravelBfsg\Css\Color;
use ItsJustVita\LaravelBfsg\Css\CssParser;
use ItsJustVita\LaravelBfsg\Dom\HtmlDocument;
use ItsJustVita\LaravelBfsg\Tests\Support\PerformanceBudget;
use ItsJustVita\LaravelBfsg\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

class CssParserTest extends TestCase
{
    private function selectors(string $css): array
    {
        return array_map(fn (array $rule) => $rule['selector'], (new CssParser)->parseStylesheet($css));
    }

    /** @return array{0: CssParser, 1: HtmlDocument} */
    private function parsed(string $css, string $body): array
    {
        $document = HtmlDocument::fromHtml('<html><head><style>'.$css.'</style></head><body>'.$body.'</body></html>');

        return [(new CssParser)->parse($document), $document];
    }

    private function target(HtmlDocument $document): DOMElement
    {
        return $document->query('//*[@id="t"]')[0];
    }

    /** @return array{0: string, 1: string, 2: bool} foreground hex, background hex, approximate */
    private function colors(string $css, string $body): array
    {
        [$parser, $document] = $this->parsed($css, $body);
        $colors = $parser->resolveColors($this->target($document));

        return [$colors['foreground']->toHex(), $colors['background']->toHex(), $colors['approximate']];
    }

    public function test_splits_selector_lists_and_strips_comments(): void
    {
        $this->assertSame(['h1', 'h2', 'p.lead'], $this->selectors('/* a { color: red } */ h1, h2 , p.lead { color: #000 } /* open'));
    }

    /** @return array<string, array{0: string}> CSS that makes the paragraph #111 behind an escaped character of the syntax */
    public static function escapedSyntax(): array
    {
        $variant = '.\\[\\&\\[data-x\\=\\"a\\"\\]\\]\\:p-2[data-x=a]'; // Tailwind's [&[data-x="a"]]:p-2

        return [
            'escaped quotes in a class name' => [$variant.'{padding:2px} p{color:#111}'],
            'one escaped quote' => ['.a\\"{padding:2px} p{color:#111}'],
            'a brace' => ['.a\\{{padding:2px} p{color:#111}'],
            'in the same list' => ['.a\\"b,p{color:#111}'],
            'in a group rule' => ['@container (width>=1px){'.$variant.'{padding:2px}} p{color:#111}'],
            'in a skipped group rule' => ['@media print{'.$variant.'{color:red}} p{color:#111}'],
            'in a nested rule' => ['body{'.$variant.'{padding:2px} p{color:#111}}'],
            'in a declaration' => ['p{content:\\";color:#111}'],
            'a string with an escaped quote' => ['p::before{content:"\\"}"} p{color:#111}'],
        ];
    }

    #[DataProvider('escapedSyntax')]
    public function test_an_escaped_character_is_no_syntax(string $css): void
    {
        $this->assertSame(['#111111', '#ffffff', false], $this->colors($css.'.after{background:#eee}', '<p id="t">x</p>'));
        $this->assertContains('.after', $this->selectors($css.'.after{background:#eee}'), 'the rest of the stylesheet is read');
    }

    public function test_an_escaped_comma_does_not_split_a_selector_list(): void
    {
        $this->assertSame(['.a\\,b', 'p'], $this->selectors('.a\\,b,p{color:#111}'));
    }

    /** @return array<string, array{0: string, 1: string}> value with var() and what it comes to; the browser never makes one token of two */
    public static function joinedTokens(): array
    {
        return [
            'control: separated already' => ['rgb(var(--n),var(--n) 14/var(--n))', 'rgb(12,12 14/12)'],
            'control: a function and a colour' => ['var(--f)0%', 'rgb(1 2 3)0%'],
            'control: an empty fallback' => ['var(--none,)blue', 'blue'],
            'a colour and its position' => ['var(--c)var(--p)', '#000 0%'],
            'a colour and a literal position' => ['var(--c)0%', '#000 0%'],
            'across an empty fallback' => ['var(--c)var(--none,)0%', '#000 0%'],
            'three numbers' => ['rgb(var(--n)var(--n)14)', 'rgb(12 12 14)'],
            'a number and a unit' => ['var(--n)px', '12 px'],
            'a sign and a number' => ['-var(--n)', '- 12'],
            'a name and a parenthesis' => ['var(--i)(255,0,0)', 'rgb (255,0,0)'],
            'a fallback' => ['var(--c)var(--none,0%)', '#000 0%'],
        ];
    }

    #[DataProvider('joinedTokens')]
    public function test_the_edge_of_a_var_ends_a_token(string $value, string $expected): void
    {
        $css = '--c:#000;--p:0%;--n:12;--f:rgb(1 2 3);--i:rgb;';

        foreach ([':root' => '//p', 'p' => '//p'] as $selector => $query) {
            [$parser, $document] = $this->parsed($selector.'{'.$css.'}', '<p>x</p>');
            $this->assertSame([$expected, false], $parser->substituteFor($document->query($query)[0], $value), $selector);
        }

        $this->assertSame($expected, $this->parsed(':root{'.$css.'}', '<p>x</p>')[0]->resolveVariables($value), 'the root map');
    }

    // Finding 5 of the review: two tokens kept apart must not become another valid colour.
    public function test_separated_tokens_are_no_alpha_channel(): void
    {
        [$color, $background, $approximate] = $this->colors('p{--n:12;background:#fff;color:rgb(var(--n)-5 0 0)}', '<p id="t">x</p>');

        $this->assertSame(['#ffffff', true], [$background, $approximate], "the browser drops $color");
        $this->assertSame(['#0c0c0c', false], array_values(array_diff_key($this->colors('p{--n:12;color:rgba(var(--n),var(--n),var(--n),1)}', '<p id="t">x</p>'), [1 => 0])));
    }

    public function test_unwraps_layer_supports_and_container_blocks(): void
    {
        $css = '@layer base, utilities; @layer base { a { color: red } } '
            .'@supports (display: grid) { .grid { color: blue } } '
            .'@container card (min-width: 400px) { .card { color: green } }';

        $this->assertSame(['a', '.grid', '.card'], $this->selectors($css));
    }

    // C5: a false @supports block is dropped, an undecidable one gives maybe rules, @document and @-moz-document are dropped.
    public function test_supports_conditions_are_evaluated(): void
    {
        $css = '@supports not (display: grid) { .false { color: red } } @supports (display: grid) { .true { color: red } } '
            .'@supports (-webkit-touch-callout: none) { .maybe { color: red } @supports not (display: grid) { .false { color: red } } } '
            .'.n { @supports (x: y) { color: red } @supports not (color: red) { color: blue } } '
            .'@-moz-document url-prefix() { .moz { color: red } } @document url-prefix() { .doc { color: red } } .after { color: red }';
        $rules = (new CssParser)->parseStylesheet($css);

        $this->assertSame(['.true' => false, '.maybe' => true, '.n' => true, '.after' => false], array_column($rules, 'maybe', 'selector'));
        $this->assertSame('red', $rules[2]['properties']['color']['value'], 'the false block nested in .n is dropped');
    }

    // R9 N1: a layer name the parser rejects only for its escapes leaves the layer order unknown (truncated).
    public function test_escaped_layer_names_make_the_order_approximate(): void
    {
        $parse = fn (string $css): CssParser => (new CssParser)->parse(HtmlDocument::fromHtml('<html><head><style>'.$css.'</style></head><body></body></html>'));

        $this->assertTrue($parse('@layer b, x\\.y, a; @layer a{p{color:#111}}')->isTruncated(), 'order statement');
        $this->assertTrue($parse('@layer x\\.y{p{color:#111}}')->isTruncated(), 'block');
        $this->assertFalse($parse('@layer b, 1x, a; @layer x y{p{color:#111}} @layer a{p{color:#111}}')->isTruncated(), 'invalid without an escape');
    }

    // R9 N2: a layer seen only behind viewport queries whose appearances straddle a sibling may rank either side of it.
    public function test_viewport_appearances_straddling_a_sibling_make_the_order_approximate(): void
    {
        [$parser, $document] = $this->parsed('@media (min-width:1000px){@layer b{.z{color:red}}} @layer a{p{color:#111}} @media (max-width:500px){@layer b{p{color:#ddd}}}', '<p id="t">x</p>');

        $this->assertSame(['colour', 'limit'], $parser->resolveColors($this->target($document))['uncertainty'], 'R15: the winning colour is unknown');
        $this->assertFalse($this->parsed('@media (min-width:640px){@layer b{.z{color:red}}} @layer a{p{color:#111}} @media (min-width:640px){@layer b{p{color:#ddd}}}', '<p id="t">x</p>')[0]->isTruncated(), 'the same condition again');
        $this->assertTrue($this->parsed('@media (min-width:640px){@layer b{.z{color:red}}} @layer a{p{color:#111}} @media (min-width:640px){@supports (-webkit-x:y){@layer b{p{color:#ddd}}}}', '<p id="t">x</p>')[0]->isTruncated(), 'a stronger condition');
        $this->assertFalse($this->parsed('@media (min-width:1000px){@layer b{.z{color:red}}} @media (max-width:500px){@layer b{p{color:#ddd}}} @layer a{p{color:#111}}', '<p id="t">x</p>')[0]->isTruncated(), 'no sibling in between');
    }

    // C4: layers rank by first appearance, a sub-layer inside its parent and below the parent's own rules; unlayered is PHP_INT_MAX.
    public function test_rules_carry_their_layer_rank(): void
    {
        $css = '@layer a, b; @layer b{.b{color:red}} @layer a{.a{color:red}} .u{color:red} @layer a.c{.c{color:red}} '
            .'@layer{.anon{color:red}} @layer b{@layer d{.d{color:red}}} @layer x, y{.invalid{color:red}} @layer 1x{.invalid{color:red}}'
            .' @layer -{.invalid{color:red}} @layer a.-{.invalid{color:red}} @layer x\\.y{.invalid{color:red}}';
        $rules = array_column((new CssParser)->parseStylesheet($css), 'layer', 'selector');

        // Post-order of a(c), b(d), anon: a.c 0, a 1, b.d 2, b 3, anon 4.
        $this->assertSame(['.b' => 3, '.a' => 1, '.u' => PHP_INT_MAX, '.c' => 0, '.anon' => 4, '.d' => 2], $rules);
    }

    // C4: layer names are shared by the sheets of a document; a sub-layer a later sheet adds ranks inside its parent.
    public function test_layer_ranks_span_the_stylesheets_of_a_document(): void
    {
        $document = HtmlDocument::fromHtml('<html><head><style>@layer a{.a{color:red}} @layer b{.b{color:red}}</style>'
            .'<style>@layer a.c{.c{color:red}} .u{color:red}</style></head><body></body></html>');

        $this->assertSame(['.a' => 1, '.b' => 2, '.c' => 0, '.u' => PHP_INT_MAX], array_column((new CssParser)->parse($document)->rules(), 'layer', 'selector'));
    }

    // C4: beyond MAX_LAYER_NAMES a new name joins its parent's last sub-layer (top level: the last layer), and the parse is truncated.
    public function test_layer_names_beyond_the_cap_share_their_parents_last_sub_layer(): void
    {
        $names = implode(',', array_map(fn (int $i): string => 'l'.$i, range(1, CssParser::MAX_LAYER_NAMES + 2)));
        $css = '@layer '.$names.'; @layer l1{@layer x{.x{color:red}} .l1{color:red}} @layer l'.(CssParser::MAX_LAYER_NAMES + 2).'{.last{color:red}}'
            .' @layer l'.(CssParser::MAX_LAYER_NAMES + 1).'{.over{color:red}} @layer l'.CssParser::MAX_LAYER_NAMES.'{.kept{color:red}}';
        $document = HtmlDocument::fromHtml('<html><head><style>'.$css.'</style></head><body></body></html>');
        $parser = (new CssParser)->parse($document);

        // The map is full: l1's new sub-layer x is l1's overflow sub-layer (rank 0), then l1 (1), l2 … lMAX (MAX), and the top-level overflow layer.
        $this->assertSame(['.x' => 0, '.l1' => 1, '.last' => CssParser::MAX_LAYER_NAMES + 1, '.over' => CssParser::MAX_LAYER_NAMES + 1, '.kept' => CssParser::MAX_LAYER_NAMES], array_column($parser->rules(), 'layer', 'selector'));
        $this->assertTrue($parser->isTruncated());
        $this->assertFalse((new CssParser)->parse(HtmlDocument::fromHtml('<html><head><style>@layer a, b; @layer a.c{p{color:red}}</style></head><body></body></html>'))->isTruncated());
    }

    // C4: a layer inside a style rule (CSS nesting) layers the nested declarations.
    public function test_layer_inside_a_style_rule(): void
    {
        $this->assertSame(['#111111', '#ffffff', false], $this->colors('.t{color:#111} p.t{@layer x{color:#ddd}}', '<p class="t" id="t">x</p>'), 'the unlayered rule wins over the layered nested declarations');
    }

    // C4: the custom properties honour layer order: the root map, an element's own declaration and a maybe rule.
    public function test_custom_properties_honour_layer_order(): void
    {
        $this->assertSame(['#111111', '#ffffff', false], $this->colors(':root{--fg:#111} @layer theme{:root{--fg:#ddd}} p{color:var(--fg)}', '<p id="t">x</p>'), 'root map');
        $this->assertSame(['#111111', '#ffffff', false], $this->colors('.t{--fg:#111} @layer x{p.t{--fg:#ddd}} p{color:var(--fg)}', '<p class="t" id="t">x</p>'), 'own declaration');
        $this->assertSame(['#111111', '#ffffff', false], $this->colors('p.t{--fg:#111} @layer x{:has(.q) .t{--fg:#ddd}} p{color:var(--fg)}', '<p class="t" id="t">x</p><i class="q"></i>'), 'a layered maybe rule cannot beat an unlayered declaration');
        $this->assertSame(['#111111', '#ffffff', false], $this->colors('*{--fg:#111} @layer x{*{--fg:#ddd}} p{color:var(--fg)}', '<p id="t">x</p>'), 'universal rules: unlayered wins');
        $this->assertSame(['#111111', '#ffffff', false], $this->colors('@layer x{*{--fg:#111!important}} *{--fg:#ddd!important} p{color:var(--fg)}', '<p id="t">x</p>'), 'universal rules: a layered !important wins');
    }

    // C4: a longhand and its shorthand are compared by layer before specificity (winningDeclaration()).
    public function test_shorthand_and_longhand_honour_layer_order(): void
    {
        [$parser, $document] = $this->parsed('.t{font:700 24px sans-serif} @layer u{p.t{font-weight:400}}', '<p class="t" id="t">x</p>');

        $this->assertTrue($parser->boldness($this->target($document)));
    }

    // C4: the cascade without hiding viewport declarations (hidesElement()) honours layer order: utilities beat base.
    public function test_revealing_cascade_honours_layer_order(): void
    {
        [$parser, $document] = $this->parsed('@media (min-width:640px){.x{display:none}} @layer base, utilities; @layer base{p.y{display:none}} @layer utilities{.z{display:block}}', '<p class="x y z" id="t">x</p>');

        $this->assertFalse($parser->hidesElement($this->target($document)), 'visible below the breakpoint');
    }

    public function test_media_is_kept_for_screen_and_dropped_for_print(): void
    {
        $css = '@media print { .p { color: red } } @media screen and (min-width: 40em) { .s { color: red } } '
            .'@media (prefers-color-scheme: dark) { .d { color: red } } @media not screen { .n { color: red } }';

        $this->assertSame(['.s', '.d'], $this->selectors($css));
    }

    public function test_drops_statement_and_descriptor_at_rules(): void
    {
        $css = '@charset "utf-8"; @import url("x.css") screen; @font-face { font-family: X; src: url(x.woff) } '
            .'@keyframes spin { from { color: red } to { color: blue } } @page { margin: 1cm } '
            .'@property --x { syntax: "<color>"; inherits: false; initial-value: red } p { color: #111 }';

        $this->assertSame(['p'], $this->selectors($css));
    }

    public function test_properties_keep_important_and_do_not_split_inside_parentheses_or_quotes(): void
    {
        $properties = (new CssParser)->parseProperties('COLOR: Red !IMPORTANT; background: url("data:image/svg+xml;utf8,<svg>;</svg>") #fff; content: "a;b"; color: blue');

        $this->assertSame(['value' => 'Red', 'important' => true], $properties['color']);
        $this->assertSame('url("data:image/svg+xml;utf8,<svg>;</svg>") #fff', $properties['background']['value']);
        $this->assertSame('"a;b"', $properties['content']['value']);
    }

    public function test_specificity(): void
    {
        $parser = new CssParser;

        $this->assertSame([0, 0, 1], $parser->calculateSpecificity('p'));
        $this->assertSame([0, 1, 0], $parser->calculateSpecificity('.btn'));
        $this->assertSame([1, 0, 0], $parser->calculateSpecificity('#header'));
        $this->assertSame([0, 1, 1], $parser->calculateSpecificity('div.btn'));
        $this->assertSame([1, 1, 1], $parser->calculateSpecificity('#nav .item a'));
        $this->assertSame([0, 2, 1], $parser->calculateSpecificity('a[href]:not(.x)'));
        $this->assertSame([0, 0, 2], $parser->calculateSpecificity('p::before'));
    }

    /** @return array<string, array{0: string, 1: array{int, int, int}}> */
    public static function attributeSelectorSpecificities(): array
    {
        return [
            'dot in a value' => ['a[href$=".pdf"]', [0, 1, 1]],
            'dot and star in a value' => ['[href*="example.com"]', [0, 1, 0]],
            'hash in a value' => ['a[href="#top"]', [0, 1, 1]],
            'bracket, dot and hash in a quoted value' => ['[data-x="a]b.c#d"]', [0, 1, 0]],
            'compound' => ['input[type="text"].big#id', [1, 2, 1]],
            'word match' => ['[class~="x"]', [0, 1, 0]],
            'plain attribute' => ['a[href]', [0, 1, 1]],
            'unclosed bracket' => ['a[href="x.y', [0, 1, 1]],
            'two attributes' => ['[a="1.2"][b=\'#c\']', [0, 2, 0]],
            'escaped quote in a value' => ['[a="x\\"].b#c"]', [0, 1, 0]],
            'escaped brackets in a class' => ['.a\\[b\\]', [0, 1, 0]],
            'tailwind length' => ['.w-\\[32px\\]', [0, 1, 0]],
            'tailwind color' => ['.bg-\\[\\#fff\\]', [0, 1, 0]],
            'tailwind variable' => ['.text-\\[color\\:var\\(--x\\)\\]', [0, 1, 0]],
            'tailwind arbitrary value with a dot' => ['.w-\\[1\\.5rem\\]', [0, 1, 0]],
            'tailwind with a descendant' => ['.p-\\[3px\\] a', [0, 1, 1]],
        ];
    }

    /** @param  array{int, int, int}  $expected */
    #[DataProvider('attributeSelectorSpecificities')]
    public function test_attribute_selectors_count_once_whatever_their_value_holds(string $selector, array $expected): void
    {
        $this->assertSame($expected, (new CssParser)->calculateSpecificity($selector));
    }

    /** @return array<string, array{0: string, 1: array{int, int, int}}> D2 */
    public static function argumentListSpecificities(): array
    {
        return [
            ':where() counts nothing' => [':where(#a .b)', [0, 0, 0]],
            ':is() counts its heaviest argument' => [':is(p,#a) .b', [1, 1, 0]],
            ':not() too' => ['a:not(.b,#c)', [1, 0, 1]],
            ':has() too' => ['.x:has(#a,p)', [1, 1, 0]],
            'Tailwind v4 dark variant' => ['.dark\\:x:where(.dark,.dark *)', [0, 1, 0]],
            'a complex argument' => [':is(ul.a > li, p) b', [0, 1, 3]],
            'compared from the left' => [':is(.a.b.c, #d p)', [1, 0, 1]],
            'nested lists' => ['p:not(:is(.a, :where(#b) i, .c.d))', [0, 2, 1]],
            ':where() inside :is()' => [':is(.a:where(#b), p)', [0, 1, 0]],
            ':is() inside :where()' => [':where(:is(#a, .b)) p', [0, 0, 1]],
            'an argument a browser drops' => [':is(*, ::before, p:after)', [0, 0, 0]],
            'an empty list' => ['p:is()', [0, 0, 1]],
            'case and commas in strings' => ['a:IS([title="#x,.y"], b)', [0, 1, 1]],
            'an escaped comma and parenthesis' => [':is(.a\\,b, .c\\))', [0, 1, 0]],
            ':nth-child() keeps its count' => ['li:nth-child(2 of .x)', [0, 2, 1]],
            'the types of :nth-child(… of S)' => [':nth-child(1 of p.y)', [0, 2, 1]],
            'the heaviest S' => ['ul :NTH-last-child(2n + 1 OF .a, p.b.c, i)', [0, 3, 2]],
            ':nth-child() without S' => ['li:nth-child( odd ) a:nth-child(even)', [0, 2, 2]],
            'namespace prefixes' => ['svg|a *|b |c', [0, 0, 3]],
            'a list inside S' => [':nth-child(even of :is(#a, p) i)', [1, 1, 1]],
            'an unclosed list' => [':is(.a .b', [0, 2, 0]],
            'relative :has()' => ['h2:has(+ p.x)', [0, 1, 2]],
        ];
    }

    /** @param  array{int, int, int}  $expected */
    #[DataProvider('argumentListSpecificities')]
    public function test_argument_lists_count_their_heaviest_argument(string $selector, array $expected): void
    {
        $this->assertSame($expected, (new CssParser)->calculateSpecificity($selector));
    }

    public function test_selector_to_xpath_supports_the_documented_subset(): void
    {
        $document = HtmlDocument::fromHtml('<html><body><main><ul class="nav main"><li><a href="/de/kontakt" data-x="a b" id="k" lang="de-AT">K</a></li><li><a>L</a></li></ul></main></body></html>');
        $parser = new CssParser;
        $count = fn (string $selector) => count($document->query($parser->simpleSelectorToXpath($selector)));

        $this->assertSame(1, $count(':root'));
        $this->assertSame(1, $count('ul.nav.main > li > a#k'));
        $this->assertSame(2, $count('main a'));
        $this->assertSame(1, $count('a:link'));
        $this->assertSame(1, $count('li:first-child a'));
        $this->assertSame(1, $count('li:last-child > a'));
        $this->assertSame(1, $count('a:not([href])'));
        $this->assertSame(1, $count('[href^="/de"]'));
        $this->assertSame(1, $count('[href$=kontakt]'));
        $this->assertSame(1, $count("[href*='kont']"));
        $this->assertSame(1, $count('[data-x~="b"]'));
        $this->assertSame(1, $count('[lang|=de]'));
        $this->assertSame(1, $count('*[id="k"]'));
    }

    public function test_unsupported_selectors_are_null(): void
    {
        $parser = new CssParser;

        foreach (['a:hover', 'a:focus', 'li:nth-child(2)', 'p::before', 'h1 + p', 'h1 ~ p', 'a:not(:focus-visible)', '[href="x" i]', '', '> a'] as $selector) {
            $this->assertNull($parser->simpleSelectorToXpath($selector), $selector);
        }
    }

    /** @return array<string, array{0: string, 1: list<string>}> D1: a selector with an argument list and the ids of the elements it matches at rest */
    public static function argumentListSelectors(): array
    {
        return [
            ':is() before a descendant' => [':is(.a,.b) p', ['p1', 'p2', 'p3']],
            ':where() on the subject, itself or below' => ['.x:where(.dark, .dark *)', ['x1', 'x2']],
            'a child combinator and a nested :not()' => [':where(.space > :not(:last-child))', ['l1', 'l2']],
            'an argument that needs a state' => [':is(:where(.group):hover *)', []],
            'a state in one argument only' => ['p:is(.b:hover, .lead)', ['p2']],
            'an argument that names a pseudo-element' => [':is(.a::before,.b)', ['b1', 'p1']],
            'a legacy pseudo-element' => [':is(.a:after,.b)', ['b1', 'p1']],
            'only pseudo-elements' => ['p:where(::before, ::after)', []],
            'a list in :not()' => ['a:not(.btn,.link)', ['k3']],
            'a descendant in :not()' => ['p:not(.a p)', ['p3', 'q1', 'x2']],
            'typography' => [':where(blockquote):not(:where([class~="not-prose"],[class~="not-prose"] *))', ['q0']],
            'Tailwind v4 *:' => [':is(.space > *)', ['l1', 'l2', 'l3']],
            'nested four deep' => [':is(:where(:is(:where(.a)))) > p', ['p1', 'p2']],
            'types and case' => ['main :IS(P, blockquote):Where(.b, #q0)', ['p1', 'q0']],
            'commas, parentheses and colons in strings' => ['a:is([title="a,b)"], [title="::x :hover"])', ['k1', 'k2']],
            'escapes' => [':is(.w-\[calc\(1px\,2px\)\], .hover\:u)', ['k1', 'k2']],
            'an empty list' => ['p:is()', []],
            'a list of whitespace' => ['p:where( )', []],
            'an empty argument' => ['p:is(.b,, .lead,)', ['p1', 'p2']],
            'a universal argument' => ['p:where(*, ::before)', ['p1', 'p2', 'p3', 'q1', 'x2']],
            'the negated universal' => ['p:not(*, .a)', []],
            'nothing negated is everything' => ['p:not(:is(::before))', ['p1', 'p2', 'p3', 'q1', 'x2']],
            'the root' => [':where(:root)', ['h']],
            'the nearest ancestor is not the one that fits' => [':is(.n1 > .n2 .n3)', ['n5']],
            'an :is() ancestor with ancestors of its own' => [':is(main .b) p', ['p3']],
            'a list closed under descendants on an ancestor' => ['.c:where(.dark, .dark *) p', ['x2']],
        ];
    }

    private const ARGUMENT_LIST_PAGE = '<html id="h"><body><main id="m"><div class="a" id="a1"><p class="b" id="p1">x</p><p class="lead" id="p2">x</p></div><div class="b" id="b1"><p id="p3">x</p></div>'
        .'<ul class="space group" id="u1"><li id="l1">x</li><li id="l2">x</li><li id="l3">x</li></ul>'
        .'<blockquote id="q0">x</blockquote><div class="not-prose" id="np"><blockquote id="q2"><p id="q1">x</p></blockquote></div>'
        .'<a class="btn w-[calc(1px,2px)]" title="a,b)" id="k1">x</a><a class="link hover:u" title="::x :hover" id="k2">x</a><a id="k3">x</a>'
        .'<section class="dark x" id="x1"><div class="c" id="c1"><p class="x" id="x2">x</p></div></section><div class="x c" id="x3"></div>'
        .'<div class="n1" id="n1"><div class="n2" id="n2"><div class="n4" id="n3"><div class="n2" id="n4"><i class="n3" id="n5">x</i></div></div></div></div></main></body></html>';

    /** @param  list<string>  $ids */
    #[DataProvider('argumentListSelectors')]
    public function test_argument_lists_match_what_a_browser_matches(string $selector, array $ids): void
    {
        $document = HtmlDocument::fromHtml(self::ARGUMENT_LIST_PAGE);
        $parser = new CssParser;
        $id = fn (DOMElement $element): string => $element->getAttribute('id');
        $expression = $parser->simpleSelectorToXpath($selector);
        $this->assertNotNull($expression);
        $matched = array_map($id, $document->query($expression));
        $match = $parser->matchExpression($selector)['expression'];
        $byElement = array_filter($document->query('//*'), fn (DOMElement $element): bool => $document->xpath()->evaluate('boolean('.$match.')', $element) === true);

        $this->assertSame($matched, array_values(array_map($id, $byElement)), 'the expression a single element is tested with decides the same');
        sort($ids);
        sort($matched);
        $this->assertSame($ids, $matched);
    }

    // D1: an argument outside the subset, a state inside :not() and an invalid argument of :not() keep the selector unsupported.
    public function test_argument_lists_outside_the_subset_are_null(): void
    {
        $parser = new CssParser;

        foreach ([':is(.a:has(b)) p', '.a:is(h2 + p)', ':where(.a ~ .b)', ':is(li:nth-child(2), .a)', ':not(.a, :focus-visible)', ':not(:is(:hover))', ':not(.a, :not(:visited))',
            ':not()', ':not(.a,)', ':not(.a, ::before)', ':is(.a > )', ':is(> .a)', ':is(.a', ':is(.a)b', ':is(.\\32 xl .y)', ':matches(.a)', '.a > '] as $selector) {
            $this->assertNull($parser->simpleSelectorToXpath($selector), $selector);
            $this->assertNull($parser->matchExpression($selector), $selector);
        }
    }

    // libxml does not insert the <tbody> a browser implies: a list that depends on it is not decided. Plain selectors are, as before.
    public function test_argument_lists_that_depend_on_an_implied_tbody_are_null(): void
    {
        $parser = new CssParser;

        foreach ([':where(table > tr) td', ':where(tbody > tr) td', ':is(thead, tbody) td', ':is(.t > tr) td', 'td:not(table > tr > td, .n)', 'tbody td:is(.a, .b)', ':is(table, .t) > tr td', 'table > :is(tr, .n) td'] as $selector) {
            $this->assertNull($parser->simpleSelectorToXpath($selector), $selector);
            $this->assertNull($parser->matchExpression($selector), $selector);
        }

        foreach (['table > tr td', 'tbody > tr td', 'tr:not(tbody)', ':where(thead > tr) th', ':where(table tr) td', ':is(tr > td)'] as $selector) {
            $this->assertNotNull($parser->simpleSelectorToXpath($selector), $selector);
        }

        $table = '<table><tr><td id="t">x</td></tr></table>';
        $this->assertSame(['colour'], $this->uncertaintyOf(':where(tbody > tr) td{color:#aaa}', $table), 'a browser matches');
        $this->assertSame(['colour'], $this->uncertaintyOf(':where(table > tr) td{color:#aaa}', $table), 'a browser does not');
    }

    /** @return array<string, array{0: string, 1: string, 2: bool}> selector, attributes of a <button> and whether a browser matches it */
    public static function attributeValueSelectors(): array
    {
        return [
            'type in another case' => ['[type="submit"]', 'type="SUBMIT"', true],
            'the selector in another case' => ['[type=SUBMIT]', 'type="submit"', true],
            'negated in a list' => ['button:not([type="submit"], .n)', 'type="SUBMIT"', false],
            'dir in a list' => [':where([dir="rtl"], [dir="rtl"] *)', 'dir="RTL"', true],
            'a language prefix' => ['[lang|=de]', 'lang="DE-at"', true],
            'the start of rel' => ['[rel^=No]', 'rel="nofollow"', true],
            'the end of rel' => ['[rel$=OW]', 'rel="nofollow"', true],
            'a part of rel' => ['[rel*=FOLL]', 'rel="nofollow"', true],
            'a word of rel' => ['[rel~=B]', 'rel="a b"', true],
            'an empty value of a missing attribute' => ['[type=""]', '', false],
            'an empty value' => ['[type=""]', 'type=""', true],
            'only ASCII letters fold' => ['[type="Ä"]', 'type="ä"', false],
            'a data attribute keeps its case' => ['[data-x="a"]', 'data-x="A"', false],
            'title keeps its case' => ['button:not([title="a"], .n)', 'title="A"', true],
            'an escaped colon in quotes' => ['[class~="md\\:x"]', 'class="md:x"', true],
            'negated in a list, with an escape' => ['button:not([class~="md\\:x"], .n)', 'class="md:x"', false],
            'single quotes' => ["[title='a\\'b']", 'title="a\'b"', true],
            'escaped quotes and brackets' => ['[title="a\\"] b"]', "title='a\"] b'", true],
            'a hex escape in quotes' => ['[title="\\32 xl\\3a y"]', 'title="2xl:y"', true],
            'an escaped line break in quotes' => ["[title=\"a\\\nb\"]", 'title="ab"', true],
            'the end in characters, not bytes' => ['[title$="ß"]', 'title="Fuß"', true],
        ];
    }

    #[DataProvider('attributeValueSelectors')]
    public function test_attribute_values_are_compared_as_a_browser_does(string $selector, string $attributes, bool $matches): void
    {
        $document = HtmlDocument::fromHtml('<html><body><button '.$attributes.'>x</button></body></html>');
        $expression = (new CssParser)->simpleSelectorToXpath($selector);

        $this->assertNotNull($expression);
        $this->assertCount($matches ? 1 : 0, $document->query($expression));
    }

    /** @return array<string, array{0: string, 1: string}> D1: a selector at a bound of the argument lists and the same one beyond it */
    public static function argumentListBounds(): array
    {
        $list = fn (int $count, string $prefix = '.a'): string => ':is('.implode(',', array_map(fn (int $i): string => $prefix.$i, range(1, $count))).')';
        $nested = fn (int $levels): string => str_repeat(':is(', $levels).'.a'.str_repeat(')', $levels);
        $descendants = fn (int $count): string => ':is(.a'.str_repeat(' .a', $count).')';

        return [
            'arguments of a list' => [$list(16), $list(17)],
            'arguments of a selector' => [str_repeat($list(16), 4), str_repeat($list(16), 4).':is(.b)'],
            'nested lists' => [$nested(4), $nested(5)],
            'descendant combinators in one argument' => [$descendants(4), $descendants(5)],
            'descendant combinators in several arguments' => [':is(.a *, .b *):not(.c *, .d *)', ':is(.a *, .b *):not(.c *, .d *, .e *)'],
            'simple selectors tested on every ancestor' => [$list(6).' p', $list(7).' p'],
            'types tested on every ancestor cost a third' => [$list(16, 'x-').' p', ':is(.b.c, '.substr($list(13, 'x-'), 4).' p'],
            'values compared in any case cost more' => [':is([type=a], [type=b], [dir=c]) p', ':is([type=a], [type=b], [dir=c], i) p'],
            'searched values too' => [':is([data-a^=a], [data-b*=b], [class$=c]) p', ':is([data-a^=a], [data-b*=b], [class$=c], i) p'],
            'and both together most' => [':is([lang|=a], .b.c) p', ':is([lang|=a], [rel~=b]) p'],
            'simple selectors tested on every ancestor, in the lists' => [':is(.a.b.c *, .d.e.f *)', ':is(.a.b.c *, .d.e.f.g *)'],
            'simple selectors' => [':is(.a'.str_repeat('.b', 127).')', ':is(.a'.str_repeat('.b', 128).')'],
            'universal compounds' => [':is(.a)'.str_repeat(' > *', 378).' > .c', ':is(.a)'.str_repeat(' > *', 379).' > .c'],
            'empty lists count as an argument each' => ['p'.str_repeat(':where()', 64), 'p'.str_repeat(':where()', 65)],
            'bytes of a list' => [':is(.a'.str_repeat(' ', 4094).')', ':is(.a'.str_repeat(' ', 4095).')'],
            'walks inside a walk' => ['.c:where(.dark, .dark *) p', '.c:where(.dark > *, .dark *) p'],
            'a negated walk inside a walk' => ['p:not(.dark *)', '.c:not(.dark *) p'],
        ];
    }

    #[DataProvider('argumentListBounds')]
    public function test_argument_lists_are_bounded(string $within, string $beyond): void
    {
        $parser = new CssParser;

        $this->assertNotNull($parser->simpleSelectorToXpath($within));
        $this->assertNull($parser->simpleSelectorToXpath($beyond));
    }

    // libxml limits the depth of an XPath expression: the longest chain within the bounds is evaluated without an error.
    public function test_the_longest_chain_with_an_argument_list_is_evaluated(): void
    {
        $document = HtmlDocument::fromHtml('<html><body><p class="c">x</p></body></html>');
        $selector = ':is(.a)'.str_repeat(' > *', 378).' > .c';
        $parser = new CssParser;

        $this->assertSame([], $document->query($parser->simpleSelectorToXpath($selector)));
        $this->assertSame('false', $document->xpath()->evaluate('string(boolean('.$parser->matchExpression($selector)['expression'].'))', $document->query('//p')[0]));
        $this->assertSame(['colour'], $this->uncertaintyOf(':is(.a)'.str_repeat(' > *', 1500).' > .c{color:#111}', '<div class="a"><p id="t" class="c">x</p></div>'), 'a maybe rule beyond them');
    }

    // Selectors without a list keep no bound: a chain of :not(<compound>) and any number of combinators, as before.
    public function test_selectors_without_argument_lists_are_not_bounded(): void
    {
        $parser = new CssParser;

        $this->assertNotNull($parser->simpleSelectorToXpath('p'.str_repeat(':not(.a)', 300)));
        $this->assertNotNull($parser->simpleSelectorToXpath(str_repeat('.a.b.c.d ', 20).'p'));
    }

    // D2: a :where() rule loses to an earlier type selector (Tailwind's preflight, the typography plugin), an :is() rule wins.
    public function test_argument_lists_take_part_in_the_cascade_with_their_specificity(): void
    {
        $body = '<div class="b"><p id="t" class="a">x</p></div>';

        $this->assertSame('#aa0000', $this->colors('p{color:#a00} :where(#t){color:#0a0}', $body)[0]);
        $this->assertSame('#aa0000', $this->colors('p.a{color:#a00} .a:where(.b, .b *){color:#0a0}', $body)[0], '(0,1,1) beats (0,1,0)');
        $this->assertSame('#00aa00', $this->colors('.a{color:#a00} .a:where(.b, .b *){color:#0a0}', $body)[0], 'the later of two (0,1,0)');
        $this->assertSame('#00aa00', $this->colors('.b :is(p, #none){color:#0a0} p.a.a{color:#a00}', $body)[0], 'the heaviest argument counts, whichever matched');
        $this->assertSame(['colour'], $this->uncertaintyOf('p{color:#a00} .a:where(#none, .b *):nth-child(1){color:#0a0}', $body), 'a maybe rule of (0,2,0)');
        $this->assertSame([], $this->uncertaintyOf('p{color:#a00} :where(.a:nth-child(1)){color:#0a0}', $body), 'a maybe rule of (0,0,0) cannot win');
        $this->assertSame(['colour'], $this->uncertaintyOf('div p.a.a{color:#a00} p:nth-child(1 of p.a){color:#0a0}', $body), 'a maybe rule of (0,2,2) wins in a browser');
    }

    // daisyUI 5 declares its default theme on `:where(:root)`: every element inherits it, and a theme attribute wins.
    public function test_custom_properties_on_a_where_root_rule_are_inherited(): void
    {
        $css = ':where(:root),[data-theme=light]{--fg:#999} [data-theme=dark]{--fg:#111} p{color:var(--fg)}';

        $this->assertSame(['#999999', '#ffffff', false], $this->colors($css, '<div><p id="t">x</p></div>'));
        $this->assertSame(['#111111', '#ffffff', false], $this->colors($css, '<div data-theme="dark"><p id="t">x</p></div>'));
        $this->assertSame(['#999999', '#ffffff', false], $this->colors(':where(*, ::before, ::after){--fg:#999} p{color:var(--fg)}', '<p id="t">x</p>'), 'a universal list is the universal selector');
    }

    // content-visibility:hidden is read from maybe rules only, so a rule with an argument list stays one, for the elements it matches.
    public function test_hidden_content_visibility_behind_an_argument_list_stays_approximate(): void
    {
        $css = ':where(.x, .y) p{content-visibility:hidden}';

        $this->assertSame(['limit'], $this->uncertaintyOf($css, '<div class="x"><p id="t">x</p></div>'));
        $this->assertSame([], $this->uncertaintyOf($css, '<div class="x"><i>x</i></div><p id="t">x</p>'));
    }

    public function test_escaped_class_names_are_supported(): void
    {
        [$parser, $document] = $this->parsed('.md\:text-gray-400 { color: #9ca3af }', '<p id="t" class="md:text-gray-400">x</p>');

        $this->assertSame('#9ca3af', $parser->resolveColors($this->target($document))['foreground']->toHex());
    }

    public function test_cascade_orders_by_important_then_specificity_then_source_order(): void
    {
        $this->assertSame('#0000ff', $this->colors('p { color: red } p { color: blue }', '<p id="t">x</p>')[0]);
        $this->assertSame('#ff0000', $this->colors('#t { color: red } p { color: blue }', '<p id="t">x</p>')[0]);
        $this->assertSame('#008000', $this->colors('p { color: green !important } #t { color: red }', '<p id="t">x</p>')[0]);
        $this->assertSame('#ff0000', $this->colors('p { color: blue }', '<p id="t" style="color: red">x</p>')[0]);
        $this->assertSame('#0000ff', $this->colors('p { color: blue !important }', '<p id="t" style="color: red">x</p>')[0]);
    }

    public function test_pseudo_class_and_pseudo_element_rules_do_not_apply(): void
    {
        $this->assertSame(['#000000', '#ffffff', false], $this->colors('p:hover { color: red } p::first-line { color: red } p:focus { background: black }', '<p id="t">x</p>'));
    }

    public function test_colour_syntaxes(): void
    {
        $this->assertSame('#ff6347', $this->colors('p { color: Tomato }', '<p id="t">x</p>')[0]);
        $this->assertSame('#ff0000', $this->colors('p { color: hsl(0 100% 50%) }', '<p id="t">x</p>')[0]);
        $this->assertSame('#808080', $this->colors('p { color: rgba(0, 0, 0, .5) }', '<p id="t">x</p>')[0]);
        $this->assertSame('#7f7f7f', $this->colors('p { color: #00000080 }', '<p id="t">x</p>')[0]);
    }

    public function test_background_inherits_through_transparent_and_composites_alpha(): void
    {
        $this->assertSame('#000080', $this->colors('div { background: navy } p { background-color: transparent }', '<div><p id="t">x</p></div>')[1]);
        $this->assertSame('#808080', $this->colors('div { background: #000 } p { background: rgba(255,255,255,.5) }', '<div><p id="t">x</p></div>')[1]);
    }

    public function test_unresolvable_values_walk_up_and_are_approximate(): void
    {
        $this->assertSame(['#333333', '#ffffff', true], $this->colors('body { color: #333 } p { color: var(--muted) }', '<p id="t">x</p>'));
        $this->assertSame(['#000000', '#eeeeee', true], $this->colors('body { background: #eee } p { background: var(--bg) }', '<p id="t">x</p>'));
        $this->assertSame(['#333333', '#ffffff', true], $this->colors('body { color: #333 } p { color: revert }', '<p id="t">x</p>'), 'revert depends on the UA stylesheet');
        $this->assertSame(['#333333', '#ffffff', false], $this->colors('body { color: #333 } p { color: currentColor }', '<p id="t">x</p>'), 'currentColor is the inherited colour, exactly');
    }

    public function test_inherited_resolved_colours_are_exact(): void
    {
        $this->assertSame(['#dddddd', '#ffffff', false], $this->colors('.parent-light { color: #ddd }', '<div class="parent-light"><span id="t">x</span></div>'));
    }

    public function test_gradients_use_the_first_stop_and_are_approximate(): void
    {
        $this->assertSame(['#000000', '#112233', true], $this->colors('p { background: linear-gradient(to right, #123 0%, #fff 100%) }', '<p id="t">x</p>'));
    }

    public function test_url_is_stripped_before_scanning_the_shorthand(): void
    {
        $this->assertSame('#000000', $this->colors('p { background: url(red.png) no-repeat #000 }', '<p id="t">x</p>')[1]);
        $this->assertSame('#ffffff', $this->colors('p { background: url("data:image/svg+xml;utf8,<svg fill=\'red\'></svg>") }', '<p id="t">x</p>')[1]);
    }

    public function test_background_shorthand_versus_longhand_precedence(): void
    {
        $this->assertSame('#0000ff', $this->colors('p { background-color: red } p { background: blue }', '<p id="t">x</p>')[1]);
        $this->assertSame('#ff0000', $this->colors('p { background: blue } p { background-color: red }', '<p id="t">x</p>')[1]);
        $this->assertSame('#ff0000', $this->colors('#t { background-color: red } p { background: blue }', '<p id="t">x</p>')[1]);
    }

    public function test_inline_style_is_parsed_and_public(): void
    {
        $document = HtmlDocument::fromHtml('<html><body><a id="t" href="/" style="outline:none; BOX-SHADOW: 0 0 0 3px #005fcc">x</a></body></html>');

        $style = (new CssParser)->inlineStyle($this->target($document));

        $this->assertSame('none', $style['outline']['value']);
        $this->assertSame('0 0 0 3px #005fcc', $style['box-shadow']['value']);
        $this->assertSame('a{}', CssParser::stripComments('a/* x */{}'));
    }

    // An inlined source map is one comment of hundreds of kilobytes; without the JIT a regular expression gives up on it.
    public function test_comments_of_any_length_are_removed(): void
    {
        $long = '/*# sourceMappingURL=data:application/json;base64,'.str_repeat('A*', 600000).' */';
        $jit = ini_set('pcre.jit', '0');

        try {
            $this->assertSame('a{}b{}', CssParser::stripComments("a{}{$long}b{}"));
        } finally {
            ini_set('pcre.jit', (string) $jit);
        }

        $this->assertSame('ab', CssParser::stripComments('a/**//*/ x */b/* open'));
        $this->assertSame('a / b * c', CssParser::stripComments('a / b * c'));
    }

    /** @return array<string, array{0: string, 1: string}> a selector and the same read from the root downwards */
    public static function plainSelectorsReadUpwards(): array
    {
        $class = fn (string $name): string => "[contains(concat(' ', normalize-space(@class), ' '), ' {$name} ')]";

        return [
            'descendant' => ['.dark p', '//*'.$class('dark').'//p'],
            'child' => ['section > div', '//section/div'],
            'two descendants' => ['main .n2 i', '//main//*'.$class('n2').'//i'],
            'a child below a descendant' => ['.n1 > .n2 .n3', '//*'.$class('n1').'/*'.$class('n2').'//*'.$class('n3')],
            'a descendant below a child' => ['.n1 .n4 > .n2 > i', '//*'.$class('n1').'//*'.$class('n4').'/*'.$class('n2').'/i'],
            'repeated classes count once' => [str_repeat('.n2', 70).' i', '//*'.$class('n2').'//i'],
            'the nearest does not fit' => ['.n4 .n2 .n2 i', '//*'.$class('n4').'//*'.$class('n2').'//*'.$class('n2').'//i'],
            'no match' => ['.n3 .n1', '//*'.$class('n3').'//*'.$class('n1')],
        ];
    }

    #[DataProvider('plainSelectorsReadUpwards')]
    public function test_plain_selectors_match_the_same_elements_read_upwards(string $selector, string $downwards): void
    {
        $document = HtmlDocument::fromHtml(self::ARGUMENT_LIST_PAGE);
        $paths = fn (string $expression): array => array_map(fn (DOMElement $element) => $element->getNodePath(), $document->query($expression));

        $this->assertSame($paths($downwards), $paths((new CssParser)->simpleSelectorToXpath($selector)));
    }

    // Conditions on parents nest, and libxml's expression parser stops at a depth.
    public function test_a_chain_of_any_number_of_parents_is_evaluated(): void
    {
        $chain = 'main'.str_repeat(' > *', 2000);

        foreach ([$chain.' > p', $chain.' > .c', $chain.' > #t'] as $selector) {
            [$parser, $document] = $this->parsed($selector.'{color:#111} main p{color:#222}', '<main><p id="t" class="c">x</p></main>');

            $this->assertSame('#222222', $parser->resolveColors($this->target($document))['foreground']->toHex());
            $this->assertSame([], $this->uncertaintyOf($selector.'{color:#111}', '<main><p id="t" class="c">x</p></main>'));
        }
    }

    // An XPath query cannot be interrupted: conditions tested on every ancestor of every element are limited without lists too.
    public function test_a_selector_that_asks_too_much_of_the_ancestors_is_not_decided(): void
    {
        $parser = new CssParser;
        $classes = fn (int $count): string => implode('', array_map(fn (int $i): string => ".c$i", range(1, $count)));

        $this->assertNotNull($parser->simpleSelectorToXpath($classes(6).' .x'));
        $this->assertNull($parser->simpleSelectorToXpath($classes(7).' .x'));
        $this->assertNull($parser->matchExpression($classes(7).' .x'));
        $this->assertNotNull($parser->simpleSelectorToXpath($classes(70).' > .x'), 'once per element');
        $this->assertNotNull($parser->simpleSelectorToXpath($classes(70)));
        $this->assertNotNull($parser->simpleSelectorToXpath(str_repeat('* ', 63).'p'));
        $this->assertNull($parser->simpleSelectorToXpath(str_repeat('* ', 64).'p'));
        $this->assertSame(['colour'], $this->uncertaintyOf($classes(7).' p{color:#aaa}', '<div class="'.str_replace('.', ' ', $classes(7)).'"><p id="t">x</p></div>'));
    }

    public function test_index_is_used_even_without_matching_rules(): void
    {
        [$parser, $document] = $this->parsed('', '<p id="t">x</p>');

        $this->assertFalse($parser->isTruncated());
        $this->assertSame(['#000000', '#ffffff', false], [
            $parser->resolveColors($this->target($document))['foreground']->toHex(),
            $parser->resolveColors($this->target($document))['background']->toHex(),
            $parser->resolveColors($this->target($document))['approximate'],
        ]);
        $this->assertTrue($parser->isIndexed());
    }

    public function test_parse_collects_rules_and_the_index_is_built_lazily_once(): void
    {
        [$parser, $document] = $this->parsed('.a { color: #123456 }', '<p id="t" class="a">x</p>');

        $this->assertCount(1, $parser->rules());
        $this->assertFalse($parser->isIndexed(), 'parse() only tokenizes');
        $this->assertSame(0, $parser->indexBuilds());

        $this->assertSame('#123456', $parser->declarationsFor($this->target($document))['color']['value']);
        $parser->resolveColors($this->target($document));
        $parser->hidesElement($this->target($document));

        $this->assertTrue($parser->isIndexed());
        $this->assertSame(1, $parser->indexBuilds());
    }

    public function test_lone_class_rules_match_escaped_and_repeated_class_tokens(): void
    {
        [$parser, $document] = $this->parsed('.md\\:muted { color: #123456 } .x { background-color: #fefefe }', "<p id=\"t\" class=\"x\tmd:muted md:muted\">x</p><p class=\"xx\" id=\"u\">y</p>");

        $this->assertSame(['#123456', '#fefefe', false], $this->colors('.md\\:muted { color: #123456 } .x { background-color: #fefefe }', "<p id=\"t\" class=\"x\tmd:muted md:muted\">x</p>"));
        $this->assertCount(2, $parser->declarationsFor($this->target($document)));
        $this->assertSame([], $parser->declarationsFor($document->elementsById()['u']));
    }

    public function test_index_build_stops_at_the_deadline_and_marks_results_approximate(): void
    {
        [$parser, $document] = $this->parsed('.a { color: #123456 }', '<p id="t" class="a">x</p>');

        $parser->buildIndex(microtime(true) - 1.0);

        $this->assertTrue($parser->isIndexed());
        $this->assertTrue($parser->isTruncated());
        $colors = $parser->resolveColors($this->target($document));
        $this->assertTrue($colors['approximate']);
        $this->assertSame('#000000', $colors['foreground']->toHex(), 'rules after the deadline are not applied');

        $parser->buildIndex();
        $this->assertSame(1, $parser->indexBuilds(), 'an existing index is not rebuilt');
    }

    public function test_overflowing_the_rule_index_marks_results_approximate(): void
    {
        $css = '';

        for ($i = 0; $i <= CssParser::MAX_INDEXED_RULES; $i++) {
            $css .= ".u{$i} { color: #111 } .n{$i} { margin: 0 } ";
        }

        [$parser, $document] = $this->parsed($css.'p { color: red }', '<p id="t" class="u1">x</p>');

        $this->assertTrue($parser->isTruncated());
        $colors = $parser->resolveColors($this->target($document));
        $this->assertTrue($colors['approximate']);
        $this->assertSame('#111111', $colors['foreground']->toHex(), 'rules beyond the cap are not applied');
    }

    public function test_font_size_and_weight(): void
    {
        [$parser, $document] = $this->parsed('.big { font-size: 1.5rem } .pt { font-size: 14pt; font-weight: 700 } .em { font-size: 2em }',
            '<h1 id="h">x</h1><p class="big" id="b">x</p><p class="pt" id="p">x</p><div class="em"><span class="em" id="e">x</span></div><h4 id="h4">x</h4>');
        $byId = $document->elementsById();

        $this->assertEqualsWithDelta(32.0, $parser->fontSizePx($byId['h']), 0.01);
        $this->assertEqualsWithDelta(24.0, $parser->fontSizePx($byId['b']), 0.01);
        $this->assertEqualsWithDelta(18.67, $parser->fontSizePx($byId['p']), 0.01);
        $this->assertEqualsWithDelta(64.0, $parser->fontSizePx($byId['e']), 0.01);
        $this->assertTrue($parser->isBold($byId['p']));
        $this->assertTrue($parser->isBold($byId['h4']));
        $this->assertFalse($parser->isBold($byId['b']));
    }

    /** Lower bound of the font size of #t (a p inside the body unless $body says otherwise). */
    private function lowerBound(string $css, string $body = '<p id="t">x</p>'): ?float
    {
        [$parser, $document] = $this->parsed($css, $body);

        return $parser->fontSizeLowerBoundPx($this->target($document));
    }

    /** @return array<string, array{0: string, 1: ?float}> */
    public static function fontSizeLowerBounds(): array
    {
        return [
            '16px' => ['16px', 16.0],
            '2rem' => ['2rem', 32.0],
            'clamp(2rem, 5vw, 3rem)' => ['clamp(2rem, 5vw, 3rem)', 32.0],
            'min(20px, 2rem)' => ['min(20px, 2rem)', 20.0],
            'max(1rem, 5vw)' => ['max(1rem, 5vw)', 16.0],
            'calc(1rem + 2px)' => ['calc(1rem + 2px)', 18.0],
            '150%' => ['150%', 24.0],
            'var(--x)' => ['var(--x)', 30.0],
            '5vw' => ['5vw', null],
            'calc(100vw - 2rem)' => ['calc(100vw - 2rem)', null],
        ];
    }

    #[DataProvider('fontSizeLowerBounds')]
    public function test_font_size_lower_bound(string $value, ?float $expected): void
    {
        $bound = $this->lowerBound(":root{--x:1.875rem} p{font-size:$value}");

        $expected === null ? $this->assertNull($bound) : $this->assertEqualsWithDelta($expected, $bound, 0.001);
    }

    /** @return array<string, array{0: string, 1: ?float}> */
    public static function fontSizeLowerBoundForms(): array
    {
        return [
            'absolute unit' => ['12pt', 16.0],
            'keyword' => ['x-large', 24.0],
            'relative keyword' => ['larger', 19.2],
            'inherit' => ['inherit', 16.0],
            'initial' => ['initial', 16.0],
            'em' => ['1.5em', 24.0],
            'scientific notation' => ['1.5e1px', 15.0],
            'uppercase' => ['CALC(1REM + 2PX)', 18.0],
            'product, number first' => ['calc(2 * 1rem)', 32.0],
            'product, number last' => ['calc(1rem * 1.5)', 24.0],
            'products bind tighter than sums' => ['calc(1rem + 2 * 3px)', 22.0],
            'parentheses and nested functions' => ['calc((1rem + 2px) * 2 + min(4px, 1em))', 40.0],
            'number products' => ['calc(2 * 3 * 1px)', 6.0],
            'a negative sum is clamped to zero' => ['calc(-2px)', 0.0],
            'clamp: the maximum caps the preferred value' => ['clamp(1vw, 30px, 10px)', 10.0],
            'clamp: the preferred value above the minimum' => ['clamp(10px, 20px, 30px)', 20.0],
            'clamp: unknown minimum' => ['clamp(1vw, 20px, 30px)', 20.0],
            'clamp: unknown minimum and maximum' => ['clamp(1vw, 20px, 5vw)', null],
            'min with an unknown argument' => ['min(20px, 5vw)', null],
            'max without a known argument' => ['max(5vw, 1vh)', null],
            'container and font-relative units' => ['calc(1cqi + 1ex)', null],
            'negative factor' => ['calc(-1 * 1rem)', null],
            'subtraction' => ['calc(2rem - 2px)', null],
            'division' => ['calc(2rem / 2)', null],
            'non-finite number' => ['1e999px', null],
            'overflowing product' => ['calc(1e300 * 1e300 * 1px)', null],
            'negative length' => ['-2px', null],
            'unsupported function' => ['round(up, 20px, 1px)', null],
            'operator without whitespace' => ['calc(1px +2px)', null],
            'length plus number' => ['calc(1px + 2)', null],
            'unclosed function' => ['calc(1px + 2px', null],
            'two values' => ['16px 2px', null],
            'parentheses outside a function' => ['(16px)', null],
            'undefined custom property' => ['var(--undefined)', null],
            'custom property fallback' => ['var(--undefined, 20px)', 20.0],
            'negative absolute term' => ['calc(40px + -10px)', 30.0],
            'viewport term in a sum counts as zero' => ['calc(12px + 0.5vw)', 12.0],
            'scaled container term in a sum counts as zero' => ['calc(12px + 2 * 1cqi)', 12.0],
            'viewport term in a nested sum' => ['calc(2px + (10px + 1vw))', 12.0],
            'negative viewport term' => ['calc(12px + -1vw)', null],
            'viewport term alone in calc' => ['calc(5vw)', null],
            'min with a viewport sum' => ['min(20px, calc(12px + 1vw))', 12.0],
            'min with a viewport argument' => ['min(20px, 1vw)', null],
        ];
    }

    #[DataProvider('fontSizeLowerBoundForms')]
    public function test_font_size_lower_bound_forms(string $value, ?float $expected): void
    {
        $bound = $this->lowerBound("p{font-size:$value}");

        $expected === null ? $this->assertNull($bound) : $this->assertEqualsWithDelta($expected, $bound, 0.001);
    }

    public function test_font_size_lower_bound_follows_the_root_and_the_parent(): void
    {
        $this->assertEqualsWithDelta(20.0, $this->lowerBound('html{font-size:62.5%} p{font-size:2rem}'), 0.001);
        $this->assertEqualsWithDelta(32.0, $this->lowerBound('html{font-size:2rem} p{font-size:1rem}'), 0.001, 'rem on the root is relative to the initial size');
        $this->assertNull($this->lowerBound('html{font-size:2vw} p{font-size:2rem}'), 'a root font-size without a bound makes rem unknown');
        $this->assertEqualsWithDelta(18.0, $this->lowerBound('html{font-size:calc(12px + 0.5vw)} p{font-size:1.5rem}'), 0.001, 'the root bound is 12px');
        $this->assertNull($this->lowerBound('html{font-size:5vw} p{font-size:1.5rem}'));
        $this->assertEqualsWithDelta(32.0, $this->lowerBound('p{font-size:2rem}'), 0.001, 'without a root rule rem is 16px');

        $unknownParent = '<div class="a"><p id="t">x</p><h1 id="h">x</h1></div>';
        $this->assertNull($this->lowerBound('.a{font-size:5vw}', $unknownParent), 'inherits an unknown size');
        $this->assertNull($this->lowerBound('.a{font-size:5vw} p{font-size:2em}', $unknownParent));
        $this->assertNull($this->lowerBound('.a{font-size:5vw} p{font-size:50%}', $unknownParent));
        $this->assertEqualsWithDelta(16.0, $this->lowerBound('.a{font-size:5vw} p{font-size:1rem}', $unknownParent), 0.001);
        $this->assertEqualsWithDelta(32.0, $this->lowerBound('.a{font-size:1rem}', '<div class="a"><h1 id="t">x</h1></div>'), 0.001, 'the UA heading size');
        $this->assertNull($this->lowerBound('.a{font-size:5vw}', '<div class="a"><h1 id="t">x</h1></div>'));
    }

    public function test_negative_relative_terms_have_no_bound(): void
    {
        $this->assertNull($this->lowerBound('.a{font-size:max(16px, 5vw)} p{font-size:calc(40px + -50%)}', '<div class="a"><p id="t">x</p></div>'));
        $this->assertNull($this->lowerBound('.a{font-size:max(16px, 5vw)} p{font-size:calc(40px + -1em)}', '<div class="a"><p id="t">x</p></div>'));
        $this->assertNull($this->lowerBound('html{font-size:max(16px,2vw)} p{font-size:calc(40px + -1rem)}'));
    }

    public function test_form_controls_and_sub_sup_use_the_ua_font_size(): void
    {
        foreach (['button', 'select', 'textarea'] as $tag) {
            $this->assertEqualsWithDelta(13.333, $this->lowerBound('body{font-size:24px}', "<$tag id=\"t\">x</$tag>"), 0.001, $tag);
        }

        $this->assertEqualsWithDelta(13.333, $this->lowerBound('body{font-size:5vw}', '<input id="t" value="x">'), 0.001, 'an absolute size, also under a fluid parent');
        $this->assertEqualsWithDelta(24.0, $this->lowerBound('body{font-size:24px} button{font:inherit}', '<button id="t">x</button>'), 0.001, 'a rule sets the size');
        $this->assertEqualsWithDelta(24.0, $this->lowerBound('body{font-size:24px} button{font-size:100%}', '<button id="t">x</button>'), 0.001);
        $this->assertEqualsWithDelta(19.92, $this->lowerBound('body{font-size:24px}', '<p><sub id="t">x</sub></p>'), 0.001);
        $this->assertEqualsWithDelta(19.92, $this->lowerBound('body{font-size:24px}', '<p><sup id="t">x</sup></p>'), 0.001);
        $this->assertEqualsWithDelta(24.0, $this->lowerBound('body{font-size:24px} sup{font-size:100%}', '<p><sup id="t">x</sup></p>'), 0.001);
    }

    public function test_font_size_px_falls_back_to_the_estimate_without_a_lower_bound(): void
    {
        [$parser, $document] = $this->parsed('.a{font-size:5vw} p{font-size:2em}', '<div class="a"><p id="t">x</p></div>');

        $this->assertNull($parser->fontSizeLowerBoundPx($this->target($document)));
        $this->assertEqualsWithDelta(32.0, $parser->fontSizePx($this->target($document)), 0.001);
    }

    public function test_font_shorthand_sets_size_and_weight(): void
    {
        $cases = [
            'p{font:italic bold 20px/1.5 serif}' => [20.0, true],
            'p{font:700 clamp(2rem, 5vw, 3rem)/1 sans-serif}' => [32.0, true],
            'p{font:small-caps 600 condensed 1.5rem / 2 "Open Sans", serif}' => [24.0, false],
            'p{font:oblique 10deg 30px serif}' => [30.0, false],
            ':root{--f:bold 30px serif} p{font:var(--f)}' => [30.0, true],
            'div{font:bold 30px serif} p{font:inherit}' => [30.0, true],
            'p{font-size:30px} p.a{font:20px serif}' => [20.0, false],
            'p.a{font-size:30px} p{font:bold 20px serif}' => [30.0, true],
            'p{font:menu}' => [null, false],
            'p{font:20px}' => [null, false],
        ];

        foreach ($cases as $css => [$size, $bold]) {
            [$parser, $document] = $this->parsed($css, '<div><p id="t" class="a">x</p></div>');
            $bound = $parser->fontSizeLowerBoundPx($this->target($document));

            $size === null ? $this->assertNull($bound, $css) : $this->assertEqualsWithDelta($size, $bound, 0.001, $css);
            $this->assertSame($bold, $parser->isBold($this->target($document)), $css);
        }

        [$parser, $document] = $this->parsed('h3{font:20px serif}', '<h3 id="t">x</h3>');
        $this->assertFalse($parser->isBold($this->target($document)), 'the shorthand resets the weight to normal');
    }

    /** @return array<string, array{0: string, 1: string, 2: bool}> */
    public static function fontWeights(): array
    {
        return [
            'inherit walks up instead of the UA bold' => ['h3{font-weight:inherit}', '<div><h3 id="t">x</h3></div>', false],
            'inherit takes a bold parent' => ['div{font-weight:700} h3{font-weight:inherit}', '<div><h3 id="t">x</h3></div>', true],
            'unset inherits' => ['div{font-weight:bold} p{font-weight:unset}', '<div><p id="t">x</p></div>', true],
            'missing inherits' => ['div{font-weight:bold}', '<div><p id="t">x</p></div>', true],
            'UA bold without a font-weight rule' => ['h3{color:#111}', '<h3 id="t">x</h3>', true],
            'a font-weight rule replaces the UA bold' => ['h3{font-weight:normal}', '<h3 id="t">x</h3>', false],
            'numeric below 700' => ['p{font-weight:650}', '<p id="t">x</p>', false],
            'numeric 700' => ['p{font-weight:700}', '<p id="t">x</p>', true],
            'custom property' => [':root{--font-weight-bold:700} p{font-weight:var(--font-weight-bold)}', '<p id="t">x</p>', true],
            'undefined custom property inherits' => ['div{font-weight:800} p{font-weight:var(--undefined)}', '<div><p id="t">x</p></div>', true],
            'invalid value is dropped' => ['p{font-weight:1001}', '<div><p id="t">x</p></div>', false],
            'bolder below 350' => ['div{font-weight:349} p{font-weight:bolder}', '<div><p id="t">x</p></div>', false],
            'bolder from 350' => ['div{font-weight:350} p{font-weight:bolder}', '<div><p id="t">x</p></div>', true],
            'bolder below 100' => ['div{font-weight:99} p{font-weight:bolder}', '<div><p id="t">x</p></div>', false],
            'bolder at 900 keeps it' => ['div{font-weight:950} p{font-weight:bolder}', '<div><p id="t">x</p></div>', true],
            'lighter below 750' => ['div{font-weight:749} p{font-weight:lighter}', '<div><p id="t">x</p></div>', false],
            'lighter from 750' => ['div{font-weight:750} p{font-weight:lighter}', '<div><p id="t">x</p></div>', true],
            'lighter from 900' => ['div{font-weight:900} p{font-weight:lighter}', '<div><p id="t">x</p></div>', true],
            'lighter twice from 900' => ['div{font-weight:900} p{font-weight:lighter} span{font-weight:lighter}', '<div><p><span id="t">x</span></p></div>', false],
            'bolder then lighter from 550' => ['div{font-weight:550} p{font-weight:bolder} span{font-weight:lighter}', '<div><p><span id="t">x</span></p></div>', true],
            'bolder twice from 100' => ['div{font-weight:100} p{font-weight:bolder} span{font-weight:bolder}', '<div><p><span id="t">x</span></p></div>', true],
            'lighter then bolder from 100' => ['div{font-weight:100} p{font-weight:lighter} span{font-weight:bolder}', '<div><p><span id="t">x</span></p></div>', false],
            'strong is bolder of a normal parent' => ['p{color:#111}', '<p><strong id="t">x</strong></p>', true],
            'strong is bolder of a light parent' => ['p{font-weight:300}', '<p><strong id="t">x</strong></p>', false],
            'b is bolder of a semi-light parent' => ['p{font-weight:350}', '<p><b id="t">x</b></p>', true],
            'th keeps the UA bold' => ['table{font-weight:300}', '<table><tr><th id="t">x</th></tr></table>', true],
        ];
    }

    #[DataProvider('fontWeights')]
    public function test_font_weight(string $css, string $body, bool $bold): void
    {
        [$parser, $document] = $this->parsed($css, $body);

        $this->assertSame($bold, $parser->isBold($this->target($document)));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function unknownWeights(): array
    {
        $chain = implode(';', array_map(fn (string $name, string $next) => "--$name:var(--$next)", range('a', 'j'), range('b', 'k')));

        return [
            'revert-layer' => ['@layer base{.t{font-weight:700}} .t{font-weight:revert-layer}', '<p class="t" id="t">x</p>'],
            'revert' => ['.t{font-weight:revert}', '<p class="t" id="t">x</p>'],
            'approximate substitution' => [':root{--fw:400} body:has(.x) .t{--fw:700} .t{font-weight:var(--fw)}', '<div class="x"></div><p class="t" id="t">x</p>'],
            'var chain deeper than the limit' => [".t{{$chain};--k:700;font-weight:var(--a)}", '<p class="t" id="t">x</p>'],
            'system font' => ['.t{font:caption}', '<p class="t" id="t">x</p>'],
            'system font in the shorthand of a heading' => ['h3{font:caption}', '<h3 id="t">x</h3>'],
            'inherited from an unknown weight' => ['div{font-weight:revert-layer}', '<div><p id="t">x</p></div>'],
            'bolder of an unknown weight' => ['div{font:caption} p{font-weight:bolder}', '<div><p id="t">x</p></div>'],
        ];
    }

    #[DataProvider('unknownWeights')]
    public function test_uncertain_weights_have_unknown_boldness(string $css, string $body): void
    {
        [$parser, $document] = $this->parsed($css, $body);

        $this->assertNull($parser->boldness($this->target($document)));
        $this->assertFalse($parser->isBold($this->target($document)));
    }

    public function test_boldness_of_known_weights(): void
    {
        [$parser, $document] = $this->parsed(':root{--w:700} .b{font-weight:var(--w)} .n{font-weight:var(--undefined)}', '<p class="b" id="b">x</p><p class="n" id="n">x</p><h2 id="h">x</h2>');
        $byId = $document->elementsById();

        $this->assertTrue($parser->boldness($byId['b']));
        $this->assertFalse($parser->boldness($byId['n']), 'an undefined reference is invalid at computed-value time and inherits');
        $this->assertTrue($parser->boldness($byId['h']));
    }

    public function test_font_size_math_is_capped_in_depth_and_length(): void
    {
        $nested = fn (int $depth, string $open = 'calc(') => str_repeat($open, $depth).'1px'.str_repeat(')', $depth);
        $sum = fn (int $terms) => 'calc('.implode(' + ', array_fill(0, $terms, '1px')).')';

        $this->assertEqualsWithDelta(1.0, $this->lowerBound('p{font-size:'.$nested(32).'}'), 0.001, '32 levels are followed');
        $this->assertNull($this->lowerBound('p{font-size:'.$nested(33).'}'), 'deeper than 32 levels is unknown');
        $this->assertNull($this->lowerBound('p{font-size:calc('.$nested(2000, '(').')}'), 'deep parentheses within the length limit');
        $this->assertEqualsWithDelta(600.0, $this->lowerBound('p{font-size:'.$sum(600).'}'), 0.001);
        $this->assertNull($this->lowerBound('p{font-size:'.$sum(700).'}'), 'longer than MAX_RESOLVED_LENGTH is unknown');
    }

    /** @return array<string, array{0: string}> */
    public static function hostileFontSizes(): array
    {
        return ['calc() nested 10,000 deep' => ['nested'], '1 MB sum' => ['sum'], '1 MB sum in the font shorthand' => ['shorthand'], '2,000 nested parentheses' => ['parentheses']];
    }

    #[Group('performance')]
    #[DataProvider('hostileFontSizes')]
    public function test_hostile_font_sizes_resolve_within_the_time_budget(string $shape): void
    {
        $sum = 'calc(1px'.str_repeat(' + 1px', 174000).')'; // about 1 MB
        $declaration = match ($shape) {
            'nested' => 'font-size:'.str_repeat('calc(', 10000).'1px'.str_repeat(')', 10000),
            'sum' => 'font-size:'.$sum,
            'shorthand' => 'font:700 '.$sum.'/1 serif',
            'parentheses' => 'font-size:calc('.str_repeat('(', 2000).'1px'.str_repeat(')', 2000).')',
        };
        [$parser, $document] = $this->parsed("p{{$declaration}}", '<div><p id="t">x</p></div>');
        $parser->buildIndex();

        $start = microtime(true);
        $bound = $parser->fontSizeLowerBoundPx($this->target($document));
        $estimate = $parser->fontSizePx($this->target($document));
        $parser->isBold($this->target($document));
        $elapsed = microtime(true) - $start;

        $this->assertNull($bound);
        $this->assertEqualsWithDelta(16.0, $estimate, 0.001);
        $this->assertLessThan(PerformanceBudget::seconds(0.2), $elapsed, sprintf('took %.3f s', $elapsed));
    }

    public function test_rules_carry_the_index_of_their_stylesheet(): void
    {
        $document = HtmlDocument::fromHtml('<html><head><style>a{color:red}</style><style media="print">b{color:red}</style><style>c{color:red}</style></head><body></body></html>');

        $rules = (new CssParser)->parse($document)->rules();

        $this->assertSame([['a', 0], ['c', 1]], array_map(fn (array $rule) => [$rule['selector'], $rule['sheet']], $rules));
    }

    public function test_hides_element_uses_display_and_visibility_from_stylesheets(): void
    {
        [$parser, $document] = $this->parsed(
            '.modal { display: none } .modal.show { display: block } .invisible { visibility: hidden } .shown { visibility: visible }',
            '<div class="modal" id="closed"><button id="b1">x</button></div><div class="modal show" id="open"><button id="b2">y</button></div>'
                .'<div class="invisible"><p id="p1">a</p><p class="shown" id="p2">b</p></div>'
        );
        $byId = $document->elementsById();

        $this->assertTrue($parser->hidesElement($byId['closed']));
        $this->assertTrue($parser->hidesElement($byId['b1']));
        $this->assertFalse($parser->hidesElement($byId['b2']));
        $this->assertTrue($parser->hidesElement($byId['p1']));
        $this->assertFalse($parser->hidesElement($byId['p2']));
    }

    public function test_viewport_rules_never_hide_an_element(): void
    {
        [$parser, $document] = $this->parsed(
            '@media (min-width: 768px) { .md\\:hidden { display: none } .md\\:invisible { visibility: hidden } } '
                .'.hidden { display: none } @media (min-width: 768px) { .md\\:block { display: block } } '
                .'@container (min-width: 1px) { .cq\\:hidden { display: none } } @media screen { .screen\\:hidden { display: none } } '
                .'@media (prefers-reduced-motion: reduce) { .motion\\:hidden { display: none } } @media (forced-colors: active) { .forced\\:hidden { display: none } } '
                .'@supports (display: grid) { .grid\\:hidden { display: none } } .invisible { visibility: hidden } '
                .'@media (min-width: 768px) { .md\\:visible { visibility: visible } } @media (min-width: 1024px) { .lg\\:hidden { display: none } .lg\\:invisible { visibility: hidden } }',
            '<p id="between" class="hidden md:block lg:hidden">k</p><p id="between-visibility" class="invisible md:visible lg:invisible">l</p>'
                .'<p id="md" class="md:hidden">a</p><p id="inv" class="md:invisible">b</p><p id="reveal" class="hidden md:block">c</p>'
                .'<div class="hidden md:block"><p id="both" class="md:hidden">d</p></div><p id="cq" class="cq:hidden">e</p>'
                .'<p id="screen" class="screen:hidden">f</p><p id="motion" class="motion:hidden">g</p><p id="forced" class="forced:hidden">h</p>'
                .'<p id="grid" class="grid:hidden">i</p><p id="plain" class="hidden">j</p>'
        );
        $byId = $document->elementsById();

        $this->assertFalse($parser->hidesElement($byId['md']), 'md:hidden is visible below the breakpoint');
        $this->assertFalse($parser->hidesElement($byId['inv']));
        $this->assertFalse($parser->hidesElement($byId['reveal']), 'hidden md:block is visible above the breakpoint');
        $this->assertFalse($parser->hidesElement($byId['both']), 'hiding viewport declarations never win: hidden below the breakpoint by its parent and above it by itself, but measured (R31)');
        $this->assertFalse($parser->hidesElement($byId['between']), 'visible only between two breakpoints');
        $this->assertFalse($parser->hidesElement($byId['between-visibility']));
        $this->assertFalse($parser->hidesElement($byId['cq']), 'container queries are size conditions too');
        $this->assertTrue($parser->hidesElement($byId['screen']), 'a media type alone is no condition');
        $this->assertFalse($parser->hidesElement($byId['motion']));
        $this->assertFalse($parser->hidesElement($byId['forced']), 'preference media is not part of the base cascade');
        $this->assertTrue($parser->hidesElement($byId['grid']), '@supports applies');
        $this->assertTrue($parser->hidesElement($byId['plain']));
    }

    public function test_rules_carry_their_media_condition(): void
    {
        $document = HtmlDocument::fromHtml('<html><head><style>'
            .'.a{color:red} @media screen{.b{color:red}} @media (min-width: 768px){.c{color:red}} @media (prefers-color-scheme: dark){.d{color:red}} '
            .'@media only screen and (FORCED-COLORS: active){.e{color:red}} @media (min-width: 1px){@media (prefers-contrast: more){.f{color:red}}} '
            .'@media (inverted-colors: inverted){@media (min-width: 1px){.g{color:red}}} @media (prefers-reduced-motion: reduce){.h{color:red}} '
            .'@media not print and (prefers-reduced-transparency: reduce){.i{color:red}} @supports (display: grid){.j{color:red}} '
            .'@container card (min-width: 1px){.k{color:red}} @media (prefers-color-scheme: dark), screen{.l{color:red}} '
            .'@media print, (hover: hover) and (prefers-color-scheme: dark){.m{color:red}} @media (prefers-color-scheme: dark), (min-width: 1px){.n{color:red}} '
            .'@layer x{@media (400px <= width <= 700px){.o{color:red}}}'
            .'</style><style media="(prefers-color-scheme: dark)">.p{color:red}</style><style media="screen and (min-width: 1px)">.q{color:red} @media (forced-colors: active){.r{color:red}}</style>'
            .'</head><body></body></html>');

        $conditions = array_column((new CssParser)->parse($document)->rules(), 'condition', 'selector');

        $this->assertSame([
            '.a' => null, '.b' => null, '.c' => 'viewport', '.d' => 'preference', '.e' => 'preference', '.f' => 'preference', '.g' => 'preference',
            '.h' => 'viewport', '.i' => 'preference', '.j' => null, '.k' => 'viewport', '.l' => null, '.m' => 'preference', '.n' => 'viewport',
            '.o' => 'viewport', '.p' => 'preference', '.q' => 'viewport', '.r' => 'preference',
        ], $conditions);
    }

    public function test_media_condition_of_query_lists(): void
    {
        $this->assertNull(HtmlDocument::mediaCondition(''));
        $this->assertNull(HtmlDocument::mediaCondition(' Screen '));
        $this->assertNull(HtmlDocument::mediaCondition('not print'));
        $this->assertSame('viewport', HtmlDocument::mediaCondition('screen and (min-width: 40em)'));
        $this->assertSame('preference', HtmlDocument::mediaCondition('(prefers-color-scheme:dark)'));
        $this->assertSame('viewport', HtmlDocument::mediaCondition('(prefers-color-scheme-x: dark)'), 'whole feature names only');
        $this->assertFalse(HtmlDocument::mediaCondition('print and (prefers-color-scheme: dark)'));
        $this->assertFalse(HtmlDocument::mediaCondition('not screen, print'));
        $this->assertFalse(HtmlDocument::mediaCondition(',, ,'), 'only empty queries');
        $this->assertFalse(HtmlDocument::mediaCondition('not ,'));
        $this->assertFalse(HtmlDocument::mediaCondition("\fprint"), 'a form feed is whitespace, not the media type all');
        $this->assertFalse(HtmlDocument::mediaAppliesToScreen("\f print"));
    }

    public function test_preference_features_are_evaluated_with_the_default_preferences(): void
    {
        $this->assertSame(CssParser::PREFERENCE_FEATURES, array_keys(CssParser::PREFERENCE_DEFAULTS));

        $expected = [
            '(prefers-color-scheme: light)' => null,
            '(PREFERS-COLOR-SCHEME: Light)' => null,
            '(prefers-color-scheme: dark)' => 'preference',
            'not (prefers-color-scheme: dark)' => null,
            'not (prefers-color-scheme: light)' => 'preference',
            'only (prefers-color-scheme: light)' => null,
            '(prefers-color-scheme: dark) or (min-width: 1px)' => 'viewport',
            '(prefers-color-scheme: dark), (min-width: 1px)' => 'viewport',
            '(prefers-color-scheme: dark) or (forced-colors: active)' => 'preference',
            '(prefers-color-scheme: dark) or (prefers-color-scheme: light)' => null,
            '(forced-colors: active)' => 'preference',
            '(forced-colors: none)' => null,
            '(prefers-contrast: more)' => 'preference',
            '(prefers-contrast: no-preference)' => null,
            '(inverted-colors: inverted)' => 'preference',
            '(prefers-reduced-transparency: reduce)' => 'preference',
            '(prefers-color-scheme)' => null,
            '(forced-colors)' => 'preference',
            '(prefers-contrast)' => 'preference',
            'screen and (prefers-color-scheme: light) and (min-width: 768px)' => 'viewport',
            'screen and (prefers-color-scheme: light)' => null,
            'screen and (prefers-color-scheme: dark) and (min-width: 768px)' => 'preference',
            '((prefers-color-scheme: light) or (forced-colors: active)) and (min-width: 1px)' => 'viewport',
            '(not (prefers-color-scheme: dark)) and (not (forced-colors: active))' => null,
            '(min-width: calc(1px + (2px))) and (prefers-color-scheme: dark)' => 'preference',
            'not (min-width: 1px)' => 'viewport',
            '(foo bar) and (prefers-color-scheme: dark)' => 'preference',
            '(prefers-color-scheme: light) and (min-width: 1px) or (hover)' => 'viewport',
            'screen and (prefers-color-scheme: light) or (min-width: 1px)' => 'viewport',
            '(prefers-color-scheme: dark' => 'viewport',
            '(prefers-color-scheme: dark))' => 'viewport',
            str_repeat('(', 16).'(prefers-color-scheme: dark)'.str_repeat(')', 16) => 'viewport',
            str_repeat('(', 15).'(prefers-color-scheme: dark)'.str_repeat(')', 15) => 'preference',
        ];

        foreach ($expected as $media => $condition) {
            $this->assertSame($condition, HtmlDocument::mediaCondition($media), $media);
        }
    }

    public function test_at_rules_nested_beyond_the_depth_limit_are_dropped(): void
    {
        $nested = fn (int $depth): string => str_repeat('@media (min-width: 1px) { ', $depth).'.deep { color: #eee }'.str_repeat(' }', $depth);
        $parser = new CssParser;

        $this->assertSame(['.top', '.deep'], array_column($parser->parseStylesheet('.top { color: #111 } '.$nested(16)), 'selector'));
        $this->assertFalse($parser->isTruncated());
        $this->assertSame(['.top', '.after'], array_column($parser->parseStylesheet('.top { color: #111 } '.$nested(17).' .after { color: #111 }'), 'selector'));
        $this->assertTrue($parser->isTruncated(), 'the dropped rules make the results approximate');
    }

    /** A 1 MB media query list (in a media attribute and in an @media prelude) and 10,000 nested @media blocks. */
    #[Group('performance')]
    public function test_hostile_media_queries_stay_linear(): void
    {
        $queries = str_repeat('screen and (min-width: 1px) and (hover: hover), ', 21000).'(prefers-color-scheme: dark)';
        $this->assertGreaterThan(1000000, strlen($queries));

        $start = microtime(true);
        [$parser] = $this->parsed('</style><style media="'.$queries.'">p { color: #eee }', '<p id="t">x</p>');
        $this->assertSame(['viewport'], array_column($parser->rules(), 'condition'));
        $elapsed = microtime(true) - $start;
        $this->assertLessThan(PerformanceBudget::seconds(1.0), $elapsed, sprintf('media attribute: %.3f s', $elapsed));

        $query = 'screen'.str_repeat(' and (min-width: 1px)', 48000).' and (forced-colors: active)';
        $this->assertGreaterThan(1000000, strlen($query));
        $start = microtime(true);
        [$parser] = $this->parsed('@media '.$query.' { p { color: #eee } }', '<p id="t">x</p>');
        $this->assertSame(['preference'], array_column($parser->rules(), 'condition'));
        $elapsed = microtime(true) - $start;
        $this->assertLessThan(PerformanceBudget::seconds(1.0), $elapsed, sprintf('@media prelude: %.3f s', $elapsed));
        unset($queries, $query, $parser);

        $start = microtime(true);
        [$parser, $document] = $this->parsed('p { color: #111 } '.str_repeat('@media (min-width: 1px) { ', 10000).'p { color: #eee }'.str_repeat(' }', 10000), '<p id="t">x</p>');
        $colors = $parser->resolveColors($this->target($document));
        $elapsed = microtime(true) - $start;

        $this->assertSame(['p'], array_column($parser->rules(), 'selector'));
        $this->assertSame('#111111', $colors['foreground']->toHex());
        $this->assertTrue($colors['approximate'], 'rules beyond the depth limit were dropped');
        $this->assertLessThan(PerformanceBudget::seconds(1.0), $elapsed, sprintf('nested @media: %.3f s', $elapsed));
    }

    public function test_nesting_with_ampersand(): void
    {
        $this->assertSame(['.a', '.a:focus'], $this->selectors('.a{color:red;&:focus{outline:none}}'));
    }

    public function test_nesting_without_ampersand(): void
    {
        $this->assertSame(['.a .b'], $this->selectors('.a{.b{color:#ccc}}'));
    }

    public function test_nesting_combinators_and_inner_ampersand(): void
    {
        $rules = (new CssParser)->parseStylesheet('.a{& > .b{color:red} + .c{color:red} .x &{color:red}}');

        $this->assertSame(['.a > .b', '.a + .c', '.x .a'], array_column($rules, 'selector'));
        $this->assertSame([0, 2, 0], $rules[2]['specificity'], 'computed on the flattened selector');
        $this->assertSame(['[title="&"] .a'], $this->selectors('.a{[title="&"] &{color:red}}'), 'an ampersand in a string is no nesting selector');
    }

    public function test_nesting_selector_lists_expand_and_cap(): void
    {
        $this->assertSame(['.a:hover', '.b:hover'], $this->selectors('.a,.b{&:hover{color:red}}'));
        $this->assertSame(['.a + .a', '.a + .b', '.b + .a', '.b + .b'], $this->selectors('.a,.b{& + &{color:red}}'), 'every ampersand stands for each parent selector');
        $this->assertSame(['.c:not(:is(.a, .b))'], $this->selectors('.a,.b{.c:not(&){color:red}}'), 'in an argument it stands for the whole list');
        $this->assertSame(['.c:not(:is(.a))', ':is(:is(.a) > *)'], $this->selectors('.a{.c:not(&){color:red} :is(& > *){color:red}}'), 'a single parent too');

        $list = fn (string $prefix): string => implode(',', array_map(fn (int $i): string => ".$prefix$i", range(1, 6)));
        $parser = new CssParser;

        $this->assertSame([], $parser->parseStylesheet($list('a').'{'.$list('b').'{color:red}}'));
        $this->assertTrue($parser->isTruncated(), 'the skipped rule makes the results approximate');
    }

    // An `&` in an argument is `:is(<parent>)`: pasted as text, a parent with a combinator would lose its own ancestors to the argument.
    public function test_nesting_selector_in_an_argument_is_one_compound(): void
    {
        $dark = '<div class="card dark"><p id="t" class="title">x</p></div>';
        $light = '<div class="card"><p id="t" class="title">x</p></div>';

        $this->assertSame(['#000000', '#ffffff', false], $this->colors('.card .title{&:not(.dark &){color:#aaa}}', $dark), '.dark is the card itself');
        $this->assertSame(['#aaaaaa', '#ffffff', false], $this->colors('.card .title{&:not(.dark &){color:#aaa}}', $light));
        $this->assertSame(['#aaaaaa', '#ffffff', false], $this->colors('.card .title{:is(.dark &){color:#aaa}}', $dark));
        $this->assertSame(['#000000', '#ffffff', false], $this->colors('.card .title{:is(.dark &){color:#aaa}}', $light));
        $this->assertSame(['#000000', '#ffffff', false], $this->colors('p{&:not(.x&, .n){color:#aaa}}', '<p id="t" class="x">x</p>'), '`.x&` is p.x, not .xp');
        $this->assertSame(['#aaaaaa', '#ffffff', false], $this->colors('p{&:not(.x&, .n){color:#aaa}}', '<p id="t" class="y">x</p>'));
    }

    // The same outside parentheses: `.dark &` asks for a .dark above the title, wherever the card is.
    public function test_nesting_selector_after_the_start_is_one_compound(): void
    {
        $css = '.card .title{.dark &{color:#aaa}}';

        foreach ([
            '<div class="card dark"><p id="t" class="title">x</p></div>' => '#aaaaaa',
            '<div class="dark"><div class="card"><p id="t" class="title">x</p></div></div>' => '#aaaaaa',
            '<div class="card"><div class="dark"><p id="t" class="title">x</p></div></div>' => '#aaaaaa',
            '<div class="card"><p id="t" class="title dark">x</p></div>' => '#000000',
            '<div class="dark"><p id="t" class="title">x</p></div>' => '#000000',
        ] as $body => $color) {
            $this->assertSame([$color, '#ffffff', false], $this->colors($css, $body), $body);
        }

        $this->assertSame(['#aaaaaa', '#ffffff', false], $this->colors('.a .b{> i &{color:#aaa}}', '<div class="a"><div class="b"><i><b id="t" class="b">x</b></i></div></div>'), 'the second of two');
        $this->assertSame(['#aaaaaa', '#ffffff', false], $this->colors('p{.x&{color:#aaa}}', '<p id="t" class="x">x</p>'), '`.x&` is p.x, not .xp');
        $this->assertSame(['#aaaaaa', '#ffffff', false], $this->colors('p{&&{color:#aaa}}', '<p id="t">x</p>'));
        $this->assertSame(['#000000', '#ffffff', false], $this->colors('p{div&{color:#aaa}}', '<p id="t">x</p>'));

        $sibling = '<div class="a"><i class="c"></i><p id="t" class="b">x</p></div>';
        $this->assertNull((new CssParser)->simpleSelectorToXpath($this->selectors('.a > .b{.c + &{color:#aaa}}')[0]));
        $this->assertSame(['colour'], $this->uncertaintyOf('.a > .b{.c + &{color:#aaa}}', $sibling), 'a sibling combinator stays a maybe rule');
    }

    // Only a parent that pasting would change is wrapped: the others stay readable in rules() and in reports.
    public function test_nesting_selector_is_wrapped_only_where_pasting_is_wrong(): void
    {
        foreach ([
            '.card{.dark &{color:red}}' => ['.dark .card'],
            'p.x{.dark &{color:red}}' => ['.dark p.x'],
            '.a .b{& .c{color:red} &.d{color:red} .e{color:red} > .f{color:red}}' => ['.a .b .c', '.a .b.d', '.a .b .e', '.a .b > .f'],
            '.a .b{.dark &{color:red}}' => ['.dark :is(.a .b)'],
            '.a b:hover:focus{.dark &{color:red}}' => ['.dark :is(.a b):hover:focus'],
            '.a :focus{.dark &{color:red}}' => ['.dark :is(.a *):focus'],
            'p:focus{.x&{color:red}}' => ['.x:is(p):focus'],
            '.a .b\\:focus{.dark &{color:red}}' => ['.dark :is(.a .b\\:focus)'],
            '.a b::before{.dark &{color:red}}' => ['.dark :is(.a b::before)'],
            '.a>.b{.c>&{color:red}}' => ['.c>:is(.a>.b)'],
            '.a .b{& + &{color:red}}' => ['.a .b + :is(.a .b)'],
            '.a .b, .c{.dark &{color:red}}' => ['.dark :is(.a .b)', '.dark .c'],
            '.a{.x&{color:red}}' => ['.x.a'],
            'p.a, .b, *{.x&{color:red}}' => ['.x:is(p.a)', '.x.b', '.x:is(*)'],
            'p{&&{color:red}}' => ['p:is(p)'],
            '.a:not(.b .c)[title="d > e"]{.dark &{color:red}}' => ['.dark .a:not(.b .c)[title="d > e"]'],
            '.w-\\[1px\\+2px\\]{.dark &{color:red}}' => ['.dark .w-\\[1px\\+2px\\]'],
        ] as $css => $selectors) {
            $this->assertSame($selectors, $this->selectors($css), $css);
        }
    }

    // `&` has the specificity of the heaviest parent, whichever one matches (CSS Nesting).
    public function test_nesting_selector_counts_the_heaviest_parent(): void
    {
        $specificities = fn (string $css): array => array_column((new CssParser)->parseStylesheet($css), 'specificity', 'selector');

        $this->assertSame(['.card:hover' => [1, 1, 0], '#x:hover' => [1, 1, 0]], $specificities('.card, #x{&:hover{color:red}}'));
        $this->assertSame(['.a b' => [1, 0, 1], '#x b' => [1, 0, 1]], $specificities('.a, #x{b{color:red}}'), 'the implied one too');
        $this->assertSame(['.a > b i' => [1, 0, 2], '#x > b i' => [1, 0, 2]], $specificities('.a, #x{> b{i{color:red}}}'), 'at every level');
        $this->assertSame(['.a' => [0, 1, 0], '#x' => [1, 0, 0]], $specificities('.a, #x{color:red}'), 'the parents themselves keep their own');
        $this->assertSame([[1, 0, 0], [1, 0, 0]], array_column((new CssParser)->parseStylesheet('.a, #x{@media (min-width:1px){& {color:red}}}'), 'specificity'));
        $this->assertSame([[0, 1, 0], [0, 1, 0]], array_column((new CssParser)->parseStylesheet('.a, #x{.c:where(&){color:red} .c:where(p &){color:red}}'), 'specificity'), ':where() counts nothing');

        $css = '.card, #x{&:is(.dark *){color:#111}} p.card.w{color:#aaa}';
        $this->assertSame(['#111111', '#ffffff', false], $this->colors($css, '<div class="dark"><p id="t" class="card w">x</p></div>'), '(1,1,0) beats (0,2,1)');
    }

    public function test_nested_media_inside_rule(): void
    {
        $rules = fn (string $css): array => array_map(fn (array $rule): array => [$rule['selector'], $rule['condition']], (new CssParser)->parseStylesheet($css));

        $this->assertSame([['.a', 'preference']], $rules('.a{@media (prefers-color-scheme: dark){color:#eee}}'));
        $this->assertSame([['.a:hover', 'viewport']], $rules('.a{@media (hover:hover){&:hover{color:red}}}'));
        $this->assertSame([['.a:hover', 'viewport']], $rules('@layer utilities{.a{&:hover{@media (hover:hover){color:red}}}}'), 'Tailwind v4 variants');
        $this->assertSame([['.a', null], ['.a .b', null]], $rules('.a{@supports (display:grid){color:red;.b{color:red}} @font-face{color:red} @starting-style{color:red}}'));
    }

    public function test_declarations_after_a_nested_block_follow_it(): void
    {
        $rules = (new CssParser)->parseStylesheet('.a{color:red;&:hover{color:blue}color:green}');

        $this->assertSame(['.a', '.a:hover', '.a'], array_column($rules, 'selector'));
        $this->assertSame('green', $rules[2]['properties']['color']['value']);
        $this->assertSame([0, 1, 2], array_column($rules, 'order'));
    }

    public function test_nested_rules_apply_through_the_cascade(): void
    {
        $this->assertSame(['#222222', '#ffffff', false], $this->colors('div{color:#111; p{color:#222; &:hover{color:#333}}}', '<div><p id="t">x</p></div>'));
        $this->assertSame(['#111111', '#ffffff', false], $this->colors('p{color:#111; @media (prefers-color-scheme: dark){color:#eee}}', '<p id="t">x</p>'));
        $this->assertSame(['#444444', '#ffffff', false], $this->colors('p{color:#111; .x &{color:#444}}', '<div class="x"><p id="t">x</p></div>'));
    }

    public function test_nested_rules_share_the_depth_limit_with_at_rules(): void
    {
        $nested = fn (int $depth): string => '.a{color:#111;'.str_repeat('@media (min-width: 1px){&{', intdiv($depth, 2)).str_repeat('&{', $depth % 2).'color:#eee'.str_repeat('}', $depth + 1);
        $parser = new CssParser;

        $this->assertCount(2, $parser->parseStylesheet($nested(16)));
        $this->assertFalse($parser->isTruncated());
        $this->assertSame(['.a', '.after'], array_column($parser->parseStylesheet($nested(17).' .after{color:#111}'), 'selector'));
        $this->assertTrue($parser->isTruncated(), 'the dropped rules make the results approximate');
    }

    /** @return array<string, array{0: string, 1: string}> shape, foreground of p.p1 */
    public static function hostileNesting(): array
    {
        return [
            '10,000 nested & levels' => ['levels', '#eeeeee'], 'a 6 × 6 × 6 selector-list nesting' => ['lists', '#111111'],
            'selectors doubling at every level' => ['doubling', '#eeeeee'], '1 MB of nested rules' => ['megabyte', '#111111'],
            '300,000 empty rules under 32 long parents' => ['empty', '#111111'],
        ];
    }

    #[Group('performance')]
    #[DataProvider('hostileNesting')]
    public function test_hostile_nesting_stays_linear_and_bounded(string $shape, string $foreground): void
    {
        $list = fn (string $prefix): string => implode(',', array_map(fn (int $i): string => ".$prefix$i", range(1, 6)));
        $children = '';

        for ($i = 0; strlen($children) < 1048576; $i++) {
            $children .= ".c$i{color:#222;&:hover{color:#333}.x &{color:#444}> .y{color:#555}@media (min-width: 1px){&:focus{outline:none}}}";
        }

        $css = match ($shape) {
            'levels' => 'p{color:#111;'.str_repeat('&{color:#eee;', 10000).str_repeat('}', 10001),
            'lists' => $list('p').'{color:#111;'.$list('q').'{color:#eee;'.$list('r').'{color:#eee}}}',
            'doubling' => '.p1{color:#111;'.str_repeat('&&{color:#eee;', 64).str_repeat('}', 65),
            'megabyte' => 'p{color:#111;'.$children.'}',
            'empty' => 'p{color:#111} '.implode(',', array_map(fn (int $i): string => ".q$i".str_repeat(' div', 1000), range(1, 32))).'{'.str_repeat('&{}', 300000).'}',
        };
        unset($children);
        $this->assertLessThan(2 * 1048576, strlen($css));
        $document = HtmlDocument::fromHtml('<html><head><style>'.$css.'</style></head><body><p id="t" class="p1">x</p></body></html>');

        memory_reset_peak_usage();
        $before = memory_get_usage(true);
        $start = microtime(true);
        $parser = (new CssParser)->parse($document);
        $colors = $parser->resolveColors($this->target($document));
        $elapsed = microtime(true) - $start;

        $this->assertTrue($parser->isTruncated(), 'the dropped rules make the results approximate');
        $this->assertSame($foreground, $colors['foreground']->toHex());
        $this->assertLessThan(PerformanceBudget::seconds(0.5), $elapsed, sprintf('%.3f s', $elapsed));
        $this->assertLessThan(32 * 1048576, memory_get_peak_usage(true) - $before, sprintf('peak grew by %.1f MB', (memory_get_peak_usage(true) - $before) / 1048576));
    }

    public function test_preference_media_is_not_part_of_the_base_cascade(): void
    {
        $this->assertSame(['#111111', '#ffffff', false], $this->colors('p{color:#111} @media (prefers-color-scheme: dark){p{color:#eee}}', '<p id="t">x</p>'));
        $this->assertSame(['#111111', '#ffffff', false], $this->colors(':root{--fg:#111} @media (forced-colors: active){:root{--fg:CanvasText}} p{color:var(--fg)}', '<p id="t">x</p>'));
        $this->assertSame(['#111111', '#ffffff', false], $this->colors('@media (prefers-contrast: more){:root{--fg:#000}} :host{--fg:#111} p{color:var(--fg)}', '<p id="t">x</p>'), 'the root custom properties');
        $this->assertSame(['#000000', '#ffffff', false], $this->colors('@media (prefers-color-scheme: dark){.x{--fg:#eee}} p{color:var(--fg, #000)}', '<div class="x"><p id="t">x</p></div>'), 'a name declared only there is undefined');

        [$parser] = $this->parsed(':root{--fg:#111} @media (prefers-color-scheme: dark){:root{--fg:#eee}} @media (min-width: 1px){:root{--bg:#fafafa}}', '<p id="t">x</p>');
        $this->assertSame('#111', $parser->resolveVariables('var(--fg)'));
        $this->assertSame('#fafafa', $parser->resolveVariables('var(--bg)'), 'viewport rules apply to the root custom properties as well');

        $this->assertSame(['#222222', '#ffffff', false], $this->colors('p{color:#111} @media (prefers-color-scheme: light){p{color:#222}}', '<p id="t">x</p>'), 'the default preferences are the base theme');
        $this->assertSame(['#333333', '#ffffff', false], $this->colors('p{color:#111} @media not (prefers-color-scheme: dark){p{color:#333}}', '<p id="t">x</p>'));
        $this->assertSame(['#444444', '#ffffff', false], $this->colors('p{color:#111} @media (forced-colors: none) and (prefers-contrast: no-preference){p{color:#444}}', '<p id="t">x</p>'));
    }

    public function test_colour_keywords_are_exact(): void
    {
        [$parser, $document] = $this->parsed('.gray{color:#ccc} a,button{color:inherit}', '<p class="gray">t <a href="#">l</a><button>b</button></p>');

        foreach (['a', 'button'] as $tag) {
            $colors = $parser->resolveColors($document->query('//'.$tag)[0]);

            $this->assertSame('#cccccc', $colors['foreground']->toHex(), $tag);
            $this->assertFalse($colors['approximate'], $tag);
        }

        $body = '<p class="gray">t <a id="t" href="#">l</a></p>';
        $this->assertSame(['#cccccc', '#ffffff', false], $this->colors('.gray{color:#ccc} a{color:currentColor}', $body));
        $this->assertSame(['#cccccc', '#ffffff', false], $this->colors('.gray{color:#ccc} a{color:UNSET}', $body));
        $this->assertSame(['#000000', '#ffffff', false], $this->colors('.gray{color:#ccc} a{color:initial}', $body));
        $this->assertSame(['#cccccc', '#ffffff', false], $this->colors('.gray{color:#ccc} a{--c:currentcolor;color:var(--c)}', $body), 'currentcolor through var()');
        $this->assertSame(['#cccccc', '#ffffff', true], $this->colors('.gray{color:#ccc} a{color:revert}', $body), 'revert depends on the UA stylesheet');
    }

    public function test_background_keywords(): void
    {
        $nested = '<div class="p"><p class="c" id="t">x</p></div>';

        $this->assertSame(['#000000', '#123456', false], $this->colors('.p{background:#123456} .c{background-color:inherit}', $nested));
        $this->assertSame(['#000000', '#123456', false], $this->colors('.p{background:#123456} .c{background:inherit}', $nested));
        $this->assertSame(['#000000', '#123456', false], $this->colors('.p{background:#123456} .c{background-color:initial}', $nested), 'transparent: the parent shows through');
        $this->assertSame(['#000000', '#123456', false], $this->colors('.p{background:#123456} .c{background-color:unset}', $nested));
        $this->assertSame(['#ffffff', '#ffffff', false], $this->colors('.c{color:#fff;background-color:currentcolor}', '<p class="c" id="t">x</p>'));
        $this->assertSame(['#000000', '#123456', false], $this->colors('.p{background:#123456} .c{background-color:inherit}', '<div class="p"><div><p class="c" id="t">x</p></div></div>'), 'the parent\'s own background is transparent');
        $this->assertSame(['#000000', '#404040', false], $this->colors('.p{background:rgba(0,0,0,.5)} .c{background-color:inherit}', $nested), 'the parent\'s own translucent colour, composited again');
        $this->assertSame(['#000000', '#123456', false], $this->colors('.p{background:#123456} .m{background-color:inherit} .c{background-color:inherit}', '<div class="p"><div class="m"><p class="c" id="t">x</p></div></div>'), 'an inherited inherit');
    }

    /** @return array{0: string, 1: string, 2: list<string>} foreground hex, background hex and uncertainty of #t in a whole page */
    private function pageColors(string $html): array
    {
        $document = HtmlDocument::fromHtml('<!DOCTYPE html>'.$html);
        $colors = (new CssParser)->parse($document)->resolveColors($this->target($document));

        return [$colors['foreground']->toHex(), $colors['background']->toHex(), $colors['uncertainty']];
    }

    // D3 control: these results are the same with and without support for color-scheme.
    public function test_pages_without_an_applying_color_scheme_keep_a_light_canvas(): void
    {
        $light = ['#000000', '#ffffff', []];

        $this->assertSame($light, $this->pageColors('<html><body><p id="t">x</p></body></html>'));
        $this->assertSame($light, $this->pageColors('<html><head><meta name="viewport" content="dark"><style>p{color:initial}</style></head><body><p id="t">x</p></body></html>'));
        $this->assertSame($light, $this->pageColors('<html><head><style>@media (prefers-color-scheme: dark){:root{color-scheme:dark}}</style></head><body><p id="t">x</p></body></html>'), 'another theme');
        $this->assertSame($light, $this->pageColors('<html><head><style media="(prefers-color-scheme: dark)">:root{color-scheme:dark}</style></head><body><p id="t">x</p></body></html>'));
        $this->assertSame($light, $this->pageColors('<html><head><style>.dark{color-scheme:dark}</style></head><body><p id="t">x</p></body></html>'), 'no element is .dark');
        $this->assertSame(['#999999', '#ffffff', []], $this->pageColors('<html style="color-scheme:dark"><head><style>body{background:#fff;color:#999}</style></head><body><p id="t">x</p></body></html>'), 'explicit colours are measured as declared');
    }

    /** @return array<string, array{0: string, 1: string, 2?: string}> D3: a page, the text colour of #t and the canvas, both as Chromium 161 paints them */
    public static function colorSchemes(): array
    {
        [$dark, $light] = [['#ffffff', '#121212'], ['#000000', '#ffffff']];
        $p = '<body><p id="t">x</p></body></html>';
        $root = fn (string $value, string $head = ''): string => "<html style=\"$value\"><head>$head</head>$p";
        $rule = fn (string $css, string $attributes = '', string $body = '<p id="t">x</p>'): string => "<html$attributes><head><style>$css</style></head><body>$body</body></html>";
        $meta = fn (string ...$contents): string => implode('', array_map(fn (string $content): string => "<meta name=\"color-scheme\" content=\"$content\">", $contents));

        return [
            'dark' => [$rule('html{color-scheme:dark}'), ...$dark],
            'dark on :root' => [$rule(':root{color-scheme:dark}'), ...$dark],
            'dark by a class of the root' => [$rule('.dark{color-scheme:dark}', ' class="dark"'), ...$dark],
            'dark in the style attribute' => [$root('color-scheme:dark'), ...$dark],
            'only dark' => [$root('color-scheme:only dark'), ...$dark],
            'dark only' => [$root('color-scheme:dark only'), ...$dark],
            'an unknown scheme besides' => [$root('color-scheme:dark foo'), ...$dark],
            'any case' => [$root('color-scheme:DARK'), ...$dark],
            'var()' => [$root('--s:dark;color-scheme:var(--s)'), ...$dark],
            'light dark: a visitor without a preference' => [$root('color-scheme:light dark'), ...$light],
            'dark light' => [$root('color-scheme:dark light'), ...$light],
            'an unknown scheme' => [$root('color-scheme:foo'), ...$light],
            'a comma: invalid' => [$root('color-scheme:dark,light'), ...$light],
            'only alone: invalid' => [$root('color-scheme:only'), ...$light],
            'only in the middle: invalid' => [$root('color-scheme:dark only foo'), ...$light],
            'normal in a list: invalid' => [$root('color-scheme:dark normal'), ...$light],
            'an invalid declaration is dropped, a lighter rule applies' => [$rule('html{color-scheme:dark}', ' style="color-scheme:dark,light"'), ...$dark],
            'an invalid declaration is dropped inside a block' => [$root('color-scheme:dark;color-scheme:dark,light'), ...$dark],
            'invalid at computed-value time: normal, not the lighter rule' => [$rule('html{color-scheme:dark}', ' style="color-scheme:var(--no)"'), ...$light],
            'the cascade decides' => [$rule('html{color-scheme:dark} :root{color-scheme:light}'), ...$light],
            'only the body' => [$rule('body{color-scheme:dark}'), ...$light],
            'only a nested element' => [$rule('div{color-scheme:dark}', body: '<div><p id="t">x</p></div>'), ...$light],
            'color: initial on a dark root' => [$rule('html{color-scheme:dark} p{color:initial}'), ...$dark],
            'color: initial in a nested dark element' => [$rule('div{color-scheme:dark} p{color:initial}', body: '<div><p id="t">x</p></div>'), '#ffffff', '#ffffff'],
            'color: initial in a nested light element' => [$rule('html{color-scheme:dark} div{color-scheme:light} p{color:initial}', body: '<div><p id="t">x</p></div>'), '#000000', '#121212'],
            'color: initial below color-scheme: normal' => [$rule('html{color-scheme:dark} div{color-scheme:normal} p{color:initial}', body: '<div><p id="t">x</p></div>'), '#000000', '#121212'],
            'color: initial below color-scheme: unset' => [$rule('html{color-scheme:dark} div{color-scheme:unset} p{color:initial}', body: '<div><p id="t">x</p></div>'), ...$dark],
            'color: initial below color-scheme: revert' => [$rule('html{color-scheme:dark} div{color-scheme:revert} p{color:initial}', body: '<div><p id="t">x</p></div>'), ...$dark],
            'meta' => ['<html><head>'.$meta('dark')."</head>$p", ...$dark],
            'meta only dark' => ['<html><head>'.$meta(' only dark ')."</head>$p", ...$dark],
            'meta in the body, any case' => ['<html><body><meta name="Color-Scheme" content="DARK"><p id="t">x</p></body></html>', ...$dark],
            'meta and normal' => [$root('color-scheme:normal', $meta('dark')), ...$dark],
            'meta and initial' => [$root('color-scheme:initial', $meta('dark')), ...$dark],
            'meta and inherit on the root' => [$root('color-scheme:inherit', $meta('dark')), ...$dark],
            'meta and an invalid var()' => [$root('--s:dark,light;color-scheme:var(--s)', $meta('dark')), ...$dark],
            'meta and light' => [$root('color-scheme:light', $meta('dark')), ...$light],
            'meta and an unknown scheme' => [$root('color-scheme:foo', $meta('dark')), ...$light],
            'the first meta' => ['<html><head>'.$meta('light', 'dark')."</head>$p", ...$light],
            'the first meta, normal' => ['<html><head>'.$meta('normal', 'dark')."</head>$p", ...$light],
            'an invalid meta is passed over' => ['<html><head>'.$meta('', 'only', 'dark, light', 'dark;', 'dark')."</head>$p", ...$dark],
            'meta with a comma' => ['<html><head>'.$meta('dark, light')."</head>$p", ...$light],
            'meta in a template' => ['<html><head><template>'.$meta('dark')."</template></head>$p", ...$light],
            'meta in a noscript' => ['<html><head><noscript>'.$meta('dark')."</noscript></head>$p", ...$light],
            'meta written as text' => ['<html><head><title>'.$meta('dark').'</title></head><body><p id="t">x</p><textarea>'.$meta('dark').'</textarea><iframe>'.$meta('dark').'</iframe><xmp>'.$meta('dark').'</xmp></body></html>', ...$light],
            'meta in another element' => ['<html><body><p id="t">x</p><dialog>'.$meta('dark').'</dialog></body></html>', ...$dark],
            'color: inherit on the root is not the default colour of the scheme' => [$rule('html{color-scheme:dark;color:inherit}'), '#000000', '#121212'],
            'color: unset on the root' => [$rule('html{color-scheme:dark;color:unset}'), '#000000', '#121212'],
            'color: currentcolor on the root' => [$rule('html{color-scheme:dark;color:currentColor}'), '#000000', '#121212'],
            'color: inherit on every element' => [$rule('html{color-scheme:dark} *{color:inherit}'), '#000000', '#121212'],
            'color: inherit on the root, meta' => [$rule('html{color:inherit}', body: $meta('dark').'<p id="t">x</p>'), '#000000', '#121212'],
            'color: inherit on the root, a light scheme' => [$rule('html{color-scheme:light;color:inherit}', body: $meta('dark').'<p id="t">x</p>'), ...$light],
            'color: initial on the root' => [$rule('html{color-scheme:dark;color:initial}'), ...$dark],
            'color: inherit below the root' => [$rule('html{color-scheme:dark} body{color:inherit}'), ...$dark],
            'meta, nested normal' => [$rule('html{color-scheme:light} div{color-scheme:normal} p{color:initial}', body: $meta('dark').'<div><p id="t">x</p></div>'), '#ffffff', '#ffffff'],
        ];
    }

    #[DataProvider('colorSchemes')]
    public function test_color_scheme_sets_the_default_canvas_and_text_colour(string $html, string $foreground, string $background): void
    {
        $this->assertSame([$foreground, $background, []], $this->pageColors($html));
    }

    // D3: only verdicts that use a default are uncertain when the scheme is.
    public function test_an_uncertain_color_scheme_makes_the_defaults_uncertain(): void
    {
        $page = fn (string $css, string $attributes = ''): array => $this->pageColors("<html$attributes><head><style>$css</style></head><body><i class=\"x\"></i><p id=\"t\">x</p></body></html>");
        $maybe = ':root:has(.x){color-scheme:dark}';

        $this->assertSame(['#000000', '#ffffff', ['backdrop', 'colour']], $page($maybe));
        $this->assertSame(['#666666', '#ffffff', ['backdrop']], $page($maybe.'p{color:#666}'), 'the default canvas');
        $this->assertSame(['#000000', '#ffffff', ['colour']], $page($maybe.'body{background:#fff}'), 'the default text colour');
        $this->assertSame(['#666666', '#ffffff', []], $page($maybe.'body{background:#fff}p{color:#666}'), 'explicit colours stay definite');
        $this->assertSame(['#000000', '#ffffff', []], $page('html:root{color-scheme:light}'.':where(:root:has(.x)){color-scheme:dark}'), 'outweighed');
        $this->assertSame(['#000000', '#ffffff', []], $page('body:has(.x){color-scheme:dark}'), 'below the root it changes neither default');
        $this->assertSame(['#000000', '#ffffff', ['colour']], $page('body:has(.x){color-scheme:dark} p{color:initial}'), 'but the initial colour');
        $this->assertSame(['#000000', '#ffffff', ['backdrop', 'colour']], $page('@supports (-webkit-x: y){:root{color-scheme:dark}}'), 'behind an undecidable condition');
        $this->assertSame(['#000000', '#ffffff', ['backdrop', 'colour']], $page('html{color-scheme:env(x, dark)}'), 'a function nobody evaluates');
        $this->assertSame(['#ffffff', '#121212', ['backdrop', 'colour']], $page('html{--s:dark;color-scheme:var(--s)} html:has(.x){--s:light}'), 'an approximate var()');
        $this->assertSame(['#000000', '#ffffff', ['backdrop', 'colour']], $page('@layer a{html{color-scheme:dark}} @layer b{html{color-scheme:revert-layer}}'));
    }

    // `all` on the root also resets the scheme and the colour, by its place in the cascade. A light page stays light with it.
    public function test_all_on_the_root_makes_a_dark_scheme_uncertain(): void
    {
        $page = fn (string $css, string $head = '', string $attributes = ''): array => $this->pageColors("<html$attributes><head>$head<style>$css</style></head><body><i class=\"x\"></i><p id=\"t\">x</p></body></html>");
        $dark = '<meta name="color-scheme" content="dark">';
        $uncertain = ['backdrop', 'colour'];

        $this->assertSame($uncertain, $page('html{color-scheme:dark} html{all:unset}')[2]);
        $this->assertSame($uncertain, $page('html{all:unset} html{color-scheme:dark}')[2], 'the text is black on the dark canvas');
        $this->assertSame($uncertain, $page('html{color-scheme:dark;--x:1;all:initial}')[2]);
        $this->assertSame($uncertain, $page('html{color-scheme:dark} *{all:revert}')[2]);
        $this->assertSame($uncertain, $page('html{color-scheme:dark}', attributes: ' style="all:unset"')[2]);
        $this->assertSame($uncertain, $page('html{color-scheme:dark} html:has(.x){all:unset}')[2]);
        $this->assertSame($uncertain, $page('html{color-scheme:light} html{all:unset}', $dark)[2], 'back to the scheme of the page');
        $this->assertSame(['#ffffff', '#121212', []], $page('html{color-scheme:dark} i{all:unset}'), 'another element');

        foreach (['html{all:unset}', 'html{color-scheme:light} html{all:unset}', '*{all:unset}', 'html{color-scheme:light dark} *{all:initial}'] as $light) {
            $this->assertSame(['#000000', '#ffffff', []], $page($light), $light);
        }
    }

    // Browsers drop an invalid `background`: the colour before it counts.
    public function test_an_invalid_background_does_not_remove_the_colour_before_it(): void
    {
        foreach (['none\\9', 'foo', '#12', 'red blue', '#fff !ie'] as $invalid) {
            $this->assertSame(['#eeeeee', '#111111', []], $this->pageColors("<html><head><style>p{background-color:#111;color:#eee;background:$invalid}</style></head><body><p id=\"t\">x</p></body></html>"), $invalid);
        }
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3?: bool}> an element a browser colours itself, its text colour and background in Chromium 161 on a dark page, whether the browser paints that background */
    public static function ownColours(): array
    {
        return [
            'link' => ['<a href="#" id="t">x</a>', '#9e9eff', '#121212', false],
            'bound link' => ['<a :href="url" id="t">x</a>', '#9e9eff', '#121212', false],
            'inside a link' => ['<a href="#"><b id="t">x</b></a>', '#9e9eff', '#121212', false],
            'button' => ['<button id="t">x</button>', '#ffffff', '#6b6b6b'],
            'inside a button' => ['<button><b id="t">x</b></button>', '#ffffff', '#6b6b6b'],
            'select' => ['<select><option id="t">x</option></select>', '#ffffff', '#6b6b6b'],
            'textarea' => ['<textarea id="t">x</textarea>', '#ffffff', '#3b3b3b'],
            'input' => ['<input id="t">', '#ffffff', '#3b3b3b'],
            'mark' => ['<mark id="t">x</mark>', '#000000', '#ffff00'],
            'link as a popover' => ['<a href="#" popover id="t">x</a>', '#9e9eff', '#121212', false],
            'select as a popover' => ['<select popover><option id="t">x</option></select>', '#ffffff', '#6b6b6b'],
        ];
    }

    // These elements do not take the text colour of a dark page. The browser's own colour is only an estimate.
    #[DataProvider('ownColours')]
    public function test_elements_with_their_own_colours_are_uncertain_on_a_dark_page(string $element, string $foreground, string $background, bool $painted = true): void
    {
        $page = fn (string $css, string $attributes = ' style="color-scheme:dark"'): array => $this->pageColors("<html$attributes><head><style>$css</style></head><body><i class=\"x\"></i><div>$element</div></body></html>");
        $own = 'a,button,select,textarea,input,dialog,[popover],mark';

        $this->assertSame([$foreground, $background, ['colour']], $page(''));
        $this->assertSame([$foreground, $background, ['colour']], $page('div:not([popover]){color:#f00}'), 'the text colour of the parent does not count');
        $this->assertSame(['#eeeeee', '#222222', []], $page($own.'{color:#eee;background:#222}'), 'the author sets both');
        $this->assertSame(['#ffffff', '#121212', []], $page($own.'{color:inherit;background:none}'), 'a reset');
        $this->assertSame(['#ffffff', '#121212', []], $page($own.'{color:inherit;background-color:transparent}'));
        $this->assertSame('#222222', $page($own.'{background:#222}')[1]);
        $this->assertSame(['colour'], $page($own.'{background:#222}')[2], 'the text colour is still the browser\'s');
        $this->assertSame(['#eeeeee', $background, $painted ? ['colour'] : []], $page($own.'{color:#eee;background-image:none}'), 'the background is still the browser\'s');
        $this->assertSame([$foreground, $painted ? $background : '#ffffff', ['colour']], $page('body{color-scheme:dark}', ''), 'a dark part of a light page');
    }

    // A dialog and a popover take the system colours, which are those of a page without colours of its own: they are known.
    public function test_a_dialog_and_a_popover_start_with_the_colours_of_a_dark_page(): void
    {
        $page = fn (string $css, string $element, string $attributes = ' style="color-scheme:dark"'): array => $this->pageColors("<html$attributes><head><style>$css</style></head><body><i class=\"x\"></i><div>$element</div></body></html>");

        foreach (['<dialog open id="t">x</dialog>', '<div popover id="t">x</div>', '<button popover="manual" id="t">x</button>', '<dialog open><b id="t">x</b></dialog>'] as $element) {
            $own = 'dialog,[popover]';

            $this->assertSame(['#ffffff', '#121212', []], $page('', $element), $element);
            $this->assertSame(['#ffffff', '#121212', []], $page('body{color:#f00;background:#fff}', $element), "$element: not those of the parent");
            $this->assertSame(['#ffffff', '#404040', []], $page($own.'{background:#404040}', $element), $element);
            $this->assertSame(['#eeeeee', '#121212', []], $page($own.'{color:#eee;background:revert}', $element), $element);
            $this->assertSame(['colour'], $page($own.'{color:#eee;background:revert-layer}', $element)[2], $element);
            $this->assertSame(['#ffffff', '#121212', []], $page('body{color-scheme:dark}', $element, ''), "$element in a dark part of a light page");
            $this->assertSame(['#000000', '#ffffff', []], $page('body{color-scheme:light}', $element), "$element in a light part of a dark page");
            $this->assertContains('colour', $page('html{color-scheme:dark} html:has(.x){color-scheme:light}', $element, '')[2], "$element: the scheme is uncertain");
        }
    }

    /** @return array<string, array{0: string, 1: string, 2: ?string}> the same elements, their text colour and background (null: none) in Chromium 161 on a light page */
    public static function ownLightColours(): array
    {
        $colours = ['link' => ['#0000ee', null], 'mark' => ['#000000', '#ffff00'], 'button' => ['#000000', '#efefef'], 'select' => ['#000000', '#efefef'], 'field' => ['#000000', '#ffffff']];
        $elements = array_map(fn (array $row): string => $row[0], self::ownColours()) + ['dialog' => '<dialog open id="t">x</dialog>', 'popover' => '<div popover id="t">x</div>', 'button as a popover' => '<button popover id="t">x</button>'];

        return array_map(fn (string $element): array => [$element, ...$colours[match (true) {
            str_starts_with($element, '<a') => 'link',
            str_starts_with($element, '<mark') => 'mark',
            str_starts_with($element, '<select') => 'select',
            str_starts_with($element, '<button') && ! str_contains($element, 'popover') => 'button',
            default => 'field',
        }]], $elements);
    }

    // Browsers agree on these: they are definite, and nothing on the way to a passing result needs a notice.
    #[DataProvider('ownLightColours')]
    public function test_elements_with_their_own_colours_on_a_light_page(string $element, string $foreground, ?string $background): void
    {
        foreach (['', 'html{color-scheme:light}', 'html{color-scheme:light dark}', '@media (prefers-color-scheme:dark){html{color-scheme:dark}}'] as $css) {
            $page = fn (string $css): array => $this->pageColors("<html><head><style>$css</style></head><body><div>$element</div></body></html>");
            $own = 'a,button,select,textarea,input,dialog,[popover],mark';

            $this->assertSame([$foreground, $background ?? '#ffffff', []], $page($css), $css);
            $this->assertSame([$foreground, $background ?? '#222222', []], $page($css.' body{color:#eee;background:#222}'), $css);
            $this->assertSame(['#eeeeee', '#222222', []], $page($css.' body{color:#eee;background:#222} '.$own.'{color:inherit;background:none}'), $css);
        }
    }

    public function test_only_elements_a_browser_colours_have_their_own_colours(): void
    {
        $page = fn (string $body, string $css = ''): array => $this->pageColors("<html style=\"color-scheme:dark\"><head><style>$css</style></head><body><i class=\"x\"></i>$body</body></html>");

        foreach (['<a id="t">x</a>', '<a name="n" tabindex="0" id="t">x</a>', '<label id="t">x</label>', '<fieldset><legend id="t">x</legend></fieldset>', '<summary id="t">x</summary>', '<area href="#" id="t">'] as $body) {
            $this->assertSame(['#ffffff', '#121212', []], $page($body), $body);
        }

        $this->assertSame(['#000000', '#efefef', []], $page('<button id="t">x</button>', 'body{color-scheme:light}'), 'a light part of a dark page');
        $this->assertSame(['#0000ee', '#121212', []], $page('<a href="#" id="t">x</a>', 'body{color-scheme:light}'));
        $this->assertSame(['colour'], $page('<button id="t">x</button>', 'button{color:#eee;background:revert}')[2], 'back to the colours of the browser');
        $this->assertSame(['colour'], $page('<button id="t">x</button>', 'button{color:#eee;background-color:revert-layer}')[2]);
        $this->assertContains('colour', $page('<button id="t">x</button>', 'body{background:#fff;color:#111} html:has(.x){color-scheme:light}')[2], 'the scheme is uncertain');
    }

    // The root of a fragment is no document root: its color-scheme does not reach the canvas of the page it goes into.
    public function test_the_color_scheme_of_a_fragment_does_not_change_the_canvas(): void
    {
        $document = HtmlDocument::fromHtml('<div style="color-scheme:dark"><p id="t">x</p><p id="i" style="color:initial">x</p></div>');
        $parser = (new CssParser)->parse($document);
        $colors = fn (string $id): array => array_map(fn (Color $color): string => $color->toHex(), array_slice($parser->resolveColors($document->elementsById()[$id]), 0, 2));

        $this->assertSame(['foreground' => '#000000', 'background' => '#ffffff'], $colors('t'));
        $this->assertSame(['foreground' => '#ffffff', 'background' => '#ffffff'], $colors('i'));
    }

    /** @return array{foreground: Color, background: Color, approximate: bool, uncertainty: list<string>} resolveColors() of the first element $xpath selects */
    private function resolved(string $css, string $body, string $xpath): array
    {
        [$parser, $document] = $this->parsed($css, $body);
        $colors = $parser->resolveColors($document->query($xpath)[0]);

        $this->assertSame($colors['uncertainty'] !== [], $colors['approximate'], 'approximate is exactly "some uncertainty"');

        return $colors;
    }

    public function test_background_image_is_backdrop(): void
    {
        $colors = $this->resolved('.hero{background-image:url(/h.jpg)}', '<div class="hero"><h1 style="color:#fff">W</h1></div>', '//h1');

        $this->assertSame(['backdrop'], $colors['uncertainty']);
        $this->assertSame('#ffffff', $colors['background']->toHex(), 'url() without a colour: the nearest solid ancestor background');
    }

    public function test_background_shorthand_with_only_url_is_backdrop(): void
    {
        $colors = $this->resolved('.hero{background:url(/h.jpg) center/cover}', '<div class="hero"><h1 style="color:#fff">W</h1></div>', '//h1');

        $this->assertSame(['backdrop'], $colors['uncertainty']);
        $this->assertSame('#ffffff', $colors['background']->toHex());
    }

    public function test_gradient_is_backdrop_with_first_stop_estimate(): void
    {
        $colors = $this->resolved('.g{background-image:linear-gradient(#000, #fff)}', '<div class="g"><p style="color:#fff">x</p></div>', '//p');

        $this->assertSame('#000000', $colors['background']->toHex());
        $this->assertSame(['backdrop'], $colors['uncertainty']);
    }

    public function test_covering_media_sibling_is_backdrop(): void
    {
        $colors = $this->resolved(
            '.absolute{position:absolute} .relative{position:relative}',
            '<div class="relative"><img class="absolute" src="a.jpg" alt=""><div class="relative"><p class="text-white" style="color:#fff">Hi</p></div></div>',
            '//p',
        );

        $this->assertSame(['backdrop'], $colors['uncertainty']);
    }

    public function test_background_image_none_is_certain(): void
    {
        $colors = $this->resolved('.x{background-image:none}', '<div class="x"><p>x</p></div>', '//p');

        $this->assertSame([], $colors['uncertainty']);
        $this->assertFalse($colors['approximate']);
    }

    public function test_unparsed_colour_is_colour_uncertainty(): void
    {
        $colors = $this->resolved('p{background:light-dark(#000,#fff);color:#fff}', '<p>x</p>', '//p');

        $this->assertSame(['colour'], $colors['uncertainty']);
    }

    public function test_truncated_index_is_limit(): void
    {
        $css = '';

        for ($i = 0; $i <= CssParser::MAX_INDEXED_RULES; $i++) {
            $css .= ".u{$i} { color: #111 } .n{$i} { margin: 0 } ";
        }

        [$parser, $document] = $this->parsed($css.'p { color: red }', '<p id="t" class="u1">x</p>');
        $colors = $parser->resolveColors($this->target($document));

        $this->assertTrue($parser->isTruncated());
        $this->assertContains('limit', $colors['uncertainty']);
        $this->assertSame(['limit'], $colors['uncertainty'], 'nothing else is uncertain');
        $this->assertTrue($colors['approximate']);
    }

    public function test_opacity_scales_text(): void
    {
        [$parser, $document] = $this->parsed('', '<div style="opacity:.3"><p style="color:#000">x</p></div>');
        $paragraph = $document->query('//p')[0];
        $colors = $parser->resolveColors($paragraph);

        $this->assertSame('#b3b3b3', $colors['foreground']->toHex());
        $this->assertSame('#ffffff', $colors['background']->toHex());
        $this->assertSame([], $colors['uncertainty']);
        $this->assertEqualsWithDelta(0.3, $parser->opacity($paragraph), 1e-9);
    }

    public function test_opacity_is_the_clamped_product_of_the_ancestors(): void
    {
        [$parser, $document] = $this->parsed(
            '.half{opacity:50%} .fade{opacity:.5} .over{opacity:2} .under{opacity:-1} .same{opacity:inherit} :root{--o:.5} .var{opacity:var(--o)}',
            '<div class="half"><div class="fade"><p id="a">a</p><p id="b" class="over">b</p><p id="c" class="same">c</p></div></div>'
                .'<p id="d" class="under">d</p><div class="var"><p id="e">e</p></div><p id="f">f</p>',
        );
        $opacity = fn (string $id): float => $parser->opacity($document->elementsById()[$id]);

        $this->assertEqualsWithDelta(0.25, $opacity('a'), 1e-9);
        $this->assertEqualsWithDelta(0.25, $opacity('b'), 1e-9, 'an opacity above 1 is clamped to 1');
        $this->assertEqualsWithDelta(0.125, $opacity('c'), 1e-9, 'inherit takes the parent\'s own opacity');
        $this->assertEqualsWithDelta(0.0, $opacity('d'), 1e-9, 'a negative opacity is clamped to 0');
        $this->assertEqualsWithDelta(0.5, $opacity('e'), 1e-9, 'var() is substituted');
        $this->assertEqualsWithDelta(1.0, $opacity('f'), 1e-9);
    }

    public function test_unknown_opacity_is_colour_uncertainty(): void
    {
        $colors = $this->resolved('p{opacity:var(--nope);color:#000}', '<p>x</p>', '//p');

        $this->assertSame(['colour'], $colors['uncertainty']);
        $this->assertSame('#000000', $colors['foreground']->toHex(), 'an unknown opacity counts as 1');
    }

    /** @return array<string, array{0: string, 1: bool}> the declarations of .x and whether they clip it to nothing (C2) */
    public static function clippingDeclarations(): array
    {
        return [
            'clip rect, commas' => ['position:absolute;clip:rect(0,0,0,0)', true],
            'clip rect, spaces' => ['position:absolute;clip:rect(0 0 0 0)', true],
            'clip rect, 1px edges' => ['position:absolute;clip:rect(1px,1px,1px,1px)', true],
            'clip rect, zero height' => ['position:absolute;clip:rect(5px, 100px, 5px, 0)', true],
            'clip rect, zero width' => ['position:fixed;clip:RECT(0px, 0px, 100px, 0px)', true],
            'clip rect with an area' => ['position:absolute;clip:rect(0,10px,10px,0)', false],
            'clip rect, auto edges' => ['position:absolute;clip:rect(auto,auto,auto,auto)', false],
            'clip rect, em edges' => ['position:absolute;clip:rect(1em,1em,1em,1em)', false],
            'clip auto' => ['position:absolute;clip:auto', false],
            'clip-path inset(50%)' => ['position:absolute;clip-path:inset(50%)', true],
            'clip-path inset(100%)' => ['position:fixed;clip-path:inset(100%)', true],
            'clip-path inset, top and bottom' => ['position:absolute;clip-path:inset(0 0 100% 0)', true],
            'clip-path inset, left and right' => ['position:absolute;clip-path:inset(0 60% 0 40%)', true],
            'clip-path inset(49%)' => ['position:absolute;clip-path:inset(49%)', false],
            'clip-path inset in px' => ['position:absolute;clip-path:inset(10px)', false],
            'clip-path none' => ['position:absolute;clip-path:none', false],
            'overflow hidden, 1px box' => ['position:absolute;width:1px;height:1px;overflow:hidden', true],
            'overflow clip, 0 box' => ['position:absolute;width:0;height:0px;overflow:clip', true],
            'overflow longhands' => ['position:absolute;width:1px;height:1px;overflow-x:hidden;overflow-y:clip', true],
            'overflow, a longhand overrides' => ['position:absolute;width:1px;height:1px;overflow:hidden;overflow-y:visible', false],
            'overflow, visible y axis' => ['position:absolute;width:1px;height:1px;overflow:hidden visible', false],
            'overflow visible' => ['position:absolute;width:1px;height:1px;overflow:visible', false],
            'overflow, 2px box' => ['position:absolute;width:2px;height:1px;overflow:hidden', false],
            'overflow, no height' => ['position:absolute;width:1px;overflow:hidden', false],
            'overflow, rem box' => ['position:absolute;width:.0625rem;height:.0625rem;overflow:hidden', false],
            'static' => ['position:static;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0);clip-path:inset(50%)', false],
            'relative' => ['position:relative;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0);clip-path:inset(50%)', false],
            'no position' => ['width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0);clip-path:inset(50%)', false],
            'var() position' => ['--p:absolute;position:var(--p);clip:rect(0,0,0,0)', false],
            'overflow, zero padding' => ['position:absolute;width:1px;height:1px;overflow:hidden;padding:0', true],
            'overflow, zero padding sides' => ['position:absolute;width:1px;height:1px;overflow:hidden;padding:0 0px;padding-left:0;padding-block:0', true],
            'overflow, padding' => ['position:absolute;width:1px;height:1px;overflow:hidden;padding:1rem', false],
            'overflow, padding on one side' => ['position:absolute;width:1px;height:1px;overflow:hidden;padding:0 0 0 4px', false],
            'overflow, padding longhand' => ['position:absolute;width:1px;height:1px;overflow:hidden;padding-top:2px', false],
            'overflow, padding then zero' => ['position:absolute;width:1px;height:1px;overflow:hidden;padding-top:2px;padding:0', true],
            'overflow, logical padding' => ['position:absolute;width:1px;height:1px;overflow:hidden;padding:0;padding-inline-start:8px', false],
            'overflow, var() padding' => ['position:absolute;width:1px;height:1px;overflow:hidden;padding:var(--p)', false],
            'overflow, min-width' => ['position:absolute;width:1px;height:1px;overflow:hidden;min-width:10rem', false],
            'overflow, min-height' => ['position:absolute;width:1px;height:1px;overflow:hidden;min-height:2px', false],
            'overflow, min-width auto' => ['position:absolute;width:1px;height:1px;overflow:hidden;min-width:auto;min-height:0', true],
            'clip, padding' => ['position:absolute;clip:rect(0,0,0,0);padding:1rem;min-width:10rem', true],
            'all' => ['position:absolute;clip:rect(0,0,0,0);all:unset', false],
        ];
    }

    #[DataProvider('clippingDeclarations')]
    public function test_visually_hidden_is_absolute_positioning_clipped_to_nothing(string $declarations, bool $hidden): void
    {
        [$parser, $document] = $this->parsed('.x{'.$declarations.'}', '<div><span id="t" class="x">x</span></div>');

        $this->assertSame($hidden, $parser->isVisuallyHidden($this->target($document)));
        $this->assertFalse($parser->isVisuallyHidden($document->query('//div')[0]), 'the parent is not clipped');
    }

    public function test_visually_hidden_holds_for_descendants_and_follows_the_cascade(): void
    {
        $sr = '.sr{position:absolute!important;clip:rect(0,0,0,0)!important}';
        $hidden = function (string $css, string $body) {
            [$parser, $document] = $this->parsed($css, $body);

            return $parser->isVisuallyHidden($this->target($document));
        };

        $this->assertTrue($hidden($sr, '<div class="sr"><p><b id="t">x</b></p></div>'), 'an ancestor clips its descendants');
        $this->assertTrue($hidden($sr.' #t.sr{position:static;clip:auto}', '<span id="t" class="sr">x</span>'), '!important beats specificity');
        $this->assertTrue($hidden($sr, '<span id="t" class="sr" style="position:static">x</span>'), '!important beats a normal style attribute');
        $this->assertFalse($hidden($sr, '<span id="t" class="sr" style="position:static!important">x</span>'));
        $this->assertFalse($hidden('.sr{position:absolute;clip:rect(0,0,0,0)} .sr.on{position:static}', '<span id="t" class="sr on">x</span>'));
        $this->assertTrue($hidden('.sr{position:absolute;clip:rect(0,0,0,0)} .sr:focus{position:static}', '<span id="t" class="sr">x</span>'), 'a user-action state does not apply at rest');
        $this->assertTrue($hidden('', '<span id="t" style="position:absolute;width:1px;height:1px;overflow:hidden">x</span>'));
    }

    // C2: an element between the text and the clipping element can escape the clip or show it on focus (R7).
    public function test_visually_hidden_stops_at_escaping_or_focusable_elements(): void
    {
        $clip = '.c{position:absolute;clip:rect(0,0,0,0)} .o{position:absolute;width:1px;height:1px;overflow:hidden} .f{position:fixed} .u{all:unset} .r{all:revert}';
        $hidden = function (string $body) use ($clip) {
            [$parser, $document] = $this->parsed($clip, $body);

            return $parser->isVisuallyHidden($this->target($document));
        };

        $this->assertFalse($hidden('<div class="o"><b class="f"><i id="t">x</i></b></div>'), 'a fixed element escapes an overflow clip');
        $this->assertFalse($hidden('<div class="o"><b id="t" class="f">x</b></div>'));
        $this->assertTrue($hidden('<div class="c"><b class="f"><i id="t">x</i></b></div>'), 'clip reaches a fixed descendant');
        $this->assertTrue($hidden('<div class="o"><b class="f o"><i id="t">x</i></b></div>'), 'its own overflow clip still holds');
        $this->assertFalse($hidden('<div class="c"><b class="u"><i id="t">x</i></b></div>'), 'all: unset between the text and the clip');
        $this->assertFalse($hidden('<div class="c"><i id="t" class="r">x</i></div>'), 'all: revert on the text element');
        $this->assertTrue($hidden('<b class="u"><div class="c"><i id="t">x</i></div></b>'), 'all above the clipping element changes nothing');
        $this->assertFalse($hidden('<a id="t" href="#main" class="c">Skip to content</a>'), 'a focusable clipping element shows on focus');
        $this->assertFalse($hidden('<div class="c"><a href="#main"><i id="t">x</i></a></div>'), 'a focusable element between');
        $this->assertFalse($hidden('<div class="c"><span id="t" tabindex="0">x</span></div>'));
        $this->assertTrue($hidden('<div class="c"><span id="t" tabindex="-1">x</span></div>'), 'not reachable by Tab');
        $this->assertTrue($hidden('<button><span id="t" class="c">Close menu</span></button>'), 'a focusable ancestor of the clipping element');
        $this->assertTrue($hidden('<a href="#"><span class="c"><b id="t">x</b></span></a>'));
    }

    // C2: like opacity 0, only the base cascade hides; conditional and maybe rules can reveal, never hide.
    public function test_visually_hidden_needs_the_base_cascade(): void
    {
        $sr = 'position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0)';
        $hidden = function (string $css, string $classes = 'x') {
            [$parser, $document] = $this->parsed($css, '<div class="wrap"><span id="t" class="'.$classes.'">x</span></div>');

            return $parser->isVisuallyHidden($this->target($document));
        };

        $this->assertFalse($hidden('@media (min-width:640px){.x{'.$sr.'}}'), 'a breakpoint rule hides at some viewports only');
        $this->assertFalse($hidden('@media (prefers-color-scheme:dark){.x{'.$sr.'}}'), 'a preference rule is another theme');
        $this->assertFalse($hidden('.x{position:absolute} @media (min-width:640px){.x{clip:rect(0,0,0,0)}}'));
        $this->assertFalse($hidden('.x{'.$sr.'} @media (min-width:640px){.x{position:static}}'), 'a breakpoint rule can reveal');
        $this->assertTrue($hidden('.x{'.$sr.'} @media (min-width:640px){.y{clip:rect(0,0,0,0)}}', 'x y'), 'a hiding breakpoint rule changes nothing');
        $this->assertTrue($hidden('.x{'.$sr.'} @media screen{.y{color:#111}}', 'x y'));
        $this->assertFalse($hidden('.x{'.$sr.'} .wrap:has(> b) .x{--m:1;position:static}'), 'a maybe rule may reveal');
        $this->assertFalse($hidden('.wrap:has(> b) .x{--m:1;'.$sr.'}'), 'a maybe rule never hides');
    }

    // C2: universal rules are folded once, and they take part in every element's clipping cascade.
    public function test_universal_rules_take_part_in_the_clipping_cascade(): void
    {
        $box = '.o{position:absolute;width:1px;height:1px;overflow:hidden}';
        $hidden = function (string $css, string $classes = 'o') {
            [$parser, $document] = $this->parsed($css, '<div><span id="t" class="'.$classes.'">x</span></div>');

            return $parser->isVisuallyHidden($this->target($document));
        };

        $this->assertFalse($hidden('*{padding:4px}'.$box), 'a universal padding');
        $this->assertFalse($hidden('*{--a:1;padding:4px}'.$box), 'a universal custom-property rule');
        $this->assertTrue($hidden('*{padding:4px}'.$box.' .o{padding:0}'));
        $this->assertTrue($hidden('*{padding:0 !important}'.$box.' .o{padding:4px}'), 'a universal !important wins');
        $this->assertFalse($hidden('*{padding:4px} @media (min-width:1px){*{padding:0}}'.$box), 'a hiding universal breakpoint rule changes nothing');
        $this->assertFalse($hidden('@media (min-width:1px){*{padding:4px}}'.$box), 'a revealing universal breakpoint rule counts');
        $this->assertTrue($hidden('*{clip:auto} .c{position:absolute;clip:rect(0,0,0,0)}', 'c'));
        $this->assertFalse($hidden('*{all:unset} .c{position:absolute;clip:rect(0,0,0,0)}', 'c'));
    }

    // C2: rules that only carry the clipping properties have their own budget, so a colour index stays as in 3.1.0.
    public function test_clipping_rules_have_their_own_budget(): void
    {
        $colours = '';

        for ($i = 1; $i < CssParser::MAX_INDEXED_RULES; $i++) {
            $colours .= ".u$i{color:#111}";
        }

        // With .sr{position:absolute} exactly MAX_INDEXED_RULES rules carry INDEXED_PROPERTIES: not truncated.
        $sr = '.sr{position:absolute} .sr{width:1px} .sr{height:1px} .sr{overflow:hidden}';
        [$parser, $document] = $this->parsed($colours.$sr.str_repeat('.w{width:2px}', 10), '<span id="t" class="sr u1">x</span>');

        $this->assertTrue($parser->isVisuallyHidden($this->target($document)));
        $this->assertFalse($parser->isTruncated());

        // Beyond the budget no clipping-only rule is indexed: nothing is taken as hidden, and the colours stay exact.
        [$parser, $document] = $this->parsed($sr.str_repeat('.w{width:2px}', CssParser::MAX_CLIPPING_RULES), '<span id="t" class="sr u1 w">x</span>');

        $this->assertFalse($parser->isVisuallyHidden($this->target($document)));
        $this->assertFalse($parser->isTruncated());
        $this->assertSame(['position'], array_keys($parser->declarationsFor($this->target($document))));
    }

    /** @return array<string, array{0: string}> */
    public static function backgroundImages(): array
    {
        return [
            'image-set' => ['image-set("a.png" 1x, "a2.png" 2x)'],
            '-webkit-image-set' => ['-webkit-image-set(url(a.png) 1x)'],
            'cross-fade' => ['cross-fade(url(a.png), url(b.png), 50%)'],
            'element' => ['element(#hero)'],
            'paint' => ['paint(checkerboard)'],
            'image' => ['image("a.png")'],
            'radial-gradient' => ['radial-gradient(circle, #000, #fff)'],
            'repeating-conic-gradient' => ['repeating-conic-gradient(#000 0 25%, #fff 0 50%)'],
            '-webkit-linear-gradient' => ['-webkit-linear-gradient(top, #000, #fff)'],
            'upper case URL' => ['URL(a.png)'],
            'second layer' => ['none, url(a.png)'],
        ];
    }

    #[DataProvider('backgroundImages')]
    public function test_image_functions_are_backdrop_never_colour(string $image): void
    {
        $longhand = $this->resolved(".x{background-image:$image}", '<div class="x"><p>x</p></div>', '//p');
        $shorthand = $this->resolved(".x{background:$image}", '<div class="x"><p>x</p></div>', '//p');

        $this->assertSame(['backdrop'], $longhand['uncertainty'], 'background-image');
        $this->assertSame(['backdrop'], $shorthand['uncertainty'], 'background');
    }

    public function test_backdrop_ends_at_the_opaque_background_used(): void
    {
        $this->assertSame([], $this->resolved('.hero{background-image:url(/h.jpg)} .card{background:#fff}', '<div class="hero"><div class="card"><p>x</p></div></div>', '//p')['uncertainty'], 'an opaque card hides the image behind it');
        $this->assertSame(['backdrop'], $this->resolved('.hero{background-image:url(/h.jpg)} .card{background:rgba(255,255,255,.8)}', '<div class="hero"><div class="card"><p>x</p></div></div>', '//p')['uncertainty'], 'a translucent card does not');
        $this->assertSame([], $this->resolved('.absolute{position:absolute} .card{background-color:#fff}', '<div><img class="absolute" src="a.jpg" alt=""><div class="x"><div class="card"><p>x</p></div></div></div>', '//p')['uncertainty'], 'covering media beyond the opaque background');
        $this->assertSame(['colour'], $this->resolved('.hero{background-image:url(/h.jpg)} .card{background:#fff} p{background:var(--nope)}', '<div class="hero"><div class="card"><p>x</p></div></div>', '//p')['uncertainty'], 'an unresolvable background of its own: the card behind it is the estimate, the image stays hidden');

        $own = $this->resolved('.hero{background:#000 url(/h.jpg)}', '<div class="hero"><p style="color:#fff">x</p></div>', '//p');
        $this->assertSame(['backdrop'], $own['uncertainty'], 'an image on the element that supplies the opaque colour paints over it');
        $this->assertSame('#000000', $own['background']->toHex(), 'its colour is the estimate');

        $inherited = $this->resolved('.hero{background-image:url(/h.jpg)} .card{background-color:#fff;background-image:inherit}', '<div class="hero"><div class="card"><p>x</p></div></div>', '//p');
        $this->assertSame(['backdrop'], $inherited['uncertainty'], 'an inherited image paints over the card');
    }

    public function test_translucent_gradient_composites_over_the_colour(): void
    {
        $colors = $this->resolved('.x{background:linear-gradient(rgba(0,0,0,.5), rgba(0,0,0,.5)), url(a.jpg) #fff}', '<div class="x"><p style="color:#fff">x</p></div>', '//p');

        $this->assertSame('#808080', $colors['background']->toHex(), 'the first stop over the final layer\'s colour');
        $this->assertSame(['backdrop'], $colors['uncertainty']);
    }

    public function test_shorthand_colour_comes_from_the_final_layer(): void
    {
        $colour = fn (string $background): string => $this->resolved(".x{background:$background;color:#123456}", '<div class="x"><p>x</p></div>', '//p')['background']->toHex();

        $this->assertSame('#123456', $colour('url(a.png), currentcolor url("b,c.png")'), 'currentcolor next to an image');
        $this->assertSame('#fafafa', $colour('url(a.png) no-repeat, rgb(250, 250, 250) url(b.png)'), 'commas inside functions and quotes do not split');
        $this->assertSame('#ffffff', $colour('#000 url(a.png), url(b.png)'), 'a colour outside the final layer is invalid');
    }

    public function test_only_out_of_flow_previous_media_siblings_are_backdrop(): void
    {
        $page = fn (string $media): array => $this->resolved('.abs{position:absolute} .fix{position:fixed} .rel{position:relative}', $media, '//p')['uncertainty'];

        $this->assertSame([], $page('<div><img src="a.jpg" alt=""><p>x</p></div>'), 'an in-flow image');
        $this->assertSame([], $page('<div><img class="rel" src="a.jpg" alt=""><p>x</p></div>'));
        $this->assertSame([], $page('<div><p>x</p><img class="abs" src="a.jpg" alt=""></div>'), 'a following sibling');
        $this->assertSame([], $page('<div><span class="abs">s</span><p>x</p></div>'), 'not a media element');
        $this->assertSame(['backdrop'], $page('<div><video class="fix"></video><span>s</span><p>x</p></div>'));
        $this->assertSame(['backdrop'], $page('<div><picture style="position:absolute"><img src="a.jpg" alt=""></picture><p>x</p></div>'));
        $this->assertSame(['backdrop'], $page('<div><canvas class="abs"></canvas><div><p>x</p></div></div>'), 'a previous sibling of an ancestor');
        $this->assertSame(['backdrop'], $page('<div><svg class="abs"></svg><p>x</p></div>'));
        $this->assertSame(['backdrop'], $page('<div><img src="a.jpg" alt=""><img class="abs" src="b.jpg" alt=""><img src="c.jpg" alt=""><p>x</p></div>'), 'behind other media');
    }

    public function test_siblings_that_paint_nothing_are_not_backdrop(): void
    {
        $page = fn (string $sibling): array => $this->resolved('', '<div>'.$sibling.'<p>x</p></div>', '//p')['uncertainty'];

        $this->assertSame([], $page('<svg aria-hidden="true" style="position:absolute;width:0;height:0;overflow:hidden"><symbol id="i"><path d="M0 0h9v9z"/></symbol></svg>'), 'a sprite sheet, 0×0');
        $this->assertSame([], $page('<svg style="position:absolute"><defs><linearGradient id="g"></linearGradient></defs><title>t</title></svg>'), 'only definitions');
        $this->assertSame([], $page('<svg style="position:absolute" width="1" height="1"><path d="M0 0h1v1z"/></svg>'), '1×1 by its attributes');
        $this->assertSame([], $page('<img style="position:absolute;height:1px" src="pixel.gif" alt="">'), 'a tracking pixel');
        $this->assertSame(['backdrop'], $page('<svg style="position:absolute;inset:0"><path d="M0 0h9v9z"/></svg>'), 'a decorative svg that draws');
        $this->assertSame(['backdrop'], $page('<svg style="position:absolute" width="2" height="2"><path d="M0 0h1v1z"/></svg>'));
    }

    public function test_out_of_flow_siblings_containing_media_are_backdrop(): void
    {
        $css = '.absolute{position:absolute} .relative{position:relative} .hidden{display:none}';
        $hero = fn (string $wrapper): array => $this->resolved($css, '<div class="relative"><div class="'.$wrapper.'"><img src="h.jpg" alt=""></div><div class="relative"><p style="color:#fff">Hi</p></div></div>', '//p')['uncertainty'];

        $this->assertSame(['backdrop'], $hero('absolute inset-0'), 'an absolutely positioned wrapper around the hero image');
        $this->assertSame([], $hero('inset-0'), 'the same wrapper in flow');
        $this->assertSame([], $hero('absolute hidden'), 'a hidden wrapper is not rendered');
        $this->assertSame(['backdrop'], $this->resolved($css, '<div><div class="absolute"><span><picture><img src="h.jpg" alt=""></picture></span></div><p>x</p></div>', '//p')['uncertainty'], 'media deeper inside');
        $this->assertSame([], $this->resolved($css, '<div><div class="absolute"><span>badge</span><svg></svg></div><p>x</p></div>', '//p')['uncertainty'], 'an icon inside does not count');
    }

    public function test_only_out_of_flow_image_layers_without_text_cover(): void
    {
        $header = '<header style="position:fixed"><img src="logo.svg" alt="Logo"><nav><a href="/">Home</a></nav></header>';

        $this->assertNotContains('backdrop', $this->resolved('', $header.'<main><p style="color:#fff;background:#000">x</p></main>', '//p')['uncertainty'], 'a fixed header with a logo and a navigation');
        $this->assertSame([], $this->resolved('', $header.'<main><p style="color:#000">x</p></main>', '//p')['uncertainty'], 'also where the range reaches the header\'s sibling');
        $this->assertSame([], $this->resolved('', '<aside style="position:absolute"><img src="logo.svg" alt=""><span>Menu</span></aside><main><p>x</p></main>', '//p')['uncertainty'], 'absolute alike');
        $this->assertSame(['backdrop'], $this->resolved('.absolute{position:absolute}', '<div class="relative"><div class="absolute inset-0"><img src="h.jpg" alt=""></div><div class="relative"><p style="color:#fff">Hi</p></div></div>', '//p')['uncertainty'], 'the hero image layer');
        $this->assertSame(['backdrop'], $this->resolved('', '<div style="position:absolute"> <picture><img src="h.jpg" alt=""></picture> <script>var hero = 1;</script></div><p>x</p>', '//p')['uncertainty'], 'whitespace and scripts are no text');
        $this->assertSame(['backdrop'], $this->resolved('', '<img style="position:absolute" src="h.jpg" alt="Hero"><p>x</p>', '//p')['uncertainty'], 'a direct media sibling is unchanged');

        $spans = str_repeat('<span></span>', 1100);
        $this->assertSame(['backdrop'], $this->resolved('', '<div style="position:absolute">'.$spans.'<img src="h.jpg" alt=""></div><p>x</p>', '//p')['uncertainty'], 'no text within the node cap: it may cover');
        $this->assertSame([], $this->resolved('', '<div style="position:absolute"><span>Menu</span>'.$spans.'<img src="h.jpg" alt=""></div><p>x</p>', '//p')['uncertainty'], 'text within the node cap');
    }

    public function test_opacity_over_a_painted_background_is_colour_uncertainty(): void
    {
        $this->assertContains('colour', $this->resolved('body{background:#000} .card{opacity:.5;background:#fff;color:#000}', '<div class="card"><p>x</p></div>', '//p')['uncertainty'], 'a white card at half opacity on a black page');
        $this->assertContains('colour', $this->resolved('.card{opacity:.5;background:#000;color:#fff}', '<div class="card"><p>x</p></div>', '//p')['uncertainty'], 'a black card at half opacity on a white page');
        $this->assertContains('colour', $this->resolved('p{opacity:.5;background:#000;color:#fff}', '<p>x</p>', '//p')['uncertainty'], 'opacity and background on the text element');
        $this->assertContains('colour', $this->resolved('.group{opacity:.5} .card{background:#000;color:#fff}', '<div class="group"><div class="card"><p>x</p></div></div>', '//p')['uncertainty'], 'a background painted inside an ancestor\'s opacity group');

        $plain = $this->resolved('body{background:#000} .card{opacity:.5;color:#fff}', '<div class="card"><p>x</p></div>', '//p');
        $this->assertSame([], $plain['uncertainty'], 'opacity without a painted background stays exact');
        $this->assertSame('#808080', $plain['foreground']->toHex());
        $this->assertSame([], $this->resolved('.card{opacity:.5} .inner{background:#fff}', '<div class="inner"><div class="card"><p>x</p></div></div>', '//p')['uncertainty'], 'a background behind the opacity group');
    }

    public function test_media_siblings_beyond_the_examined_ones_may_cover(): void
    {
        $static = str_repeat('<img src="a.jpg" alt="">', 64);

        $this->assertSame([], $this->resolved('', "<div>$static<p>x</p></div>", '//p')['uncertainty'], 'every examined image is in flow');
        $this->assertSame(['backdrop'], $this->resolved('', "<div>$static<img src=\"b.jpg\" alt=\"\"><p>x</p></div>", '//p')['uncertainty'], 'an unexamined image may cover: never silent');
        $this->assertSame([], $this->resolved('', "<div><p>x</p>$static<img src=\"b.jpg\" alt=\"\"></div>", '//p')['uncertainty'], 'it is not a previous sibling');
    }

    public function test_parent_keys_are_the_parents_node_paths(): void
    {
        $fixtures = glob(__DIR__.'/../../Fixtures/*.html') ?: [];
        $this->assertNotSame([], $fixtures);
        $checked = 0;

        foreach ([...$fixtures, null] as $fixture) {
            $html = $fixture === null
                ? '<!doctype html><html><body><svg:rect></svg:rect><div><p>a</p><p>b<span>c</span></p><x-card><img></x-card></div><table><tr><td>t</td></tr></table></body></html>'
                : (string) file_get_contents($fixture);
            $document = HtmlDocument::fromHtml($html);
            $parser = (new CssParser)->parse($document);

            foreach ($document->query('//*[parent::*]') as $element) {
                $key = (fn () => $this->nodeKey($element))->call($parser);
                $this->assertSame($element->parentNode->getNodePath(), (fn () => $this->parentKey($key, $element->parentNode))->call($parser), $key);
                $checked++;
            }

            foreach ($document->query('//*[*]') as $parent) {
                $children = (fn () => iterator_to_array($this->elementChildren($parent, $parent->getNodePath())))->call($parser);

                foreach ($children as [$child, $key]) {
                    $this->assertSame($child->getNodePath(), $key, 'derived child key');
                    $checked++;
                }
            }
        }

        $this->assertGreaterThan(100, $checked);
    }

    public function test_foreground_uncertainty_is_only_inherited(): void
    {
        $this->assertSame([], $this->resolved('div{color:var(--nope)} p{color:#111}', '<div><p>x</p></div>', '//p')['uncertainty'], 'an own colour does not depend on the parent\'s');
        $this->assertSame(['colour'], $this->resolved('div{color:var(--nope)}', '<div><p>x</p></div>', '//p')['uncertainty'], 'an inherited one does');
    }

    /**
     * 3000 nested elements (12 chains of 250, below the flattening depth), each with a 1000-layer background list whose
     * image is the last layer and which never paints opaquely (the walk goes up to the root), after 2000 covering images
     * at one level.
     */
    #[Group('performance')]
    public function test_hostile_backdrops_stay_linear_and_bounded(): void
    {
        $layers = str_repeat('none, ', 999);
        $css = '.abs{position:absolute} .l{background-image:'.$layers.'url(a.png)} .s{background:'.$layers.'linear-gradient(transparent, #000) rgba(0,0,0,0)}';
        $chain = fn (string $class): string => str_repeat("<div class=\"$class\">t", 250).str_repeat('</div>', 250);
        $body = '<section>'.str_repeat('<img class="abs" src="a.png" alt="">', 2000).str_repeat($chain('l').$chain('s'), 6).'</section>';
        $document = HtmlDocument::fromHtml('<html><head><style>'.$css.'</style></head><body>'.$body.'</body></html>');
        $this->assertLessThan(2 * 1048576, strlen($css.$body));
        $this->assertCount(3000, $document->query('//div'), 'no element was flattened away');

        memory_reset_peak_usage();
        $before = memory_get_usage(true);
        $start = microtime(true);
        $parser = (new CssParser)->parse($document);
        $results = [];

        foreach ($document->query('//div') as $element) {
            $colors = $parser->resolveColors($element);
            $results[$colors['background']->toHex().' '.implode(',', $colors['uncertainty'])] = true;
        }

        $elapsed = microtime(true) - $start;

        $this->assertSame(['#ffffff backdrop' => true], $results);
        $this->assertLessThan(PerformanceBudget::seconds(1.0), $elapsed, sprintf('%.3f s', $elapsed));
        $this->assertLessThan(32 * 1048576, memory_get_peak_usage(true) - $before, sprintf('peak grew by %.1f MB', (memory_get_peak_usage(true) - $before) / 1048576));
        unset($document, $parser);

        // Media siblings at every level of a 250-deep chain: 900 fillers, 32 out-of-flow siblings without media and 32
        // in-flow images per level (64 examined, none covering), so every level is looked up in full. The siblings are
        // positioned by their style attribute: an indexed rule matching thousands of deep elements costs a node path each
        // in the index build, whatever it declares.
        $level = str_repeat('<i></i>', 900).str_repeat('<i style="position:absolute"><b></b></i>', 32).str_repeat('<img>', 32);
        $body = str_repeat($level.'<div>', 250).'<p>x</p>'.str_repeat('</div>', 250);
        $this->assertLessThan(2 * 1048576, strlen($body));
        $document = HtmlDocument::fromHtml('<html><head><style>.abs{position:absolute}</style></head><body>'.$body.'</body></html>');
        $this->assertCount(250, $document->query('//div'));

        memory_reset_peak_usage();
        $before = memory_get_usage(true);
        $start = microtime(true);
        $parser = (new CssParser)->parse($document);
        $results = [];

        foreach ([...$document->query('//div'), ...$document->query('//p')] as $element) {
            $results[implode(',', $parser->resolveColors($element)['uncertainty'])] = true;
        }

        $elapsed = microtime(true) - $start;

        $this->assertSame(['' => true], $results);
        $this->assertLessThan(PerformanceBudget::seconds(1.0), $elapsed, sprintf('media at every level: %.3f s', $elapsed));
        $this->assertLessThan(32 * 1048576, memory_get_peak_usage(true) - $before, sprintf('media at every level: peak grew by %.1f MB', (memory_get_peak_usage(true) - $before) / 1048576));
    }

    public function test_custom_properties_resolve_from_the_root_with_fallbacks(): void
    {
        $root = ':root { --fg: #222; --muted: var(--gray-500); --gray-500: oklch(55% 0 0); --Brand: #0000ff } html { --bg: #fafafa }';

        $this->assertSame(['#222222', '#ffffff', false], $this->colors($root.' p { color: var(--fg) }', '<p id="t">x</p>'));
        $this->assertSame(['#717171', '#ffffff', false], $this->colors($root.' p { color: var(--muted) }', '<p id="t">x</p>'), 'nested references');
        $this->assertSame(['#0000ff', '#fafafa', false], $this->colors($root.' p { color: var(--Brand); background: var(--bg) }', '<p id="t">x</p>'), 'names are case-sensitive and kept');
        $this->assertSame(['#333333', '#ffffff', false], $this->colors($root.' p { color: var(--missing, #333) }', '<p id="t">x</p>'), 'fallback for an undefined name');
        $this->assertSame(['#444444', '#ffffff', false], $this->colors($root.' p { color: var(--missing, var(--also-missing, #444)) }', '<p id="t">x</p>'));
        $this->assertSame(['#000000', '#ffffff', true], $this->colors($root.' p { color: var(--brand) }', '<p id="t">x</p>'), 'undefined without fallback stays approximate');
        $this->assertSame(['#ffffff', '#ffffff', false], $this->colors('.dark { --fg: #fff } p { color: var(--fg) }', '<div class="dark"><p id="t">x</p></div>'), 'element-scoped properties inherit');
    }

    public function test_custom_properties_follow_the_cascade_and_the_html_style_attribute(): void
    {
        $document = HtmlDocument::fromHtml('<html style="--c: #111"><head><style>:root { --a: #aaa !important; --b: #bbb } :root { --a: #ccc; --b: #ddd }</style></head><body></body></html>');
        $parser = (new CssParser)->parse($document);

        $this->assertSame(['--a' => '#aaa', '--b' => '#ddd', '--c' => '#111'], $parser->customProperties());
        $this->assertSame('1px solid #ddd', $parser->resolveVariables('1px solid var(--b)'));
        $this->assertNull($parser->resolveVariables('var(--nope)'));
        $this->assertNull($parser->resolveVariables('var(--b'));
    }

    public function test_nested_custom_properties_are_capped_instead_of_expanding_exponentially(): void
    {
        $css = ':root { --v0: #111; ';

        for ($level = 1; $level <= 8; $level++) {
            $css .= "--v$level: ".implode(' ', array_fill(0, 8, 'var(--v'.($level - 1).')')).'; ';
        }

        [$parser] = $this->parsed($css.'}', '<p id="t">x</p>');

        $this->assertNull($parser->resolveVariables('var(--v8)'));
        $this->assertSame(str_repeat('#111 ', 7).'#111', $parser->resolveVariables('var(--v1)'), 'short values still resolve');
    }

    #[Group('performance')]
    public function test_nested_custom_properties_resolve_within_the_time_budget(): void
    {
        $css = ':root { --v0: #111; ';

        for ($level = 1; $level <= 8; $level++) {
            $css .= "--v$level: ".implode(' ', array_fill(0, 8, 'var(--v'.($level - 1).')')).'; ';
        }

        [$parser] = $this->parsed($css.'}', '<p id="t">x</p>');

        $start = microtime(true);
        $parser->resolveVariables('var(--v8)');
        $this->assertLessThan(PerformanceBudget::seconds(0.1), microtime(true) - $start);
    }

    public function test_custom_properties_declared_outside_the_root_resolve_per_element(): void
    {
        $this->assertSame(['#eeeeee', '#ffffff', false], $this->colors(':root { --fg: #111 } .dark { --fg: #eee } p { color: var(--fg) }', '<div class="dark"><p id="t">x</p></div>'), 'the closest declaration wins');
        $this->assertSame(['#111111', '#ffffff', false], $this->colors(':root { --fg: #111 } html.dark { --fg: #eee } p { color: var(--fg) }', '<p id="t">x</p>'), 'a rule that matches nothing changes nothing');
        $this->assertSame(['#111111', '#ffffff', false], $this->colors(':root { --fg: #111 } @media (prefers-color-scheme: dark) { :root { --fg: #eee } } p { color: var(--fg) }', '<p id="t">x</p>'), 'preference media is not part of the base cascade, as for color');
        $this->assertSame(['#111111', '#fafafa', false], $this->colors(':root { --fg: #111; --bg: #fafafa } .x { --fg: #222 } p { color: var(--fg); background: var(--bg) }', '<p id="t">x</p>'));
        $this->assertSame(['#111111', '#fafafa', false], $this->colors('@layer theme { :root { --fg: #111 } } @media screen { :root { --bg: #fafafa } } p { color: var(--fg); background: var(--bg) }', '<p id="t">x</p>'), '@layer and plain screen media are unconditional');
    }

    public function test_guaranteed_invalid_initial_uses_the_fallback(): void
    {
        [$parser, $document] = $this->parsed('*{--tw-text:initial} p{color:var(--tw-text, #777)}', '<p id="t">x</p>');
        $colors = $parser->resolveColors($this->target($document));

        $this->assertSame('#777777', $colors['foreground']->toHex());
        $this->assertFalse($colors['approximate']);

        $this->assertSame(['#777777', '#ffffff', false], $this->colors(':root{--tw-text:#111} *{--tw-text:initial} p{color:var(--tw-text, #777)}', '<p id="t">x</p>'), 'a reset on the element itself wins over the inherited value');
        $this->assertSame(['#000000', '#ffffff', true], $this->colors('*{--tw-text:INITIAL} p{color:var(--tw-text)}', '<p id="t">x</p>'), 'initial without a fallback is unresolvable');
    }

    public function test_cyclic_custom_properties_are_approximate(): void
    {
        [$parser, $document] = $this->parsed('body{color:#333} p{--a:var(--b);--b:var(--a);color:var(--a)}', '<p id="t">x</p>');
        $colors = $parser->resolveColors($this->target($document));

        $this->assertTrue($colors['approximate']);
        $this->assertSame('#333333', $colors['foreground']->toHex(), 'an unresolvable colour walks up');
        $this->assertSame([null, true], $parser->substituteFor($this->target($document), 'var(--a)'));
        $this->assertNull($parser->customProperty($this->target($document), '--b'));

        $this->assertSame(['#123456', '#ffffff', false], $this->colors('p{--a:var(--b);--b:#123456;color:var(--a)}', '<p id="t">x</p>'), 'a chain without a cycle resolves');
    }

    public function test_custom_property_rules_do_not_evict_colour_rules(): void
    {
        $css = '';

        for ($i = 0; $i < 2500; $i++) {
            $css .= ".v{$i}{--x{$i}:1}";
        }

        [$parser, $document] = $this->parsed($css.'*{--tw-a:initial} .low{color:#ccc}', '<p id="t" class="low v2499">x</p>');
        $paragraph = $this->target($document);

        $this->assertFalse($parser->isTruncated());
        $this->assertSame('#cccccc', $parser->resolveColors($paragraph)['foreground']->toHex());
        $this->assertSame('1', $parser->customProperty($paragraph, '--x2499'), 'custom-property-only rules are indexed');
        $this->assertNull($parser->customProperty($paragraph, '--x1'));
        $this->assertNull($parser->customProperty($paragraph, '--tw-a'));
    }

    public function test_overflowing_the_custom_property_budget_marks_results_approximate(): void
    {
        $css = '';

        for ($i = 0; $i <= CssParser::MAX_CUSTOM_PROPERTY_RULES; $i++) {
            $css .= ".v{$i}{--x:#{$i}}";
        }

        [$parser, $document] = $this->parsed($css.'.low{color:#ccc} .late{--late:#123456}', '<p id="t" class="low late">x</p>');

        $this->assertTrue($parser->isTruncated());
        $colors = $parser->resolveColors($this->target($document));
        $this->assertSame('#cccccc', $colors['foreground']->toHex(), 'colour rules after the overflow still apply');
        $this->assertTrue($colors['approximate']);
        $this->assertNull($parser->customProperty($this->target($document), '--late'), 'custom-property rules beyond the cap are not applied');
    }

    public function test_custom_properties_resolve_per_element(): void
    {
        [$parser, $document] = $this->parsed(
            ':root{--fg:#111;--ref:var(--fg)} .a{--fg:#222} .b{--fg:#333 !important} .c{--fg:inherit} .d{--fg:unset} .e{--fg:initial}',
            '<div class="a" id="a"><p id="inherits">x</p><p id="inline" style="--fg: #444">x</p><p id="important" class="b" style="--fg: #444">x</p>'
                .'<p id="ref">x</p><div class="e" id="e"><p class="c" id="c">x</p><p class="d" id="d">x</p></div></div><p id="root">x</p>',
        );
        $byId = $document->elementsById();

        $this->assertSame('#222', $parser->customProperty($byId['a'], '--fg'));
        $this->assertSame('#222', $parser->customProperty($byId['inherits'], '--fg'), 'the parent value inherits');
        $this->assertSame('#444', $parser->customProperty($byId['inline'], '--fg'), 'the inline style wins over rules');
        $this->assertSame('#333', $parser->customProperty($byId['important'], '--fg'), 'an important rule wins over the inline style');
        $this->assertSame('#111', $parser->customProperty($byId['root'], '--fg'));
        $this->assertSame('#111', $parser->customProperty($byId['ref'], '--ref'), 'var() inside a custom property resolves where it is declared');
        $this->assertNull($parser->customProperty($byId['e'], '--fg'), 'initial is the guaranteed-invalid value');
        $this->assertNull($parser->customProperty($byId['c'], '--fg'), 'inherit takes the parent value');
        $this->assertNull($parser->customProperty($byId['d'], '--fg'), 'unset inherits');
        $this->assertNull($parser->customProperty($byId['root'], '--missing'));
        $this->assertNull($parser->customProperty($byId['root'], '--FG'), 'names are case-sensitive');

        $this->assertSame(['1px solid #222', false], $parser->substituteFor($byId['inherits'], '1px solid var(--fg)'));
        $this->assertSame(['#abc', false], $parser->substituteFor($byId['e'], 'var(--fg, #abc)'), 'the fallback applies to initial');
        $this->assertSame(['#abc', false], $parser->substituteFor($byId['e'], 'var(--missing, var(--also-missing, #abc))'));
        $this->assertSame([null, true], $parser->substituteFor($byId['e'], 'var(--missing)'));
        $this->assertSame([null, true], $parser->substituteFor($byId['e'], 'var(--fg'), 'unclosed var()');
        $this->assertSame(['red', false], $parser->substituteFor($byId['e'], 'red'));
        $this->assertSame('#111', $parser->resolveVariables('var(--fg)'), 'resolveVariables() stays root-only');
    }

    public function test_host_custom_properties_still_resolve_from_the_root(): void
    {
        $this->assertSame(['#0000ff', '#ffffff', false], $this->colors(':host{--brand:#00f} p{color:var(--brand)}', '<p id="t">x</p>'));
    }

    public function test_conditional_custom_properties_apply_like_other_declarations(): void
    {
        $this->assertSame(['#eeeeee', '#ffffff', false], $this->colors('.x{--fg:#111} @media (min-width: 768px) { .x{--fg:#eee} } p{color:var(--fg)}', '<div class="x"><p id="t">x</p></div>'), 'as declarationsFor() applies a colour from that rule');
        $this->assertSame(['#111111', '#ffffff', false], $this->colors('@supports (color: red) { .x{--fg:#eee} } .x{--fg:#111} p{color:var(--fg)}', '<div class="x"><p id="t">x</p></div>'), 'a lighter conditional declaration loses');
        $this->assertSame(['#eeeeee', '#ffffff', false], $this->colors(':root{--fg:#111} @container (min-width: 1px) { .x{--fg:#eee} } p{color:var(--fg)}', '<div class="x"><p id="t">x</p></div>'));

        [$parser, $document] = $this->parsed('@media (min-width: 768px) { .x{--fg:#eee;color:var(--fg)} }', '<p id="t" class="x">x</p>');
        $this->assertSame('#eee', $parser->declarationsFor($this->target($document))['--fg']['value'], 'both read the same cascade');
        $this->assertSame('#eee', $parser->customProperty($this->target($document), '--fg'));
    }

    /** @return list<string> resolveColors()['uncertainty'] of #t */
    private function uncertaintyOf(string $css, string $body): array
    {
        [$parser, $document] = $this->parsed($css, $body);

        return $parser->resolveColors($this->target($document))['uncertainty'];
    }

    // C1: a rule whose selector cannot be evaluated is a maybe rule for the properties that decide contrast.
    public function test_colour_rules_behind_unsupported_selectors_make_the_colours_uncertain(): void
    {
        $li = '<ul><li id="t">x</li></ul>';
        $this->assertSame(['colour'], $this->uncertaintyOf('li:nth-child(odd){color:#111}', $li), 'odd rows may render another colour');
        $this->assertSame([], $this->uncertaintyOf('li:nth-child(odd){color:#111}', '<p id="t">x</p>'), 'the maybe rule covers li elements only');
        $this->assertSame(['colour'], $this->uncertaintyOf('div:nth-child(1){color:#111}', '<div><p id="t">x</p></div>'), 'an inherited colour');
        $this->assertSame([], $this->uncertaintyOf('div:nth-child(1){color:#111} p{color:#999}', '<div><p id="t">x</p></div>'), 'an own colour does not inherit');
        $this->assertSame([], $this->uncertaintyOf('#t{color:#999} li:nth-child(odd){color:#111}', $li), 'a heavier definite declaration wins');
        $this->assertSame(['colour'], $this->uncertaintyOf('#t{color:#999} li:nth-child(odd){color:#111 !important}', $li), 'an important maybe declaration may win');
        $this->assertSame([], $this->uncertaintyOf('@layer a{li:nth-child(odd){color:#111}} li{color:#999}', $li), 'a layered maybe rule loses to an unlayered one');
        $this->assertSame(['colour'], $this->uncertaintyOf('@layer a{li{color:#999}} @layer b{li:nth-child(odd){color:#111}}', $li), 'a later layer wins');
        $this->assertSame([], $this->uncertaintyOf('li{color:#999} li:nth-child(odd){color:#999}', $li), 'the same value cannot change the colour');
        $this->assertSame([], $this->uncertaintyOf('li:hover{color:#111} li:focus-within{background:#111} li::before{color:#111}', $li), 'states and pseudo-elements never style the element at rest');
        $this->assertSame([], $this->uncertaintyOf('.a ~ p{margin:0;line-height:2} li:nth-child(odd){display:block}', $li), 'no deciding property');
    }

    // C1: the backdrop range and the opacity chain take maybe rules into account like the colour.
    public function test_background_and_opacity_rules_behind_unsupported_selectors_make_the_backdrop_uncertain(): void
    {
        $nested = '<div class="a"><p id="t">x</p></div>';
        $this->assertSame(['colour'], $this->uncertaintyOf('.a:has(p){background:#111}', $nested), 'the parent supplies the backdrop');
        $this->assertSame(['colour'], $this->uncertaintyOf('.a:has(p){background-image:linear-gradient(#000,#000)}', $nested));
        $this->assertSame(['colour'], $this->uncertaintyOf('.a{background:#fff} .a:has(p){background-color:#111}', $nested), 'the element that paints the opaque backdrop');
        $this->assertSame([], $this->uncertaintyOf('.a:has(p){background:#111} p{background:#fff}', $nested), 'above an opaque backdrop it is hidden');
        $this->assertSame(['colour'], $this->uncertaintyOf('h2 + p{background:#111}', '<h2>t</h2><p id="t">x</p>'), 'on the element itself');
        $this->assertSame(['colour'], $this->uncertaintyOf('.a:has(p){opacity:.5}', $nested), 'an opacity anywhere above');
        $this->assertSame(['colour'], $this->uncertaintyOf('body:has(.a){opacity:.5} p{background:#fff}', $nested), 'the text alpha is above an opaque backdrop too');
    }

    // C1: universal maybe rules (an empty reduction) are folded once; their heaviest declaration per property counts.
    public function test_universal_maybe_rules_make_every_element_uncertain_unless_outweighed(): void
    {
        $body = '<div class="x"><p id="t">x</p><i class="q r"></i></div>';
        $this->assertSame(['colour'], $this->uncertaintyOf(':has(.q){color:#111}', $body));
        $this->assertSame(['colour'], $this->uncertaintyOf(':is(.x > :nth-child(1)){color:#111}', $body), 'an argument that reduces to nothing');
        $this->assertSame(['#111111', '#ffffff', false], $this->colors(':is(.x > *){color:#111}', $body), 'Tailwind v4 *: variants are evaluated');
        $this->assertSame([], $this->uncertaintyOf('#t{color:#999} :has(.q){color:#111} :has(.r){color:#222}', $body));
        $this->assertSame(['colour'], $this->uncertaintyOf('#t{color:#999} :has(.q){color:#111} :has(.r){color:#222 !important}', $body));
        $this->assertSame(['colour'], $this->uncertaintyOf(':has(.q){background:#111}', $body));
    }

    // C1, the interface for undecidable rules: whether a maybe rule could win the property on the element.
    public function test_maybe_declares(): void
    {
        [$parser, $document] = $this->parsed('.a:has(b) p{color:#111} p.x{color:#999 !important} li:nth-child(2){font-size:30px}', '<div class="a"><p id="t">x</p><p class="x">y</p></div>');
        $paragraphs = $document->query('//p');

        $this->assertTrue($parser->maybeDeclares($paragraphs[0], 'color'));
        $this->assertFalse($parser->maybeDeclares($paragraphs[1], 'color'), 'outweighed');
        $this->assertFalse($parser->maybeDeclares($paragraphs[0], 'font-size'), 'not declared for p');
        $this->assertFalse($parser->maybeDeclares($paragraphs[0], 'margin'));
    }

    // C1: a maybe rule that could win the size or the weight leaves it unknown (an unknown size is held to the normal threshold).
    public function test_font_rules_behind_unsupported_selectors_make_size_and_weight_unknown(): void
    {
        $bound = function (string $css, string $body = '<div class="a"><p id="t">x</p></div>'): ?float {
            [$parser, $document] = $this->parsed($css, $body);

            return $parser->fontSizeLowerBoundPx($this->target($document));
        };
        $bold = function (string $css): ?bool {
            [$parser, $document] = $this->parsed($css, '<div class="a"><p id="t">x</p></div>');

            return $parser->boldness($this->target($document));
        };

        $this->assertSame(24.0, $bound('p{font-size:24px}'));
        $this->assertNull($bound('p{font-size:24px} .a:has(b) p{font-size:12px}'));
        $this->assertNull($bound('p{font-size:24px} .a:has(b) p{font:12px serif}'), 'the shorthand');
        $this->assertNull($bound('.a:has(b){font-size:12px} p{font-size:1.5em}'), 'relative to an unknown parent size');
        $this->assertSame(24.0, $bound('.a:has(b){font-size:12px} p{font-size:24px}'), 'an absolute size does not inherit');
        $this->assertSame(24.0, $bound('#t{font-size:24px} .a:has(b) p{font-size:12px}'), 'outweighed');
        $this->assertTrue($bold('p{font-weight:700}'));
        $this->assertNull($bold('p{font-weight:700} .a:has(b) p{font-weight:400}'));
        $this->assertNull($bold('.a:has(b){font-weight:400} p{font-weight:bolder}'), 'relative to an unknown parent weight');
    }

    // C1, C2 review: a revealing rule behind an unsupported selector blocks the exemption without custom properties too.
    public function test_revealing_maybe_rule_without_custom_properties_blocks_the_visually_hidden_exemption(): void
    {
        $sr = 'position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0)';
        $hidden = function (string $css): bool {
            [$parser, $document] = $this->parsed($css, '<div class="wrap"><b>b</b><span id="t" class="x">x</span></div>');

            return $parser->isVisuallyHidden($this->target($document));
        };

        $this->assertTrue($hidden('.x{'.$sr.'}'));
        $this->assertFalse($hidden('.x{'.$sr.'} .wrap:has(b) .x{position:static}'), 'a maybe rule may reveal');
        $this->assertFalse($hidden('.x{'.$sr.'} .wrap:has(b) .x{clip:auto}'), 'a clipping-only maybe rule');
        $this->assertFalse($hidden('.x{'.$sr.'} :has(b){overflow:visible;clip:auto}'), 'a universal one reveals anything');
        $this->assertTrue($hidden('.x{'.$sr.'} .wrap:has(b) .x{color:#111}'), 'no clipping property');
    }

    /** @return array<string, array{0: string, 1: bool}> R10: an unsupported selector setting color on #t, and whether it may match the document */
    public static function existenceSelectors(): array
    {
        return [
            'present class' => ['.on:has(b) p', true],
            'absent class' => ['.off:has(b) p', false],
            'absent id' => ['#nope:nth-child(1) p', false],
            'absent class anywhere in the chain' => ['.off > .on ~ p', false],
            ':is() with one possible argument' => [':is(.off, .on) p:nth-child(2)', true],
            ':is() with no possible argument' => [':is(.off, .gone .on) p:nth-child(2)', false],
            ':where() nested' => [':where(:is(.off), .gone) p:nth-child(2)', false],
            'an unsupported argument' => [':is(.on:has(b)) p', true],
            'an evaluated list' => [':is(.off, .on) p', false],
            ':has() needs its argument' => ['.on:has(.off) p', false],
            ':not() never counts' => [':not(.off) p:nth-child(1)', true],
            ':has(:not()) never counts' => ['.on:has(:not(.off)) p', true],
            'other functions never count' => ['p:nth-child(1 of .off)', true],
            'ASCII case-insensitive (quirks mode)' => ['.ON:has(b) p', true],
            'escapes' => ['.\\32 xl\\:text-lg:has(b) p, .x\\:y:has(b) p', true],
            'hex escape of the wrong class' => ['.\\32 xl\\:text-sm:has(b) p', false],
            ':checked without a checked element' => ['.on:checked + p', false],
            ':checked inside :not()' => ['.on:not(:checked) + p', true],
            'a pseudo-element name is not a class' => ['.on:has(b) p:nth-last-child(1)', true],
            ':disabled without a disabled element' => ['.on:has(:disabled) p', false],
            ':placeholder-shown without a placeholder' => ['.on:placeholder-shown ~ p, p:placeholder-shown', false],
            ':required without a required element' => ['.on:has(:required) p', false],
            ':not(:disabled) never counts' => ['.on:not(:disabled) p:nth-child(1)', true],
            // I2: the attribute must be in the document (class is); the escaped bracket still does not end it.
            'an escaped bracket inside an attribute selector' => ['[class=a\\].absent]:has(b) p', true],
            'an attribute no element carries (I2)' => ['[data-x=a\\].absent]:has(b) p', false],
            'an attribute in :not() never counts (I2)' => [':not([data-x]) p:nth-child(1)', true],
        ];
    }

    // R10: an unsupported rule whose required compounds name a class or id the document lacks cannot match and is dropped.
    #[DataProvider('existenceSelectors')]
    public function test_unsupported_rules_that_cannot_match_are_dropped(string $selector, bool $possible): void
    {
        [$parser, $document] = $this->parsed($selector.'{color:#111}', '<div class="on 2xl:text-lg x:y"><b>b</b><p id="t">x</p></div>');

        $this->assertSame($possible, $parser->maybeDeclares($this->target($document), 'color'));
    }

    // R10: :checked can match a checked or selected element, and an option (a select selects its first by default).
    public function test_checked_needs_a_checkable_element(): void
    {
        foreach (['<input type="checkbox" checked>' => true, '<select><option>a</option></select>' => true, '<input type="checkbox">' => false] as $control => $possible) {
            [$parser, $document] = $this->parsed(':checked ~ p{color:#111}', $control.'<p id="t">x</p>');
            $this->assertSame($possible, $parser->maybeDeclares($this->target($document), 'color'), $control);
        }
    }

    // R12: :disabled, :placeholder-shown and :required need their attribute on some element.
    public function test_state_pseudo_classes_need_their_attribute(): void
    {
        foreach ([':disabled' => '<fieldset disabled></fieldset>', ':placeholder-shown' => '<input placeholder="Name">', ':required' => '<input required>'] as $state => $control) {
            [$parser, $document] = $this->parsed("$state ~ p{color:#111}", $control.'<p id="t">x</p>');
            $this->assertTrue($parser->maybeDeclares($this->target($document), 'color'), $state);
        }
    }

    // R12 re-review: only content-visibility:hidden behind an unsupported selector becomes a maybe rule (the value read).
    public function test_only_hidden_content_visibility_becomes_a_maybe_rule(): void
    {
        $limit = function (string $value): array {
            [$parser, $document] = $this->parsed(".x:has(b) p{content-visibility:$value} p{color:#aaa}", '<div class="x"><b>b</b><p id="t">x</p></div>');

            return $parser->resolveColors($this->target($document))['uncertainty'];
        };

        $this->assertSame(['limit'], $limit('hidden'));
        $this->assertSame([], $limit('auto'));
        $this->assertSame([], $limit('visible'));
    }

    // R12: beyond MAX_DOCUMENT_TOKENS class names the prefilter keeps nothing, and every rule may match.
    public function test_too_many_document_tokens_disable_the_prefilter(): void
    {
        $classes = implode(' ', array_map(fn (int $i): string => "k$i", range(1, 100001)));
        [$parser, $document] = $this->parsed('.absent:has(b) p{color:#111}', '<i class="'.$classes.'"></i><p id="t">x</p>');

        $this->assertTrue($parser->maybeDeclares($this->target($document), 'color'));
    }

    public function test_custom_properties_from_unsupported_selectors_are_approximate(): void
    {
        $this->assertSame(['#999999', '#ffffff', true], $this->colors(':root{--fg:#999} li:nth-child(odd){--fg:#111} li{color:var(--fg)}', '<ul><li id="t">x</li></ul>'), 'odd rows may render another value');
        $this->assertSame(['#999999', '#ffffff', false], $this->colors(':root{--fg:#999} li:nth-child(odd){--fg:#111} p{color:var(--fg)}', '<div><p id="t">x</p></div>'), 'the maybe rule covers li elements only');
        $this->assertSame(['#999999', '#ffffff', true], $this->colors(':root{--fg:#999} :root:has(.on){--fg:#111} p{color:var(--fg)}', '<p id="t" class="on">x</p>'), ':root:has() reduces to :root, whose value every element inherits');
        $this->assertSame(['#999999', '#ffffff', true], $this->colors(':root{--fg:#999} .a ~ p{--fg:#111} p{color:var(--fg, #000)}', '<i class="a"></i><p id="t">x</p>'), 'the rightmost compound decides');
        $this->assertSame(['#999999', '#ffffff', true], $this->colors(':root{--fg:#999} div:nth-child(1){--fg:#111}', '<div><p id="t" style="color:var(--fg)">x</p></div>'), 'inherited from an element a maybe rule covers');
        $this->assertSame(['#999999', '#ffffff', false], $this->colors(':root{--fg:#111} li:nth-child(odd){--fg:#111} #t{--fg:#999} li{color:var(--fg)}', '<ul><li id="t">x</li></ul>'), 'a heavier definite declaration wins over the maybe rule');
        $this->assertSame(['#999999', '#ffffff', true], $this->colors(':root{--fg:#999} .x:not(:hover){--fg:#111} p{color:var(--fg)}', '<p id="t" class="x">x</p>'), ':not(:hover) matches at rest');
        $this->assertSame(['#999999', '#ffffff', true], $this->colors(':root{--fg:#999} :not(:focus-visible){--fg:#111} p{color:var(--fg)}', '<p id="t">x</p>'), 'an empty reduction covers every element');
        $this->assertSame(['#999999', '#ffffff', false], $this->colors(':root{--fg:#999} .x:hover{--fg:#111} a:focus-visible{--fg:#222} :active{--fg:#333} .y:hover .z{--fg:#444} p{color:var(--fg)}', '<p id="t" class="x z">x</p>'), 'user-action states are not the base state');
        $this->assertSame(['#999999', '#ffffff', false], $this->colors(':root{--fg:#999} *, ::before, ::after{--other:1} p::first-line{--fg:#111} p:after{--fg:#111} p{color:var(--fg)}', '<p id="t">x</p>'), 'pseudo-element rules never style the element itself');
        $this->assertSame(['#999999', '#ffffff', false], $this->colors(':root{--fg:#999} .x:hover:nth-child(2){--fg:#111} .peer:hover ~ .peer-hover\\:x{--fg:#111} p{color:var(--fg)}', '<p id="t" class="x peer-hover:x">x</p>'), 'a state outside parentheses never matches at rest, whatever else is unsupported');
        $this->assertSame(['#999999', '#ffffff', true], $this->colors(':root{--fg:#999} :is(.dark .dark\\:x):nth-child(1){--fg:#111} p{color:var(--fg)}', '<div class="dark"><p id="t" class="dark:x">x</p></div>'), ':is() arguments reduce to their rightmost compound');
        $this->assertSame(['#111111', '#ffffff', false], $this->colors(':root{--fg:#999} :is(.dark .dark\\:x){--fg:#111} p{color:var(--fg)}', '<div class="dark"><p id="t" class="dark:x">x</p></div>'), 'Tailwind v3 dark: variants are evaluated');
        $this->assertSame(['#999999', '#ffffff', false], $this->colors(':root{--fg:#999} :is(.dark .dark\\:x):nth-child(1){--fg:#111} :is(:where(.dark) .dark\\:y, .z):nth-child(1){--fg:#111} p{color:var(--fg)}', '<p id="t" class="dark">x</p>'), 'elements without the argument classes stay exact');
        $this->assertSame(['#999999', '#ffffff', true], $this->colors(':root{--fg:#999} :is(:where(.dark) .dark\\:y, .z):nth-child(1){--fg:#111} p{color:var(--fg)}', '<p id="t" class="z">x</p>'), 'the union of the arguments');
        $this->assertSame(['#111111', '#ffffff', false], $this->colors(':root{--fg:#999} :is(:where(.dark) .dark\\:y, .z){--fg:#111} p{color:var(--fg)}', '<p id="t" class="z">x</p>'), 'one argument of an evaluated list matches');
        $this->assertSame(['#999999', '#ffffff', true], $this->colors(':root{--fg:#999} p:is(.a, :nth-child(2)){--fg:#111} p{color:var(--fg)}', '<p id="t">x</p>'), 'an argument that reduces to nothing leaves the rest of the compound');
        $this->assertSame(['#999999', '#ffffff', false], $this->colors(':root{--fg:#999} p:is(.a, :nth-child(2)){--fg:#111} div{color:var(--fg)}', '<div id="t">x</div>'), 'whose type still applies');
        $this->assertSame(['#999999', '#ffffff', false], $this->colors(':root{--fg:#999} :is(.x:hover){--fg:#111} p{color:var(--fg)}', '<p id="t" class="x">x</p>'), 'an argument that needs a state never matches at rest');
        $this->assertSame(['#999999', '#ffffff', false], $this->colors(':root{--fg:#999} .disabled\\:x:disabled{--fg:#111} .peer:checked ~ .peer-checked\\:x{--fg:#111} p{color:var(--fg)}', '<p id="t" class="x">x</p>'), 'variant classes the element does not carry');
    }

    /**
     * Rules whose rightmost compound nests :is() 8 levels deep with 40 arguments each (followed by 8 :is() of 16 arguments),
     * and a cartesian product: 16 alternatives times an :is() with 20,000 arguments.
     */
    private static function hostileSelectorRule(): string
    {
        $selector = '.x';

        for ($level = 0; $level < 8; $level++) {
            $selector = ':is('.implode(',', array_map(fn (int $i) => ".a{$level}_$i", range(0, 38))).','.$selector.')';
        }

        for ($level = 0; $level < 8; $level++) {
            $selector .= ':is('.implode(',', array_map(fn (int $i) => "li.b{$level}_$i", range(0, 15))).')';
        }

        $product = 'li:is('.implode(',', array_map(fn (int $i) => ".c$i", range(0, 15))).'):is('.implode(',', array_map(fn (int $i) => ".d$i", range(0, 19999))).')';

        return $selector.'{--fg:#111} '.$product.'{--fg:#111} :root{--fg:#999}';
    }

    /** A rule whose rightmost compound is 63 KB: li:is() of 16 arguments, 2000 classes and 1030 :is() of 16 equal arguments. */
    private static function longCompoundRule(): string
    {
        $selector = 'li:is('.implode(',', array_map(fn (int $i) => ".a$i", range(0, 15))).')';

        for ($i = 0; $i < 2000; $i++) {
            $selector .= ".q$i";
        }

        return $selector.str_repeat(':is('.implode(',', array_fill(0, 16, '.r')).')', 1030).'{--fg:#111} :root{--fg:#999}';
    }

    /** An element carrying every class the rules name, so that none of them is dropped as unable to match (R10). */
    private static function carrying(string $rules): string
    {
        preg_match_all('/\.([\w-]+)/', $rules, $m);

        return '<i class="'.implode(' ', array_unique($m[1])).'"></i>';
    }

    /** @return array<string, array{0: string}> */
    public static function hostileSelectorRules(): array
    {
        $lists = 'li';

        for ($list = 0; $list < 5; $list++) {
            $lists .= ':is('.implode(',', array_map(fn (int $i) => ".e{$list}_$i", range(0, 15))).')';
        }

        return [
            'nested lists and a 16 × 20,000 product' => [self::hostileSelectorRule()],
            // 16^5 alternatives unless the cap applies while they are built: each list stays within the argument cap
            'five lists of 16 arguments' => [$lists.'{--fg:#111} :root{--fg:#999}'],
            'a 63 KB rightmost compound' => [self::longCompoundRule()],
        ];
    }

    #[DataProvider('hostileSelectorRules')]
    public function test_selector_reduction_is_bounded(string $rules): void
    {
        [$parser, $document] = $this->parsed($rules, '<p id="t" class="x">x</p>'.self::carrying($rules));
        memory_reset_peak_usage();
        $before = memory_get_usage(true);

        $result = $parser->buildIndex()->substituteFor($this->target($document), 'var(--fg)');

        $this->assertLessThan(8 * 1048576, memory_get_peak_usage(true) - $before, sprintf('peak grew by %.1f MB', (memory_get_peak_usage(true) - $before) / 1048576));
        $this->assertSame(['#999', true], $result, 'too many alternatives or too long to reduce: the maybe rule covers every element');
    }

    #[Group('performance')]
    #[DataProvider('hostileSelectorRules')]
    public function test_selector_reduction_finishes_within_the_time_budget(string $rules): void
    {
        [$parser, $document] = $this->parsed($rules, '<p id="t" class="x">x</p>'.self::carrying($rules));

        $start = microtime(true);
        $parser->buildIndex()->substituteFor($this->target($document), 'var(--fg)');

        $this->assertLessThan(PerformanceBudget::seconds(0.5), microtime(true) - $start);
    }

    #[Group('performance')]
    public function test_a_long_compound_reduces_within_the_time_budget(): void
    {
        [$parser, $document] = $this->parsed(self::longCompoundRule(), '<p id="t">x</p>'.self::carrying(self::longCompoundRule()));

        $start = microtime(true);
        $parser->buildIndex()->substituteFor($this->target($document), 'var(--fg)');
        $elapsed = microtime(true) - $start;

        $this->assertLessThan(PerformanceBudget::seconds(0.2), $elapsed, sprintf('the reduction took %.2f s', $elapsed));
    }

    public function test_invalid_at_computed_value_time_uses_the_fallback(): void
    {
        $this->assertSame(['#777777', '#ffffff', false], $this->colors(':root{--a:var(--undef)} p{color:var(--a,#777)}', '<p id="t">x</p>'), 'an undefined reference chain is exact');
        $this->assertSame(['#777777', '#ffffff', true], $this->colors('p{--a:var(--b);--b:var(--a);color:var(--a,#777)}', '<p id="t">x</p>'), 'a cycle is approximate');
        $this->assertSame(['#000000', '#ffffff', true], $this->colors(':root{--a:var(--undef)} p{color:var(--a)}', '<p id="t">x</p>'), 'without a fallback it stays unresolvable');

        [$parser, $document] = $this->parsed(':root{--a:var(--undef)}', '<p id="t">x</p>');
        $this->assertNull($parser->customProperty($this->target($document), '--a'));
        $this->assertSame(['#777', false], $parser->substituteFor($this->target($document), 'var(--a, #777)'));
    }

    // D4 control: names without an @property rule behave the same with and without support for it.
    public function test_unregistered_custom_properties_are_unchanged(): void
    {
        $nested = '<div><p id="t">x</p></div>';

        foreach (['', '@property --other{syntax:"<color>";inherits:false;initial-value:#111111}'] as $other) {
            $this->assertSame(['#00ff00', '#ffffff', false], $this->colors($other.'p{color:var(--c,#0f0)}', $nested), 'undeclared');
            $this->assertSame(['#000000', '#ffffff', true], $this->colors($other.'p{color:var(--c)}', $nested));
            $this->assertSame(['#ff0000', '#ffffff', false], $this->colors($other.'div{--c:#f00} p{color:var(--c,#0f0)}', $nested), 'inherited');
            $this->assertSame(['#ff0000', '#ffffff', false], $this->colors($other.'div{--c:#f00} p{--c:unset;color:var(--c,#0f0)}', $nested));
            $this->assertSame(['#00ff00', '#ffffff', false], $this->colors($other.'div{--c:#f00} *{--c:initial} p{color:var(--c,#0f0)}', $nested));
            $this->assertSame(['#00ff00', '#ffffff', false], $this->colors($other.'div{--c:#f00} p{--c:var(--nope);color:var(--c,#0f0)}', $nested));
            $this->assertSame(['#00ff00', '#ffffff', true], $this->colors($other.'p{--c:var(--d);--d:var(--c);color:var(--c,#0f0)}', $nested), 'a cycle');
            $this->assertSame(['#0000ff', '#ffffff', true], $this->colors($other.'p{--c:var(--d);--d:var(--c,#00f);color:var(--c,#0f0)}', $nested), 'a cycle with a fallback inside is an estimate');
        }
    }

    /** `@property --c`, or another name; null leaves a descriptor out. */
    private static function property(?string $inherits = 'false', ?string $initial = '#111111', ?string $syntax = '"<color>"', string $name = '--c'): string
    {
        $descriptors = array_filter(['syntax' => $syntax, 'inherits' => $inherits, 'initial-value' => $initial], fn (?string $value): bool => $value !== null);

        return "@property $name{".implode(';', array_map(fn (string $key, string $value): string => "$key:$value", array_keys($descriptors), $descriptors)).'}';
    }

    /** @return array<string, array{0: string, 1: string, 2?: bool}> D4: the CSS of `<div><p id="t">` and the colour of the paragraph in Chromium 161, whether it is approximate here */
    public static function registeredProperties(): array
    {
        [$no, $yes, $use, $red] = [self::property(), self::property('true'), 'p{color:var(--c)}', 'div{--c:#f00}'];
        $fallback = 'p{color:var(--c,#0f0)}';

        return [
            'nothing declared' => [$no.$use, '#111111'],
            'nothing declared, with a fallback' => [$no.$fallback, '#111111'],
            'the parent declares, inherits false' => [$no.$red.$use, '#111111'],
            'the parent declares, inherits true' => [$yes.$red.$use, '#ff0000'],
            'the root declares, inherits false' => [$no.':root{--c:#f00}'.$use, '#111111'],
            'the root declares, inherits true' => [$yes.':root{--c:#f00}'.$use, '#ff0000'],
            ':host declares, inherits false' => [$no.':host{--c:#f00}'.$use, '#111111'],
            'own value' => [$no.$red.'p{--c:#00f;color:var(--c)}', '#0000ff'],
            'own style attribute' => [$no.$red.'p{color:var(--c)}', '#0000ff', false, '--c:#00f'],
            'own initial' => [$no.'p{--c:initial;color:var(--c)}', '#111111'],
            'own initial, inherits true' => [$yes.$red.'p{--c:initial;color:var(--c)}', '#111111'],
            'own inherit, inherits false' => [$no.$red.'p{--c:inherit;color:var(--c)}', '#ff0000'],
            'own inherit, the grandparent declares, inherits false' => [$no.'body{--c:#f00} p{--c:inherit;color:var(--c)}', '#111111'],
            'universal inherit, inherits false' => [$no.'body{--c:#f00 !important} *{--c:inherit}'.$use, '#ff0000'],
            'own unset, inherits false' => [$no.$red.'p{--c:unset;color:var(--c)}', '#111111'],
            'own unset, inherits true' => [$yes.$red.'p{--c:unset;color:var(--c)}', '#ff0000'],
            'own revert, inherits false' => [$no.$red.'p{--c:revert;color:var(--c)}', '#111111'],
            'invalid at computed-value time, inherits false' => [$no.$red.'p{--c:var(--nope);color:var(--c)}', '#111111'],
            'invalid at computed-value time, inherits true' => [$yes.$red.'p{--c:var(--nope);color:var(--c)}', '#ff0000'],
            'invalid at computed-value time on the root' => [$yes.':root{--c:var(--nope)}'.$use, '#111111'],
            'a universal invalid value outweighs the root' => [$yes.':root{--c:#f00} *{--c:var(--nope) !important}'.$use, '#111111'],
            'own inherit on the root' => [$yes.'html{--c:inherit}'.$use, '#111111'],
            'own cycle' => [$no.'p{--c:var(--d);--d:var(--c);color:var(--c,red)}', '#111111', true],
            'own cycle, inherits true' => [$yes.$red.'p{--c:var(--d);--d:var(--c);color:var(--c,red)}', '#ff0000', true],
            'own cycle of two registered names' => [$no.self::property(initial: '#222222', name: '--d').'p{--c:var(--d);--d:var(--c);color:var(--c,red)}', '#111111', true],
            'own cycle with a fallback inside' => [$no.'p{--c:var(--d);--d:var(--c,blue);color:var(--c,red)}', '#111111', true],
            'own cycle inside a function' => [$no.'p{--c:color-mix(in srgb,var(--d),white);--d:var(--c);color:var(--c,red)}', '#111111', true],
            'the last valid rule' => [$no.self::property(initial: '#222222').$use, '#222222'],
            'a later rule without inherits' => [$no.self::property(null, '#222222').$use, '#111111'],
            'a colour without an initial value' => [self::property(initial: null).$red.$use, '#ff0000'],
            'an initial value with var()' => [self::property(initial: 'var(--d)').':root{--d:#222}'.$red.$use, '#ff0000'],
            'any syntax with var()' => [self::property(initial: 'var(--d)', syntax: '"*"').':root{--d:#222}'.$red.$use, '#ff0000'],
            'a CSS-wide keyword as the initial value' => [self::property(initial: 'inherit', syntax: '"*"').$red.$use, '#ff0000'],
            'any syntax without an initial value, inherits false' => [self::property(initial: null, syntax: '"*"').$red.$fallback, '#00ff00'],
            'any syntax without an initial value, own inherit' => [self::property(initial: null, syntax: '"*"').$red.'p{--c:inherit;color:var(--c,#0f0)}', '#ff0000'],
            'any syntax without an initial value, inherits true' => [self::property('true', null, '"*"').$red.$fallback, '#ff0000'],
            'any syntax with an empty initial value' => [self::property(initial: '', syntax: '"*"').'p{color:var(--c,#0f0)rgb(1,2,3)}', '#010203'],
            'any syntax, invalid at computed-value time' => [self::property('true', syntax: '"*"').$red.'p{--c:var(--nope);color:var(--c,#0f0)}', '#00ff00'],
            'any syntax, invalid at computed-value time, inherits false' => [self::property(syntax: '"*"').'p{--c:var(--nope);color:var(--c,#0f0)}', '#00ff00'],
            'any syntax, the parent is invalid at computed-value time' => [self::property('true', syntax: '"*"').'div{--c:var(--nope)}'.$fallback, '#00ff00'],
            'any syntax, invalid on the root' => [self::property('true', syntax: '"*"').':root{--c:var(--nope)}'.$fallback, '#00ff00'],
            'any syntax, own cycle with a fallback' => [self::property(syntax: '"*"').'p{--c:var(--c,#00f);color:var(--c,#0f0)}', '#00ff00', true],
            'an important initial value is ignored' => [self::property(initial: '#111111 !important').$red.$use, '#ff0000'],
            'names and keywords in any case' => ['@PROPERTY --c{SYNTAX:"<color>";Inherits:FALSE;INITIAL-VALUE:#111111}'.$red.$use, '#111111'],
            'an unknown inherits is ignored' => ['@property --c{syntax:"<color>";inherits:false;inherits:maybe;initial-value:#111111}'.$red.$use, '#111111'],
            'the last initial value' => ['@property --c{syntax:"<color>";inherits:false;initial-value:#222;initial-value:#111}'.$red.$use, '#111111'],
            'single quotes and a multiplier' => [self::property(syntax: "' <color># | none '").$red.$use, '#111111'],
            'an unquoted syntax' => [self::property(syntax: '*').$red.$use, '#ff0000'],
            'an unknown syntax' => [self::property(syntax: '"<foo>"').$red.$use, '#ff0000'],
            'an empty syntax' => [self::property(syntax: '""').$red.$use, '#ff0000'],
            'any syntax in a list' => [self::property(syntax: '"* | <color>"').$red.$use, '#ff0000'],
            'another name' => [self::property(name: '--C').$red.$use, '#ff0000'],
            'two names' => [self::property(name: '--c, --d').$red.$use, '#ff0000'],
            'unclosed at the end' => [$red.$use.rtrim($no, '}'), '#111111'],
            'in print' => ['@media print{'.$no.'}'.$fallback, '#00ff00'],
            'in a preference query' => ['@media (prefers-color-scheme:dark){'.$no.'}'.$fallback, '#00ff00'],
            'in a viewport query' => ['@media (min-width:1px){'.$no.'}'.$fallback, '#111111'],
            'in a true @supports' => ['@supports (color:red){'.$no.'}'.$fallback, '#111111'],
            'in a false @supports' => ['@supports not (color:red){'.$no.'}'.$fallback, '#00ff00'],
            'in an undecidable @supports: the estimate is the CSS without it' => ['@supports (hyphens:auto){'.$no.'}'.$fallback, '#00ff00', true],
            'in an undecidable @supports, as registered before' => [$no.'@supports (hyphens:auto){'.$no.'}'.$fallback, '#111111'],
            'in an undecidable @supports, registered again after it' => ['@supports (hyphens:auto){'.self::property(initial: '#222222').'}'.$no.$fallback, '#111111'],
            'in an undecidable @supports, invalid' => ['@supports (hyphens:auto){'.self::property(null).'}'.$fallback, '#00ff00'],
            'in a layer' => ['@layer x{'.$no.'}'.$fallback, '#111111'],
            'twice in a layer' => ['@layer x{'.self::property(initial: '#222222').'} @layer x{'.$no.'}'.$fallback, '#111111'],
            'the same in two layers' => ['@layer a,b;@layer b{'.$no.'}@layer a{'.$no.'}'.$fallback, '#111111'],
            'different in two layers: the estimate is the last one' => ['@layer a,b;@layer b{'.$no.'}@layer a{'.self::property(initial: '#eeeeee').'}'.$use, '#eeeeee', true],
            'different in a layer and outside' => [$no.'@layer a{'.self::property(initial: '#eeeeee').'}'.$use, '#eeeeee', true],
            'the same in two layers, then changed in one' => ['@layer a,b;@layer a{'.$no.'}@layer b{'.$no.self::property(initial: '#eeeeee').'}'.$use, '#eeeeee', true],
            'different in two layers, then repeated' => ['@layer a,b;@layer b{'.$no.'}@layer a{'.self::property(initial: '#eeeeee').self::property(initial: '#eeeeee').'}'.$use, '#eeeeee', true],
            'the same behind an undecidable @supports in another layer, then changed' => ['@layer a,b;@layer a{'.$no.'}@supports (hyphens:auto){@layer b{'.$no.'}}@layer a{'.self::property(initial: '#eeeeee').'}'.$use, '#eeeeee', true],
            'behind an undecidable @supports, then in another layer' => ['@layer a{@supports (hyphens:auto){'.self::property(initial: '#eeeeee').'}}'.$no.$use, '#111111', true],
            'a CSS-wide keyword in the syntax' => [self::property(syntax: '"<color> | inherit"').$red.$use, '#ff0000'],
            'initial in the syntax' => [self::property(syntax: '"<color> | Initial"').$red.$use, '#ff0000'],
            'default in the syntax' => [self::property(syntax: '"<color> | default"').$red.$use, '#ff0000'],
            'another keyword in the syntax' => [self::property(syntax: '"<color> | defaults | initially"').$red.$use, '#111111'],
            'a transform list with a multiplier' => [self::property(syntax: '"<color> | <transform-list>+"').$red.$use, '#ff0000'],
            'a transform list' => [self::property(syntax: '"<color> | <transform-list>"').$red.$use, '#111111'],
            'a block before a descriptor' => ['@property --c{syntax:"<color>";inherits:false;{}initial-value:#111111}'.$red.$use, '#ff0000', true],
            'a rule in the block' => ['@property --c{syntax:"<color>";inherits:false;a{x:y;z:w}initial-value:#111111}'.$red.$use, '#ff0000', true],
            'a keyword from a fallback: initial' => [$no.$red.'p{--c:var(--x,initial);color:var(--c)}', '#111111'],
            'a keyword from a fallback: inherit' => [$no.$red.'p{--c:var(--x, INHERIT );color:var(--c)}', '#ff0000'],
            'a keyword from a fallback: unset' => [$no.$red.'p{--c:var(--x,unset);color:var(--c)}', '#111111'],
            'a keyword from a fallback: unset, inherits true' => [$yes.$red.'p{--c:var(--x,unset);color:var(--c)}', '#ff0000'],
            'a keyword from a fallback: revert' => [$no.$red.'p{--c:var(--x,revert);color:var(--c)}', '#111111'],
            'a keyword from a fallback on the root' => [$yes.':root{--c:var(--x,inherit)}'.$use, '#111111'],
            'a keyword from a fallback, not registered: initial' => [$red.'p{--c:var(--x,initial);color:var(--c,#0f0)}', '#00ff00'],
            'a keyword from a fallback, not registered: unset' => [$red.'p{--c:var(--x,unset);color:var(--c,#0f0)}', '#ff0000'],
            'a keyword from a fallback, not registered, on :host' => [':host{--c:var(--x,unset)}'.$fallback, '#00ff00'],
            'in a style rule' => ['div{'.$no.'}'.$fallback, '#00ff00'],
            'in a group in a style rule' => ['div{@media all{'.$no.'}}'.$fallback, '#00ff00'],
        ];
    }

    #[DataProvider('registeredProperties')]
    public function test_registered_custom_properties(string $css, string $color, bool $approximate = false, string $style = ''): void
    {
        $this->assertSame([$color, '#ffffff', $approximate], $this->colors($css, "<div><p id=\"t\" style=\"$style\">x</p></div>"));
    }

    // D4: the root map and the element lookup give the root the same values.
    public function test_registered_custom_properties_of_the_root(): void
    {
        $css = self::property().self::property(name: '--u').self::property(name: '--k').self::property('true', name: '--n').self::property(initial: null, syntax: '"*"', name: '--a').self::property(name: '--h')
            .self::property(name: '--y').':root{--c:#f00;--k:unset;--n:var(--nope);--ref:var(--u);--y:var(--z);--z:var(--y)} :host{--h:#00f}';
        [$parser, $document] = $this->parsed($css, '<p id="t">x</p>');
        $root = $document->root();

        foreach (['--c' => '#f00', '--u' => '#111111', '--k' => '#111111', '--n' => '#111111', '--a' => null, '--h' => '#00f', '--ref' => '#111111', '--y' => '#111111'] as $name => $value) {
            $this->assertSame($value, $parser->customProperty($root, $name), $name);
            $this->assertSame($value, $parser->resolveVariables("var($name)"), $name);
        }

        $this->assertSame(['#f00', '#111111', '#111111', '#00f'], [$parser->customProperties()['--c'], $parser->customProperties()['--u'], $parser->customProperties()['--k'], $parser->customProperties()['--h']]);
        $this->assertArrayNotHasKey('--a', $parser->customProperties());
        $this->assertSame('#0f0', $parser->resolveVariables('var(--a, #0f0)'));
        $this->assertSame('#111111', $parser->customProperty($this->target($document), '--h'), ':host counts for the root only');
    }

    // D4: Tailwind v4 repeats its registrations for old browsers behind an @supports condition the parser cannot decide.
    public function test_a_fallback_that_agrees_with_the_registration_is_no_uncertainty(): void
    {
        $fallback = fn (string $value): string => "@layer properties{@supports (-webkit-hyphens:none) and (not (margin-trim:inline)){*,:before,::backdrop{--c:$value}}}";
        $use = '<div><p id="t">x</p></div>';

        foreach (['initial', '#111111', 'unset'] as $value) {
            $this->assertSame(['#111111', '#ffffff', false], $this->colors(self::property().'div{--c:#f00}p{color:var(--c)}'.$fallback($value), $use), $value);
        }

        $this->assertSame(['#111111', '#ffffff', true], $this->colors(self::property().'p{color:var(--c)}'.$fallback('#222'), $use), 'another value may apply');
        $this->assertSame(['#111111', '#ffffff', true], $this->colors(self::property().'p{color:var(--c)}'.$fallback('inherit'), $use));
        $this->assertSame(['#111111', '#ffffff', true], $this->colors(self::property().'p{color:var(--c)}p:has(b){--c:#222}p:nth-child(1){--c:initial}', '<b></b><p id="t">x</p>'), 'one that agrees does not hide one that does not');
        $this->assertSame(['#ff0000', '#ffffff', true], $this->colors(self::property('true').'div{--c:#f00}p{color:var(--c)}'.$fallback('initial'), $use), 'an inherited value is not the initial one');
        $this->assertSame(['#0000ff', '#ffffff', false], $this->colors(self::property().'p{--c:#00f;color:var(--c)}'.$fallback('initial'), $use), 'outweighed');
        $this->assertSame(['#0000ff', '#ffffff', true], $this->colors(self::property().'@layer properties{p{--c:#00f}}p{color:var(--c)}'.$fallback('initial').'@layer properties{@supports (-webkit-x:y){p{--c:initial}}}', $use));
        $this->assertSame(['#000000', '#ffffff', true], $this->colors('p{color:var(--c)}'.$fallback('initial'), $use), 'unregistered: as before');
    }

    /** @return array<string, array{0: string, 1: string}> a CSS-wide keyword for a custom property on every element, and the colour of the paragraph with the fallback #0f0 in Chromium 161 */
    public static function universalKeywords(): array
    {
        $rows = [];

        foreach (['inherit', 'unset', 'revert'] as $keyword) {
            $rows += [
                "$keyword, important, outweighs the root" => [":root{--c:#f00} *{--c:$keyword!important}", '#00ff00'],
                "$keyword, important, with a colour" => [":root{--c:#f00} *{background:#fff;--c:$keyword!important}", '#00ff00'],
                "$keyword, important, outweighs the parent" => ["div{--c:#f00} *{--c:$keyword!important}", '#00ff00'],
                "$keyword, important, outweighs a style attribute" => ["*{--c:$keyword!important}", '#00ff00', 'div style="--c:#f00"'],
                "$keyword, important on both" => ["div{--c:#f00!important} *{--c:$keyword!important}", '#ff0000'],
                "$keyword outweighs a layer" => ["@layer b{:root{--c:#f00}} *{--c:$keyword}", '#00ff00'],
                "$keyword does not outweigh the root" => [":root{--c:#f00} *{--c:$keyword}", '#ff0000'],
                "$keyword does not outweigh a style attribute" => ["*{--c:$keyword}", '#ff0000', 'div style="--c:#f00"'],
            ];
        }

        return $rows;
    }

    #[DataProvider('universalKeywords')]
    public function test_a_universal_keyword_counts_where_it_wins(string $css, string $expected, string $parent = 'div'): void
    {
        $page = "<html><head><style>$css p{color:var(--c,#0f0)}</style></head><body><$parent><p id=\"t\">x</p></div></body></html>";

        $this->assertSame([$expected, []], array_values(array_diff_key($this->pageColors($page), [1 => 0])));
    }

    public function test_registrations_belong_to_the_parsed_document(): void
    {
        $document = fn (string $css): HtmlDocument => HtmlDocument::fromHtml('<html><head><style>'.$css.'</style></head><body><p id="t">x</p></body></html>');
        $parser = new CssParser;
        $value = fn (HtmlDocument $document): ?string => $parser->customProperty($this->target($document), '--c');

        $parser->parse($first = $document(self::property()));
        $parser->parseStylesheet(self::property(initial: '#222222').self::property(name: '--d'));
        $this->assertSame('#111111', $value($first), 'parseStylesheet() leaves the document alone');
        $this->assertNull($parser->customProperty($this->target($first), '--d'));

        $parser->parse($second = $document('p{color:red}'));
        $this->assertNull($value($second));
    }

    /** The gradient utilities of Tailwind v4 (`.from-*` and `.to-*` in short) with their registrations. */
    private const TAILWIND_GRADIENT = '@property --tw-gradient-position{syntax:"*";inherits:false}@property --tw-gradient-from{syntax:"<color>";inherits:false;initial-value:#0000}'
        .'@property --tw-gradient-via{syntax:"<color>";inherits:false;initial-value:#0000}@property --tw-gradient-to{syntax:"<color>";inherits:false;initial-value:#0000}'
        .'@property --tw-gradient-stops{syntax:"*";inherits:false}@property --tw-gradient-via-stops{syntax:"*";inherits:false}'
        .'@property --tw-gradient-from-position{syntax:"<length-percentage>";inherits:false;initial-value:0%}@property --tw-gradient-to-position{syntax:"<length-percentage>";inherits:false;initial-value:100%}'
        .'.bg-linear-to-b{--tw-gradient-position:to bottom in oklab;background-image:linear-gradient(var(--tw-gradient-stops))}'
        .'.from-black{--tw-gradient-from:#000;--tw-gradient-stops:var(--tw-gradient-via-stops,var(--tw-gradient-position),var(--tw-gradient-from)var(--tw-gradient-from-position),var(--tw-gradient-to)var(--tw-gradient-to-position))}'
        .'.to-gray{--tw-gradient-to:#222;--tw-gradient-stops:var(--tw-gradient-via-stops,var(--tw-gradient-position),var(--tw-gradient-from)var(--tw-gradient-from-position),var(--tw-gradient-to)var(--tw-gradient-to-position))}';

    // D4: the positions nobody declares are the registered 0% and 100%, so the stops resolve; before, the whole gradient was unknown.
    public function test_a_tailwind_v4_gradient_resolves_its_first_stop(): void
    {
        $css = self::TAILWIND_GRADIENT.'p{color:#fff}';

        foreach (['', '@layer properties{@supports (-webkit-hyphens:none){*{--tw-gradient-position:initial;--tw-gradient-from:#0000;--tw-gradient-to:#0000;--tw-gradient-stops:initial;--tw-gradient-via-stops:initial;--tw-gradient-from-position:0%;--tw-gradient-to-position:100%}}}'] as $fallback) {
            $page = fn (string $body): array => $this->pageColors("<html><head><style>@layer properties;$css$fallback</style></head><body>$body</body></html>");

            $this->assertSame(['#ffffff', '#000000', ['backdrop']], $page('<div class="bg-linear-to-b from-black to-gray"><p id="t">x</p></div>'));
            $this->assertSame(['#ffffff', '#ffffff', ['backdrop']], $page('<div class="from-black"><div class="bg-linear-to-b to-gray"><p id="t">x</p></div></div>'), 'the from-* of a parent is not inherited: this gradient starts transparent');
        }
    }

    // D4: a registered name that no rule declares, or that does not inherit, adds no cache entry per element.
    #[Group('performance')]
    public function test_registered_names_cost_no_cache_entries_per_element(): void
    {
        $css = '.o{--o:1}';

        for ($i = 0; $i < 2000; $i++) {
            $css .= self::property($i % 2 === 0 ? 'false' : 'true', name: "--r$i").($i % 4 === 0 ? ":root{--r$i:#f00}" : '');
        }

        $css .= implode('', array_map(fn (int $i): string => ".c$i{color:var(--r$i);background:var(--r".($i + 1).')}', range(0, 1998)));
        // In groups of 100: the node path of one of 20 000 siblings costs more than all look-ups.
        $body = implode('', array_map(fn (int $i): string => '<p class="o c'.($i % 1999).'">x</p>'.($i % 100 === 0 ? '</div><div>' : ''), range(1, 20000)));
        [$parser, $document] = $this->parsed($css, '<div>'.$body.'</div>');
        $paragraphs = $document->query('//p');
        $parser->buildIndex();

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $start = microtime(true);
        $colors = array_unique(array_map(fn (DOMElement $element): string => implode(' ', $parser->substituteFor($element, 'var(--r0)var(--r1)var(--r2)var(--r3)')), $paragraphs));
        $elapsed = microtime(true) - $start;

        $this->assertCount(20000, $paragraphs);
        $this->assertSame(['#111111#111111#111111#111111 '], array_values($colors));
        $this->assertSame([], (fn (): array => $this->customPropertyCache)->call($parser));
        $this->assertLessThan(PerformanceBudget::seconds(1.0), $elapsed, sprintf('%.2f s', $elapsed));
        $this->assertLessThan(24 * 1048576, memory_get_peak_usage() - $before, sprintf('peak grew by %.1f MB', (memory_get_peak_usage() - $before) / 1048576));
    }

    /** @return array<string, array{0: string}> about 200 KB of @property rules */
    public static function hostileRegistrations(): array
    {
        return [
            'many names' => [implode('', array_map(fn (int $i): string => "@property --p$i{syntax:\"*\";inherits:false;initial-value:$i}", range(1, 3300)))],
            'one name' => [str_repeat('@property --p{syntax:"<color>";inherits:false;initial-value:#222}', 3100)],
            'a long syntax' => ['@property --p{syntax:"'.str_repeat('<length>|', 22000).'";inherits:false;initial-value:0}'],
            'a long initial value' => ['@property --p{syntax:"*";inherits:false;initial-value:'.str_repeat('a ', 100000).'}'],
            'many descriptors' => ['@property --p{'.str_repeat('inherits:false;', 13000).'}'],
            'nested blocks' => ['@property --p{'.str_repeat('{', 100000).str_repeat('}', 100000).'}'],
            'unclosed blocks' => [str_repeat('@property --p{', 14000)],
            'unclosed strings' => [str_repeat('@property --p{syntax:"', 9000)],
        ];
    }

    #[Group('performance')]
    #[DataProvider('hostileRegistrations')]
    public function test_a_flood_of_registrations_stays_within_the_time_budget(string $css): void
    {
        $this->assertLessThan(250 * 1024, strlen($css));
        [$parser, $document] = $this->parsed('p{color:#111}'.$css, str_repeat('<p style="color:var(--p,#111)">x</p>', 1000).'<p id="t">x</p>');

        $start = microtime(true);
        $colors = $parser->parse($document)->resolveColors($this->target($document));

        foreach ($document->query('//p') as $paragraph) {
            $parser->resolveColors($paragraph);
        }

        $elapsed = microtime(true) - $start;
        $this->assertSame('#111111', $colors['foreground']->toHex());
        $this->assertLessThan(PerformanceBudget::seconds(1.0), $elapsed, sprintf('%.2f s', $elapsed));
    }

    public function test_inherited_custom_properties_are_shared_through_owners(): void
    {
        $css = '*{--x:#777} div,p{--x:inherit} .b{--x:#123}';
        $body = '<div><div class="b"><p id="a">x</p></div><p id="c">x</p></div>';

        foreach ([['a', 'c'], ['c', 'a']] as $order) {
            [$parser, $document] = $this->parsed($css, $body);
            $byId = $document->elementsById();
            $values = [];

            foreach ($order as $id) {
                $values[$id] = $parser->customProperty($byId[$id], '--x');
            }

            $this->assertSame(['#123', '#777'], [$values['a'], $values['c']], 'queried as '.implode(', ', $order));
        }

        [$parser, $document] = $this->parsed(':root{--x:#111} .o{--y:1} .o2{--x:var(--y)}', '<div class="o"><div class="o"><p id="t">x</p></div></div><div class="o"><div class="o2"><p id="u">x</p></div></div>');
        $this->assertSame('#111', $parser->customProperty($this->target($document), '--x'), 'owners that declare other names are passed');
        $this->assertSame('1', $parser->customProperty($document->elementsById()['u'], '--x'), 'var() resolves where it is declared');
    }

    public function test_var_references_per_value_are_capped(): void
    {
        [$parser, $document] = $this->parsed(':root{--x:a}', '<p id="t">x</p>');
        $paragraph = $this->target($document);

        $this->assertSame([rtrim(str_repeat('a ', CssParser::MAX_VAR_REFERENCES)), false], $parser->substituteFor($paragraph, str_repeat('var(--x)', CssParser::MAX_VAR_REFERENCES)));
        $this->assertSame([null, true], $parser->substituteFor($paragraph, str_repeat('var(--x)', CssParser::MAX_VAR_REFERENCES + 1)));
        $this->assertSame([null, true], $parser->substituteFor($paragraph, str_repeat('var(--undefined,)', CssParser::MAX_VAR_REFERENCES + 1)));
    }

    public function test_nested_custom_properties_per_element_are_capped(): void
    {
        [$parser, $document] = $this->parsed($this->exponentialCustomProperties('p').'}', '<p id="t">x</p>');

        $this->assertSame([null, true], $parser->substituteFor($this->target($document), 'var(--v8)'));
        $this->assertSame([str_repeat('#111 ', 7).'#111', false], $parser->substituteFor($this->target($document), 'var(--v1)'), 'short values still resolve');

        $chain = '--c0: #111; ';

        for ($level = 1; $level <= 9; $level++) {
            $chain .= "--c$level: var(--c".($level - 1).'); ';
        }

        [$parser, $document] = $this->parsed(":root { $chain } p { $chain }", '<p id="t">x</p>');

        $this->assertSame(['#111', false], $parser->substituteFor($this->target($document), 'var(--c8)'));
        $this->assertSame([null, true], $parser->substituteFor($this->target($document), 'var(--c9)'), 'nesting deeper than 8 is unresolvable');
        $this->assertSame(['#111', null], [$parser->resolveVariables('var(--c8)'), $parser->resolveVariables('var(--c9)')], 'the same depth as the root-only resolver');
    }

    #[Group('performance')]
    public function test_per_element_custom_properties_resolve_within_the_time_budget(): void
    {
        [$parser, $document] = $this->parsed($this->exponentialCustomProperties('div').'} p { color: var(--v8, #333); background: var(--v7) }', str_repeat('<div><p>x</p></div>', 300));

        $start = microtime(true);

        foreach ($document->query('//p') as $paragraph) {
            $parser->resolveColors($paragraph);
        }

        $this->assertLessThan(PerformanceBudget::seconds(0.2), microtime(true) - $start);
    }

    /** Opens a rule for $selector with --v0 … --v8, each level referencing the previous one eight times. */
    private function exponentialCustomProperties(string $selector): string
    {
        $css = "$selector { --v0: #111; ";

        for ($level = 1; $level <= 8; $level++) {
            $css .= "--v$level: ".implode(' ', array_fill(0, 8, 'var(--v'.($level - 1).')')).'; ';
        }

        return $css;
    }

    public function test_match_expressions_bucket_by_the_rightmost_compound(): void
    {
        $parser = new CssParser;

        $this->assertSame(['class', 'title'], $parser->matchExpression('.card > h2.title')['bucket']);
        $this->assertSame(['id', 'main'], $parser->matchExpression('body div#main.wide')['bucket']);
        $this->assertNull($parser->matchExpression('nav a')['bucket']);
        $this->assertSame(['class', 'x'], $parser->matchExpression('p:not(.y).x')['bucket']);
        $this->assertNull($parser->matchExpression('a:hover'));
        $this->assertStringStartsWith('self::', $parser->matchExpression('.a .b')['expression']);
        $this->assertNull($parser->matchExpression('nav a[href="#top"]')['bucket'], 'a # inside an attribute value is not an id');
        $this->assertNull($parser->matchExpression('a[href$=".pdf"]')['bucket'], 'a . inside an attribute value is not a class');
        $this->assertSame(['class', 'btn'], $parser->matchExpression('a[href$=".pdf"].btn')['bucket']);
        $this->assertNull($parser->matchExpression('p:not(#intro)')['bucket'], 'a negated id is not a bucket');
        $this->assertSame(['class', 'bg-[#fff]'], $parser->matchExpression('.dark .bg-\[\#fff\]')['bucket'], 'escapes are decoded');
        $this->assertSame(['class', 'title'], $parser->matchExpression('[data-x=".5"].title')['bucket']);
        $this->assertSame(['class', 'dark:x'], $parser->matchExpression(':is(.dark .dark\:x)')['bucket'], 'the only argument');
        $this->assertSame(['id', 'y'], $parser->matchExpression('p:is(.x:hover, a > #y)')['bucket'], 'the only argument that can match at rest');
        $this->assertSame(['class', 'x'], $parser->matchExpression('.x:where(.dark, .dark *)')['bucket']);
        $this->assertNull($parser->matchExpression(':is(.x, .y)')['bucket']);
        $this->assertNull($parser->matchExpression('p:not(.x, .y)')['bucket']);
    }

    public function test_bucketed_rules_match_exactly_what_the_document_query_matches(): void
    {
        $selectors = ['.card .title', '.card > .title', 'section .card .title', 'main > section > .card', '#hero .title', 'div.card:first-child .title',
            '.card :not(.title).meta', 'ul > li.item', 'ul li.item.active', '.list .item:last-child', '[data-x] .title', ':root .title', 'body #hero',
            'nav a[href="#top"]', 'a[href$=".pdf"]', 'a[href$=".pdf"].btn', 'p:not(#intro)', '.dark .bg-\[\#fff\]', '[data-x=".5"].title',
            ':is(.card .title)', '.title:where(#hero, #hero *)', '.item:not(.active, .list > :last-child)', ':is(.card, .list) .item', ':where(main > section) .title:is(h2, h3)'];
        $body = '<main><section id="hero"><div class="card"><h2 class="title">A</h2><p class="meta">m</p></div><div class="card"><div><h3 class="title">B</h3></div></div></section>'
            .'<section><ul class="list"><li class="item">1</li><li class="item active">2</li></ul><div data-x><span class="title">C</span></div></section>'
            .'<nav><a href="#top">Top</a></nav><p id="intro">i</p><a href="/a.pdf">A</a><a class="btn" href="/b.pdf">B</a>'
            .'<div class="dark"><span class="bg-[#fff]">D</span></div><span data-x=".5" class="title">E</span></main>';
        $css = implode(' ', array_map(fn (string $selector) => $selector.' { color: #123456 }', $selectors));
        [$parser, $document] = $this->parsed($css, $body);
        $parser->buildIndex();

        foreach ($selectors as $position => $selector) {
            $expected = array_map(fn (DOMElement $element) => $element->getNodePath(), $document->query($parser->simpleSelectorToXpath($selector)));
            $actual = [];

            foreach ($document->query('//*') as $element) {
                if (in_array($position, (fn () => $this->index[$element->getNodePath()] ?? [])->call($parser), true)) {
                    $actual[] = $element->getNodePath();
                }
            }

            $this->assertSame($expected, $actual, $selector);
            $this->assertNotSame([], $expected, "$selector should match something in the fixture");
        }
    }

    // R40: what the selectors see of an element, for ContrastAnalyzer's style chain.
    public function test_selector_attributes(): void
    {
        $css = '.bg-\[\#fff\]{color:red} a[title="#x"]{color:red} a[href]{color:red} a[href^="/p/1" i]{color:red} [lang|=en] p{color:red}'
            .' [*|data-x]{color:red} :not([aria-expanded=true]):hover{color:red} .x{&[data-state=open]{color:red}} a:link{color:red}';
        [$parser] = $this->parsed($css, '');

        $this->assertSame([
            'id' => false,
            'all' => false,
            'attributes' => ['title' => true, 'href' => true, 'lang' => true, 'data-x' => false, 'aria-expanded' => true, 'data-state' => true],
        ], $parser->selectorAttributes());

        [$parser] = $this->parsed('a:link{color:red} #main p{color:red}', '');
        $this->assertSame(['id' => true, 'all' => false, 'attributes' => ['href' => false]], $parser->selectorAttributes());

        [$parser] = $this->parsed('p[ ="x"]{color:red}', '');
        $this->assertTrue($parser->selectorAttributes()['all']);
    }

    /** @return array<string, array{0: string, 1: int}> C3/F10: the <head> content and CssParser::missingStylesheets() */
    public static function missingStylesheetHeads(): array
    {
        return [
            'nothing' => ['<style>p{color:#111}</style>', 0],
            'a linked stylesheet' => ['<link rel="stylesheet" href="/a.css">', 1],
            'an @import' => ['<style>@import url("x.css"); p{color:#111}</style>', 1],
            'a string @import for the screen' => ['<style>@IMPORT "x.css" screen;</style>', 1],
            'an @import with layer, supports and a viewport query' => ['<style>@import url(x.css) layer(base) supports(display: grid) (min-width: 40em);</style>', 1],
            'after @charset and an @layer statement, with comments' => ['<style>@charset "utf-8"; /* x */ @layer a, b; <!-- @import url(x.css); --> @import url(y.css)</style>', 2],
            'an unknown statement does not end the imports' => ['<style>@foo bar; @import url(x.css);</style>', 1],
            'a print @import' => ['<style>@import url(x.css) print;</style>', 0],
            'a false supports()' => ['<style>@import url(x.css) supports(not (display: grid));</style>', 0],
            'an undecidable supports()' => ['<style>@import url(x.css) supports(-webkit-touch-callout: none);</style>', 1],
            'after a style rule (ignored by browsers)' => ['<style>p{color:#111} @import url(x.css);</style>', 0],
            'inside a block (invalid)' => ['<style>@media screen { @import url(x.css); }</style>', 0],
            'after @namespace' => ['<style>@namespace svg url(http://www.w3.org/2000/svg); @import url(x.css);</style>', 0],
            'without a URL' => ['<style>@import ; @import screen;</style>', 0],
            'in a print <style>' => ['<style media="print">@import url(x.css);</style>', 0],
            'a semicolon in the URL string' => ['<style>@import "a;b.css" screen; @import url(y.css);</style>', 2],
            'after a byte order mark' => ["<style>\u{FEFF}@import url(x.css);</style>", 1],
            'braces in an unquoted url()' => ['<style>@import url(data:text/css,.q{color:red}); @import url(https://cdn.test/c.css);</style>', 2],
            'a preference-only @import' => ['<style>@import url(dark.css) (prefers-color-scheme: dark);</style>', 0],
            'a preference-only link' => ['<link rel="stylesheet" media="(prefers-color-scheme: dark)" href="/dark.css">', 0],
            'two <style> elements and two links' => ['<link rel="stylesheet" href="/a.css"><style>@import url(x.css);</style><style>@import url(y.css);</style><link rel="stylesheet" href="/b.css">', 4],
        ];
    }

    #[DataProvider('missingStylesheetHeads')]
    public function test_missing_stylesheets_count_links_and_unresolved_imports(string $head, int $missing): void
    {
        $document = HtmlDocument::fromHtml('<html><head>'.$head.'</head><body><p id="t">x</p></body></html>');
        $parser = (new CssParser)->parse($document);

        $this->assertSame($missing, $parser->missingStylesheets());
        $this->assertSame($missing > 0 ? ['stylesheets'] : [], $parser->resolveColors($this->target($document))['uncertainty']);
        $this->assertSame($missing > 0, $parser->possiblyHidden($this->target($document)), 'A4');
    }

    public function test_import_rule_parts(): void
    {
        $this->assertSame(['url' => 'x.css', 'layer' => null, 'supports' => null, 'media' => ''], CssParser::importRule(' url( "x.css" ) '));
        $this->assertSame(['url' => 'x.css', 'layer' => '', 'supports' => null, 'media' => 'screen'], CssParser::importRule('url(x.css) layer screen'));
        $this->assertSame(['url' => 'a b.css', 'layer' => 'base.reset', 'supports' => 'selector(:has(a)) and (display: grid)', 'media' => 'screen and (min-width: 40em)'],
            CssParser::importRule("'a b.css' LAYER( base.reset ) supports(selector(:has(a)) and (display: grid)) screen and (min-width: 40em)"));
        $this->assertSame(['url' => 'x.css', 'layer' => null, 'supports' => 'display: grid', 'media' => 'layers'], CssParser::importRule('url(x.css) supports(display: grid) layers'));
        $this->assertSame(['url' => 'all.css', 'layer' => 'base', 'supports' => 'display:grid', 'media' => 'screen'], CssParser::importRule('url(all.css) layer(base) supports(display:grid) screen'));
        $this->assertNull(CssParser::importRule(' screen'));
        $this->assertNull(CssParser::importRule('url(x.css'));
        $this->assertNull(CssParser::importRule('url(x.css) supports(display: grid'));
    }

    // Carried from Task 9: the condition that identifies a layer's appearances ignores whitespace and case.
    public function test_layer_condition_keys_ignore_whitespace_and_case(): void
    {
        $page = fn (string $second): bool => $this->parsed('@media (min-width:640px){@layer b{.z{color:red}}} @layer a{p{color:#111}} @media '.$second.'{@layer b{p{color:#ddd}}}', '<p id="t">x</p>')[0]->isTruncated();

        $this->assertFalse($page('(min-width: 640px)'));
        $this->assertFalse($page("( MIN-WIDTH :\n640px )"));
        $this->assertFalse($page('(Min-Width:640PX)'));
        $this->assertTrue($page('(min-width:641px)'), 'another condition');
        $this->assertTrue($page('(min-width:640px) and (hover: hover)'), 'another condition');
    }

    /** @return array<string, array{0: string, 1: int}> hostile heads (about 1 MB) and CssParser::missingStylesheets() */
    public static function hostileStylesheetHeads(): array
    {
        return [
            '50 000 links' => [str_repeat('<link rel=stylesheet href=a>', 25000).str_repeat('<link rel="alternate stylesheet" href=b>', 25000), 25000],
            '50 000 imports' => ['<style>'.str_repeat('@import url(x.css);', 50000).'</style>', 50000],
            '50 000 imports with braces in unquoted url()' => ['<style>'.str_repeat('@import url(a{b);', 50000).'</style>', 50000],
            'one import with 200 000 nested supports()' => ['<style>@import url(x.css) supports('.str_repeat('(', 200000).'display: grid'.str_repeat(')', 200000).');</style>', 1],
            'an import ended by the end of the sheet after 1 MB of whitespace' => ['<style>@import url(x.css)'.str_repeat(' ', 1000000).'</style>', 1],
            'an unclosed url( of 1 MB' => ['<style>@import url('.str_repeat('a', 1000000).'</style>', 0],
            '8 000 font links and imports (I1)' => [str_repeat('<link rel=stylesheet href=https://fonts.bunny.net/css?family=a>', 4000).'<style>'.str_repeat('@import url(//fonts.googleapis.com/css);', 4000).'</style>', 0],
            'a font host link with a 400 KB host' => ['<link rel=stylesheet href="https://fonts.bunny.net.'.str_repeat('a', 400000).'/css">', 1],
            'a 1 MB media prelude around a layer' => ['<style>@media (min-width:640px){@layer b{.z{color:red}}} @layer a{p{color:#111}} @media '.str_repeat(' ( min-width : 640px ) and', 40000).' (x){@layer b{p{color:#ddd}}}</style>', 0],
        ];
    }

    #[Group('performance')]
    #[DataProvider('hostileStylesheetHeads')]
    public function test_hostile_stylesheet_heads_are_counted_within_the_time_budget(string $head, int $missing): void
    {
        $html = '<html><head>'.$head.'</head><body><p id="t">x</p></body></html>';
        $this->assertLessThan(2 * 1024 * 1024, strlen($html));
        $document = HtmlDocument::fromHtml($html);

        $start = microtime(true);
        $parser = (new CssParser)->parse($document);
        $elapsed = microtime(true) - $start;

        $this->assertSame($missing, $parser->missingStylesheets());
        $this->assertLessThan(PerformanceBudget::seconds(1.0), $elapsed, sprintf('took %.3f s', $elapsed));
    }

    // Final review I1: the font host list is read once per parse; without an application the built-in list applies.
    public function test_font_stylesheet_hosts_come_from_config_or_the_built_in_list(): void
    {
        config()->set('bfsg.fetch.font_stylesheet_hosts', ['Fonts.Example.COM.', '', 7]);
        $this->assertSame(['fonts.example.com' => true], CssParser::fontStylesheetHosts());

        $container = Container::getInstance();

        try {
            Container::setInstance(new Container);
            $this->assertSame(array_fill_keys(CssParser::FONT_STYLESHEET_HOSTS, true), CssParser::fontStylesheetHosts());
        } finally {
            Container::setInstance($container);
        }

        $hosts = CssParser::fontStylesheetHosts();
        $this->assertTrue(CssParser::isFontStylesheet('https://FONTS.example.com/css?family=a@b', $hosts));
        $this->assertTrue(CssParser::isFontStylesheet('//fonts.example.com./x', $hosts));
        $this->assertFalse(CssParser::isFontStylesheet('/x.css', $hosts));
        $this->assertFalse(CssParser::isFontStylesheet('data:text/css,a', $hosts));
        $this->assertFalse(CssParser::isFontStylesheet('https://a.fonts.example.com/x', $hosts));
    }
}
