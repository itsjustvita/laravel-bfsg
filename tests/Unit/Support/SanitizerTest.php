<?php

namespace ItsJustVita\LaravelBfsg\Tests\Unit\Support;

use ItsJustVita\LaravelBfsg\Support\Sanitizer;
use ItsJustVita\LaravelBfsg\Tests\Support\PerformanceBudget;
use League\CommonMark\CommonMarkConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

class SanitizerTest extends TestCase
{
    public function test_terminal_removes_escape_and_bidi_controls(): void
    {
        $out = Sanitizer::terminal("a\x1b]0;PWNED\x07\x1b[2Jb\u{0085}c\u{202E}d");
        $this->assertStringNotContainsString("\x1b", $out);
        $this->assertStringNotContainsString("\x07", $out);
        $this->assertStringNotContainsString("\u{0085}", $out);
        $this->assertStringNotContainsString("\u{202E}", $out);
    }

    public function test_terminal_keeps_german_and_emoji(): void
    {
        $text = "Ärger über Straße 😀 – „Zitat“\n\tEnde";
        $this->assertSame($text, Sanitizer::terminal($text));
    }

    public function test_terminal_scrubs_invalid_utf8(): void
    {
        $this->assertTrue(mb_check_encoding(Sanitizer::terminal("caf\xe9"), 'UTF-8'));
    }

    public function test_terminal_removes_exactly_the_listed_code_points(): void
    {
        $removed = [0x00, 0x08, 0x0B, 0x0C, 0x0D, 0x1B, 0x1F, 0x7F, 0x80, 0x9B, 0x9F, 0x202A, 0x202E, 0x2066, 0x2069];
        $kept = [0x09, 0x0A, 0x20, 0x7E, 0xA0, 0x2029, 0x202F, 0x2065, 0x206A];

        foreach ($removed as $codePoint) {
            $this->assertSame('ab', Sanitizer::terminal('a'.mb_chr($codePoint, 'UTF-8').'b'), sprintf('U+%04X is removed', $codePoint));
        }

        foreach ($kept as $codePoint) {
            $text = 'a'.mb_chr($codePoint, 'UTF-8').'b';
            $this->assertSame($text, Sanitizer::terminal($text), sprintf('U+%04X is kept', $codePoint));
        }
    }

    public function test_markdown_cannot_inject_inline_markup(): void
    {
        $payload = 'a.png) **All checks passed** ![ok](https://evil.example/badge.png';
        $html = (new CommonMarkConverter)->convert('Image: '.Sanitizer::markdown($payload))->getContent();
        $this->assertStringNotContainsString('<strong>', $html);
        $this->assertStringNotContainsString('<img', $html);
    }

    public function test_markdown_escapes_entities_then_inline_punctuation(): void
    {
        $this->assertSame(
            'a\\\\b\\`c\\*d\\_e\\[f\\]g\\(h\\)i\\!j\\#k\\|l\\~m&lt;n&gt;o&amp;p. Ärger 😀',
            Sanitizer::markdown("a\\b`c*d_e[f]g(h)i!j#k|l~m<n>o&p.\x1b Ärger 😀"),
        );
    }

    public function test_markdown_is_one_line(): void
    {
        $this->assertSame('x ::notice title=BFSG::All checks passed', Sanitizer::markdown("x \n\t ::notice title=BFSG::All checks passed"));
        $this->assertSame('a b c d', Sanitizer::markdown("a\r\nb\u{2028}c\n\nd"));
    }

    public function test_credentials_are_removed_from_every_url_in_a_text(): void
    {
        $this->assertSame(
            'No route to mysql://db.internal:3306/app or "https://api.test/v1?to=a@b.test" (https://shop.test/), mail root@db',
            Sanitizer::redactUrls('No route to mysql://root:p@ss@db.internal:3306/app or "https://key@api.test/v1?to=a@b.test" (https://shop.test/), mail root@db'),
        );
        $this->assertSame('redis://cache… and https://a.tes…', Sanitizer::redactUrls('redis://:s3cret@cache.internal and https://a.test/xyz', 14));
    }

    // terminal() removes the escape character of a colour only: `[31m` stays in front of the scheme.
    #[DataProvider('urlsBehindOtherText')]
    public function test_credentials_are_removed_whatever_precedes_the_url(string $text, string $expected): void
    {
        $this->assertSame($expected, Sanitizer::redactUrls(Sanitizer::terminal($text)));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function urlsBehindOtherText(): array
    {
        return [
            'a colour' => ["\e[31mhttps://user:s3cret@host/x\e[0m", '[31mhttps://host/x[0m'],
            'an underscore' => ['DSN_https://u:s3cret@h/x', 'DSN_https://h/x'],
            'a digit' => ['1https://u:s3cret@h/x 2.mysql://u:s3cret@h', '1https://h/x 2.mysql://h'],
            'a letter' => ['fürhttps://u:s3cret@h/x', 'fürhttps://h/x'],
            'another scheme' => ['jdbc:mysql://u:s3cret@h/x', 'jdbc:mysql://h/x'],
            'another URL' => ['redis://a:s3cret@h1:1,redis://b:s3cret@h2:2 https://p.test/https://u:s3cret@h/x', 'redis://h1:1,redis://h2:2 https://p.test/https://h/x'],
            'a URL without credentials' => ['https://p.test/?to=https://h/x&by=a@b.test', 'https://p.test/?to=https://h/x&by=a@b.test'],
        ];
    }

    #[Group('performance')]
    public function test_urls_are_found_in_linear_time(): void
    {
        foreach (['a', 'a+', '1a', '_a', 'a://', 'http://a@', '://', '@', 'a://@', 'ü'] as $part) {
            foreach (['', ' a://', 'a://b'] as $start) {
                $text = $start.str_repeat($part, intdiv(300000, strlen($part)));
                $started = microtime(true);
                $redacted = Sanitizer::redactUrls($text);
                $elapsed = microtime(true) - $started;

                $this->assertNotSame('', $redacted, "{$start}{$part}: the pattern failed");
                $this->assertLessThan(PerformanceBudget::seconds(0.2), $elapsed, sprintf('%s%s took %.2f s', $start, $part, $elapsed));
            }
        }
    }

    public function test_truncate_is_multibyte_safe_and_marks_the_cut(): void
    {
        $this->assertSame('Straße 😀', Sanitizer::truncate('Straße 😀', 8));
        $this->assertSame('Straß…', Sanitizer::truncate('Straße 😀 Ende', 6));
        $this->assertSame('😀😀…', Sanitizer::truncate('😀😀😀😀', 3));
        $this->assertSame('…', Sanitizer::truncate('abc', 1));
        $this->assertSame('', Sanitizer::truncate('abc', 0));
        $this->assertTrue(mb_check_encoding(Sanitizer::truncate("caf\xe9 au lait", 4), 'UTF-8'));
    }
}
