<?php

namespace ItsJustVita\LaravelBfsg\Tests\Unit\Dom;

use DOMElement;
use DOMNode;
use DOMText;
use ItsJustVita\LaravelBfsg\Dom\AccessibleName;
use ItsJustVita\LaravelBfsg\Dom\Element;
use ItsJustVita\LaravelBfsg\Dom\HtmlDocument;
use ItsJustVita\LaravelBfsg\Dom\Text;
use ItsJustVita\LaravelBfsg\Tests\TestCase;
use ReflectionMethod;

/**
 * The name walks are linear in the subtree (fix round 2 of task 1): names must stay byte-identical. The snapshot holds
 * of() and authored() of every element of the corpus and of tests/Fixtures/*.html, recorded with the code before the
 * change (at c34c41d); the differential test compares the walk with a verbatim copy of content() as it was then. Two
 * entries of corpus:6 were changed in 3.3: the second control in each label has no name, a label names its first one only.
 */
class AccessibleNameSnapshotTest extends TestCase
{
    private const SNAPSHOT = __DIR__.'/Snapshots/accessible-names.json';

    /** Hidden ancestors above the walk root, hidden nodes inside it, aria-labelledby to hidden elements, a skipped control. */
    public const CORPUS = [
        '<div hidden><button id="b1">Save <span>draft</span><img src="x.png" alt="icon"> <svg><title>Ti<b>tle</b></title></svg></button></div>',
        '<section style="display:none"><div><a href="/" id="a1">Go <b>now</b><svg><title>T<b>x</b></title></svg></a></div></section><p><a href="/">Shown <b hidden>x</b></a></p>',
        '<div style="visibility: hidden"><h2>Head <em>line</em><span aria-label="Label"></span></h2></div><div aria-hidden="true"><h3>Aria <i>hidden</i> heading</h3></div>',
        '<button>A<span hidden>B</span><span aria-hidden="true">C</span><span style="display:none">D</span><span style="visibility:hidden">E</span><span style="DISPLAY: NONE !important">F</span><span>G<i hidden>H</i><i style="color: red">I</i></span></button>',
        '<main><span id="l1" hidden>Hid <b>den</b> <span aria-hidden="true">x</span><svg><title>T1<b hidden>t</b></title></svg><img src="a.png" alt="Alt"></span><input aria-labelledby="l1"></main>',
        '<div hidden><span id="l2">Two <i style="display:none">i</i><svg><title>S2<em>e</em></title></svg></span></div><button aria-labelledby="l2 l1 missing"></button><div role="dialog" aria-labelledby="l2"><p>Body</p></div>',
        '<label>Name <input type="text" value="v"> <select><option>A</option></select> tail</label><label><span>Pre</span><button>Btn <b>text</b></button><input type="checkbox"></label>',
        '<label for="c1">City <b hidden>x</b><input type="submit" value="Go"></label><input id="c1"><label for="c2" hidden>Hidden <i>label</i></label><input id="c2"><label for="c3"><span style="display:none">x</span></label><textarea id="c3"></textarea>',
        '<a href="/">X<template><b>T</b></template><noscript>N</noscript><script>s</script><style>.a{}</style></a><a href="/" aria-hidden="true">Y <b>z</b></a>',
        '<figure hidden><figcaption>Cap <b>tion</b></figcaption><table><caption>Tab <i hidden>x</i><i>le</i></caption><tr><th>H</th></tr></table></figure><fieldset><legend>Leg <span aria-hidden="true">*</span>end</legend><input type="radio" name="r"></fieldset>',
        '<button><span aria-label="Close"></span><img src="i.png" alt="x" aria-label="Img label"><svg aria-label="Svg label"><title>no</title></svg></button><div role="heading" aria-level="2" title="Ti">  </div>',
        '<template><button id="in-template">Inside <b>template</b></button></template><noscript><a href="/">No script</a></noscript><div hidden><div><div><span id="deep">Deep <b>text</b></span></div></div></div><input aria-labelledby="deep">',
        '<ul><li><a href="/1"><span><span><span>Deep <i>link</i></span></span></span></a></li><li hidden><a href="/2"><span>H<span>x</span></span></a></li></ul><p style="visibility:hidden"><span id="vh">Vis <b>hidden</b></span></p><a href="/v" aria-labelledby="vh"></a>',
    ];

    /** @return array<string, array{of: string, authored: string}> every element's names, keyed by source and selector */
    public static function names(): array
    {
        $names = [];

        foreach (self::documents() as $source => $document) {
            foreach ($document->query('//*') as $element) {
                $names[$source.' '.$document->selectorFor($element)] = [
                    'of' => self::encode(AccessibleName::of($element, $document)),
                    'authored' => self::encode(AccessibleName::authored($element, $document)),
                ];
            }
        }

        return $names;
    }

    /** @return array<string, HtmlDocument> */
    private static function documents(): array
    {
        $documents = [];

        foreach (self::CORPUS as $index => $html) {
            $documents['corpus:'.$index] = HtmlDocument::fromHtml('<!DOCTYPE html><html lang="en"><head><title>Corpus '.$index.'</title></head><body>'.$html.'</body></html>');
        }

        foreach (glob(__DIR__.'/../../Fixtures/*.html') ?: [] as $file) {
            $documents[basename($file)] = HtmlDocument::fromHtml((string) file_get_contents($file));
        }

        return $documents;
    }

    private static function encode(string $name): string
    {
        return strlen($name) > 200 ? 'sha1:'.sha1($name) : $name;
    }

    public function test_names_match_the_snapshot_recorded_before_the_linear_walks(): void
    {
        if (LIBXML_VERSION >= 21400) {
            // The snapshot was recorded with libxml 2.9. From 2.14 on the parser builds another tree for parts of the
            // corpus (markup inside an SVG title is text there), so element paths differ. The comparison with a copy
            // of the old walk below runs on every libxml.
            $this->markTestSkipped('The snapshot belongs to the libxml 2.9 tree.');
        }

        $expected = json_decode((string) file_get_contents(self::SNAPSHOT), true, flags: JSON_THROW_ON_ERROR);
        $actual = self::names();

        $this->assertGreaterThan(400, count($expected));
        $this->assertSame(array_keys($expected), array_keys($actual), 'the same elements');

        foreach ($expected as $key => $names) {
            $this->assertSame($names, $actual[$key], $key);
        }
    }

    public function test_the_linear_content_walk_reads_what_the_ancestor_walk_read(): void
    {
        $content = new ReflectionMethod(AccessibleName::class, 'content');
        $compared = 0;

        foreach (self::documents() as $source => $document) {
            foreach ($document->query('//*') as $element) {
                $skip = $document->query('.//input|.//select|.//textarea|.//button', $element)[0] ?? null;

                foreach ([false, true] as $includeHidden) {
                    foreach (array_unique([null, $skip], SORT_REGULAR) as $skipped) {
                        $this->assertSame(
                            self::referenceContent($element, $includeHidden, $skipped),
                            $content->invoke(null, $element, $includeHidden, $skipped),
                            $source.' '.$document->selectorFor($element).($includeHidden ? ' (hidden included)' : '').($skipped === null ? '' : ' (skip)'),
                        );
                        $compared++;
                    }
                }
            }
        }

        $this->assertGreaterThan(1000, $compared);
    }

    /** AccessibleName::content() as of c34c41d: every element checks all its ancestors (Element::isNotRendered()). */
    private static function referenceContent(DOMNode $node, bool $includeHidden, ?DOMElement $skip = null): string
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
                'svg' => self::referenceChildText($child, 'title'),
                'input' => in_array(Element::enumAttr($child, 'type'), ['submit', 'reset', 'button'], true) ? Text::normalize($child->getAttribute('value')) : '',
                'script', 'style', 'template', 'noscript' => '',
                default => self::referenceContent($child, $includeHidden, $skip),
            };

            $text .= ' ';
        }

        return Text::normalize($text);
    }

    private static function referenceChildText(DOMElement $element, string $tag): string
    {
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && Element::tag($child) === $tag) {
                return self::referenceContent($child, false);
            }
        }

        return '';
    }
}
