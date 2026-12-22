# Upgrading

## From 3.2.0 to 3.3.0

3.3.0 has no breaking changes to the PHP API, config keys, env vars, command options, MCP tool names, violation keys or the JSON report shape. Requirements are unchanged.

1. `composer require itsjustvita/laravel-bfsg:^3.3.0`. No migration is needed.
2. If you published the config, raise `fetch.max_stylesheet_bytes` in `config/bfsg.php` to `1048576`. Your file keeps the old 512 KB otherwise, and a larger stylesheet (Filament's has about 700 KB) stays unread.
3. Re-run your accessibility checks. A CI gate on the score or on the number of findings can move in either direction.

What could matter:

- **Contrast in dark mode is definite now.** Pages with class-based dark mode (Tailwind 4, Flux, Filament) used to get warnings tagged `approximate` and `contrast.unverifiable` notices. Most of them disappear. Where the dark colours really are too weak, `contrast.insufficient` is now an error with the measured ratio, as on a light page.
- **More of your CSS is read.** Stylesheets with escaped quotes in class names (Flux), larger than 512 KB, or with more than 2,000 colour rules were read in part or not at all. Contrast findings that this hid can appear.
- **A second field in one label is reported.** `<label>Date <input name="day"><input name="month"></label>` names only the first field. A `<button>`, `<select>` or `<output>` before the field is the first one too. Give each field its own label or an `aria-label`. The same applies to a field inside a label whose `for` points at another id, and to the second of two fields with the same id: `forms.control_missing_label` is an error.
- **Unstyled links, buttons and fields have the browser's colours.** `<a>` in a dark panel without a rule for its colour is blue on dark in the browser, and now an error here; a plain `<button>` there is black on light grey, and no longer one. A reset such as Tailwind's (`color: inherit; background: transparent`) or `all: unset` is respected. On a dark-only page these colours differ between browsers and count as estimates (warning or notice): set `color` and `background` to settle them.
- **Pages with `color-scheme: dark`.** Text without a colour of its own counts as white on `#121212`, Chromium's dark canvas. `light dark` is measured as light.
- **`focus.outline_removed`** can be new for class names with capital letters (`.Btn:focus { outline: none }`), which were not matched before. For selectors the package cannot evaluate it changes from an error to a warning tagged `approximate`, or disappears when the page has no such element.
- **HTTP 500 messages are longer.** `bfsg:check` and the MCP tools append `Cause: …` for pages of this application. A script that compares the whole line needs to match its beginning. With `app.debug` on the text holds the exception message and place (for a database error only its codes); keep it off where the output is public.
- **For custom code:** `FetchFailed` has a new property `$cause` (null unless a page of the application failed), and `FocusAnalyzer::uncoveredSeverity()` can also return `Severity::Warning` (not certain).

## From 3.1.2 to 3.2.0

3.2.0 has no breaking changes to config keys, env vars, MCP tool names, violation keys or the JSON report shape. Requirements: PHP 8.2 to 8.6 (PHP 8.6 needs Laravel 13; Laravel 12 supports PHP up to 8.5), Laravel 12 or 13.

1. `composer require itsjustvita/laravel-bfsg:^3.2.0`. No migration is needed.
2. Re-run your accessibility checks. For most applications nothing in your code or config has to change.

What could matter:

- **Fewer errors on Alpine, Vue, Livewire and Flux pages in server HTML.** In plain `bfsg:check`, the middleware, `Bfsg::analyze()` and the MCP tools, an attribute or text that a script binds (`:aria-label`, `x-bind:id`, `v-bind:alt`, `x-text`, `v-html`, `wire:text`, `<template x-for>` and the like) now counts as present, and a Flux `ui-label` or `ui-legend` names its control or fieldset (the inputs of a `ui-otp` are named too). Findings such as `forms.control_missing_label`, `images.missing_alt` and `links.missing_name` disappear for such elements, and scores rise. Check CI thresholds that sit right at the line. Use `bfsg:check --browser` for the rendered truth.
- **A binding that evaluates to nothing is not seen in server HTML.** A `:aria-label` that is empty at runtime passes the static check. `--browser` finds it.
- **Programmatic browser analysis needs `'rendered' => true`.** If your code renders a page with `BrowserAnalyzer` and passes the HTML to `Bfsg::analyze()`, add the option (`Bfsg::analyze($html, ['url' => $url, 'fragment' => false, 'rendered' => true])`); without it the bindings still left in that DOM count as present. `bfsg:check --browser` does this for you.
- **`--min-score`, `--as` and `--output` need a value.** Given without one (also `'--min-score' => null` in `Artisan::call()`, or an unset shell variable), they exit 2; before, they were silently ignored and a gate could be switched off by accident.
- **`bfsg:history` marks partial runs.** Reports stored from 3.2 on record the analyzers that ran (`metadata.analyzers`). Runs with `--only` or `--except` are marked in the `--trend` table, and the trend compares only runs with the same analyzers. Reports stored before 3.2 count as full runs. A test that compares the exact stored `metadata` array needs the new `analyzers` key.
- **Custom analyzers.** `BaseAnalyzer` gained the protected methods `nameMissing()`, `authoredNameMissing()`, `attributeMissing()`, `valueIsBound()` and `hasBoundContent()`. A subclass that declares a method of the same name must rename it. `InProcessFetcher::get()` gained an optional fourth parameter (`$accept`); a subclass that overrides `get()` must add it.
- **HTML answered for a stylesheet URL.** A page that a server answers instead of a stylesheet (a soft 404) used to be inlined as CSS. It is now a fetch warning and counts as a missing stylesheet, so contrast results on such pages are approximate and carry the notice `contrast.stylesheets_missing`.
- **Other findings that change.** German new-window hints ("öffnet sich in neuem Fenster") are recognised, short Chinese, Japanese and Korean link texts, headings and titles are not reported as too short, and `lang` values with extension subtags are valid.

## From 3.1.1 to 3.1.2

3.1.2 has no breaking changes to the PHP API, config keys, env vars, MCP tool names, violation keys or the JSON report shape. Requirements are unchanged.

1. `composer require itsjustvita/laravel-bfsg:^3.1.2`. No migration is needed.
2. Re-run your accessibility checks. Nothing in your code or config has to change.

What could matter:

- **Some findings disappear.** Collapsed `aria-controls` triggers, key/value tables, clickable items of tabs, listboxes and menus, `aria-modal="false"`, `aria-disabled` links, text that is not rendered (`video`, `audio`, `canvas`, `iframe` fallbacks) and a few more false positives are no longer reported, so scores can rise slightly. Check CI thresholds that sit right at the line.
- **A few findings can appear where 3.1.1 was wrong.** A link or control named through `aria-labelledby` now takes the referenced element's `aria-label` or image `alt`, so name checks such as `links.non_descriptive` judge that name. A page with `<base href>` gets its stylesheets from the right URL (the Angular default `<base href="/">` with `styles.css`), so contrast findings that were hidden behind a stylesheet that failed to load can show up. A `<title>` the parser moved into the body is judged like any title (`page_title.generic_title` instead of `page_title.missing_title`).
- **`bfsg:history` exit codes.** An unknown option or a stray argument exits 2 (it used to exit 1), like `bfsg:check`. Scripts that test for exit code 1 on invalid invocations need to test for 2.
- **`--days` and `--limit` take at most 6 digits.** A longer value is an invalid option and exits 2.
- **`bfsg:check --auth` prompts on stderr.** The interactive e-mail and password prompts moved from stdout to stderr. A test of your own that answers them with `expectsQuestion()` no longer sees them; pass `--email` and `--password`, or set `BFSG_AUTH_EMAIL` and `BFSG_AUTH_PASSWORD`.
- **`ignored_paths`.** An entry with a leading slash (`/admin/*`) now matches. The pattern `/*` ignores every path (it used to match only the homepage); remove it if you did not mean that.

## From 3.1.0 to 3.1.1

3.1.1 has no breaking changes to the PHP API, config keys, env vars, command options, MCP tool names, violation keys or the JSON report shape. Requirements are unchanged. What changes is a handful of severities and counts; check CI thresholds that are close to the line.

1. `composer require itsjustvita/laravel-bfsg:^3.1.1`. No migration is needed.
2. Re-run your accessibility checks. Nothing in your code or config has to change (see "Config" below for the optional items, and "PHP API" if you subclass `FocusAnalyzer`).

### Severity and count changes you will see

- **Pages with a stylesheet the analysis did not see.** Pages analysed through the middleware or `Bfsg::analyze()` (they only see the HTML), and `bfsg:check` pages with cross-origin or unloaded stylesheets, now get one Notice, `contrast.stylesheets_missing`. Their `contrast.insufficient` failures are Warnings tagged `approximate` instead of Errors, because the stylesheet that may fix the colours was never read. Nothing to do; if you want definite contrast results, run `bfsg:check <url>`, which inlines same-origin stylesheets. If CI fails on `error` only, such pages stop failing on contrast; fail on `warning` to keep them in. Web-font stylesheets (Google Fonts, Bunny Fonts, Adobe Fonts, cdnfonts; see `bfsg.fetch.font_stylesheet_hosts`) do not count.
- **Middleware.** The middleware sees the HTML only, so every page that links a stylesheet (every Vite page) has the `contrast.stylesheets_missing` Notice. A page with that notice and nothing else gets no `BFSG: N violations` log line and no `X-BFSG-Violations` header; with other findings the notice is counted with them. Reports stored with `bfsg.reporting.save_to_database` keep it, so their totals include it.
- **`@layer`, `@supports`, visually hidden text, unsupported selectors.** Cascade layers and `@supports` conditions are evaluated, text hidden with `sr-only` / `visually-hidden` (skip links excepted) is not measured, and rules behind selectors the parser cannot evaluate give Notices or Warnings instead of definite results; rules that cannot match anything on the page (a class or attribute no element has, `:disabled` without a disabled element) are ignored. Expect some false Errors to disappear and a few Notices (`contrast.unverifiable`) or approximate Warnings to appear. Nothing to do.
- **`focus.outline_removed`** reports only focusable elements; `tabindex="-1"` targets are a Notice; `outline-style`, `outline-width` and `outline-color` longhands count as an indicator. Fewer findings.
- **`input_purpose.invalid_autocomplete`** is an Error only on personal-data fields (including `type="email"` and `type="tel"`) and a best-practice Notice otherwise; `false`, `true`, `none`, `nope` and `disabled` are treated exactly like `off` on every field (no `invalid_autocomplete`; on a personal-data field the `autocomplete_off_on_personal_field` Notice); hidden inputs are skipped. Some Errors become Notices, some disappear.
- **`links.non_descriptive`**: the pagination words "next", "previous", "prev", "weiter", "zurück" and "vor" in a navigation or on `rel="next"` / `rel="prev"` links are the Notice `links.non_descriptive_in_context` instead of a Warning. Nothing to do.
- **`aria.hidden_focusable`** on an element that is only possibly hidden is a Warning tagged `approximate` instead of an Error.
- A wrapping `<label>` names only its labelled control, and a `<label for>` can name a button; a few name findings on buttons and controls change accordingly.

### Commands and fetching

- `bfsg:history --cleanup --url=...` now deletes only the reports of that URL. If you relied on `--url` being ignored, drop it to clean everything.
- `bfsg:history --cleanup --trend` exits 2 (it used to ignore `--trend`).
- MCP `analyze_url` and `generate_report` return an error when the page redirects to the login page. The error names the login URL; use `bfsg:check --allow-login-page` if you really want the login page analysed.
- The page and stylesheet size caps count decoded bytes (gzip); a response that expands beyond the cap is refused as if it had been sent that large. Nothing to do.
- Invalid `@layer` blocks are dropped like browsers do, and `<link rel="stylesheet" disabled>` is ignored. The commands are registered outside the console, so `Artisan::call()` works from web requests.
- `bfsg:check --browser` does not load the `@import` rules of a stylesheet yet; a same-origin import gives `contrast.stylesheets_missing` there. A plain `bfsg:check` loads it.

### PHP API

- The protected method `uncoveredElementExists()` of the focus analyzer was replaced by `FocusAnalyzer::uncoveredSeverity()`, which returns the severity (or null) instead of a bool. A subclass that overrides the old method must move its logic to the new one; the public API is unchanged.

### Config

New keys `bfsg.authentication.email`, `bfsg.authentication.password` and `bfsg.authentication.token` (env `BFSG_AUTH_EMAIL`, `BFSG_AUTH_PASSWORD`, `BFSG_AUTH_TOKEN`, default `null`) make the credentials for `bfsg:check --auth` survive `config:cache`. Nothing to do unless you published `config/bfsg.php` and run `config:cache`: add the three keys under `authentication` by hand (the config is merged shallowly):

```php
// config/bfsg.php
return [
    // ...
    'authentication' => [
        'default_login_url' => '/login',
        'email' => env('BFSG_AUTH_EMAIL'),
        'password' => env('BFSG_AUTH_PASSWORD'),
        'token' => env('BFSG_AUTH_TOKEN'),
    ],
];
```

New key `bfsg.fetch.font_stylesheet_hosts` (default `fonts.googleapis.com`, `fonts.bunny.net`, `use.typekit.net`, `fonts.cdnfonts.com`): web-font stylesheets on these hosts are not loaded and do not count as missing. A published `config/bfsg.php` without the key gets the defaults; add it under `fetch` only to change the list (`[]` treats them like any other origin).

The new `contrast.stylesheets_missing` message is in `lang/en` and `lang/de`; if you published the translations, re-publish them or add the key.

## From 3.0 to 3.1

3.1 has no breaking changes to the PHP API, config keys, env vars, command options, MCP tool names or the JSON report shape. Requirements are unchanged (PHP 8.2 to 8.5, Laravel 12 or 13, `laravel/mcp` `^0.6.4 || ^1.0`). What changes is what the analyzers report and how the commands behave; check your CI thresholds, which may see different counts and scores.

1. `composer require itsjustvita/laravel-bfsg:^3.1`. No migration is needed.
2. If you published `config/bfsg.php`, add the new keys under `mcp` by hand if you want them (see "Config" below); the config is merged shallowly, so env variables alone have no effect.
3. Re-run your accessibility checks and re-baseline any score threshold (`--min-score`).

### Contrast findings

- **Fewer, grouped findings.** `contrast.insufficient` and `contrast.unverifiable` are grouped by colour signature, one finding per group. The finding points at the first element; `meta.occurrences` holds the total and `meta.selectors` up to 20 further elements. The CLI and HTML reports show only the first element, so read the JSON report if you need the others. Code that counts `contrast.insufficient` findings as a number of elements must read `meta.occurrences`.
- **Uncertain is never a definite Error.** A failing estimate with an unknown colour (image, gradient, unresolvable colour function or custom property) is a Warning tagged `approximate`; an unknown font size is an Error only below 3:1, a Warning below 4.5:1. If your CI fails on `error` only, some previous errors are now warnings, and a few results that were wrongly exact are now correctly uncertain.
- **New `contrast.unverifiable` (Notice).** Text over an image, gradient or unparsed colour whose estimate passes. Notices do not affect `--fail-on=error|warning` or `isAccessible()`, but they do count in the score. Verify these places with a browser-based tool.
- **New findings** where element-level custom properties were ignored before (Tailwind v3, Bootstrap 5.3, Filament), and for text that is only `aria-hidden` (it is visible, so it is measured).
- **Fewer findings** for inactive controls (disabled controls, `fieldset[disabled]`, `[aria-disabled="true"]`, labels of disabled controls), for dark-mode and other preference media rules (evaluated against the default preferences), for viewport rules that used to hide elements (they never hide now) and for large text recognised through `var()`, `calc()` and `clamp()`.
- `opacity: 0` skips the text only when the zero is certain and unconditional.
- `meta.approximate` of `contrast.insufficient` mirrors the `approximate` tag, and `meta.large` may be `null` (unknown size). Consumers of the JSON report that expect a boolean must accept `null`.

### Commands

- `bfsg:history` exits **2** (was 1) for a missing table, a database error and `--trend` without `--url`, and 2 for an invalid `--days` or `--limit`. Update scripts that test for exit code 1.
- `bfsg:history --url` and MCP `get_history` normalise the URL (lowercase scheme and host, default port dropped, query and fragment removed). **Rows stored before 3.1 with an uppercase host or a default port no longer match such filters**; filter with the normalised form of what was stored, or let new runs accumulate.
- `bfsg:check` prints page text on one line (newlines collapse to a space, also in `--detailed` snippets) and strips control characters; output the application writes outside the response while it is rendered in-process is discarded and reported as a warning on stderr.

### Fetching and the MCP server

- **Global `Http` configuration no longer applies.** `Http::globalOptions()`, `globalMiddleware()`, `globalRequestMiddleware()` and `globalResponseMiddleware()` (for example a `proxy` or `verify` option set in a service provider) are ignored by every request the package makes, `bfsg:check` included. Use `fetch.verify_ssl` and `bfsg.mcp.verify_ssl` for TLS, and the standard proxy environment variables where a proxy is needed.
- **MCP fetches are refused in proxied environments.** While `bfsg.mcp.allowed_hosts` is `null` or empty, `analyze_url` and `generate_report` fail when a proxy is in effect (`HTTPS_PROXY`, `http_proxy`, `ALL_PROXY`, … unless `NO_PROXY` covers the host), because address pinning cannot be enforced through a proxy. Set `bfsg.mcp.allow_proxy` to `true` to allow it. `bfsg:check` is not affected. Fetch warnings are not shown to MCP clients in 3.1.
- `analyze_html` rejects HTML larger than 5 MiB. A failing tool now returns an error instead of ending the server.

### Config

For a published `config/bfsg.php`, add the new keys under `mcp` (setting only the env variable has no effect with a published file):

```php
// config/bfsg.php
return [
    // ...
    'mcp' => [
        'allowed_hosts' => null,
        'verify_ssl' => true,
        'allow_proxy' => env('BFSG_MCP_ALLOW_PROXY', false),   // allow guarded fetches through a proxy
        'boost' => env('BFSG_MCP_BOOST', true),                // false: keep the tools out of Laravel Boost's MCP server
    ],
];
```

Everything else in the config is unchanged. The new `report.fetch_warnings.*` and `contrast.unverifiable` messages are in `lang/en` and `lang/de`; if you published the translations, re-publish them or add the keys.

### Known gaps

The warning for very deeply nested markup is not shown in reports yet, and `bfsg:check --browser` inlines stylesheets with the old reading of `not (…)` and preference media. `dd()`, `exit` and `fwrite(STDOUT)` in an in-process page cannot be captured. The first two gaps are planned for 3.2.

## From 2.x to 3.0

3.0 is a rewrite of the package's core: typed results instead of nested arrays, one analyzer registry for every entry point, localized messages, a reworked analyzer set, and a `bfsg:check` command with CI-friendly exit codes. Plan for about an hour for a typical application; most of it is updating code that reads violation arrays and CI scripts that call the commands.

Requirements are unchanged: PHP 8.2+, Laravel 12 or 13.

### Checklist

1. `composer require itsjustvita/laravel-bfsg:^3.0` (and `composer require laravel/mcp` if you use the MCP server).
2. If you published the migrations in 2.x, re-publish them (`php artisan vendor:publish --tag=bfsg-migrations --force`) or delete your copy of `create_bfsg_tables.php` (section 8). Re-publishing also copies the 3.0 upgrade migrations; that is harmless, they only add what is missing.
3. `php artisan migrate`.
4. Re-publish or merge the config if you published it (`php artisan vendor:publish --tag=bfsg-config --force`, then re-apply your changes).
5. Delete published views and translations you did not change (`resources/views/vendor/bfsg`, `lang/vendor/bfsg`), re-publish the ones you did change and re-apply your edits.
6. Update code that reads analysis results (section 1), CI scripts (section 4) and Blade usage of the image component (section 9).

### 1. `Bfsg::analyze()` returns an `AnalysisResult`

Findings are `Violation` objects instead of arrays, grouped by analyzer.

Before (2.x):

<!-- docs: v2 -->
```php
use ItsJustVita\LaravelBfsg\Facades\Bfsg;

$violations = Bfsg::analyze($html);

foreach ($violations as $category => $issues) {
    foreach ($issues as $issue) {
        echo $issue['type'].' '.$issue['rule'].': '.$issue['message'];   // "error WCAG 1.1.1: …"
    }
}
```

After (3.0):

<!-- docs: run -->
```php
use ItsJustVita\LaravelBfsg\Facades\Bfsg;

$result = Bfsg::analyze('<main><img src="hero.jpg"></main>');

foreach ($result->byAnalyzer() as $analyzer => $violations) {
    foreach ($violations as $violation) {
        echo $violation->severity->value.' '.$violation->rule.' '.$violation->key.': '.$violation->message().PHP_EOL;
    }
}

$array = $result->toArray();   // ['analyzers' => […], 'summary' => […], 'violations' => ['images' => [[…]]]]
```

Keys of a violation array (`$violation->toArray()`, the JSON report):

| 2.x | 3.0 |
|---|---|
| `type` | `severity` (`error`, `warning`, `notice`; `critical` no longer exists and counts as `error`) |
| `rule` (`WCAG 1.1.1`) | `rule` (`1.1.1`, no prefix; exactly one criterion, `null` for non-WCAG findings) |
| | new: `id` (stable fingerprint), `analyzer`, `key` (`images.missing_alt`), `related`, `tags`, `selector`, `snippet`, `params`, `meta` |
| `element`, `message`, `suggestion`, `auto_fixable` | unchanged names; messages are translated and reworded (section 7) |
| `count`, `stats` | removed: every finding points at one element; count with `$result->count()`, `countBySeverity()` |
| `src`, `href`, `content`, `name`, `linkText` | removed; the values an analyzer keeps are in `params` or `meta` |
| `fix_example` | removed |

The report shape (`bfsg:check --format=json`, MCP) is documented in the [README](README.md#reports-and-score).

### 2. `getViolations()` is gone; `isAccessible()` ignores notices

Before (2.x):

<!-- docs: v2 -->
```php
use ItsJustVita\LaravelBfsg\Facades\Bfsg;

if (! Bfsg::isAccessible($html)) {
    $violations = Bfsg::getViolations();
}
```

After (3.0):

<!-- docs: run -->
```php
use ItsJustVita\LaravelBfsg\Facades\Bfsg;

$result = Bfsg::analyze('<main><img src="hero.jpg"></main>');

if (! $result->isAccessible()) {
    $violations = $result->all();
}
```

`isAccessible()` is `true` when there is no error and no warning; notices (best practices, AAA) no longer make a page "not accessible". The analyzer object holds no state between calls.

### 3. Custom analyzers implement `Contracts\Analyzer` and are registered with `Bfsg::register()`

2.x had no registration API for the main registry; analyzers were duck-typed objects with `analyze(DOMDocument $dom): array` returning `['issues' => [...]]`, and only the browser analyzer accepted extra ones.

Before (2.x):

<!-- docs: v2 -->
```php
use ItsJustVita\LaravelBfsg\BrowserAnalyzer;

class MarqueeAnalyzer
{
    public function analyze(\DOMDocument $dom): array
    {
        $issues = [];

        foreach ($dom->getElementsByTagName('marquee') as $marquee) {
            $issues[] = ['type' => 'error', 'rule' => 'WCAG 2.2.2', 'element' => 'marquee', 'message' => 'Moving content'];
        }

        return ['issues' => $issues];
    }
}

(new BrowserAnalyzer)->addAnalyzer(new MarqueeAnalyzer);
```

After (3.0), in a service provider's `boot()`:

<!-- docs: run -->
```php
namespace App\Bfsg;

use ItsJustVita\LaravelBfsg\Analyzers\BaseAnalyzer;
use ItsJustVita\LaravelBfsg\Facades\Bfsg;
use ItsJustVita\LaravelBfsg\Severity;

class LegacyMarqueeAnalyzer extends BaseAnalyzer
{
    protected string $key = 'legacy_marquee';

    protected function inspect(): void
    {
        foreach ($this->queryVisible('//marquee') as $element) {
            $this->report('moving_content', Severity::Error, '2.2.2', $element);
        }
    }
}

Bfsg::register('legacy_marquee', LegacyMarqueeAnalyzer::class);
```

The analyzer then runs in `bfsg:check`, the middleware, MCP and `Bfsg::analyze()`. Its messages come from `lang/vendor/bfsg/<locale>/violations.php` (`'legacy_marquee' => ['moving_content' => ['message' => …, 'suggestion' => …]]`); see [Custom analyzers](README.md#custom-analyzers).

### 4. Commands: `bfsg:analyze` removed, exit codes, `--fail-on`, `--insecure`, pure JSON

| 2.x | 3.0 |
|---|---|
| `bfsg:analyze <url> --browser` | `bfsg:check <url> --browser` |
| `bfsg:analyze <url>` | `bfsg:check <url>` |
| `--verify-ssl=false` (the default: certificates were **not** verified) | certificates are verified; `--insecure` turns it off for one run (only for hosts you control) |
| exit 1 on any finding (notices included) and on every error | `0` threshold met, `1` threshold exceeded, `2` operational error |
| no threshold options | `--fail-on=error` (default), `warning`, `notice`, `none`; `--min-score=` |
| `--format=json` mixed status lines into stdout | stdout carries only the report for `json` and `markdown`; status lines go to stderr |
| `--format=html` / `pdf` wrote to `storage/app/bfsg-reports` | the same by default (`bfsg.reporting.output_path`), or `--output=<file>` |
| an unknown `--format` fell back to the CLI output; unknown options exited 1 | unknown options, formats, analyzers and invalid values exit 2 with the reason; so do option combinations that would be ignored |
| a JSON answer or a download was analyzed as a page | non-HTML answers (JSON, downloads) exit 2 |
| pages of any size were loaded | fetched pages larger than 5 MiB are aborted while loading (exit 2; `--browser` pages are not capped) |
| `--guard` was sent as a login form field | `--guard` selects the guard for the new `--as=<user>` |
| `--jwt` was sent as `Authorization: JWT …` | sent as `Authorization: Bearer …` |

Before (2.x), a CI step:

<!-- docs: v2 -->
```bash
php artisan bfsg:analyze https://staging.example.com --browser --verify-ssl=false
php artisan bfsg:check https://staging.example.com --format=json > report.json || true
```

After (3.0):

```bash
php artisan bfsg:check https://staging.example.com --browser
php artisan bfsg:check https://staging.example.com --insecure --format=json --fail-on=none > report.json
```

Use `--insecure` only for hosts you control with self-signed certificates: with it, credentials and tokens are sent without verifying the server.

Paths are rendered in-process now (`php artisan bfsg:check /pricing`), so CI jobs that started a web server only for the check can drop it. The `.test`/`server.php` detour of 2.x is gone.

### 5. Configuration

Re-publish the config (`php artisan vendor:publish --tag=bfsg-config --force`) and re-apply your changes, or edit your published file:

| Key | Change |
|---|---|
| `auto_fix` (`BFSG_AUTO_FIX`) | removed (it never did anything) |
| `reporting.enabled`, `reporting.email` (`BFSG_REPORTING`, `BFSG_REPORT_EMAIL`) | removed |
| `authentication.sanctum_enabled` | removed; use `--sanctum` |
| `authentication.timeout` | moved to `fetch.timeout` (`BFSG_FETCH_TIMEOUT`) |
| `compliance_level` | `AA` (default) or `AAA`; it now sets the contrast thresholds (2.x only stored it with the report) |
| `locale` | new (`BFSG_LOCALE`) |
| `scoring.weights` | new |
| `fetch.*` | new: `timeout`, `verify_ssl` (`BFSG_VERIFY_SSL`), `user_agent`, `inline_stylesheets` (`BFSG_INLINE_CSS`), `max_stylesheets`, `max_stylesheet_bytes` |
| `reporting.output_path` | new |
| `mcp.allowed_hosts`, `mcp.verify_ssl` | new |
| `middleware.log_channel` | new |
| `middleware.ignored_paths` | new defaults: `livewire/*`, `telescope/*`, `horizon/*`, `reset-password/*`, `password/reset/*` |

A config file published from 2.x keeps its old `middleware.ignored_paths`. Add at least `reset-password/*` and `password/reset/*`: Laravel's password reset links carry the reset token in the path, and the middleware would otherwise log and store those URLs.

```php
return [
    'middleware' => [
        'ignored_paths' => [
            'admin/*',
            'api/*',
            '_debugbar/*',
            'livewire/*',
            'telescope/*',
            'horizon/*',
            'reset-password/*',
            'password/reset/*',
        ],
    ],
];
```

### 6. MCP: `laravel/mcp` is optional, tools are `snake_case`

`laravel/mcp` is no longer installed with the package. Install it (`composer require laravel/mcp`; `^0.6.4` and `^1.0` are supported); without it, `bfsg:mcp-server` is not registered.

The tools are named `analyze_html`, `analyze_url`, `check_contrast`, `list_analyzers`, `get_history`, `get_report` and `generate_report` (2.x exposed them as `analyze-html`, …). Update tool allow-lists in your MCP client. Further changes: `analyze_url` and `generate_report` fetch any public host while `bfsg.mcp.allowed_hosts` is empty; a list replaces that default, so only the listed hosts are fetched (an internal staging host must be listed, and so must every public host the tools should still reach). Listed hosts are trusted as they are, without the private-network check and address pinning, so list only hosts whose DNS you control. An invalid or untranslated `locale` argument is a tool error before anything is fetched. The `verify_ssl` tool argument is gone (`bfsg.mcp.verify_ssl`), `generate_report` returns `summary` instead of `stats`, and `list_analyzers` returns `rules` as an array (was `wcag_rules`, a string).

### 7. Messages are localized and reworded

Every message and suggestion is a translation (`lang/en`, `lang/de`); the wording changed throughout. Code, tests or dashboards that matched message text must match the `key` instead:

Before (2.x):

<!-- docs: v2 -->
```php
$missingAlt = array_filter($violations['images'] ?? [], fn ($issue) => str_contains($issue['message'], 'alt'));
```

After (3.0):

<!-- docs: run -->
```php
use ItsJustVita\LaravelBfsg\Facades\Bfsg;
use ItsJustVita\LaravelBfsg\Violation;

$result = Bfsg::analyze('<main><img src="hero.jpg"></main>');
$missingAlt = array_filter($result->forAnalyzer('images'), fn (Violation $violation) => $violation->key === 'images.missing_alt');
```

The locale is `bfsg.locale`, else `app.locale`. Several checks were removed, added, re-rated or re-scoped (see the CHANGELOG), so expect different findings and counts on the same page.

### 8. Database: run `php artisan migrate`

Two migrations upgrade the 2.x tables in place and keep your data:

- `bfsg_violations` gets `key`, `fingerprint` and `context` (selector, snippet, params, meta, related criteria, tags).
- `bfsg_reports.url` becomes a text column (URLs up to 2048 characters) with an indexed `url_hash`; existing rows get their hash.

Published copies of the package migrations keep their file names, so the published and the package copy never run twice.

If you published the migrations in 2.x, re-publish them with `php artisan vendor:publish --tag=bfsg-migrations --force`, or delete your copy of `create_bfsg_tables.php`. Your 2.x copy has the same name as the package copy and takes its place, so every fresh database (CI, `RefreshDatabase` tests, a new machine) gets the 2.x tables from it, after both upgrade migrations have already run and found no table. 3.0 ships an undated `upgrade_bfsg_tables` migration that sorts after `create_bfsg_tables` and adds whatever is still missing, so such databases end up with the 3.0 schema anyway, but your repository should not keep the 2.x schema. Re-publishing is safe on existing databases: `create_bfsg_tables` is already recorded there and does not run again.

Rows written by 2.x keep a `null` key and fingerprint, and their `critical` severities stay as they were. Scores are computed differently (section 12), so 2.x and 3.0 scores of the same page are not comparable. `bfsg:check --save` and `bfsg:history` exit with the `migrate` hint until the migrations have run.

### 9. Blade component: `<x-bfsg-accessible-image>`, boolean `decorative`

The tag is `<x-bfsg-accessible-image>`. The 2.x README documented `<x-bfsg::accessible-image>`, which does not resolve to the component class; the registered tag was already `<x-bfsg-accessible-image>`. The component changed:

- A missing or empty `alt` throws an `InvalidArgumentException` unless the image is decorative; 2.x rendered `alt=""` silently.
- `decorative` must be a boolean binding: `decorative="false"` is the non-empty string `"false"`, which PHP treats as `true`, so in 2.x it made the image decorative.
- Decorative images render `alt="" aria-hidden="true"` instead of `role="presentation"`, and cannot have a caption.
- It renders a bare `<img>`. The wrapper is a plain `<figure>` without the `bfsg-image` class and appears only with `caption`. Every attribute you pass, `class` included, goes on the `<img>` (2.x put `class` on the figure, merged with `bfsg-image`), so CSS that targets `.bfsg-image` no longer matches.
- `loading="lazy"` is no longer added by default.

Before (2.x):

<!-- docs: v2 -->
```blade
<x-bfsg::accessible-image src="/img/logo.svg" alt="Company logo" decorative="false" />
<x-bfsg::accessible-image src="/img/divider.svg" decorative="true" />
```

After (3.0):

```blade
<x-bfsg-accessible-image src="/img/logo.svg" alt="Company logo" />
<x-bfsg-accessible-image src="/img/divider.svg" :decorative="true" />
```

If you published the component view (`resources/views/vendor/bfsg/components/accessible-image.blade.php`), delete it or re-publish it.

### 10. Namespaces: `Services\*` is gone, `BrowserAnalyzer` and `ReportGenerator` changed

| 2.x | 3.0 |
|---|---|
| `ItsJustVita\LaravelBfsg\Services\HtmlLoader::load($html)` | `ItsJustVita\LaravelBfsg\Dom\HtmlDocument::fromHtml($html)` |
| `ItsJustVita\LaravelBfsg\Services\CssParser` | `ItsJustVita\LaravelBfsg\Css\CssParser`, colours in `Css\Color` |
| `ItsJustVita\LaravelBfsg\Services\AuthenticatedHttpClient` | `ItsJustVita\LaravelBfsg\Http\AuthenticatedHttpClient` (rewritten: `loginWithForm()`, `loginWithJson()`, `loginWithSanctum()`, `withBearer()`, `withJwt()`, `withApiKey()`, `withHeaders()`, `withSessionCookie()`, `withVerifySsl()`) |
| `ItsJustVita\LaravelBfsg\BrowserAnalyzer::analyzeUrl($url)` | `ItsJustVita\LaravelBfsg\Browser\BrowserAnalyzer::render($url, $options)` returns the HTML; analyze it with `Bfsg::analyze()` |
| `new ReportGenerator($url, $violations)`, `setFormat()`, `generate()`, `saveToFile()`, `getStats()` | `new ReportGenerator($result, $locale)`, `format()`, `render()`, `saveTo($path)`, `summary()`, `score()`, `grade()` |
| analyzers: `analyze(DOMDocument $dom): array` | `analyze(HtmlDocument $document): array` returning `list<Violation>` |

`Http\AuthenticatedHttpClient` binds credentials to one origin: `withSessionCookie()` sets a host-only cookie of its origin that is no longer in the Guzzle cookie jar or `cookies()`, and `withBearer()`, `withJwt()`, `withApiKey()` and `withHeaders()` take an optional `$origin` (default: the requested URL). A redirect to another host, another port or from `https` to `http` drops them.

Before (2.x):

<!-- docs: v2 -->
```php
use ItsJustVita\LaravelBfsg\Facades\Bfsg;
use ItsJustVita\LaravelBfsg\Reports\ReportGenerator;

$report = new ReportGenerator($url, Bfsg::analyze($html));
$path = $report->setFormat('html')->saveToFile();
$stats = $report->getStats();
```

After (3.0):

<!-- docs: run -->
```php
use ItsJustVita\LaravelBfsg\Facades\Bfsg;
use ItsJustVita\LaravelBfsg\Reports\ReportGenerator;

$report = new ReportGenerator(Bfsg::analyze('<main><img src="hero.jpg"></main>', ['url' => 'https://example.com/']));
$html = $report->format('html')->render();
$summary = $report->summary();   // total, errors, warnings, notices, score, grade, accessible
```

### 11. Middleware: analysis after the response, count-only logs

The middleware is registered under the alias `bfsg` (2.x had no alias). It now analyzes in `terminate()`, after the response was sent, so pages are no longer slowed down; with `app.debug` on it still analyzes before sending to set `X-BFSG-Violations`. The log line carries the counts per severity instead of every violation, on `bfsg.middleware.log_channel`. It skips XHR, Livewire and Inertia requests, stores every analyzed page (clean ones too) when `bfsg.reporting.save_to_database` is on, and logs and stores URLs without their query string.

Before (2.x), `app/Http/Kernel.php`:

<!-- docs: v2 -->
```php
use Illuminate\Foundation\Http\Kernel as HttpKernel;

class Kernel extends HttpKernel
{
    protected $routeMiddleware = [
        'accessible' => \ItsJustVita\LaravelBfsg\Middleware\CheckAccessibility::class,
    ];
}
```

After (3.0), `routes/web.php`:

```php
use Illuminate\Support\Facades\Route;

Route::middleware('bfsg')->group(function () {
    Route::view('/', 'welcome');
});
```

The middleware stays inactive until `BFSG_MIDDLEWARE_ENABLED=true`. If your log alerts parse the old log context, switch them to the `errors`, `warnings` and `notices` counts.

### 12. Score and grade

`score = max(0, round(100 − Σ weight))` with configurable weights (`bfsg.scoring.weights`, default error 5, warning 2, notice 0.5; 2.x truncated instead of rounding and weighted `critical` 10). The grade is capped: any error means at most B, five or more errors at most D. Together with the reworked analyzers, scores move; compare 3.0 scores only with 3.0 scores.

### 13. Things that are easy to miss

- **In-process checks and `auth.basic`.** Pages of your application are rendered in-process; credentials in the URL are not passed to them. A route behind `auth.basic` answers 401 (exit 2): check it with `--as=<user>` instead of `https://user:pass@…`.
- **Credentials in the URL** of a remote page become a `Basic` header for that origin, also for the login of `--auth`/`--sanctum`. They cannot be combined with `--bearer`, `--jwt`, `--api-key-header=Authorization` or a login that returns a bearer token (exit 2).
- **`--sanctum` with an absolute `--login-url`** on another origin than the checked page exits 2: Sanctum logs in on the checked site and uses only the path of the login URL.
- **`--browser`** cannot be combined with authentication options, `--insecure`, `--allow-login-page` or `--login-url` (exit 2): the browser does not share them.
- **Published translations** from 2.x contain the old flat messages; delete `lang/vendor/bfsg` or re-publish it (`--tag=bfsg-lang --force`).
- **Installing a development version** of 3.x needs the constraint `3.x-dev` (the `main` branch).
