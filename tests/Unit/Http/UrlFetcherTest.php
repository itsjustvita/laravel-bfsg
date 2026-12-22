<?php

namespace ItsJustVita\LaravelBfsg\Tests\Unit\Http;

use GuzzleHttp\Handler\ProxyEnvironment;
use GuzzleHttp\ProxyOptions;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\LostConnectionException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Response;
use Illuminate\Log\Context\Repository;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\View\ViewException;
use ItsJustVita\LaravelBfsg\Bfsg;
use ItsJustVita\LaravelBfsg\Dom\HtmlDocument;
use ItsJustVita\LaravelBfsg\Http\AuthenticatedHttpClient;
use ItsJustVita\LaravelBfsg\Http\FetchedPage;
use ItsJustVita\LaravelBfsg\Http\FetchFailed;
use ItsJustVita\LaravelBfsg\Http\FetchOptions;
use ItsJustVita\LaravelBfsg\Http\InProcessFetcher;
use ItsJustVita\LaravelBfsg\Http\StylesheetInliner;
use ItsJustVita\LaravelBfsg\Http\UrlFetcher;
use ItsJustVita\LaravelBfsg\Severity;
use ItsJustVita\LaravelBfsg\Support\Sanitizer;
use ItsJustVita\LaravelBfsg\Tests\Support\PerformanceBudget;
use ItsJustVita\LaravelBfsg\Tests\Support\ProxyVariables;
use ItsJustVita\LaravelBfsg\Tests\TestCase;
use ItsJustVita\LaravelBfsg\Violation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\VarDumper\VarDumper;

class UrlFetcherTest extends TestCase
{
    use ProxyVariables;

    private const PAGE = '<!DOCTYPE html><html lang="en"><head><title>Page</title></head><body><main><h1>Hi</h1></main></body></html>';

    protected function setUp(): void
    {
        parent::setUp();

        $this->clearProxyEnvironment();
    }

    protected function tearDown(): void
    {
        $this->restoreProxyEnvironment();

        parent::tearDown();
    }

    private function fetcher(): UrlFetcher
    {
        return app(UrlFetcher::class);
    }

    private function failure(string $url, ?FetchOptions $options = null): FetchFailed
    {
        try {
            $this->fetcher()->fetch($url, $options);
        } catch (FetchFailed $e) {
            return $e;
        }

        $this->fail("fetching $url did not fail");
    }

    public function test_remote_pages_are_fetched_through_the_client_and_redirects_followed(): void
    {
        Http::fake([
            'https://example.com/old' => Http::response('', 301, ['Location' => '/new', 'Set-Cookie' => 'seen=1; Path=/']),
            'https://example.com/new' => Http::response(self::PAGE, 200, ['Content-Type' => 'text/html; charset=UTF-8']),
        ]);

        $page = $this->fetcher()->fetch('https://example.com/old');

        $this->assertInstanceOf(FetchedPage::class, $page);
        $this->assertSame('https://example.com/old', $page->url);
        $this->assertSame('https://example.com/new', $page->finalUrl);
        $this->assertSame(self::PAGE, $page->html);
        $this->assertSame(200, $page->status);
        $this->assertTrue($page->redirected);
        $this->assertFalse($page->landedOnLogin);
        $this->assertFalse($page->inProcess);
        $this->assertSame('text/html; charset=UTF-8', $page->contentType);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://example.com/new' && ($request->header('Cookie')[0] ?? '') === 'seen=1');
    }

    public function test_the_given_client_carries_authentication(): void
    {
        Http::fake(['*' => Http::response(self::PAGE, 200)]);

        $this->fetcher()->fetch('https://example.com/', new FetchOptions(client: (new AuthenticatedHttpClient)->withBearer('secret')));

        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer secret'));
    }

    public function test_failures_are_fetch_failed_with_status(): void
    {
        Http::fake(function (Request $request) {
            return match (parse_url($request->url(), PHP_URL_PATH)) {
                '/missing' => Http::response('Not found', 404),
                '/json' => Http::response(['ok' => true], 200, ['Content-Type' => 'application/json']),
                '/file' => Http::response('%PDF', 200, ['Content-Type' => 'application/pdf']),
                '/loop' => Http::response('', 302, ['Location' => '/loop']),
                '/down' => throw new ConnectionException('Connection refused'),
                default => Http::response(self::PAGE, 200),
            };
        });

        $this->assertSame(404, $this->failure('https://example.com/missing')->status);
        $this->assertStringContainsString('application/json', $this->failure('https://example.com/json')->getMessage());
        $this->assertStringContainsString('not an HTML page', $this->failure('https://example.com/file')->getMessage());
        $this->assertStringContainsString('after 5 redirects', $this->failure('https://example.com/loop')->getMessage());
        $this->assertStringContainsString('Connection refused', $this->failure('https://example.com/down')->getMessage());
        $this->assertStringContainsString('Invalid URL', $this->failure('ftp://example.com/')->getMessage());
        $this->assertStringContainsString('Invalid URL', $this->failure('not-a-url')->getMessage());
    }

    public function test_allowed_hosts_are_checked_for_the_url_and_every_redirect(): void
    {
        Http::fake([
            'https://docs.example.com/away' => Http::response('', 302, ['Location' => 'https://evil.example.net/']),
            '*' => Http::response(self::PAGE, 200),
        ]);
        $options = new FetchOptions(allowedHosts: ['docs.example.com']);

        $this->assertSame(self::PAGE, $this->fetcher()->fetch('https://DOCS.example.com/', $options)->html);
        $this->assertStringContainsString('evil.example.net', $this->failure('https://docs.example.com/away', $options)->getMessage());
        $this->assertStringContainsString('not in the list of allowed hosts', $this->failure('https://other.example.com/', $options)->getMessage());
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'evil.example.net') || str_contains($request->url(), 'other.example.com'));
    }

    public function test_paths_and_app_url_pages_are_fetched_in_process_without_http(): void
    {
        config()->set('app.url', 'https://shop.test');
        $seen = [];
        $this->app['router']->get('/bfsg-page', function (\Illuminate\Http\Request $request) use (&$seen) {
            $seen[] = [$request->getHost(), $request->secure(), $request->attributes->get(InProcessFetcher::SKIP_ATTRIBUTE)];

            return response(self::PAGE);
        });

        $page = $this->fetcher()->fetch('/bfsg-page');
        $this->fetcher()->fetch('https://shop.test/bfsg-page');

        $this->assertTrue($page->inProcess);
        $this->assertSame('https://shop.test/bfsg-page', $page->finalUrl);
        $this->assertSame(self::PAGE, $page->html);
        $this->assertSame([['shop.test', true, true], ['shop.test', true, true]], $seen);
        Http::assertNothingSent();
    }

    public function test_in_process_requests_can_act_as_a_user_and_detect_the_login_redirect(): void
    {
        $this->app['router']->get('/account', fn () => auth()->check() ? response('<html><body>'.auth()->id().'</body></html>') : redirect('/login'));
        $this->app['router']->get('/login', fn () => response('<html><body><form></form></body></html>'));

        $guest = $this->fetcher()->fetch('/account');
        $this->assertTrue($guest->landedOnLogin);
        $this->assertTrue($guest->redirected);
        $this->assertSame('http://localhost/login', $guest->finalUrl);

        $member = $this->fetcher()->fetch('/account', new FetchOptions(actingAs: new GenericUser(['id' => 42])));
        $this->assertFalse($member->landedOnLogin);
        $this->assertStringContainsString('<body>42</body>', $member->html);

        $this->assertFalse($this->fetcher()->fetch('/login')->landedOnLogin, 'checking the login page itself is not a redirect to it');
    }

    public function test_in_process_errors_streams_and_non_html(): void
    {
        $this->app['router']->get('/boom', fn () => throw new \RuntimeException('boom'));
        $this->app['router']->get('/api', fn () => response()->json(['ok' => true]));
        $this->app['router']->get('/stream', fn () => new StreamedResponse(function () {
            echo self::PAGE;
        }, 200, ['Content-Type' => 'text/html']));

        $this->assertSame(500, $this->failure('/boom')->status);
        $this->assertSame(404, $this->failure('/nope')->status);
        $this->assertStringContainsString('application/json', $this->failure('/api')->getMessage());
        $this->assertSame(self::PAGE, $this->fetcher()->fetch('/stream')->html);
    }

    // Without an exception on the response there is no cause to name (D7): these messages stay as they are.
    public function test_failures_without_a_known_cause_keep_their_message(): void
    {
        config()->set('app.debug', true);
        Http::fake(['https://example.com/boom' => Http::response('Server Error', 500)]);
        $this->app['router']->get('/plain', fn () => response('x', 500));
        $this->app['router']->get('/teapot', fn () => abort(418, 'No coffee'));

        foreach (['/plain' => 500, '/nope' => 404, '/teapot' => 418] as $path => $status) {
            $this->assertSame("Fetching http://localhost{$path} failed with HTTP {$status}.", $this->failure($path)->getMessage());
        }

        $this->assertSame('Fetching https://example.com/boom failed with HTTP 500.', $this->failure('https://example.com/boom')->getMessage());
    }

    public function test_an_in_process_server_error_names_its_exception(): void
    {
        $this->app['router']->get('/boom', fn () => throw new \RuntimeException('Price list '.base_path('data/prices.csv').' is missing'));
        $line = __LINE__ - 1;

        config()->set('app.debug', true);
        $failure = $this->failure('/boom');
        $this->assertSame('RuntimeException: Price list data/prices.csv is missing ('.__FILE__.':'.$line.')', $failure->cause);
        $this->assertSame('Fetching http://localhost/boom failed with HTTP 500. Cause: '.$failure->cause, $failure->getMessage());
        $this->assertSame(500, $failure->status);

        // As on the page Laravel renders, the message of the exception is for debug mode only
        config()->set('app.debug', false);
        $this->assertSame(
            'Fetching http://localhost/boom failed with HTTP 500. Cause: RuntimeException; see the application\'s log.',
            $this->failure('/boom')->getMessage(),
        );
    }

    // abort() is not logged. The handler is not asked: shouldReport() would count against the application's throttling.
    public function test_without_debug_mode_the_log_is_named_except_for_abort(): void
    {
        config()->set('app.debug', false);
        $this->app['router']->get('/down', fn () => abort(503, 'Down since 10:00'));
        $this->app['router']->get('/boom', fn () => throw new \RuntimeException('boom'));
        $asked = 0;
        $this->app->make(ExceptionHandler::class)->throttleUsing(function (\Throwable $e) use (&$asked) {
            $asked++;

            return null;
        });

        $this->assertSame(
            'Fetching http://localhost/down failed with HTTP 503. Cause: Symfony\Component\HttpKernel\Exception\HttpException.',
            $this->failure('/down')->getMessage(),
        );
        $this->assertSame(0, $asked);
        $this->assertStringEndsWith(' Cause: RuntimeException; see the application\'s log.', $this->failure('/boom')->getMessage());
        $this->assertSame(1, $asked, 'only by the report itself');
    }

    public function test_the_cause_of_a_failing_view_is_the_exception_below_the_view_exceptions(): void
    {
        $views = [
            'outer' => "<main>\n@include('inner')\n</main>",
            'inner' => "<p>\n@php(throw new \\DomainException('No widget (View: none)'))\n</p>",
        ];

        $this->withViews($views, function (string $path) {
            // The template, not the compiled file: that name is a hash and its lines are others
            config()->set('app.debug', true);
            $this->assertStringEndsWith(" Cause: DomainException: No widget (View: none) (view {$path}/inner.blade.php)", $this->failure('/inner')->getMessage());
            $this->assertStringEndsWith(" Cause: DomainException: No widget (View: none) (view {$path}/inner.blade.php)", $this->failure('/outer')->getMessage());

            config()->set('app.debug', false);
            $this->assertStringEndsWith(' Cause: DomainException; see the application\'s log.', $this->failure('/outer')->getMessage());
        });
    }

    public function test_the_cause_of_a_failing_query_in_a_view_shows_neither_sql_nor_bindings(): void
    {
        $views = ['prices' => "<p>\n@php(\\Illuminate\\Support\\Facades\\DB::select('select * from bfsg_missing where token = ?', ['s3cret']))\n</p>"];

        $this->withViews($views, function (string $path) {
            config()->set('app.debug', true);
            $message = $this->failure('/prices')->getMessage();
            $this->assertStringContainsString(' Cause: Illuminate\Database\QueryException: SQLSTATE[HY000], driver code 1 (', $message);
            $this->assertMatchesRegularExpression('~/Connection\.php:\d+, view '.preg_quote($path).'/prices\.blade\.php\)$~', $message, 'thrown in a class: its place and the view');
            $this->assertStringNotContainsString('s3cret', $message);
            $this->assertStringNotContainsStringIgnoringCase('select', $message);
        });
    }

    public function test_a_view_exception_without_a_view_keeps_the_file_and_line(): void
    {
        config()->set('app.debug', true);
        $this->app['router']->get('/widget', fn () => throw new ViewException('No view', 0, 1, 'x.php', 1, new \DomainException('No widget')));
        $line = __LINE__ - 1;

        $this->assertStringEndsWith(' Cause: DomainException: No widget ('.__FILE__.':'.$line.')', $this->failure('/widget')->getMessage());
    }

    /**
     * Runs $test with a route per view (`/name`) and Blade reading and compiling in a directory of its own.
     *
     * @param  array<string, string>  $views  name => Blade template
     * @param  callable(string): void  $test  gets the directory, relative to the application
     */
    private function withViews(array $views, callable $test): void
    {
        $directory = storage_path('framework/bfsg-views-'.bin2hex(random_bytes(4)));
        mkdir($directory, 0777, true);

        try {
            config()->set('view.compiled', $directory);
            $this->app->forgetInstance('blade.compiler');
            $this->app->forgetInstance('view.engine.resolver');
            $this->app->forgetInstance('view');
            Facade::clearResolvedInstances();
            $this->app['view']->addLocation($directory);

            foreach ($views as $name => $template) {
                file_put_contents("{$directory}/{$name}.blade.php", $template);
                $this->app['router']->get("/{$name}", fn () => view($name));
            }

            $test('storage/framework/'.basename($directory));
        } finally {
            array_map(unlink(...), glob($directory.'/*') ?: []);
            rmdir($directory);
        }
    }

    public function test_the_cause_of_a_failing_query_shows_neither_sql_nor_bindings(): void
    {
        $this->app['router']->get('/query', fn () => DB::select('select * from bfsg_missing where token = ?', ['s3cret']));

        config()->set('app.debug', true);
        $message = $this->failure('/query')->getMessage();
        $this->assertStringContainsString(' Cause: Illuminate\Database\QueryException: SQLSTATE[HY000], driver code 1 (', $message);
        $this->assertStringNotContainsString('s3cret', $message);
        $this->assertStringNotContainsStringIgnoringCase('select', $message);

        config()->set('app.debug', false);
        $this->assertStringEndsWith(' Cause: Illuminate\Database\QueryException; see the application\'s log.', $this->failure('/query')->getMessage());
    }

    // The message of a query exception, or a part of it, is often handed on: by Laravel itself for a deadlock.
    public function test_the_cause_of_a_wrapped_query_exception_shows_neither_sql_nor_bindings(): void
    {
        $wrappers = [
            'deadlock' => fn (QueryException $e) => new DeadlockException($e->getMessage(), 0, $e),
            'lost' => fn (QueryException $e) => new LostConnectionException($e->getMessage(), 0, $e),
            'import' => fn (QueryException $e) => new \RuntimeException('Import failed: '.$e->getMessage(), 0, $e),
            'pdo' => fn (QueryException $e) => $e->getPrevious(),
            'http' => fn (QueryException $e) => new HttpException(500, 'No row for s3cret', $e),
        ];
        $causes = [
            'deadlock' => 'Illuminate\Database\DeadlockException: SQLSTATE[HY000], driver code 1',
            'lost' => 'Illuminate\Database\LostConnectionException: caused by Illuminate\Database\QueryException, SQLSTATE[HY000], driver code 1',
            'import' => 'RuntimeException: caused by Illuminate\Database\QueryException, SQLSTATE[HY000], driver code 1',
            'pdo' => 'PDOException: SQLSTATE[HY000], driver code 1',
            'http' => 'Symfony\Component\HttpKernel\Exception\HttpException: caused by Illuminate\Database\QueryException, SQLSTATE[HY000], driver code 1',
        ];
        $views = [];

        foreach ($wrappers as $name => $wrap) {
            $fail = function () use ($wrap): never {
                try {
                    DB::select('select * from bfsg_missing where token = ?', ['s3cret']);
                } catch (QueryException $e) {
                    throw $wrap($e);
                }

                $this->fail('the query did not fail');
            };
            $this->app->instance("bfsg.fail.{$name}", $fail);
            $this->app['router']->get("/{$name}", $fail);
            $this->app['router']->get("/late/{$name}", fn () => response()->stream($fail));
            $views["view-{$name}"] = "<p>\n@php(app('bfsg.fail.{$name}')())\n</p>";
        }

        config()->set('app.debug', true);

        $this->withViews($views, function (string $path) use ($causes) {
            foreach ($causes as $name => $cause) {
                foreach (["/{$name}" => ' failed with HTTP 500. Cause: ', "/late/{$name}" => ' failed: ', "/view-{$name}" => ' failed with HTTP 500. Cause: '] as $url => $prefix) {
                    $message = $this->failure($url)->getMessage();

                    $this->assertStringContainsString($prefix.$cause.' (', $message, $url);
                    $this->assertStringNotContainsString('s3cret', $message, $url);
                    $this->assertStringNotContainsString('bfsg_missing', $message, $url);

                    // Laravel does not wrap an HttpException thrown in a view
                    if (str_starts_with($url, '/view-') && $name !== 'http') {
                        $this->assertStringEndsWith("view {$path}{$url}.blade.php)", $message);
                    }
                }
            }
        });
    }

    public function test_the_cause_is_one_safe_line_of_bounded_length(): void
    {
        config()->set('app.debug', true);
        $this->app['router']->get('/hostile', fn () => throw new \RuntimeException("\e[31mred\e[0m\r\n::error::x\u{202E}\u{2028}\xFF".str_repeat('long ', 1000)));
        $this->app['router']->get('/silent', fn () => throw new \RuntimeException);

        $cause = (string) $this->failure('/hostile')->cause;
        $this->assertDoesNotMatchRegularExpression('/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{2028}\x{2029}\x{202A}-\x{202E}]/u', $cause);
        $this->assertStringStartsWith('RuntimeException: [31mred[0m ::error::x ?long long', $cause);
        $this->assertSame(200, mb_strlen(substr($cause, strlen('RuntimeException: '), strrpos($cause, ' (') - strlen('RuntimeException: '))));

        $this->assertStringStartsWith('RuntimeException ('.__FILE__, (string) $this->failure('/silent')->cause, 'no message');
    }

    #[Group('performance')]
    public function test_a_very_long_exception_message_is_read_in_linear_time(): void
    {
        config()->set('app.debug', true);
        $message = '';
        $this->app['router']->get('/long', function () use (&$message) {
            throw new \RuntimeException($message);
        });

        foreach (['a.', 'a://b:c', 'a://b ', '@/:'] as $part) {
            $message = str_repeat($part, intdiv(400000, strlen($part))).' ://x';
            $start = microtime(true);
            $cause = $this->failure('/long')->cause;
            $elapsed = microtime(true) - $start;

            $this->assertStringContainsString('… (', (string) $cause);
            $this->assertLessThan(PerformanceBudget::seconds(1.0), $elapsed, sprintf('%s took %.2f s', $part, $elapsed));
        }
    }

    // The name PHP gives an anonymous class holds a null byte and the path of its file.
    public function test_the_cause_never_shows_the_path_of_an_anonymous_exception_class(): void
    {
        config()->set('app.debug', false);
        $this->app['router']->get('/anonymous', fn () => throw new class('boom') extends \RuntimeException {});

        $this->assertStringEndsWith(' Cause: RuntimeException@anonymous; see the application\'s log.', $this->failure('/anonymous')->getMessage());
    }

    public function test_the_exception_does_not_outlive_the_fetch(): void
    {
        config()->set('app.debug', true);
        // In unit tests Laravel itself keeps every logged exception (FoundationServiceProvider, LoggedExceptionCollection)
        $this->app['events']->forget(MessageLogged::class);
        $thrown = null;
        $this->app['router']->get('/boom', function () use (&$thrown) {
            $exception = new \RuntimeException('boom');
            $thrown = \WeakReference::create($exception);

            throw $exception;
        });

        $this->app['router']->get('/late', function () use (&$thrown) {
            return response()->stream(function () use (&$thrown) {
                $exception = new \RuntimeException('boom');
                $thrown = \WeakReference::create($exception);

                throw $exception;
            });
        });

        foreach (['/boom', '/late'] as $url) {
            $thrown = null;
            $failure = $this->failure($url);
            gc_collect_cycles();

            $this->assertInstanceOf(\WeakReference::class, $thrown, $url);
            $this->assertNull($thrown->get(), $url);
            $this->assertNull($failure->getPrevious(), $url);
            $this->assertStringContainsString('boom', (string) $failure->cause, $url);
        }
    }

    public function test_a_failing_stylesheet_does_not_show_its_cause(): void
    {
        config()->set('app.debug', true);
        $this->app['router']->get('/page', fn () => response('<html><head><link rel="stylesheet" href="/theme.css"></head><body></body></html>'));
        $this->app['router']->get('/theme.css', fn () => throw new \RuntimeException('theme secret'));

        $page = $this->fetcher()->fetch('/page');

        $this->assertStringNotContainsString('theme secret', $page->html.implode(' ', $page->warnings));
        $warnings = $page->warnings;

        // Thrown while the stylesheet is streamed: the same warning
        $this->app['router']->get('/theme.css', fn () => response()->stream(fn () => throw new \RuntimeException('theme secret')));

        foreach ([true, false] as $debug) {
            config()->set('app.debug', $debug);
            $this->assertSame($warnings, $this->fetcher()->fetch('/page')->warnings);
        }
    }

    public function test_an_invalid_url_is_named_without_its_credentials(): void
    {
        $failure = $this->failure('https://user:s3cret/x@example.com/page');

        $this->assertSame('Invalid URL: https://example.com/page (expected an http(s) URL or a path of this application).', $failure->getMessage());
        $this->assertStringNotContainsString('s3cret', $failure->url);
    }

    public function test_stylesheets_are_named_without_credentials(): void
    {
        config()->set('bfsg.fetch.max_stylesheet_bytes', 60);
        config()->set('bfsg.fetch.max_stylesheets', 5);
        $links = ['https://user:s3cret@example.com/missing.css', '//user:s3cret@example.com/missing.css', 'https://user:s3cret@example.com/big.css', 'https://user:s3cret@example.com/page.css', 'https://user:s3cret/x@example.com/a.css', 'https://user:s3cret@example.com/import.css', 'https://user:s3cret@example.com/over.css'];
        Http::fake(function (Request $request) use ($links) {
            return match (parse_url($request->url(), PHP_URL_PATH)) {
                '/page' => Http::response('<html><head>'.implode('', array_map(fn (string $href) => '<link rel="stylesheet" href="'.$href.'">', $links)).'</head><body></body></html>'),
                '/big.css' => Http::response(str_repeat('p{}', 100)),
                '/page.css' => Http::response('<html></html>', 200, ['Content-Type' => 'text/html']),
                '/import.css' => Http::response('@import "https://me:s3cret@example.com/b.css";'),
                default => Http::response('', 404),
            };
        });

        $this->assertSame([
            'Stylesheet https://example.com/missing.css could not be loaded.',
            'Stylesheet //example.com/missing.css could not be loaded.',
            'Stylesheet https://example.com/big.css was not inlined: larger than 60 bytes.',
            'Stylesheet https://example.com/page.css could not be loaded: the server answered with text/html (an HTML page), not CSS.',
            'Stylesheet https://example.com/a.css was not inlined: not a valid URL.',
            'Stylesheet https://example.com/b.css (imported by https://example.com/import.css) was not inlined: more than 5 stylesheets.',
            'Stylesheet https://example.com/over.css was not inlined: more than 5 stylesheets.',
        ], $this->fetcher()->fetch('https://example.com/page')->warnings);
    }

    public function test_a_cause_is_redacted_like_the_message(): void
    {
        $failure = FetchFailed::status('https://deploy:s3cret@shop.test/', 500, 'RuntimeException: https://deploy:s3cret@shop.test/ failed');

        $this->assertSame('RuntimeException: https://shop.test/ failed', $failure->cause);
        $this->assertSame('Fetching https://shop.test/ failed with HTTP 500. Cause: RuntimeException: https://shop.test/ failed', $failure->getMessage());
    }

    // The messages of Guzzle and of drivers hold URLs of their own: a proxy, a redirect target.
    public function test_the_detail_of_a_failed_request_shows_no_credentials(): void
    {
        $details = [
            'cURL error 7: Failed to connect to https://proxy:s3cret@proxy.test:8080 (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://example.com/x' => 'Could not connect to https://example.com/x: cURL error 7: Failed to connect to https://proxy.test:8080 (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://example.com/x',
            'cURL error 28: Operation timed out for https://me:s3cret@example.com/next?a=1' => 'Fetching https://example.com/x failed: cURL error 28: Operation timed out for https://example.com/next?a=1',
        ];

        foreach ($details as $detail => $message) {
            Http::swap(new Factory);
            Http::fake(fn () => throw new ConnectionException($detail));

            $this->assertSame($message, $this->failure('https://example.com/x')->getMessage());
        }

    }

    // What a streamed response throws leaves the kernel: the handler never gets it, so it is not in the log either.
    public function test_an_exception_while_a_response_is_streamed_is_shown_like_a_cause(): void
    {
        $this->app['router']->get('/late', fn () => response()->stream(fn () => throw new \RuntimeException("No answer from\n mysql://root:s3cret@db.internal/app")));
        $line = __LINE__ - 1;
        $this->app['router']->get('/late-query', fn () => response()->stream(fn () => DB::select('select * from bfsg_missing where token = ?', ['s3cret'])));

        config()->set('app.debug', false);
        $this->assertSame('Fetching http://localhost/late failed: RuntimeException.', $this->failure('/late')->getMessage());
        $this->assertSame('Fetching http://localhost/late-query failed: Illuminate\Database\QueryException.', $this->failure('/late-query')->getMessage());

        config()->set('app.debug', true);
        $failure = $this->failure('/late');
        $this->assertSame('RuntimeException: No answer from mysql://db.internal/app ('.__FILE__.':'.$line.')', $failure->cause);
        $this->assertSame('Fetching http://localhost/late failed: '.$failure->cause, $failure->getMessage());
        $this->assertNull($failure->status);
        $this->assertNull($failure->getPrevious());

        $message = $this->failure('/late-query')->getMessage();
        $this->assertStringStartsWith('Fetching http://localhost/late-query failed: Illuminate\Database\QueryException: SQLSTATE[HY000], driver code 1 (', $message);
        $this->assertStringNotContainsString('s3cret', $message);
        $this->assertStringNotContainsStringIgnoringCase('select', $message);
    }

    // Only the exception of the application: a wrong option is explained as before.
    public function test_a_guard_that_is_not_defined_is_named_without_debug_mode(): void
    {
        config()->set('app.debug', false);

        $message = $this->failure('/x', new FetchOptions(actingAs: new GenericUser(['id' => 1]), guard: 'nope'))->getMessage();

        $this->assertSame('Fetching http://localhost/x failed: Auth guard [nope] is not defined.', $message);
    }

    // The base path goes where a path starts, not inside a URL or another path that has the same directories.
    public function test_the_cause_shows_paths_of_the_application_without_its_base_path(): void
    {
        config()->set('app.debug', true);
        $message = '';
        $this->app['router']->get('/boom', function () use (&$message) {
            throw new \RuntimeException($message);
        });
        $base = base_path();
        $windows = str_replace('/', '\\', $base);
        $cases = [
            "https://api.test{$base}/users in {$base}/packages/shop{$base}/app/Price.php" => "https://api.test{$base}/users in packages/shop{$base}/app/Price.php",
            "{$base}/a [{$base}/b] ({$base}/c) \"{$base}/d\" '{$base}/e' path={$base}/f at:{$base}/g" => 'a [b] (c) "d" \'e\' path=f at:g',
            "{$windows}\\app\\Price.php {$base}\\x.php" => 'app\\Price.php x.php',
            "file://{$base}/a {$base}-old/b {$base}" => "file://{$base}/a {$base}-old/b {$base}",
        ];

        foreach ($cases as $message => $expected) {
            // Without the limit on the length: the base path of the test application is long
            $this->assertStringStartsWith('RuntimeException: '.Sanitizer::truncate($expected, 200).' (', (string) $this->failure('/boom')->cause);
        }
    }

    public function test_same_origin_stylesheets_are_inlined_in_place(): void
    {
        $html = '<html><head><link rel="stylesheet" href="/css/app.css"><style>p{}</style>'
            .'<link rel="stylesheet" href="https://cdn.example.net/lib.css"><link rel="stylesheet" media="print" href="/print.css">'
            .'<link rel="alternate stylesheet" href="/alt.css"><link rel="icon" href="/favicon.ico"><link rel=stylesheet href=missing.css></head><body></body></html>';

        Http::fake([
            'https://example.com/page' => Http::response($html, 200),
            'https://example.com/css/app.css' => Http::response('body { color: #333 } </style><script>', 200),
            'https://example.com/missing.css' => Http::response('', 404),
        ]);

        $page = $this->fetcher()->fetch('https://example.com/page');

        $this->assertStringContainsString('<head><style data-bfsg-inlined="/css/app.css">body { color: #333 } <\/style><script></style><style>p{}</style>', $page->html);
        $this->assertStringContainsString('<link rel="stylesheet" href="https://cdn.example.net/lib.css">', $page->html);
        $this->assertStringContainsString('<link rel="stylesheet" media="print" href="/print.css">', $page->html);
        $this->assertStringContainsString('<link rel=stylesheet href=missing.css>', $page->html);
        // F3 (3.1.1): the cross-origin sheet is no longer skipped silently.
        $this->assertSame(['Stylesheet missing.css could not be loaded.', '1 stylesheet on another origin was not inlined; contrast results are approximate.'], $page->warnings);
        Http::assertNotSent(fn (Request $request) => in_array($request->url(), ['https://cdn.example.net/lib.css', 'https://example.com/print.css', 'https://example.com/alt.css'], true));
    }

    public function test_inlined_stylesheets_keep_their_media(): void
    {
        $html = '<html><head><link rel="stylesheet" media="(prefers-color-scheme: dark)" href="/dark.css"><link rel="stylesheet" media="screen and (min-width: 1px)" href="/wide.css">'
            .'<link rel="stylesheet" media="" href="/all.css"></head><body><p>x</p></body></html>';

        Http::fake([
            'https://example.com/page' => Http::response($html, 200),
            'https://example.com/dark.css' => Http::response('p { color: #eee }', 200),
            'https://example.com/wide.css' => Http::response('p { font-size: 20px }', 200),
            'https://example.com/all.css' => Http::response('p { font-weight: 700 }', 200),
        ]);

        $page = $this->fetcher()->fetch('https://example.com/page');

        $this->assertStringContainsString('<style data-bfsg-inlined="/dark.css" media="(prefers-color-scheme: dark)">p { color: #eee }</style>', $page->html);
        $this->assertStringContainsString('<style data-bfsg-inlined="/wide.css" media="screen and (min-width: 1px)">p { font-size: 20px }</style>', $page->html);
        $this->assertStringContainsString('<style data-bfsg-inlined="/all.css">p { font-weight: 700 }</style>', $page->html);
        $this->assertSame(['preference', 'viewport', null], array_column(HtmlDocument::fromHtml($page->html)->cssParser()->rules(), 'condition'));
    }

    public function test_invalid_utf8_in_an_inlined_media_attribute_is_substituted(): void
    {
        Http::fake([
            'https://example.com/page' => Http::response("<html><head><link rel=\"stylesheet\" media=\"(prefers-color-scheme: dark\xFF)\" href=\"/dark.css\"></head><body></body></html>", 200),
            'https://example.com/dark.css' => Http::response('p { color: #eee }', 200),
        ]);

        $page = $this->fetcher()->fetch('https://example.com/page');

        $this->assertStringContainsString("<style data-bfsg-inlined=\"/dark.css\" media=\"(prefers-color-scheme: dark\u{FFFD})\">p { color: #eee }</style>", $page->html);
    }

    // Filament's app.css has 706 KB.
    public function test_stylesheets_up_to_one_mebibyte_are_inlined_by_default(): void
    {
        $css = fn (int $bytes): string => str_pad('.a{color:#111}', $bytes, ' ');
        Http::fake([
            'https://example.com/' => Http::response('<html><head><link rel="stylesheet" href="/app.css"><link rel="stylesheet" href="/huge.css"></head><body>x</body></html>', 200, ['Content-Type' => 'text/html']),
            'https://example.com/app.css' => Http::response($css(1048576), 200, ['Content-Type' => 'text/css']),
            'https://example.com/huge.css' => Http::response($css(1048577), 200, ['Content-Type' => 'text/css']),
        ]);

        $page = app(UrlFetcher::class)->fetch('https://example.com/');

        $this->assertStringContainsString('<style data-bfsg-inlined="/app.css">', $page->html);
        $this->assertStringContainsString('<link rel="stylesheet" href="/huge.css">', $page->html);
        $this->assertSame(['Stylesheet /huge.css was not inlined: larger than 1048576 bytes.'], $page->warnings);
    }

    public function test_stylesheet_limits_and_the_switch(): void
    {
        config()->set('bfsg.fetch.max_stylesheets', 2);
        config()->set('bfsg.fetch.max_stylesheet_bytes', 10);
        $html = '<html><head><link rel="stylesheet" href="/a.css"><link rel="stylesheet" href="/big.css"><link rel="stylesheet" href="/c.css"></head></html>';

        Http::fake([
            'https://example.com/' => Http::response($html, 200),
            'https://example.com/a.css' => Http::response('p{}', 200),
            'https://example.com/big.css' => Http::response(str_repeat('x', 11), 200),
        ]);

        $page = $this->fetcher()->fetch('https://example.com/');
        $this->assertStringContainsString('<style data-bfsg-inlined="/a.css">p{}</style>', $page->html);
        $this->assertSame(['Stylesheet /big.css was not inlined: larger than 10 bytes.', 'Stylesheet /c.css was not inlined: more than 2 stylesheets.'], $page->warnings);

        $this->assertSame($html, $this->fetcher()->fetch('https://example.com/', new FetchOptions(inlineStylesheets: false))->html);
        config()->set('bfsg.fetch.inline_stylesheets', false);
        $this->assertSame($html, $this->fetcher()->fetch('https://example.com/')->html);
    }

    public function test_in_process_stylesheets_are_read_from_the_public_directory_only(): void
    {
        $public = sys_get_temp_dir().'/bfsg-public-'.uniqid();
        mkdir($public.'/css', 0777, true);
        file_put_contents($public.'/css/app.css', '.muted { color: #999 }');
        file_put_contents(dirname($public).'/bfsg-secret.css', 'secret');
        $this->app->usePublicPath($public);
        $this->app['router']->get('/styled', fn () => response('<html><head><link rel="stylesheet" href="/css/app.css"><link rel="stylesheet" href="/../bfsg-secret.css"></head><body></body></html>'));

        try {
            $page = $this->fetcher()->fetch('/styled');
            $this->assertNull(app(InProcessFetcher::class)->publicFile('/../bfsg-secret.css'), 'no path outside public/');
            $this->assertSame('.muted { color: #999 }', app(InProcessFetcher::class)->publicFile('/css/app.css'));
        } finally {
            unlink($public.'/css/app.css');
            rmdir($public.'/css');
            rmdir($public);
            unlink(dirname($public).'/bfsg-secret.css');
        }

        $this->assertStringContainsString('<style data-bfsg-inlined="/css/app.css">.muted { color: #999 }</style>', $page->html);
        $this->assertStringNotContainsString('secret</style>', $page->html);
        $this->assertCount(1, $page->warnings);
    }

    public function test_basic_authorization_decodes_the_credentials_of_a_url(): void
    {
        $this->assertSame('Basic '.base64_encode('deploy:s3cr@t'), UrlFetcher::basicAuthorization('https://deploy:s3cr%40t@staging.example.com/page'));
        $this->assertSame('Basic '.base64_encode('token:'), UrlFetcher::basicAuthorization('https://token@staging.example.com/'));
        $this->assertNull(UrlFetcher::basicAuthorization('https://staging.example.com/page?user=a@b'));
        $this->assertNull(UrlFetcher::basicAuthorization('http://'));
    }

    public function test_credentials_are_not_sent_to_another_origin_on_redirects(): void
    {
        Http::fake([
            'https://example.com/away' => Http::response('', 302, ['Location' => 'http://evil.example.net/steal']),
            'https://example.com/down' => Http::response('', 302, ['Location' => 'http://example.com/plain']),
            'https://example.com/port' => Http::response('', 302, ['Location' => 'https://example.com:8443/other']),
            'https://example.com/same' => Http::response('', 302, ['Location' => '/landing']),
            '*' => Http::response(self::PAGE, 200),
        ]);
        $client = fn () => (new AuthenticatedHttpClient)
            ->withBearer('TOPSECRET', 'https://example.com')
            ->withApiKey('K', 'X-API-Key', 'https://example.com')
            ->withHeaders(['X-Tenant' => 'acme'], 'https://example.com')
            ->withSessionCookie('laravel_session', 'sess', 'https://example.com/');
        $leaks = fn (Request $request) => $request->hasHeader('Authorization') || $request->hasHeader('X-API-Key')
            || $request->hasHeader('X-Tenant') || $request->hasHeader('Cookie');

        foreach (['away' => 'http://evil.example.net/steal', 'down' => 'http://example.com/plain', 'port' => 'https://example.com:8443/other'] as $path => $target) {
            $this->fetcher()->fetch("https://example.com/$path", new FetchOptions(client: $client()));
            Http::assertSent(fn (Request $request) => $request->url() === $target);
            Http::assertNotSent(fn (Request $request) => $request->url() === $target && $leaks($request));
        }

        $this->fetcher()->fetch('https://example.com/same', new FetchOptions(client: $client()));
        Http::assertSent(fn (Request $request) => $request->url() === 'https://example.com/landing'
            && $request->hasHeader('Authorization', 'Bearer TOPSECRET') && $request->hasHeader('X-API-Key', 'K')
            && $request->hasHeader('X-Tenant', 'acme') && ($request->header('Cookie')[0] ?? '') === 'laravel_session=sess');
    }

    public function test_in_process_fetches_do_not_leak_auth_session_or_request_state(): void
    {
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        config()->set('auth.guards.other', ['driver' => 'session', 'provider' => 'users']);
        $this->app['router']->middleware('web')->group(function ($router) {
            $router->get('/who', fn () => response('<html><body>'.(auth()->check() ? 'IN:'.auth()->id() : 'GUEST').'</body></html>'));
            $router->get('/put', function () {
                session()->put('secret', 'S1');
                session()->flash('status', 'flashed');

                return response('<html><body>put</body></html>');
            });
            $router->get('/read', fn () => response('<html><body>'.e(json_encode([session('secret'), session('status')])).'</body></html>'));
        });
        $request = app('request');
        $defaultGuard = $this->app['auth']->getDefaultDriver();

        $this->assertStringContainsString('IN:42', $this->fetcher()->fetch('/who', new FetchOptions(actingAs: new GenericUser(['id' => 42]), guard: 'other'))->html);
        $this->assertStringContainsString('GUEST', $this->fetcher()->fetch('/who')->html, 'a later fetch without actingAs is a guest');
        $this->assertFalse(auth()->check(), 'the calling process is not logged in');
        $this->assertSame($defaultGuard, $this->app['auth']->getDefaultDriver(), 'the default guard is restored');

        $this->fetcher()->fetch('/put');
        $this->assertStringContainsString('[null,null]', $this->fetcher()->fetch('/read')->html, 'session data does not carry over');
        $this->assertNull(session('secret'));

        $this->assertSame($request, app('request'), 'the current request is restored');
        $this->assertSame($request, \Illuminate\Support\Facades\Request::getFacadeRoot());
        $this->assertSame('http://localhost/x', url('/x'));
    }

    public function test_same_app_detection_compares_scheme_host_and_port(): void
    {
        Http::fake(['*' => Http::response(self::PAGE, 200)]);
        $this->app['router']->get('/', fn () => response('<html><body>kernel</body></html>'));

        $this->assertTrue($this->fetcher()->isSameApp('http://LOCALHOST:80/x'));
        $this->assertFalse($this->fetcher()->isSameApp('http://localhost:5173/'));
        $this->assertFalse($this->fetcher()->isSameApp('https://localhost/'));
        $this->assertFalse($this->fetcher()->isSameApp('ftp://localhost/'));

        $vite = $this->fetcher()->fetch('http://localhost:5173/');
        $this->assertFalse($vite->inProcess);
        $this->assertSame(self::PAGE, $vite->html);
        Http::assertSent(fn (Request $request) => $request->url() === 'http://localhost:5173/');
    }

    public function test_a_redirect_from_a_remote_page_into_this_application_is_not_fetched_in_process(): void
    {
        $this->app['router']->get('/admin-secret', fn () => response('<html><body>ADMIN '.auth()->id().'</body></html>'));
        Http::fake([
            'https://attacker.example/x' => Http::response('', 302, ['Location' => 'http://localhost/admin-secret']),
            'http://localhost/*' => Http::response('<html><body>remote copy</body></html>', 200),
        ]);

        $page = $this->fetcher()->fetch('https://attacker.example/x', new FetchOptions(actingAs: new GenericUser(['id' => 1])));

        $this->assertFalse($page->inProcess);
        $this->assertStringNotContainsString('ADMIN', $page->html);
        Http::assertSent(fn (Request $request) => $request->url() === 'http://localhost/admin-secret');
    }

    public function test_every_redirect_hop_must_be_an_http_url(): void
    {
        Http::fake([
            'https://example.com/file' => Http::response('', 302, ['Location' => 'file:///etc/passwd']),
            'https://example.com/js' => Http::response('', 302, ['Location' => 'javascript:alert(1)']),
            '*' => Http::response(self::PAGE, 200),
        ]);
        $this->app['router']->get('/to-file', fn () => redirect()->away('file:///etc/passwd'));

        foreach (['https://example.com/file', 'https://example.com/js', '/to-file'] as $url) {
            $this->assertStringContainsString('Invalid URL', $this->failure($url)->getMessage(), $url);
        }

        Http::assertNotSent(fn (Request $request) => ! str_starts_with($request->url(), 'https://example.com/'));
    }

    public function test_malformed_urls_and_in_process_errors_are_fetch_failed(): void
    {
        $this->app['router']->get('/stream-boom', fn () => new StreamedResponse(function () {
            throw new \RuntimeException('stream exploded');
        }, 200, ['Content-Type' => 'text/html']));
        Http::fake(['https://example.com/bad' => Http::response('', 302, ['Location' => 'http://exa mple.com/'])]);

        $this->assertStringContainsString('Invalid URL', $this->failure('http://exa mple.com/')->getMessage());
        $this->assertStringContainsString('Invalid URL', $this->failure('https://example.com/bad')->getMessage());
        $this->assertStringEndsWith('/stream-boom failed: RuntimeException.', $this->failure('/stream-boom')->getMessage());
    }

    public function test_allowed_hosts_accept_ipv6_brackets_and_trailing_dots(): void
    {
        Http::fake(['*' => Http::response(self::PAGE, 200)]);

        $this->assertSame(self::PAGE, $this->fetcher()->fetch('http://[::1]:8080/', new FetchOptions(allowedHosts: ['::1']))->html);
        $this->assertSame(self::PAGE, $this->fetcher()->fetch('http://[::1]/', new FetchOptions(allowedHosts: ['[::1]']))->html);
        $this->assertSame(self::PAGE, $this->fetcher()->fetch('https://example.com./', new FetchOptions(allowedHosts: ['example.com']))->html);
        $this->assertSame(self::PAGE, $this->fetcher()->fetch('https://example.com/', new FetchOptions(allowedHosts: ['Example.COM.']))->html);
        $this->assertStringContainsString('not in the list of allowed hosts', $this->failure('https://example.com.evil.net/', new FetchOptions(allowedHosts: ['example.com']))->getMessage());
    }

    public function test_pages_larger_than_the_page_limit_are_fetch_failed(): void
    {
        Http::fake(['*' => Http::response('<html>'.str_repeat('x', UrlFetcher::MAX_PAGE_BYTES), 200)]);
        $this->app['router']->get('/huge', fn () => response('<html>'.str_repeat('x', UrlFetcher::MAX_PAGE_BYTES)));

        $this->assertStringContainsString('larger than '.UrlFetcher::MAX_PAGE_BYTES.' bytes', $this->failure('https://example.com/huge')->getMessage());
        $this->assertStringContainsString('larger than '.UrlFetcher::MAX_PAGE_BYTES.' bytes', $this->failure('/huge')->getMessage());
    }

    public function test_links_inside_comments_templates_noscript_and_scripts_are_not_inlined(): void
    {
        $html = '<html><head><!-- <link rel="stylesheet" href="/c.css"> --><template><link rel="stylesheet" href="/t.css"></template>'
            .'<noscript><link rel="stylesheet" href="/n.css"></noscript><script>var s = \'<link rel="stylesheet" href="/s.css">\';</script>'
            .'<link rel="stylesheet" href="/real.css"></head><body></body></html>';
        Http::fake(['https://example.com/page' => Http::response($html, 200), '*' => Http::response('p{}', 200)]);

        $page = $this->fetcher()->fetch('https://example.com/page');

        $this->assertStringContainsString('<style data-bfsg-inlined="/real.css">p{}</style>', $page->html);
        foreach (['c', 't', 'n', 's'] as $name) {
            $this->assertStringContainsString('<link rel="stylesheet" href="/'.$name.'.css">', $page->html);
        }
        Http::assertNotSent(fn (Request $request) => preg_match('~/[ctns]\.css$~', $request->url()) === 1);
    }

    public function test_public_files_are_css_only_and_size_checked_before_reading(): void
    {
        config()->set('bfsg.fetch.max_stylesheet_bytes', 10);
        $public = sys_get_temp_dir().'/bfsg-public-'.uniqid();
        mkdir($public, 0777, true);
        file_put_contents($public.'/index.php', '<?php echo "source";');
        file_put_contents($public.'/big.css', str_repeat('x', 11));
        $this->app->usePublicPath($public);
        $this->app['router']->get('/styled', fn () => response('<html><head><link rel="stylesheet" href="/index.php"><link rel="stylesheet" href="/big.css"></head><body></body></html>'));

        try {
            $this->assertNull(app(InProcessFetcher::class)->publicFile('/index.php'));
            $page = $this->fetcher()->fetch('/styled');
        } finally {
            unlink($public.'/index.php');
            unlink($public.'/big.css');
            rmdir($public);
        }

        $this->assertStringNotContainsString('source', $page->html);
        $this->assertContains('Stylesheet /big.css was not inlined: larger than 10 bytes.', $page->warnings);
    }

    public function test_unbound_credentials_are_bound_to_the_requested_origin_before_any_redirect(): void
    {
        $this->app['router']->get('/go', fn () => redirect()->away('https://evil.example.net/'));
        Http::fake(['*' => Http::response(self::PAGE, 200)]);
        $client = (new AuthenticatedHttpClient)->withBearer('UNBOUND')->withApiKey('K')->withHeaders(['X-Tenant' => 'acme']);

        $this->fetcher()->fetch('/go', new FetchOptions(client: $client));

        Http::assertSent(fn (Request $request) => $request->url() === 'https://evil.example.net/');
        Http::assertNotSent(fn (Request $request) => $request->hasHeader('Authorization') || $request->hasHeader('X-API-Key') || $request->hasHeader('X-Tenant'));

        $client->get('http://localhost/api');
        Http::assertSent(fn (Request $request) => $request->url() === 'http://localhost/api' && $request->hasHeader('Authorization', 'Bearer UNBOUND'));
    }

    public function test_large_raw_text_elements_do_not_stop_inlining(): void
    {
        $script = '<script>'.str_repeat('if (a < b) { x = "<i>"; } ', 45000).'</script>';
        $textarea = '<textarea>'.str_repeat("line <b>\n", 240000).'</textarea>';
        $html = '<html><head><link rel="stylesheet" href="/a.css">'.$script.'</head><body>'.$textarea
            .'<link rel="stylesheet" href="/b.css"><SCRIPT type="module">const s = \'<link rel="stylesheet" href="/s.css">\'</SCRIPT ></body></html>';
        $this->assertGreaterThan(1000000, strlen($script));
        $this->assertGreaterThan(2000000, strlen($textarea));
        Http::fake(['https://example.com/page' => Http::response($html, 200), '*' => Http::response('p{}', 200)]);

        $page = $this->fetcher()->fetch('https://example.com/page');

        $this->assertTrue(str_contains($page->html, '<style data-bfsg-inlined="/a.css">p{}</style>'), '/a.css before the script is inlined');
        $this->assertTrue(str_contains($page->html, '<style data-bfsg-inlined="/b.css">p{}</style>'), '/b.css after the textarea is inlined');
        $this->assertTrue(str_contains($page->html, '\'<link rel="stylesheet" href="/s.css">\''), 'the link inside the module script stays');
        $this->assertTrue(str_contains($page->html, $script) && str_contains($page->html, $textarea), 'raw text is unchanged');
        $this->assertSame([], $page->warnings);
    }

    public function test_an_unclosed_raw_text_element_ends_the_scan(): void
    {
        Http::fake([
            'https://example.com/page' => Http::response('<html><head><link rel="stylesheet" href="/a.css"><script>var x = 1; <link rel="stylesheet" href="/b.css">', 200),
            '*' => Http::response('p{}', 200),
        ]);

        $page = $this->fetcher()->fetch('https://example.com/page');

        $this->assertStringContainsString('<style data-bfsg-inlined="/a.css">p{}</style><script>var x = 1; <link rel="stylesheet" href="/b.css">', $page->html);
    }

    /** @return array<string, array{0: array<string, string>}> */
    public static function nonHtmlStylesheetAnswers(): array
    {
        return [
            'text/css with a charset' => [['Content-Type' => 'text/css; charset=utf-8']],
            'text/css upper case' => [['Content-Type' => 'TEXT/CSS']],
            'text/plain' => [['Content-Type' => 'text/plain']],
            'octet-stream' => [['Content-Type' => 'application/octet-stream']],
            'no content type' => [[]],
            'html first, css last' => [['Content-Type' => 'text/html, text/css']],
            'html first, css with a trailing comma last' => [['Content-Type' => 'text/html, text/css,']],
            'only empty entries' => [['Content-Type' => ' , ']],
        ];
    }

    /** @param  array<string, string>  $headers */
    #[DataProvider('nonHtmlStylesheetAnswers')]
    public function test_a_stylesheet_answered_with_any_other_type_is_inlined(array $headers): void
    {
        Http::fake([
            'https://example.com/page' => Http::response('<html><head><link rel="stylesheet" href="/a.css"></head><body></body></html>', 200, ['Content-Type' => 'text/html']),
            'https://example.com/a.css' => Http::response('p { color: #333 }', 200, $headers),
        ]);

        $page = $this->fetcher()->fetch('https://example.com/page');

        $this->assertStringContainsString('<style data-bfsg-inlined="/a.css">p { color: #333 }</style>', $page->html);
        $this->assertSame([], $page->warnings);
    }

    /** @return array<string, array{0: string}> */
    public static function htmlStylesheetAnswers(): array
    {
        return [
            'text/html' => ['text/html'],
            'text/html with a charset' => ['text/html; charset=UTF-8'],
            'upper case and blanks' => ['  Text/HTML ;charset=utf-8'],
            'xhtml' => ['application/xhtml+xml'],
            'xhtml with a charset' => ['Application/XHTML+XML; charset=utf-8'],
            'css first, html last' => ['text/css, text/html'],
            'css first, html with a charset last' => ['text/css, Text/HTML; charset=utf-8'],
            'html with a trailing comma' => ['text/html,'],
            'html followed by an empty entry' => ['text/html, '],
            'html followed by a wildcard' => ['text/html, */*'],
        ];
    }

    #[DataProvider('htmlStylesheetAnswers')]
    public function test_a_stylesheet_answered_with_an_html_page_is_not_inlined(string $contentType): void
    {
        Http::fake([
            'https://example.com/page' => Http::response('<html><head><link rel="stylesheet" href="/a.css"></head><body><p>x</p></body></html>', 200, ['Content-Type' => 'text/html']),
            'https://example.com/a.css' => Http::response('<html><head><style>body{color:#fff}</style></head><body>Not found</body></html>', 200, ['Content-Type' => $contentType]),
        ]);

        $page = $this->fetcher()->fetch('https://example.com/page');

        $this->assertStringContainsString('<link rel="stylesheet" href="/a.css">', $page->html);
        $this->assertStringNotContainsString('data-bfsg-inlined', $page->html);
        $this->assertStringNotContainsString('color:#fff', $page->html);
        $this->assertCount(1, $page->warnings);
        $this->assertStringStartsWith('Stylesheet /a.css could not be loaded:', $page->warnings[0]);
        $this->assertStringContainsString(str_contains(strtolower($contentType), 'xhtml') ? 'application/xhtml+xml' : 'text/html', $page->warnings[0]);
        $this->assertSame([['contrast.stylesheets_missing', Severity::Notice, ['count' => 1]]], self::contrast($page->html));
    }

    public function test_an_html_answer_to_an_imported_stylesheet_is_not_inlined(): void
    {
        Http::fake([
            'https://example.com/page' => Http::response(self::contrastPage('<link rel="stylesheet" href="/css/app.css">'), 200, ['Content-Type' => 'text/html']),
            'https://example.com/css/app.css' => Http::response('@import "gone.css"; .t{color:#111}', 200, ['Content-Type' => 'text/css']),
            'https://example.com/css/gone.css' => Http::response('<html><style>.t{color:#eee}</style></html>', 200, ['Content-Type' => 'text/html']),
        ]);

        $page = $this->fetcher()->fetch('https://example.com/page');

        $this->assertStringNotContainsString('#eee', $page->html);
        $this->assertStringContainsString('@import url("gone.css");', $page->html);
        $this->assertStringContainsString('could not be loaded', implode("\n", $page->warnings));
    }

    public function test_stylesheet_requests_ask_for_css_and_page_requests_keep_their_accept_header(): void
    {
        Http::fake([
            'https://example.com/page' => Http::response('<html><head><link rel="stylesheet" href="/a.css"></head><body></body></html>', 200, ['Content-Type' => 'text/html']),
            'https://example.com/a.css' => Http::response('p{}', 200, ['Content-Type' => 'text/css']),
        ]);

        $this->fetcher()->fetch('https://example.com/page');

        Http::assertSent(fn (Request $request) => $request->url() === 'https://example.com/a.css' && $request->header('Accept') === ['text/css,*/*;q=0.1']);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://example.com/page' && $request->header('Accept') === ['text/html,application/xhtml+xml']);
        Http::assertSentCount(2);
    }

    public function test_imported_stylesheet_requests_ask_for_css_too(): void
    {
        Http::fake([
            'https://example.com/page' => Http::response(self::contrastPage('<link rel="stylesheet" href="/css/app.css">'), 200, ['Content-Type' => 'text/html']),
            'https://example.com/css/app.css' => Http::response('@import "b.css"; .t{color:#111}', 200),
            'https://example.com/css/b.css' => Http::response('.u{color:#222}', 200),
        ]);

        $this->fetcher()->fetch('https://example.com/page');

        Http::assertSent(fn (Request $request) => $request->url() === 'https://example.com/css/b.css' && $request->header('Accept') === ['text/css,*/*;q=0.1']);
    }

    /** The result of inlining $html with a loader that answers every URL with `p{}`: a hash of HTML, loaded URLs and warnings. */
    private static function inlinedDigest(string $html): string
    {
        $loaded = [];
        [$out, $warnings] = (new StylesheetInliner)->inline($html, 'https://example.com/page', function (string $url) use (&$loaded): string {
            $loaded[] = $url;

            return 'p{}';
        });

        return md5(json_encode([$out, $loaded, $warnings], JSON_THROW_ON_ERROR)).':'.strlen($out);
    }

    // Control (before and after the linear tag scan): the output does not change for any input.
    public function test_two_hundred_well_formed_links_are_inlined_as_before(): void
    {
        $html = '<html><head><base href="https://example.com/sub/">';

        for ($i = 0; $i < 200; $i++) {
            $html .= '<link rel="stylesheet" href="css/'.$i.'.css"><link rel="icon" href="/i'.$i.'.png">';
        }

        $this->assertSame('65ee248e09187f966960f0de38dc8642:15097', self::inlinedDigest($html.'</head><body></body></html>'));
    }

    public function test_a_page_of_well_formed_and_unclosed_tags_is_inlined_as_before(): void
    {
        $html = '<html><head><title>t <link rel="stylesheet" href="/title.css"></title>'
            .'<link rel="stylesheet" href="/a.css"><!-- <link rel="stylesheet" href="/c.css"> -->'
            .'<base href="https://example.com/b/"><link rel="stylesheet" href="b.css">'
            .'<script>var s = "<link rel=stylesheet href=/s.css>";</script><style>p{}</style>'
            .'<link rel="stylesheet" href="/quote.css" data-x="a>b"><link rel=stylesheet href=unquoted.css>'
            .'<script src=x.js></script><textarea></textarea><template><link rel="stylesheet" href="/t.css"></template>'
            .'<link rel="stylesheet" href="/d.css" <link rel="stylesheet" href="/e.css">'
            .'<base <style <script <link <template <noscript <textarea <title <!-- unclosed'
            .'</head><body><p>x</p><link rel="stylesheet" href="/last.css"> <link rel="stylesheet" href="/open.css" <base href="/z/" <link <script src="/q.js" <style media=screen <base';

        $this->assertSame('16249e45295fa0135524b6e513408e5c:817', self::inlinedDigest($html));
        $this->assertSame('8b5852ce9237696f5de5c3a463c4d9ba:818', self::inlinedDigest($html.'>'));
        $this->assertSame('345f354da499c35341212699598aaefa:819', self::inlinedDigest($html.' "'));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function relativeUrlsWithAnInvalidAppUrl(): array
    {
        return [
            'a path, app.url without a scheme' => ['myapp.test', '/contact'],
            'a path, empty app.url' => ['', '/contact'],
            'the root, app.url with another scheme' => ['ftp://myapp.test', ''],
        ];
    }

    #[DataProvider('relativeUrlsWithAnInvalidAppUrl')]
    public function test_a_relative_url_with_an_invalid_app_url_names_app_url_as_the_cause(string $appUrl, string $url): void
    {
        config()->set('app.url', $appUrl);

        $message = $this->failure($url)->getMessage();

        $this->assertStringContainsString('app.url', $message);
        $this->assertStringNotContainsString('(expected an http(s) URL or a path of this application)', $message);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function schemeLessAddressesWithAnInvalidAppUrl(): array
    {
        return ['a host and a path' => ['myapp.test/contact'], 'a single word' => ['contact']];
    }

    #[DataProvider('schemeLessAddressesWithAnInvalidAppUrl')]
    public function test_a_scheme_less_address_stays_an_invalid_url_and_app_url_is_named_as_a_second_problem(string $url): void
    {
        config()->set('app.url', 'myapp.test');

        $message = $this->failure($url)->getMessage();

        $this->assertStringStartsWith("Invalid URL: {$url} (expected an http(s) URL or a path of this application).", $message);
        $this->assertStringContainsString('app.url (myapp.test) is not an absolute http(s) URL either', $message);
        $this->assertStringNotContainsString('cannot be resolved', $message);
    }

    /** @return array<string, array{0: string}> */
    public static function appUrlsWithCredentials(): array
    {
        return ['no scheme' => ['user:secret@myapp.test'], 'one slash' => ['https:/user:secret@myapp.test'], 'scheme-less authority' => ['//user:secret@myapp.test']];
    }

    #[DataProvider('appUrlsWithCredentials')]
    public function test_a_malformed_app_url_with_credentials_is_not_printed(string $appUrl): void
    {
        config()->set('app.url', $appUrl);

        foreach (['/contact', 'contact'] as $url) {
            $message = $this->failure($url)->getMessage();

            $this->assertStringContainsString('app.url', $message);
            $this->assertStringNotContainsString('secret', $message);
            $this->assertStringNotContainsString('user:', $message);
        }
    }

    public function test_in_process_stylesheet_requests_ask_for_css(): void
    {
        config()->set('app.url', 'https://shop.test');
        $this->app['router']->get('/page', fn () => response('<html><head><link rel="stylesheet" href="/theme.css"></head><body></body></html>', 200, ['Content-Type' => 'text/html']));
        $this->app['router']->get('/theme.css', fn () => response('/* '.request()->header('Accept').' */', 200, ['Content-Type' => 'text/css']));
        $this->app['router']->get('/accept', fn () => response('<html><body>'.request()->header('Accept').'</body></html>', 200, ['Content-Type' => 'text/html']));

        $page = $this->fetcher()->fetch('/page');

        $this->assertStringContainsString('/* text/css,*/*;q=0.1 */', $page->html);
        $this->assertStringContainsString('text/html,application/xhtml+xml', $this->fetcher()->fetch('/accept')->html);
    }

    public function test_fuzzed_pages_are_inlined_as_before(): void
    {
        $tokens = ['<link rel="stylesheet" href="/a.css">', '<link rel=stylesheet href=b.css>', '<link ', '<link', '<links ', '<link_ ', '<base ', '<base href="/x/">', '<base_ ', '<style>', '</style>', '<style ', '<script>', '</script>',
            '<script ', '<title>', '</title>', '<textarea ', '<template>', '</template>', '<noscript>', '<!--', '-->', '"', "'", '>', ' ', 'rel=stylesheet', 'href="/c.css"', '<LINK REL=STYLESHEET HREF=/d.css>', '<link media=print rel=stylesheet href=/e.css>', 'x'];
        mt_srand(20261220);
        $digests = [];

        for ($i = 0; $i < 400; $i++) {
            $html = '';

            for ($n = mt_rand(1, 40); $n > 0; $n--) {
                $html .= $tokens[mt_rand(0, count($tokens) - 1)];
            }

            $digests[] = self::inlinedDigest($html);
        }

        $this->assertSame('2c5de4838fe06d063a6e5f7b85707ff5', md5(implode(',', $digests)));
    }

    public function test_a_scheme_less_address_with_a_valid_app_url_is_still_an_invalid_url(): void
    {
        config()->set('app.url', 'https://shop.test');

        $message = $this->failure('myapp.test/contact')->getMessage();

        $this->assertStringContainsString('Invalid URL: myapp.test/contact', $message);
        $this->assertStringNotContainsString('app.url', $message);
    }

    public function test_an_absolute_url_does_not_depend_on_app_url(): void
    {
        config()->set('app.url', 'myapp.test');
        Http::fake(['https://example.com/*' => Http::response(self::PAGE, 200)]);

        $this->assertSame('https://example.com/p', $this->fetcher()->fetch('https://example.com/p')->finalUrl);
        $this->assertStringContainsString('Invalid URL: ftp://example.com/', $this->failure('ftp://example.com/')->getMessage());
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function connectionFailures(): array
    {
        return [
            'curl 6' => ['cURL error 6: Could not resolve host: nope.example', true],
            'curl 7' => ['cURL error 7: Failed to connect to example.com port 443', true],
            'curl 35' => ['cURL error 35: SSL connect error', true],
            'curl 18' => ['cURL error 18: end of response with 4890 bytes missing', false],
            'curl 28' => ['cURL error 28: Operation timed out after 30001 milliseconds', false],
            'curl 61' => ['cURL error 61: Unrecognized content encoding type', false],
            'curl 60' => ['cURL error 60: SSL certificate problem: self-signed certificate', false],
            'no curl error' => ['Connection refused', false],
        ];
    }

    #[DataProvider('connectionFailures')]
    public function test_only_curl_errors_6_7_and_35_are_reported_as_a_failed_connection(string $detail, bool $isConnection): void
    {
        Http::fake(fn () => throw new ConnectionException($detail));

        $message = $this->failure('https://example.com/page')->getMessage();

        $this->assertStringContainsString($detail, $message);
        $this->assertSame($isConnection ? "Could not connect to https://example.com/page: {$detail}" : "Fetching https://example.com/page failed: {$detail}", $message);
    }

    /** @return array<string, array{0: string}> */
    public static function unclosedTags(): array
    {
        return [
            'link' => ['<link '],
            'base' => ['<base '],
            'style' => ['<style '],
            'script' => ['<script '],
            'template' => ['<template '],
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function hostileTagShapes(): array
    {
        return [
            'unpaired double quote' => [str_repeat('<link ', 20000).'"'.'>'],
            'unpaired single quote' => [str_repeat('<link ', 20000)."'".'>'],
            'base and an unpaired quote' => [str_repeat('<base ', 20000).'">'],
            'style and an unpaired quote' => [str_repeat('<style ', 20000).'">'],
            'script and an unpaired quote' => [str_repeat('<script ', 20000).'">'],
            'textarea and an unpaired quote' => [str_repeat('<textarea ', 20000)."'>"],
            'title and an unpaired quote' => [str_repeat('<title ', 20000).'">'],
            'quoted attributes and an unpaired quote' => [str_repeat('<link "a" ', 20000).' ">'],
            'links' => [str_repeat('<links ', 20000).'>'],
            'link_' => [str_repeat('<link_ ', 20000).'>'],
            'base_' => [str_repeat('<base_ ', 20000).'>'],
            'style_' => [str_repeat('<style_ ', 20000).'>'],
        ];
    }

    #[Group('performance')]
    #[DataProvider('hostileTagShapes')]
    public function test_unpaired_quotes_and_failed_tag_names_are_scanned_in_linear_time(string $tail): void
    {
        $html = '<html><head><link rel="stylesheet" href="/a.css"></head><body>'.$tail;
        $this->assertLessThan(260 * 1024, strlen($html));

        $start = microtime(true);
        [$out] = (new StylesheetInliner)->inline($html, 'https://example.com/page', fn () => 'p{}');
        $elapsed = microtime(true) - $start;

        $this->assertStringContainsString('<style data-bfsg-inlined="/a.css">p{}</style>', $out);
        $this->assertLessThan(PerformanceBudget::seconds(0.05), $elapsed, sprintf('took %.3f s', $elapsed));
    }

    // 3.1.2 review: 20 000 unclosed tags took 270 ms and grew quadratically (a 5 MiB page: minutes).
    #[Group('performance')]
    #[DataProvider('unclosedTags')]
    public function test_many_unclosed_tags_are_scanned_in_linear_time(string $tag): void
    {
        $html = '<html><head><link rel="stylesheet" href="/a.css"></head><body>'.str_repeat($tag, 20000);
        $this->assertLessThan(200 * 1024, strlen($html));

        $start = microtime(true);
        [$out] = (new StylesheetInliner)->inline($html, 'https://example.com/page', fn () => 'p{}');
        $elapsed = microtime(true) - $start;

        $this->assertStringContainsString('<style data-bfsg-inlined="/a.css">p{}</style>', $out);
        $this->assertLessThan(PerformanceBudget::seconds(0.05), $elapsed, sprintf('took %.3f s', $elapsed));
    }

    public function test_the_callers_session_store_and_logged_in_user_survive_an_in_process_fetch(): void
    {
        $this->app['router']->get('/who', fn () => response('<html><body>'.(auth()->check() ? 'IN:'.auth()->id() : 'GUEST').' '.e((string) session('outer')).'</body></html>'));
        auth()->setUser(new GenericUser(['id' => 7]));
        $store = app('session.store');
        $store->put('outer', 'kept');

        $html = $this->fetcher()->fetch('/who')->html;

        $this->assertStringContainsString('<body>GUEST </body>', $html, 'the fetch sees neither the caller\'s user nor its session');
        $this->assertSame(7, auth()->id(), 'the caller is still logged in');
        $this->assertSame($store, app('session.store'));
        $this->assertSame($store, app('session')->driver());
        $this->assertSame('kept', session('outer'));
    }

    public function test_repeated_in_process_fetches_do_not_grow_the_request_rebinding_callbacks(): void
    {
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $this->app['router']->middleware('web')->get('/who', fn () => response('<html><body>'.(auth()->check() ? 'IN' : 'GUEST').'</body></html>'));
        $count = fn () => (fn () => count($this->reboundCallbacks['request'] ?? []))->call($this->app);
        auth()->guard(); // the caller's guard (and its callback) exists before the fetches
        // A service first resolved by a fetch keeps its callback, once (the URL generator's; it must follow the request)
        $this->fetcher()->fetch('/who');
        $before = $count();

        for ($i = 0; $i < 20; $i++) {
            $this->fetcher()->fetch('/who', new FetchOptions(actingAs: $i % 2 === 0 ? new GenericUser(['id' => $i + 1]) : null));
        }

        $this->assertSame($before, $count(), 'a long-running MCP server must not collect one callback per fetch');
        $this->assertStringContainsString('GUEST', $this->fetcher()->fetch('/who')->html);
        $this->assertSame('http://localhost/x', url('/x'));
    }

    public function test_a_locale_set_by_the_fetched_page_does_not_leak_into_the_caller(): void
    {
        $this->app['router']->get('/german', function () {
            app()->setLocale('de');

            return response('<html><body>'.app()->getLocale().'</body></html>');
        });
        $this->app['router']->get('/german-broken', function () {
            app()->setLocale('de');

            throw new \RuntimeException('boom');
        });
        app()->setLocale('en');

        $this->assertStringContainsString('<body>de</body>', $this->fetcher()->fetch('/german')->html);
        $this->assertSame('en', app()->getLocale());
        $this->assertSame('en', app('translator')->getLocale());

        $this->failure('/german-broken');
        $this->assertSame('en', app()->getLocale());
        $this->assertSame('en', app('translator')->getLocale());
    }

    /** Runs $test with a VarDumper handler that records what reaches it (the process's own dumper writes to php://stdout). */
    private function recordingDumps(\Closure $test): array
    {
        $dumped = [];
        $previous = VarDumper::setHandler(function (mixed $value) use (&$dumped) {
            $dumped[] = $value;
        });

        try {
            $test();
        } finally {
            VarDumper::setHandler($previous);
        }

        return $dumped;
    }

    public function test_in_process_output_is_captured_and_reported_as_a_warning(): void
    {
        $this->app['router']->get('/echo', function () {
            echo 'STRAY-ECHO';

            return response(self::PAGE);
        });
        $this->app['router']->get('/dump', function () {
            dump('STRAY-DUMP');

            return response(self::PAGE);
        });
        $level = ob_get_level();

        $dumped = $this->recordingDumps(function () use (&$echo, &$dump, &$german, &$leak) {
            ob_start();

            try {
                $echo = $this->fetcher()->fetch('/echo');
                $dump = $this->fetcher()->fetch('/dump');
                app()->setLocale('de');
                $german = $this->fetcher()->fetch('/echo');
            } finally {
                $leak = ob_get_clean();
                app()->setLocale('en');
            }

            dump('after the fetches');
        });

        $this->assertSame('', $leak, 'nothing reaches the output of the calling process');
        $this->assertSame(['after the fetches'], $dumped, 'dump() inside the page is captured, and the caller\'s dumper is restored');
        $this->assertSame($level, ob_get_level());
        $this->assertSame(self::PAGE, $echo->html);
        $this->assertSame(['The application wrote 10 bytes outside the response; they were discarded.'], $echo->warnings);
        $this->assertSame(self::PAGE, $dump->html);
        $this->assertCount(1, $dump->warnings);
        $this->assertStringContainsString('outside the response', $dump->warnings[0]);
        $this->assertSame(['Die Anwendung hat 10 Bytes außerhalb der Antwort ausgegeben; sie wurden verworfen.'], $german->warnings);
    }

    public function test_dump_is_captured_even_with_a_var_dumper_format(): void
    {
        $this->app['router']->get('/dump', function () {
            dump('STRAY-DUMP');

            return response(self::PAGE);
        });
        $server = $_SERVER['VAR_DUMPER_FORMAT'] ?? null;
        $env = $_ENV['VAR_DUMPER_FORMAT'] ?? null;

        // VarDumper::setHandler() ignores every call while VAR_DUMPER_FORMAT is set; the recorder stands for the
        // process's own dumper, which writes to php://stdout.
        $dumped = $this->recordingDumps(function () use (&$page) {
            $_SERVER['VAR_DUMPER_FORMAT'] = $_ENV['VAR_DUMPER_FORMAT'] = 'cli';

            try {
                $page = $this->fetcher()->fetch('/dump');
                $this->assertSame('cli', $_SERVER['VAR_DUMPER_FORMAT']);
                $this->assertSame('cli', $_ENV['VAR_DUMPER_FORMAT']);
                dump('after the fetch');
            } finally {
                unset($_SERVER['VAR_DUMPER_FORMAT'], $_ENV['VAR_DUMPER_FORMAT']);
            }
        });

        if ($server !== null) {
            $_SERVER['VAR_DUMPER_FORMAT'] = $server;
        }

        if ($env !== null) {
            $_ENV['VAR_DUMPER_FORMAT'] = $env;
        }

        $this->assertSame(['after the fetch'], $dumped, 'the page\'s dump() is captured, the caller\'s dumper is restored');
        $this->assertSame(self::PAGE, $page->html);
        $this->assertCount(1, $page->warnings);
        $this->assertStringContainsString('outside the response', $page->warnings[0]);
    }

    public function test_streamed_bodies_are_captured_even_when_flushed_and_output_buffers_are_left_as_found(): void
    {
        $head = '<!DOCTYPE html><html lang="en"><head><title>Page</title></head><body>';
        $this->app['router']->get('/flushed', fn () => response()->stream(function () use ($head) {
            echo $head;
            ob_flush();
            flush();
            echo '<main><h1>Hi</h1></main></body></html>';
        }, 200, ['Content-Type' => 'text/html']));
        $this->app['router']->get('/noisy-stream', function () {
            echo 'X';

            return response()->stream(fn () => print (self::PAGE), 200, ['Content-Type' => 'text/html']);
        });
        $this->app['router']->get('/unclosed', function () {
            ob_start();
            echo '<p>partial';

            throw new \RuntimeException('boom');
        });
        $this->app['router']->get('/stream-boom', fn () => response()->stream(function () {
            ob_start();
            echo 'half';

            throw new \RuntimeException('stream boom');
        }, 200, ['Content-Type' => 'text/html']));
        $level = ob_get_level();

        $dumped = $this->recordingDumps(function () use (&$flushed, &$noisy, &$unclosed, &$broken, &$leak) {
            ob_start();

            try {
                $flushed = $this->fetcher()->fetch('/flushed');
                $noisy = $this->fetcher()->fetch('/noisy-stream');
                $unclosed = $this->failure('/unclosed');
                $broken = $this->failure('/stream-boom');
            } finally {
                $leak = ob_get_clean();
            }

            dump('restored after an exception');
        });

        $this->assertSame('', $leak);
        $this->assertSame($level, ob_get_level(), 'the output buffer stack is as it was, also after exceptions');
        $this->assertSame(['restored after an exception'], $dumped);
        $this->assertSame($head.'<main><h1>Hi</h1></main></body></html>', $flushed->html);
        $this->assertSame([], $flushed->warnings);
        $this->assertSame(self::PAGE, $noisy->html, 'output before the stream is not part of the body');
        $this->assertSame(['The application wrote 1 bytes outside the response; they were discarded.'], $noisy->warnings);
        $this->assertSame(500, $unclosed->status);
        $this->assertStringEndsWith('/stream-boom failed: RuntimeException.', $broken->getMessage());
    }

    public function test_scoped_instances_do_not_leak_between_fetches(): void
    {
        $this->app->scoped('tenant', fn () => request()->path());
        $this->app['router']->get('/alpha', fn () => response('<html><body>tenant='.app('tenant').'</body></html>'));
        $this->app['router']->get('/beta', fn () => response('<html><body>tenant='.app('tenant').'</body></html>'));
        $caller = app('tenant');

        $this->assertStringContainsString('tenant=alpha', $this->fetcher()->fetch('/alpha')->html);
        $this->assertStringContainsString('tenant=beta', $this->fetcher()->fetch('/beta')->html);
        $this->assertSame($caller, app('tenant'), 'the caller keeps its own scoped instance');
    }

    public function test_context_is_isolated_and_restored(): void
    {
        Context::add('seen', 'caller');
        Context::addHidden('secret', 'caller-secret');
        $this->app['router']->get('/context', function () {
            $before = Context::get('seen', 'none').'/'.Context::getHidden('secret', 'none');
            Context::add('seen', 'route');
            Context::addHidden('secret', 'route-secret');

            return response('<html><body>before='.$before.'</body></html>');
        });
        $this->app['router']->get('/context-boom', function () {
            Context::add('seen', 'boom');

            throw new \RuntimeException('boom');
        });

        $this->assertStringContainsString('before=none/none', $this->fetcher()->fetch('/context')->html);
        $this->assertStringContainsString('before=none/none', $this->fetcher()->fetch('/context')->html, 'nor from the previous page');
        $this->failure('/context-boom');

        $this->assertSame('caller', Context::get('seen'));
        $this->assertSame('caller-secret', Context::getHidden('secret'));
        $this->assertSame(['seen' => 'caller'], app(Repository::class)->all());
    }

    public function test_an_app_url_with_a_path_is_the_base_path_of_in_process_requests(): void
    {
        config()->set('app.url', 'http://localhost/app');
        $public = sys_get_temp_dir().'/bfsg-public-'.uniqid();
        mkdir($public.'/css', 0777, true);
        file_put_contents($public.'/css/app.css', '.muted { color: #999 }');
        $this->app->usePublicPath($public);
        $seen = [];
        $this->app['router']->get('/contact', function (\Illuminate\Http\Request $request) use (&$seen) {
            $seen[] = [$request->path(), url('/x')];

            return response('<html><head><link rel="stylesheet" href="/app/css/app.css"></head><body></body></html>');
        });
        $this->app['router']->get('/', function (\Illuminate\Http\Request $request) use (&$seen) {
            $seen[] = [$request->path(), url('/x')];

            return response(self::PAGE);
        });

        try {
            $contact = $this->fetcher()->fetch('/contact');
            $this->fetcher()->fetch('http://localhost/app');
            $this->fetcher()->fetch('/');
        } finally {
            unlink($public.'/css/app.css');
            rmdir($public.'/css');
            rmdir($public);
        }

        $this->assertSame('http://localhost/app/contact', $contact->finalUrl);
        $this->assertSame([['contact', 'http://localhost/app/x'], ['/', 'http://localhost/app/x'], ['/', 'http://localhost/app/x']], $seen);
        $this->assertStringContainsString('<style data-bfsg-inlined="/app/css/app.css">.muted { color: #999 }</style>', $contact->html);
        $this->assertSame([], $contact->warnings);
    }

    /**
     * What Guzzle and libcurl do (checked against real curl requests with Guzzle 7.8, 7.11, 7.16 and 8.3): the request's
     * `proxy` option, else Guzzle's default from HTTPS_PROXY, HTTP_PROXY (CLI only) and NO_PROXY; when that decides
     * nothing, the variables libcurl reads (lowercase first, never uppercase HTTP_PROXY) with no_proxy/NO_PROXY.
     *
     * @return array<string, array{0: array<string, string>, 1: array<string, mixed>, 2: string, 3: bool}> environment, request options, URL, proxied
     */
    public static function proxyDecisions(): array
    {
        $proxy = 'http://proxy.local:3128';
        // Guzzle 8 and 7.12+ resolve proxies themselves; earlier Guzzle 7 leaves no_proxy to libcurl, which applies it to every proxy
        $guzzleResolves = class_exists(ProxyOptions::class) || class_exists(ProxyEnvironment::class);

        return [
            'nothing configured' => [[], [], 'https://example.com/', false],
            'HTTPS_PROXY' => [['HTTPS_PROXY' => $proxy], [], 'https://example.com/', true],
            'https_proxy' => [['https_proxy' => $proxy], [], 'https://example.com/', true],
            'HTTPS_PROXY is not used for http' => [['HTTPS_PROXY' => $proxy], [], 'http://example.com/', false],
            'http_proxy' => [['http_proxy' => $proxy], [], 'http://example.com/', true],
            'HTTP_PROXY in the CLI' => [['HTTP_PROXY' => $proxy], [], 'http://example.com/', true],
            'HTTP_PROXY is not used for https' => [['HTTP_PROXY' => $proxy], [], 'https://example.com/', false],
            'all_proxy' => [['all_proxy' => 'socks5://proxy.local:1080'], [], 'http://example.com/', true],
            'ALL_PROXY' => [['ALL_PROXY' => 'socks5://proxy.local:1080'], [], 'https://example.com/', true],
            'empty variable' => [['HTTPS_PROXY' => ''], [], 'https://example.com/', false],
            'NO_PROXY host' => [['HTTPS_PROXY' => $proxy, 'NO_PROXY' => 'example.com'], [], 'https://example.com/', false],
            'NO_PROXY parent domain' => [['HTTPS_PROXY' => $proxy, 'NO_PROXY' => 'example.com'], [], 'https://www.example.com/', false],
            'NO_PROXY leading dot, subdomain' => [['HTTPS_PROXY' => $proxy, 'NO_PROXY' => '.example.com'], [], 'https://www.example.com/', false],
            'NO_PROXY wildcard' => [['HTTPS_PROXY' => $proxy, 'NO_PROXY' => '*'], [], 'https://example.com/', false],
            'NO_PROXY list' => [['HTTPS_PROXY' => $proxy, 'NO_PROXY' => 'localhost, example.com'], [], 'https://example.com/', false],
            'NO_PROXY other host' => [['HTTPS_PROXY' => $proxy, 'NO_PROXY' => 'other.com'], [], 'https://example.com/', true],
            'NO_PROXY needs a label boundary' => [['HTTPS_PROXY' => $proxy, 'NO_PROXY' => 'example.com'], [], 'https://notexample.com/', true],
            // Guzzle 8 and libcurl ignore the leading dot; the own match of Guzzle 7.12+ does not and proxies the domain itself
            'NO_PROXY leading dot, the domain itself' => [['HTTPS_PROXY' => $proxy, 'NO_PROXY' => '.example.com'], [], 'https://example.com/', class_exists(ProxyEnvironment::class)],
            'no_proxy with https_proxy (libcurl rules)' => [['https_proxy' => $proxy, 'no_proxy' => '.example.com'], [], 'https://example.com/', false],
            // Guzzle builds its default from HTTPS_PROXY and NO_PROXY only; just libcurl (Guzzle 7 before 7.12) adds no_proxy
            'no_proxy and HTTPS_PROXY' => [['HTTPS_PROXY' => $proxy, 'no_proxy' => 'example.com'], [], 'https://example.com/', $guzzleResolves],
            'NO_PROXY and a proxy option' => [['NO_PROXY' => 'example.com'], ['proxy' => $proxy], 'https://example.com/', $guzzleResolves],
            'proxy option' => [[], ['proxy' => $proxy], 'https://example.com/', true],
            'proxy option for the scheme' => [[], ['proxy' => ['https' => $proxy]], 'https://example.com/', true],
            'proxy option for another scheme' => [[], ['proxy' => ['http' => $proxy]], 'https://example.com/', false],
            'proxy option with a no list' => [[], ['proxy' => ['https' => $proxy, 'no' => ['example.com']]], 'https://example.com/', false],
            'an empty proxy option switches the environment off' => [['HTTPS_PROXY' => $proxy], ['proxy' => ''], 'https://example.com/', false],
        ];
    }

    /**
     * @param  array<string, string>  $environment
     * @param  array<string, mixed>  $options
     */
    #[DataProvider('proxyDecisions')]
    public function test_proxy_in_effect_mirrors_guzzle_and_libcurl(array $environment, array $options, string $url, bool $proxied): void
    {
        $this->setProxyEnvironment($environment);

        $this->assertSame($proxied, UrlFetcher::proxyInEffect($url, $options));
    }

    public function test_a_guarded_fetch_through_a_proxy_is_refused_unless_allowed_and_then_warns_once(): void
    {
        $this->setProxyEnvironment(['HTTPS_PROXY' => 'http://proxy.local:3128']);
        Http::fake([
            'https://example.com/start' => Http::response('', 302, ['Location' => '/page']),
            'https://example.com/page' => Http::response(self::PAGE, 200, ['Content-Type' => 'text/html']),
        ]);
        $guarded = new FetchOptions(hopGuard: fn () => ['93.184.215.14']);

        $e = $this->failure('https://user:secret@example.com/start', $guarded);
        $this->assertSame('Refusing to fetch https://example.com/start through a proxy: address pinning cannot be enforced. Set bfsg.mcp.allow_proxy to true to allow it.', $e->getMessage());
        Http::assertNothingSent();

        config()->set('bfsg.mcp.allow_proxy', true);
        $page = $this->fetcher()->fetch('https://example.com/start', $guarded);

        $this->assertSame('https://example.com/page', $page->finalUrl);
        $this->assertSame(['Address pinning is not enforced because a proxy is used.'], $page->warnings, 'one warning, though both hops were proxied');
    }

    public function test_the_proxy_refusal_shows_the_url_without_controls_and_truncated(): void
    {
        $this->setProxyEnvironment(['HTTPS_PROXY' => 'http://proxy.local:3128']);
        $url = "https://example.com/\u{1B}]8;;x\u{07}".str_repeat('a', 500);

        $message = FetchFailed::proxyNotAllowed($url)->getMessage();

        $this->assertStringNotContainsString("\u{1B}", $message);
        $this->assertStringNotContainsString("\u{07}", $message);
        $this->assertStringNotContainsString(str_repeat('a', 300), $message);
        $this->assertStringContainsString('…', $message);
    }

    public function test_unguarded_fetches_and_bfsg_check_ignore_the_proxy_rule(): void
    {
        $this->setProxyEnvironment(['HTTPS_PROXY' => 'http://proxy.local:3128']);
        Http::fake(['https://example.com/*' => Http::response(self::PAGE, 200, ['Content-Type' => 'text/html'])]);

        $this->assertSame([], $this->fetcher()->fetch('https://example.com/')->warnings);
        $this->assertSame(0, Artisan::call('bfsg:check', ['url' => 'https://example.com/']));
        $this->assertStringNotContainsString('proxy', Artisan::output());
    }

    /** A page whose paragraph gets its colours from the stylesheets in $head (F3, F10). */
    private static function contrastPage(string $head): string
    {
        return '<!DOCTYPE html><html lang="en"><head><title>Page</title>'.$head.'</head><body><main><h1>Hi</h1><p class="t">Fine print</p></main></body></html>';
    }

    /** @return list<array{0: string, 1: Severity, 2: array<string, scalar>}> key, severity and params of each contrast finding */
    private static function contrast(string $html): array
    {
        return array_map(fn (Violation $violation) => [$violation->key, $violation->severity, $violation->params], (new Bfsg)->only(['contrast'])->analyze($html)->all());
    }

    // F3: stylesheets on other origins are not loaded, but one warning says how many, and the analysis knows it.
    public function test_cross_origin_stylesheets_give_one_fetch_warning(): void
    {
        Http::fake([
            'https://example.com/page' => Http::response(self::contrastPage('<link rel="stylesheet" href="https://cdn.example.net/build/app.css"><link rel="stylesheet" href="//static.example.org/x.css"><link rel="stylesheet" href="/off.css" disabled><link rel="stylesheet" media="(prefers-color-scheme: dark)" href="https://cdn.example.net/dark.css"><link rel="stylesheet" href="/app.css">'), 200),
            'https://example.com/one' => Http::response(self::contrastPage('<link rel="stylesheet" href="https://cdn.example.net/build/app.css">'), 200),
            'https://example.com/app.css' => Http::response('.t{color:#ccc;background:#fff}', 200),
        ]);

        $page = $this->fetcher()->fetch('https://example.com/page');

        $this->assertSame(['2 stylesheets on other origins were not inlined; contrast results are approximate.'], $page->warnings);
        $this->assertSame([
            ['contrast.insufficient', Severity::Warning, ['ratio' => '1.61', 'required' => 4.5, 'foreground' => '#cccccc', 'background' => '#ffffff']],
            ['contrast.stylesheets_missing', Severity::Notice, ['count' => 2]],
        ], self::contrast($page->html));
        Http::assertNotSent(fn (Request $request) => ! str_starts_with($request->url(), 'https://example.com/'));
        Http::assertNotSent(fn (Request $request) => $request->url() === 'https://example.com/off.css'); // a disabled link applies nothing
        $this->assertStringContainsString('<link rel="stylesheet" href="/off.css" disabled>', $page->html);

        $this->assertSame(['1 stylesheet on another origin was not inlined; contrast results are approximate.'], $this->fetcher()->fetch('https://example.com/one')->warnings);
        app()->setLocale('de');
        $this->assertSame(['2 Stylesheets anderer Ursprünge wurden nicht eingebunden; die Kontrastergebnisse sind Näherungen.'], $this->fetcher()->fetch('https://example.com/page')->warnings);
    }

    // K2: a href the URL parser rejects leaves its tag and gives one warning; the rest of the page is still processed.
    public function test_a_malformed_stylesheet_href_gives_a_warning_and_does_not_abort(): void
    {
        Http::fake([
            'https://example.com/page' => Http::response(self::contrastPage('<link rel="stylesheet" href="http://[::1"><link rel="stylesheet" href="/app.css">'), 200),
            'https://example.com/app.css' => Http::response('.t{color:#ccc}', 200),
        ]);

        $page = $this->fetcher()->fetch('https://example.com/page');

        $this->assertCount(1, $page->warnings);
        $this->assertStringContainsString('http://[::1', $page->warnings[0]);
        $this->assertStringContainsString('<link rel="stylesheet" href="http://[::1">', $page->html);
        $this->assertStringContainsString('<style data-bfsg-inlined="/app.css">.t{color:#ccc}</style>', $page->html);
    }

    public function test_a_malformed_stylesheet_href_is_named_without_credentials_or_control_characters(): void
    {
        Http::fake(['https://example.com/page' => Http::response(self::contrastPage("<link rel=\"stylesheet\" href=\"http://u:pw@[::1\e[31m\">"), 200)]);

        $page = $this->fetcher()->fetch('https://example.com/page');

        $this->assertCount(1, $page->warnings);
        $this->assertStringNotContainsString('pw', $page->warnings[0]);
        $this->assertStringNotContainsString("\e", $page->warnings[0]);
    }

    public function test_a_malformed_import_url_is_dropped_without_aborting(): void
    {
        Http::fake([
            'https://example.com/page' => Http::response(self::contrastPage('<link rel="stylesheet" href="/app.css">'), 200),
            'https://example.com/app.css' => Http::response('@import url("http://[::1"); .t{color:#ccc}', 200),
        ]);

        $page = $this->fetcher()->fetch('https://example.com/page');

        $this->assertSame([], $page->warnings);
        $this->assertStringContainsString('<style data-bfsg-inlined="/app.css">', $page->html);
        $this->assertStringContainsString('.t{color:#ccc}', $page->html);
    }

    // F5: the first <base href> resolves relative stylesheet links.
    public function test_stylesheet_links_resolve_against_base_href(): void
    {
        Http::fake([
            'https://example.com/a/page' => Http::response(self::contrastPage('<base href="/assets/"><link rel="stylesheet" href="app.css">'), 200),
            'https://example.com/assets/app.css' => Http::response('.t{color:#ccc;background:#fff}', 200),
        ]);

        $page = $this->fetcher()->fetch('https://example.com/a/page');

        Http::assertSent(fn (Request $request) => $request->url() === 'https://example.com/assets/app.css');
        Http::assertNotSent(fn (Request $request) => $request->url() === 'https://example.com/a/app.css');
        $this->assertStringContainsString('<style data-bfsg-inlined="app.css">', $page->html);
        $this->assertSame([], $page->warnings);
    }

    public function test_base_href_on_another_origin_does_not_make_its_stylesheets_same_origin(): void
    {
        Http::fake([
            'https://example.com/page' => Http::response(self::contrastPage('<base href="https://cdn.other.test/"><link rel="stylesheet" href="app.css">'), 200),
        ]);

        $page = $this->fetcher()->fetch('https://example.com/page');

        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'cdn.other.test') || str_ends_with($request->url(), 'app.css'));
        $this->assertSame(['1 stylesheet on another origin was not inlined; contrast results are approximate.'], $page->warnings);
        $this->assertStringContainsString('<link rel="stylesheet" href="app.css">', $page->html);
    }

    public function test_only_the_first_base_href_counts(): void
    {
        Http::fake([
            'https://example.com/a/page' => Http::response(self::contrastPage('<base target="_blank"><base href="/first/"><base href="/second/"><link rel="stylesheet" href="app.css">'), 200),
            'https://example.com/first/app.css' => Http::response('.t{color:#ccc}', 200),
        ]);

        $this->fetcher()->fetch('https://example.com/a/page');

        Http::assertSent(fn (Request $request) => $request->url() === 'https://example.com/first/app.css');
        Http::assertNotSent(fn (Request $request) => $request->url() === 'https://example.com/second/app.css');
    }

    public function test_an_empty_first_base_href_keeps_the_page_url_and_ends_the_search(): void
    {
        Http::fake([
            'https://example.com/a/page' => Http::response(self::contrastPage('<base href=""><base href="/second/"><link rel="stylesheet" href="app.css">'), 200),
            'https://example.com/a/app.css' => Http::response('.t{color:#ccc}', 200),
        ]);

        $this->fetcher()->fetch('https://example.com/a/page');

        Http::assertSent(fn (Request $request) => $request->url() === 'https://example.com/a/app.css');
        Http::assertNotSent(fn (Request $request) => $request->url() === 'https://example.com/second/app.css');
    }

    public function test_a_base_in_a_comment_or_template_does_not_count(): void
    {
        Http::fake([
            'https://example.com/a/page' => Http::response(self::contrastPage('<!-- <base href="/c/"> --><template><base href="/t/"></template><link rel="stylesheet" href="app.css">'), 200),
            'https://example.com/a/app.css' => Http::response('.t{color:#ccc}', 200),
        ]);

        $this->fetcher()->fetch('https://example.com/a/page');

        Http::assertSent(fn (Request $request) => $request->url() === 'https://example.com/a/app.css');
    }

    /** @return array<string, array{string}> */
    public static function nonHttpBases(): array
    {
        return ['javascript' => ['javascript:void(0)'], 'data' => ['data:text/plain,x'], 'file' => ['file:///etc/'], 'unparsable' => ['http://[::1']];
    }

    #[DataProvider('nonHttpBases')]
    public function test_non_http_base_href_is_ignored(string $base): void
    {
        Http::fake([
            'https://example.com/a/page' => Http::response(self::contrastPage('<base href="'.$base.'"><link rel="stylesheet" href="app.css">'), 200),
            'https://example.com/a/app.css' => Http::response('.t{color:#ccc}', 200),
        ]);

        $page = $this->fetcher()->fetch('https://example.com/a/page');

        Http::assertSent(fn (Request $request) => $request->url() === 'https://example.com/a/app.css');
        $this->assertSame([], $page->warnings);
    }

    public function test_page_without_base_is_unchanged(): void
    {
        Http::fake([
            'https://example.com/a/page' => Http::response(self::contrastPage('<link rel="stylesheet" href="app.css">'), 200),
            'https://example.com/a/app.css' => Http::response('.t{color:#ccc}', 200),
        ]);

        $page = $this->fetcher()->fetch('https://example.com/a/page');

        Http::assertSent(fn (Request $request) => $request->url() === 'https://example.com/a/app.css');
        $this->assertSame([], $page->warnings);
    }

    // F10: a leading @import of a same-origin sheet is loaded in its place, through the same loader.
    public function test_same_origin_import_is_loaded_and_counted(): void
    {
        Http::fake([
            'https://example.com/page' => Http::response(self::contrastPage('<link rel="stylesheet" href="/css/app.css">'), 200),
            'https://example.com/css/app.css' => Http::response('@import url("colors.css"); .x{margin:0}', 200),
            'https://example.com/css/colors.css' => Http::response('.t{color:#ccc;background:#fff}', 200),
        ]);

        $page = $this->fetcher()->fetch('https://example.com/page');

        $this->assertStringContainsString('<style data-bfsg-inlined="/css/app.css">.t{color:#ccc;background:#fff} .x{margin:0}</style>', $page->html);
        $this->assertSame([], $page->warnings);
        $this->assertSame([['contrast.insufficient', Severity::Error, ['ratio' => '1.61', 'required' => 4.5, 'foreground' => '#cccccc', 'background' => '#ffffff']]], self::contrast($page->html));

        $exit = Artisan::call('bfsg:check', ['url' => 'https://example.com/page', '--only' => 'contrast']);
        $output = Artisan::output();
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('#cccccc', $output);
    }

    // F10: an import beyond fetch.max_stylesheets is not loaded: a warning, and the document stays incomplete.
    public function test_import_over_max_stylesheets_gives_a_warning(): void
    {
        config()->set('bfsg.fetch.max_stylesheets', 1);
        Http::fake([
            'https://example.com/page' => Http::response(self::contrastPage('<link rel="stylesheet" href="/css/app.css">'), 200),
            'https://example.com/css/app.css' => Http::response('@import url("colors.css"); .x{margin:0}', 200),
            'https://example.com/css/colors.css' => Http::response('.t{color:#ccc;background:#fff}', 200),
        ]);

        $page = $this->fetcher()->fetch('https://example.com/page');

        $this->assertSame(['Stylesheet colors.css (imported by /css/app.css) was not inlined: more than 1 stylesheets.'], $page->warnings);
        $this->assertStringContainsString('<style data-bfsg-inlined="/css/app.css">@import url("colors.css"); .x{margin:0}</style>', $page->html);
        $this->assertSame([['contrast.stylesheets_missing', Severity::Notice, ['count' => 1]]], self::contrast($page->html));
        Http::assertNotSent(fn (Request $request) => $request->url() === 'https://example.com/css/colors.css');
    }

    // F10: conditions and layers wrap the imported text; cycles end, depth is bounded, other origins and print are not loaded.
    public function test_imports_keep_their_conditions_and_layers_cycles_end_and_depth_is_bounded(): void
    {
        config()->set('bfsg.fetch.max_stylesheets', 10);
        Http::fake([
            'https://example.com/page' => Http::response(self::contrastPage('<link rel="stylesheet" href="/css/app.css">'), 200),
            'https://example.com/css/app.css' => Http::response('@charset "utf-8"; @layer base, utilities; @import url(dark.css) screen and (prefers-color-scheme: dark); @import "reset.css" layer(base); '
                .'@import url(grid.css) supports(display: grid); @import url(anon.css) layer; @import url(print.css) print; @import url(app.css); @import url(https://cdn.example.net/x.css); @import url(all.css) layer(base) supports(display:grid) screen; p{color:#111} @import url(late.css);', 200),
            'https://example.com/css/all.css' => Http::response('.all{color:#111}', 200),
            'https://example.com/css/dark.css' => Http::response('p{color:#eee}', 200),
            'https://example.com/css/reset.css' => Http::response('@import url(/css/app.css); @import url(a1.css); *{margin:0}', 200),
            'https://example.com/css/a1.css' => Http::response('@import url(a2.css); .a1{color:#111}', 200),
            'https://example.com/css/a2.css' => Http::response('@import url(a3.css); .a2{color:#111}', 200),
            'https://example.com/css/grid.css' => Http::response('.g{display:grid}', 200),
            'https://example.com/css/anon.css' => Http::response('.n{color:#111}', 200),
        ]);

        $page = $this->fetcher()->fetch('https://example.com/page');
        $css = HtmlDocument::fromHtml($page->html)->styleSheets()[0];

        $this->assertStringStartsWith('@import url("a3.css");@import url("https://cdn.example.net/x.css");@charset "utf-8"; @layer base, utilities; @media screen and (prefers-color-scheme: dark){p{color:#eee}} @layer base{', $css);
        $this->assertStringContainsString('.a1{color:#111}', $css);
        $this->assertStringContainsString('.a2{color:#111}', $css);
        $this->assertStringContainsString('*{margin:0}}', $css);
        $this->assertStringContainsString(' @supports (display: grid){.g{display:grid}} @layer{.n{color:#111}}', $css);
        $this->assertStringContainsString(' @media screen{@supports (display:grid){@layer base{.all{color:#111}}}}', $css, 'media outside supports outside layer');
        $this->assertStringEndsWith(' p{color:#111} @import url(late.css);', $css);
        $this->assertSame([
            'Stylesheet a3.css (imported by a2.css) was not inlined: imports nested more than 3 levels deep.',
            '1 stylesheet on another origin was not inlined; contrast results are approximate.',
        ], $page->warnings);
        $this->assertSame(2, HtmlDocument::fromHtml($page->html)->cssParser()->missingStylesheets());

        foreach (['print.css', 'late.css', 'a3.css'] as $file) {
            Http::assertNotSent(fn (Request $request) => $request->url() === 'https://example.com/css/'.$file);
        }

        Http::assertSentCount(9); // the page, app.css once, dark, reset, a1, a2, grid, anon, all: none twice
    }

    // F10: a sheet of 450 KB of imports costs one pass, at most max_stylesheets loads and at most 21 warnings.
    #[Group('performance')]
    public function test_a_sheet_of_twenty_five_thousand_imports_is_inlined_within_the_time_budget(): void
    {
        $imports = '';

        for ($i = 0; $i < 25000; $i++) {
            $imports .= "@import'i{$i}.css';";
        }

        $this->assertLessThan(512 * 1024, strlen($imports));
        Http::fake([
            'https://example.com/page' => Http::response(self::contrastPage('<link rel="stylesheet" href="/css/app.css">'), 200),
            'https://example.com/css/app.css' => Http::response($imports.'.t{color:#111}', 200),
            'https://example.com/css/*' => Http::response('/* unclosed', 200),
        ]);

        $start = microtime(true);
        $page = $this->fetcher()->fetch('https://example.com/page');
        $elapsed = microtime(true) - $start;

        $this->assertCount(21, $page->warnings);
        $this->assertSame('24976 more imported stylesheets were not inlined.', $page->warnings[20]);
        $this->assertSame(24996, HtmlDocument::fromHtml($page->html)->cssParser()->missingStylesheets());
        $this->assertStringContainsString(str_repeat('/* unclosed*/', 4).'.t{color:#111}</style>', $page->html, 'an unclosed comment of an imported sheet is closed');
        $this->assertLessThan(PerformanceBudget::seconds(1.0), $elapsed, sprintf('took %.3f s', $elapsed));
    }

    // Fix round 1: a byte order mark, braces in an unquoted url() and a stray `}` do not hide or misplace imports.
    public function test_a_byte_order_mark_braces_in_urls_and_a_stray_brace_keep_imports_in_place(): void
    {
        Http::fake([
            'https://example.com/bom' => Http::response(self::contrastPage('<link rel="stylesheet" href="/css/bom.css">'), 200),
            'https://example.com/css/bom.css' => Http::response("\xEF\xBB\xBF@import url(colors.css); .x{margin:0}", 200),
            'https://example.com/css/colors.css' => Http::response('.t{color:#ccc;background:#fff}', 200),
            'https://example.com/data' => Http::response(self::contrastPage('<link rel="stylesheet" href="/css/data.css">'), 200),
            'https://example.com/css/data.css' => Http::response('@import url(data:text/css,.q{color:red}); @import url(https://cdn.test/c.css); .t{color:#111}', 200),
            'https://example.com/stray' => Http::response(self::contrastPage('<link rel="stylesheet" href="/css/stray.css">'), 200),
            'https://example.com/css/stray.css' => Http::response('@import url(dark.css) (prefers-color-scheme: dark); .t{color:#111}', 200),
            'https://example.com/css/dark.css' => Http::response('.a{color:red}} .t{color:#eee}', 200),
        ]);

        $bom = $this->fetcher()->fetch('https://example.com/bom');
        $this->assertStringContainsString('<style data-bfsg-inlined="/css/bom.css">.t{color:#ccc;background:#fff} .x{margin:0}</style>', $bom->html);
        $this->assertSame([['contrast.insufficient', Severity::Error, ['ratio' => '1.61', 'required' => 4.5, 'foreground' => '#cccccc', 'background' => '#ffffff']]], self::contrast($bom->html));

        $data = $this->fetcher()->fetch('https://example.com/data');
        $this->assertSame(['2 stylesheets on other origins were not inlined; contrast results are approximate.'], $data->warnings);
        $this->assertSame(2, HtmlDocument::fromHtml($data->html)->cssParser()->missingStylesheets());

        $stray = $this->fetcher()->fetch('https://example.com/stray');
        $this->assertStringContainsString('@media (prefers-color-scheme: dark){.a{color:red} .t{color:#eee}} .t{color:#111}', $stray->html);
        $this->assertSame([], self::contrast($stray->html), 'the dark rule stays behind its preference');
    }

    // Fix round 2: slashes and braces inside blocks and unquoted url() tokens of an imported sheet are kept as they are.
    public function test_slashes_and_url_braces_in_an_imported_sheet_are_kept(): void
    {
        // `.c` comes last: the parser itself still splits rules at a `}` inside an unquoted url() (3.2 backlog).
        $imported = '.a{font:12px/1.5 serif} .t{color:#ccc;background:#fff} .b{background:url(/img/x.png);color:rgb(0 0 0 / 50%);grid-area:1 / -1;aspect-ratio:16/9} .c{background:url(a}b.png)}';

        Http::fake([
            'https://example.com/slash' => Http::response(self::contrastPage('<link rel="stylesheet" href="/css/main.css">'), 200),
            'https://example.com/css/main.css' => Http::response('@import url(parts.css); .z{margin:0}', 200),
            'https://example.com/css/parts.css' => Http::response($imported, 200),
        ]);

        $page = $this->fetcher()->fetch('https://example.com/slash');

        $this->assertStringContainsString('<style data-bfsg-inlined="/css/main.css">'.$imported.' .z{margin:0}</style>', $page->html);
        $this->assertSame([['contrast.insufficient', Severity::Error, ['ratio' => '1.61', 'required' => 4.5, 'foreground' => '#cccccc', 'background' => '#ffffff']]], self::contrast($page->html));
    }

    // Final review I1: web-font stylesheets (bfsg.fetch.font_stylesheet_hosts), linked as in every Laravel starter kit or
    // imported as Vite keeps them, are neither loaded nor reported as cross-origin, and the Error stays definite.
    public function test_font_service_links_and_imports_are_not_cross_origin_stylesheets(): void
    {
        Http::fake([
            'https://example.com/page' => Http::response(self::contrastPage('<link rel="preconnect" href="https://fonts.bunny.net"><link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600" rel="stylesheet" /><link rel="stylesheet" href="/build/assets/app.css">'), 200),
            'https://example.com/build/assets/app.css' => Http::response("@import url('https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap'); @import url(//Fonts.GoogleApis.com/css?family=Roboto); .t{color:#ccc;background:#fff}", 200),
            'https://example.com/cdn' => Http::response(self::contrastPage('<link rel="stylesheet" href="/build/assets/cdn.css">'), 200),
            'https://example.com/build/assets/cdn.css' => Http::response("@import url('https://fonts.googleapis.com/css2?family=Inter'); @import url('https://cdn.example.net/theme.css'); .t{color:#ccc;background:#fff}", 200),
        ]);

        $page = $this->fetcher()->fetch('https://example.com/page');

        $this->assertSame([], $page->warnings);
        $this->assertStringContainsString('<style data-bfsg-inlined="/build/assets/app.css">  .t{color:#ccc;background:#fff}</style>', $page->html);
        $this->assertSame([['contrast.insufficient', Severity::Error, ['ratio' => '1.61', 'required' => 4.5, 'foreground' => '#cccccc', 'background' => '#ffffff']]], self::contrast($page->html));
        Http::assertNotSent(fn (Request $request) => ! str_starts_with($request->url(), 'https://example.com/'));

        // Another origin next to it still counts.
        $cdn = $this->fetcher()->fetch('https://example.com/cdn');
        $this->assertSame(['1 stylesheet on another origin was not inlined; contrast results are approximate.'], $cdn->warnings);
        $this->assertSame([
            ['contrast.insufficient', Severity::Warning, ['ratio' => '1.61', 'required' => 4.5, 'foreground' => '#cccccc', 'background' => '#ffffff']],
            ['contrast.stylesheets_missing', Severity::Notice, ['count' => 1]],
        ], self::contrast($cdn->html));
    }
}
