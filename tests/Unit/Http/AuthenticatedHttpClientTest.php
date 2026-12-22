<?php

namespace ItsJustVita\LaravelBfsg\Tests\Unit\Http;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use ItsJustVita\LaravelBfsg\Http\AuthenticatedHttpClient;
use ItsJustVita\LaravelBfsg\Http\AuthenticationFailed;
use ItsJustVita\LaravelBfsg\Http\ResponseTooLarge;
use ItsJustVita\LaravelBfsg\Tests\Support\LoopbackOrigin;
use ItsJustVita\LaravelBfsg\Tests\Support\PerformanceBudget;
use ItsJustVita\LaravelBfsg\Tests\Support\ProxyVariables;
use ItsJustVita\LaravelBfsg\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

class AuthenticatedHttpClientTest extends TestCase
{
    use ProxyVariables;

    private const LOGIN_PAGE = '<html><head><meta name="csrf-token" content="meta-token"></head><body><form method="POST" action="/login">'
        .'<input type="hidden" name="_token" value="form-token"><input name="email"><input name="password" type="password"></form></body></html>';

    protected function tearDown(): void
    {
        $this->restoreProxyEnvironment();
        parent::tearDown();
    }

    private function client(): AuthenticatedHttpClient
    {
        return new AuthenticatedHttpClient;
    }

    /** A Laravel-like login page: GET sets XSRF-TOKEN + session, POST answers with $post. */
    private function fakeLogin(\Closure|array $post, string $url = 'https://app.example.com/login'): void
    {
        Http::fake(function (Request $request) use ($post, $url) {
            if ($request->url() === $url && $request->method() === 'GET') {
                return Http::response(self::LOGIN_PAGE, 200, ['Set-Cookie' => ['XSRF-TOKEN=xsrf%3Dvalue; Path=/', 'app_session=guest; Path=/; HttpOnly']]);
            }

            if ($request->url() === $url && $request->method() === 'POST') {
                return is_array($post) ? Http::response(...$post) : $post($request);
            }

            return Http::response('<html><body>Dashboard</body></html>', 200);
        });
    }

    private function failure(\Closure $attempt): AuthenticationFailed
    {
        try {
            $attempt();
        } catch (AuthenticationFailed $e) {
            return $e;
        }

        $this->fail('AuthenticationFailed was not thrown');
    }

    public function test_form_login_sends_the_csrf_token_and_the_cookies_of_the_login_page(): void
    {
        $this->fakeLogin(['', 302, ['Location' => 'https://app.example.com/dashboard', 'Set-Cookie' => 'app_session=authenticated; Path=/; HttpOnly']]);

        $client = $this->client();
        $client->loginWithForm('https://app.example.com/login', 'user@example.com', 'secret', ['remember' => '1']);
        $client->get('https://app.example.com/dashboard');

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request['_token'] === 'form-token'
            && $request['email'] === 'user@example.com'
            && $request['password'] === 'secret'
            && $request['remember'] === '1'
            && $request->hasHeader('X-XSRF-TOKEN', 'xsrf=value')
            && str_contains($request->header('Cookie')[0] ?? '', 'app_session=guest'));

        Http::assertSent(fn (Request $request) => $request->url() === 'https://app.example.com/dashboard'
            && str_contains($request->header('Cookie')[0] ?? '', 'app_session=authenticated')
            && str_contains($request->header('Cookie')[0] ?? '', 'XSRF-TOKEN=xsrf%3Dvalue'));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function quotedTokenFields(): array
    {
        return [
            'double quotes' => ['<input type="hidden" name="_token" value="abc123">', 'abc123'],
            'single quotes' => ["<input type='hidden' name='_token' value='abc123'>", 'abc123'],
            'value first' => ['<input value="abc123" type="hidden" name="_token">', 'abc123'],
            'upper case' => ['<INPUT TYPE="hidden" NAME="_token" VALUE="abc123">', 'abc123'],
            'entities' => ['<input type="hidden" name="_token" value="a&amp;b">', 'a&b'],
            'self-closing' => ['<input type="hidden" name="_token" value="abc123" />', 'abc123'],
        ];
    }

    #[DataProvider('quotedTokenFields')]
    public function test_a_quoted_token_field_of_the_login_page_is_sent(string $input, string $expected): void
    {
        $this->assertTokenIsSent($input, $expected);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function unquotedTokenFields(): array
    {
        return [
            'as minifiers write it' => ['<input type=hidden name=_token value=abc123>', 'abc123'],
            'value first' => ['<input value=abc123 type=hidden name=_token>', 'abc123'],
            'before a self-closing slash' => ['<input type=hidden name=_token value=abc123 />', 'abc123'],
            'followed by another attribute' => ['<input type=hidden name=_token value=abc123 autocomplete=off>', 'abc123'],
            'name quoted, value not' => ['<input type="hidden" name="_token" value=abc123>', 'abc123'],
            'upper case' => ['<INPUT TYPE=hidden NAME=_token VALUE=abc123>', 'abc123'],
            'a newline ends the value' => ["<input type=hidden\nname=_token\nvalue=abc123\n>", 'abc123'],
            'base64 characters' => ['<input type=hidden name=_token value=a+b/c==>', 'a+b/c=='],
        ];
    }

    #[DataProvider('unquotedTokenFields')]
    public function test_an_unquoted_token_field_of_the_login_page_is_sent(string $input, string $expected): void
    {
        $this->assertTokenIsSent($input, $expected);
    }

    private function assertTokenIsSent(string $input, string $expected): void
    {
        $page = '<html><head><meta name="csrf-token" content="meta-token"></head><body><form method="POST" action="/login">'
            .$input.'<input name="email"><input name="password" type="password"></form></body></html>';
        Http::fake(fn (Request $request) => $request->method() === 'GET'
            ? Http::response($page, 200)
            : Http::response('', 302, ['Location' => '/home']));

        $this->client()->loginWithForm('https://app.example.com/login', 'u', 'p');

        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request['_token'] === $expected);
    }

    /** @return array<string, array{0: string}> */
    public static function decoysBeforeTheField(): array
    {
        return [
            'comment' => ['<!-- <input type=hidden name=_token value=decoy> -->'],
            'unclosed-looking comment text' => ['<!-- <input name="_token" value="decoy"> --><!-- x -->'],
            'textarea' => ['<textarea><input type=hidden name=_token value=decoy></textarea>'],
            'script' => ['<SCRIPT>document.write("<input type=hidden name=_token value=decoy>")</SCRIPT >'],
            'style' => ['<style><input name=_token value=decoy></style>'],
        ];
    }

    #[DataProvider('decoysBeforeTheField')]
    public function test_a_token_field_inside_a_comment_textarea_script_or_style_is_skipped(string $decoy): void
    {
        $this->assertTokenIsSent($decoy.'<input type=hidden name=_token value=abc123>', 'abc123');
    }

    public function test_a_script_that_merely_starts_like_a_raw_text_element_does_not_hide_the_field(): void
    {
        $this->assertTokenIsSent('<scripts><input type=hidden name=_token value=abc123>', 'abc123');
    }

    public function test_a_token_field_without_a_value_falls_back_to_the_meta_token(): void
    {
        $this->assertTokenIsSent('<input type="hidden" name="_token">', 'meta-token');
    }

    #[Group('performance')]
    public function test_a_login_page_of_unclosed_token_inputs_is_read_in_linear_time(): void
    {
        $page = '<html><body>'.str_repeat('<input name=_token ', 20000).'</body></html>';
        Http::fake(fn (Request $request) => $request->method() === 'GET'
            ? Http::response($page, 200)
            : Http::response('', 302, ['Location' => '/home']));

        $start = microtime(true);
        $this->client()->loginWithForm('https://app.example.com/login', 'u', 'p');
        $elapsed = microtime(true) - $start;

        $this->assertLessThan(PerformanceBudget::seconds(1.0), $elapsed, sprintf('took %.3f s', $elapsed));
    }

    public function test_form_login_uses_custom_field_names(): void
    {
        $this->fakeLogin(['', 302, ['Location' => '/home']]);

        $this->client()->loginWithForm('https://app.example.com/login', 'jane', 'pw', [], ['username' => 'username', 'password' => 'pass']);

        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request['username'] === 'jane' && $request['pass'] === 'pw' && ! isset($request['email']));
    }

    public function test_form_login_with_a_2xx_answer_needs_a_session_cookie_and_no_login_form(): void
    {
        $this->fakeLogin(['<html>ok</html>', 200]);

        $this->client()->loginWithForm('https://app.example.com/login', 'u', 'p'); // app_session from the login page
        $this->assertSame('no_session', $this->failure(fn () => $this->client()->loginWithForm('https://other.example.com/login', 'u', 'p'))->reason);
    }

    public function test_a_2xx_answer_that_renders_the_login_form_again_is_a_failure(): void
    {
        $this->fakeLogin([self::LOGIN_PAGE, 200]); // "These credentials do not match" re-rendered with 200, guest session unchanged

        $this->assertSame('credentials', $this->failure(fn () => $this->client()->loginWithForm('https://app.example.com/login', 'u', 'wrong'))->reason);
    }

    public function test_a_2xx_answer_with_the_login_form_fails_even_with_a_reissued_session_cookie(): void
    {
        // EncryptCookies re-encrypts laravel_session on every response, so a changed cookie value proves nothing
        $this->fakeLogin([self::LOGIN_PAGE, 200, ['Set-Cookie' => 'app_session=reissued; Path=/']]);
        $this->assertSame('credentials', $this->failure(fn () => $this->client()->loginWithForm('https://app.example.com/login', 'u', 'p'))->reason);
    }

    public function test_a_2xx_answer_with_a_form_posting_to_the_login_url_is_a_failure(): void
    {
        $this->fakeLogin(['<html><body><form method="post" action="https://app.example.com/login"><input name="pin"></form></body></html>', 200, ['Set-Cookie' => 'app_session=reissued; Path=/']]);
        $this->assertSame('credentials', $this->failure(fn () => $this->client()->loginWithForm('https://app.example.com/login', 'u', 'p', [], ['password' => 'pin']))->reason, 'a form posting to the login URL');
    }

    public function test_a_2xx_page_with_an_unrelated_form_is_a_login(): void
    {
        $this->fakeLogin(['<html><body><form action="/search"><input name="q"></form></body></html>', 200, ['Set-Cookie' => 'app_session=user; Path=/']]);

        $this->client()->loginWithForm('https://app.example.com/login', 'u', 'p');
        $this->addToAssertionCount(1);
    }

    public function test_a_json_2xx_that_reports_a_failure_is_a_credentials_failure(): void
    {
        foreach ([['ok' => false], ['success' => false], ['errors' => ['email' => ['These credentials do not match our records.']]]] as $body) {
            Http::fake(['*' => Http::response($body, 200, ['Set-Cookie' => 'api_session='.uniqid().'; Path=/'])]);

            $this->assertSame('credentials', $this->failure(fn () => $this->client()->loginWithJson('https://api.example.com/login', 'u', 'p'))->reason, json_encode($body));
        }
    }

    public function test_a_two_factor_challenge_is_a_failure(): void
    {
        $this->fakeLogin(['', 302, ['Location' => '/two-factor-challenge']]);
        $this->assertSame('two_factor', $this->failure(fn () => $this->client()->loginWithForm('https://app.example.com/login', 'u', 'p'))->reason);
    }

    public function test_a_json_two_factor_answer_is_a_failure(): void
    {
        Http::fake(['*' => Http::response(['two_factor' => true], 200, ['Set-Cookie' => 'api_session=pending; Path=/'])]);
        $this->assertSame('two_factor', $this->failure(fn () => $this->client()->loginWithJson('https://api.example.com/login', 'u', 'p'))->reason);
    }

    public function test_json_login_redirected_back_to_the_login_page_is_a_failure(): void
    {
        Http::fake(['*' => Http::response('', 302, ['Location' => '/login', 'Set-Cookie' => 'api_session=guest; Path=/'])]);

        $this->assertSame('credentials', $this->failure(fn () => $this->client()->loginWithJson('https://api.example.com/login', 'u', 'p'))->reason);
    }

    public function test_sanctum_login_needs_a_regenerated_session(): void
    {
        Http::fake([
            'https://spa.example.com/sanctum/csrf-cookie' => Http::response('', 204, ['Set-Cookie' => ['XSRF-TOKEN=abc; Path=/', 'spa_session=guest; Path=/']]),
            '*' => Http::response('', 204),
        ]);

        $this->assertSame('no_session', $this->failure(fn () => $this->client()->loginWithSanctum('https://spa.example.com', 'u', 'p'))->reason);
    }

    public function test_form_login_failures_name_their_cause(): void
    {
        $post = [];
        $this->fakeLogin(function () use (&$post) {
            return Http::response(...$post);
        });

        $cases = [
            'csrf' => ['', 419],
            'validation' => [['message' => 'The given data was invalid.', 'errors' => ['email' => ['These credentials do not match our records.']]], 422],
            'credentials' => ['', 401],
        ];

        foreach ($cases as $reason => $response) {
            $post = $response;
            $failure = $this->failure(fn () => $this->client()->loginWithForm('https://app.example.com/login', 'u', 'p'));

            $this->assertSame($reason, $failure->reason, $reason);
            $this->assertStringContainsString('https://app.example.com/login', $failure->getMessage());
        }

        $this->assertStringContainsString('These credentials do not match our records.', $this->failure(function () use (&$post) {
            $post = [['errors' => ['email' => ['These credentials do not match our records.']]], 422];
            $this->client()->loginWithForm('https://app.example.com/login', 'u', 'p');
        })->getMessage());
    }

    public function test_a_redirect_back_to_the_login_page_means_invalid_credentials(): void
    {
        $this->fakeLogin(['', 302, ['Location' => '/login']]);

        $failure = $this->failure(fn () => $this->client()->loginWithForm('https://app.example.com/login', 'u', 'wrong'));

        $this->assertSame('credentials', $failure->reason);
        $this->assertNull($failure->status);
    }

    public function test_an_unreachable_or_missing_login_page_fails_early(): void
    {
        Http::fake(fn (Request $request) => $request->url() === 'https://nowhere.invalid/login'
            ? throw new ConnectionException('cURL error 6: Could not resolve host')
            : Http::response('Not Found', 404));

        $this->assertSame('login_page', $this->failure(fn () => $this->client()->loginWithForm('https://app.example.com/login', 'u', 'p'))->reason);
        $failure = $this->failure(fn () => $this->client()->loginWithForm('https://nowhere.invalid/login', 'u', 'p'));
        $this->assertSame('connection', $failure->reason);
        $this->assertStringContainsString('Could not resolve host', $failure->getMessage());
    }

    public function test_json_login_turns_a_token_into_a_bearer_header(): void
    {
        $payloads = ['a' => ['token' => 't-a'], 'b' => ['access_token' => 't-b', 'token_type' => 'Bearer'], 'c' => ['data' => ['token' => 't-c']]];

        Http::fake(function (Request $request) use ($payloads) {
            preg_match('~https://api\.example\.com/(\w)/login~', $request->url(), $m);

            return $m === [] ? Http::response('{}', 200) : Http::response($payloads[$m[1]], 200);
        });

        foreach (array_keys($payloads) as $api) {
            $client = $this->client();
            $client->loginWithJson("https://api.example.com/$api/login", 'user@example.com', 'secret', ['device' => 'ci']);
            $client->get("https://api.example.com/$api/data");

            Http::assertSent(fn (Request $request) => $request->url() === "https://api.example.com/$api/data" && $request->hasHeader('Authorization', "Bearer t-$api"));
        }

        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.example.com/a/login'
            && $request->isJson() && $request['email'] === 'user@example.com' && $request['device'] === 'ci'
            && $request->hasHeader('Accept', 'application/json'));
    }

    public function test_json_login_without_token_or_session_fails(): void
    {
        Http::fake(['*' => Http::response(['ok' => true], 200)]);

        $this->assertSame('no_session', $this->failure(fn () => $this->client()->loginWithJson('https://api.example.com/login', 'u', 'p'))->reason);
    }

    public function test_sanctum_login_uses_the_csrf_cookie_origin_and_referer(): void
    {
        Http::fake([
            'https://spa.example.com/sanctum/csrf-cookie' => Http::response('', 204, ['Set-Cookie' => ['XSRF-TOKEN=abc%3D; Path=/', 'spa_session=guest; Path=/']]),
            'https://spa.example.com/auth/login' => Http::response('', 204, ['Set-Cookie' => 'spa_session=user; Path=/']),
            '*' => Http::response('<html></html>', 200),
        ]);

        $client = $this->client();
        $client->loginWithSanctum('https://spa.example.com/', 'user@example.com', 'secret', '/auth/login');
        $client->get('https://spa.example.com/dashboard');

        Http::assertSent(fn (Request $request) => $request->url() === 'https://spa.example.com/auth/login'
            && $request->hasHeader('X-XSRF-TOKEN', 'abc=')
            && $request->hasHeader('Origin', 'https://spa.example.com')
            && $request->hasHeader('Referer', 'https://spa.example.com/')
            && str_contains($request->header('Cookie')[0] ?? '', 'spa_session=guest'));
        Http::assertSent(fn (Request $request) => $request->url() === 'https://spa.example.com/dashboard' && str_contains($request->header('Cookie')[0] ?? '', 'spa_session=user'));
    }

    public function test_sanctum_login_without_xsrf_cookie_is_a_csrf_failure(): void
    {
        Http::fake(['*' => Http::response('', 204)]);

        $this->assertSame('csrf', $this->failure(fn () => $this->client()->loginWithSanctum('https://spa.example.com', 'u', 'p'))->reason);
    }

    public function test_every_set_cookie_header_is_stored_and_sent_back(): void
    {
        Http::fake([
            'https://example.com/start' => Http::response('', 200, ['Set-Cookie' => ['a=1; Path=/', 'b=2; Path=/', 'laravel_session=s; Path=/; HttpOnly']]),
            '*' => Http::response('', 200),
        ]);

        $client = $this->client();
        $client->get('https://example.com/start');
        $client->get('https://example.com/next');
        $client->get('https://elsewhere.example.org/');

        $this->assertTrue($client->hasSessionCookie('https://example.com/'));
        $this->assertFalse($client->hasSessionCookie('https://elsewhere.example.org/'));
        Http::assertSent(fn (Request $request) => $request->url() === 'https://example.com/next' && ($request->header('Cookie')[0] ?? '') === 'a=1; b=2; laravel_session=s');
        Http::assertSent(fn (Request $request) => $request->url() === 'https://elsewhere.example.org/' && ! $request->hasHeader('Cookie'));
    }

    public function test_the_app_session_cookie_name_counts_for_the_same_app(): void
    {
        config()->set('app.url', 'https://shop.example.com');
        config()->set('session.cookie', 'shopcookie');
        Http::fake(['*' => Http::response('', 200, ['Set-Cookie' => 'shopcookie=x; Path=/'])]);

        $client = $this->client();
        $client->get('https://shop.example.com/');

        $this->assertTrue($client->hasSessionCookie('https://shop.example.com/cart'));
    }

    public function test_token_header_and_session_cookie_helpers(): void
    {
        Http::fake(['*' => Http::response('', 200)]);

        $client = $this->client()
            ->withJwt('jwt-1')
            ->withApiKey('key-2', 'X-Custom-Key')
            ->withHeaders(['X-Tenant' => 'acme'])
            ->withSessionCookie('laravel_session', 'from-browser', 'https://app.example.com/dashboard');
        $client->get('https://app.example.com/dashboard');

        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer jwt-1')
            && $request->hasHeader('X-Custom-Key', 'key-2')
            && $request->hasHeader('X-Tenant', 'acme')
            && ($request->header('Cookie')[0] ?? '') === 'laravel_session=from-browser');
        $this->assertSame('Bearer b', $this->client()->withBearer('b')->headers()['Authorization']);
    }

    public function test_request_factory_applies_timeout_tls_user_agent_and_no_redirects(): void
    {
        config()->set('bfsg.fetch.timeout', 12);
        config()->set('bfsg.fetch.verify_ssl', false);
        config()->set('bfsg.fetch.user_agent', 'bfsg-test/1.0');
        $options = [];

        Http::fake(function (Request $request, array $requestOptions) use (&$options) {
            $options = $requestOptions;

            return Http::response('', 302, ['Location' => '/elsewhere']);
        });

        $response = $this->client()->get('https://self-signed.test/');

        $this->assertSame(302, $response->status(), 'redirects are not followed');
        $this->assertFalse($options['verify']);
        $this->assertSame(12, $options['timeout']);
        $this->assertFalse($options['allow_redirects']);
        Http::assertSent(fn (Request $request) => $request->hasHeader('User-Agent', 'bfsg-test/1.0'));
        $this->assertTrue((new AuthenticatedHttpClient(verifySsl: true))->verifiesSsl());
        $this->assertFalse((new AuthenticatedHttpClient)->withVerifySsl(false)->verifiesSsl());
    }

    public function test_credentials_are_read_from_the_environment(): void
    {
        putenv('BFSG_AUTH_EMAIL=ci@example.com');
        putenv('BFSG_AUTH_PASSWORD=from-env');
        putenv('BFSG_AUTH_TOKEN');

        try {
            $this->assertSame(['email' => 'ci@example.com', 'password' => 'from-env', 'token' => null], AuthenticatedHttpClient::credentialsFromEnv());
        } finally {
            putenv('BFSG_AUTH_EMAIL');
            putenv('BFSG_AUTH_PASSWORD');
        }
    }

    public function test_credentials_come_from_config_when_env_is_not_loaded(): void
    {
        config()->set('bfsg.authentication.email', 'cfg@example.com');
        config()->set('bfsg.authentication.password', 'cfg-secret');
        config()->set('bfsg.authentication.token', '');

        $this->assertSame(['email' => 'cfg@example.com', 'password' => 'cfg-secret', 'token' => null], AuthenticatedHttpClient::credentialsFromEnv());
    }

    public function test_credentials_fall_back_to_env_when_config_keys_are_absent(): void
    {
        config()->set('bfsg.authentication', ['default_login_url' => '/login']);
        putenv('BFSG_AUTH_EMAIL=ci@example.com');
        putenv('BFSG_AUTH_PASSWORD=from-env');

        try {
            $this->assertSame(['email' => 'ci@example.com', 'password' => 'from-env', 'token' => null], AuthenticatedHttpClient::credentialsFromEnv());
        } finally {
            putenv('BFSG_AUTH_EMAIL');
            putenv('BFSG_AUTH_PASSWORD');
        }
    }

    public function test_credentials_fall_back_to_env_when_config_values_are_null_or_empty(): void
    {
        putenv('BFSG_AUTH_EMAIL=ci@example.com');
        putenv('BFSG_AUTH_PASSWORD=from-env');
        putenv('BFSG_AUTH_TOKEN=tok-env');

        try {
            foreach ([null, ''] as $value) {
                config()->set('bfsg.authentication.email', $value);
                config()->set('bfsg.authentication.password', $value);
                config()->set('bfsg.authentication.token', $value);

                $this->assertSame(['email' => 'ci@example.com', 'password' => 'from-env', 'token' => 'tok-env'], AuthenticatedHttpClient::credentialsFromEnv(), var_export($value, true));
            }
        } finally {
            putenv('BFSG_AUTH_EMAIL');
            putenv('BFSG_AUTH_PASSWORD');
            putenv('BFSG_AUTH_TOKEN');
        }
    }

    public function test_login_failure_messages_do_not_contain_url_credentials(): void
    {
        $url = 'https://deploy:s3cret@staging.example.com/login';
        $failures = [
            AuthenticationFailed::csrf($url),
            AuthenticationFailed::csrf($url, null),
            AuthenticationFailed::credentials($url, 401),
            AuthenticationFailed::credentials($url, null),
            AuthenticationFailed::validation($url, 'bad'),
            AuthenticationFailed::validation($url, 'The form at '.$url.' rejected the email'),
            AuthenticationFailed::validation($url, null),
            AuthenticationFailed::noSession($url, 200),
            AuthenticationFailed::twoFactor($url),
            AuthenticationFailed::loginPage($url, 500),
            AuthenticationFailed::connection($url, 'cURL error 6: Could not resolve host for '.$url),
        ];

        foreach ($failures as $failure) {
            $this->assertStringNotContainsString('s3cret', $failure->getMessage());
            $this->assertStringNotContainsString('deploy:', $failure->getMessage());
            $this->assertStringContainsString('https://staging.example.com/login', $failure->getMessage());
        }
    }

    // Not only those of the login URL: a proxy, a redirect target, what the server answers
    public function test_login_failure_messages_do_not_contain_credentials_of_another_url(): void
    {
        $failures = [
            AuthenticationFailed::connection('https://staging.example.com/login', 'cURL error 5: Could not resolve proxy: http://proxy:s3cret@proxy.test:8080/'),
            AuthenticationFailed::validation('https://staging.example.com/login', 'No answer from mysql://root:s3cret@db.internal/app'),
        ];

        $this->assertSame('Could not reach the login URL https://staging.example.com/login: cURL error 5: Could not resolve proxy: http://proxy.test:8080/', $failures[0]->getMessage());
        $this->assertStringContainsString(': No answer from mysql://db.internal/app.', $failures[1]->getMessage());
    }

    public function test_a_login_against_a_url_with_credentials_fails_without_them_in_the_message(): void
    {
        $this->fakeLogin(['', 401], 'https://staging.example.com/login');

        $failure = $this->failure(fn () => $this->client()->loginWithForm('https://deploy:s3cret@staging.example.com/login', 'u', 'p'));

        $this->assertStringNotContainsString('s3cret', $failure->getMessage());
    }

    public function test_credential_headers_are_bound_to_one_origin(): void
    {
        Http::fake(['https://api.example.com/login' => Http::response(['token' => 'from-login'], 200), '*' => Http::response('', 200)]);

        $unbound = $this->client()->withBearer('first-origin');
        $unbound->get('https://app.example.com/a');
        $unbound->get('https://app.example.com:444/b');
        $unbound->get('https://elsewhere.example.org/c');

        $login = $this->client();
        $login->loginWithJson('https://api.example.com/login', 'u', 'p');
        $login->get('https://api.example.com/data');
        $login->get('http://api.example.com/data');
        $login->get('https://cdn.example.net/x');

        Http::assertSent(fn (Request $request) => $request->url() === 'https://app.example.com/a' && $request->hasHeader('Authorization', 'Bearer first-origin'));
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.example.com/data' && $request->hasHeader('Authorization', 'Bearer from-login'));

        foreach (['https://app.example.com:444/b', 'https://elsewhere.example.org/c', 'http://api.example.com/data', 'https://cdn.example.net/x'] as $url) {
            Http::assertNotSent(fn (Request $request) => $request->url() === $url && $request->hasHeader('Authorization'));
        }
    }

    public function test_a_given_session_cookie_is_host_only_and_never_sent_over_http(): void
    {
        Http::fake(['*' => Http::response('', 200)]);

        $client = $this->client()->withSessionCookie('laravel_session', 'from-browser', 'https://app.example.com/dashboard');
        $this->assertTrue($client->hasSessionCookie('https://app.example.com/'));
        $client->get('https://sub.app.example.com/');
        $client->get('http://app.example.com/');

        Http::assertNotSent(fn (Request $request) => $request->hasHeader('Cookie'));
    }

    public function test_tls_verification_stays_on_unless_explicitly_disabled(): void
    {
        foreach ([[null, true], ['', true], ['null', true], ['garbage', true], [true, true], ['true', true], ['0', false], ['false', false], [false, false]] as [$value, $expected]) {
            config()->set('bfsg.fetch.verify_ssl', $value);
            $this->assertSame($expected, (new AuthenticatedHttpClient)->verifiesSsl(), var_export($value, true));
        }
    }

    public function test_credentials_are_read_from_server_and_env_variables(): void
    {
        $_SERVER['BFSG_AUTH_TOKEN'] = 'server-token';
        $_ENV['BFSG_AUTH_EMAIL'] = 'env@example.com';

        try {
            $this->assertSame(['email' => 'env@example.com', 'password' => null, 'token' => 'server-token'], AuthenticatedHttpClient::credentialsFromEnv());
        } finally {
            unset($_SERVER['BFSG_AUTH_TOKEN'], $_ENV['BFSG_AUTH_EMAIL']);
        }
    }

    public function test_a_response_larger_than_the_limit_is_rejected(): void
    {
        Http::fake(['*' => Http::response(str_repeat('x', 11), 200)]);

        try {
            $this->client()->get('https://example.com/big', [], 10);
            $this->fail('ResponseTooLarge was not thrown');
        } catch (ResponseTooLarge $e) {
            $this->assertSame(10, $e->limit);
        }

        $this->assertSame(11, strlen($this->client()->get('https://example.com/big', [], 11)->body()));
    }

    public function test_global_options_are_not_applied(): void
    {
        Http::globalOptions(['headers' => ['X-Leak' => '1'], 'proxy' => 'http://proxy.internal:3128']);
        Http::fake(function (Request $request, array $options) {
            return Http::response(isset($options['proxy']) ? 'proxied' : 'direct', 200);
        });

        $response = $this->client()->get('https://third-party.example/');

        $this->assertSame('direct', $response->body());
        Http::assertSent(fn (Request $request) => ! $request->hasHeader('X-Leak'));
    }

    public function test_global_request_and_response_middleware_is_not_applied(): void
    {
        Http::globalRequestMiddleware(fn ($request) => $request->withHeader('Authorization', 'Bearer INTERNAL'));
        Http::globalMiddleware(fn (callable $handler) => fn ($request, array $options) => $handler($request->withHeader('X-Internal', 'yes'), $options));
        Http::globalResponseMiddleware(fn ($response) => $response->withHeader('X-Rewritten', 'yes'));
        Http::fake(['*' => Http::response('<html></html>', 200)]);

        $response = $this->client()->get('https://third-party.example/');

        $this->assertSame('', $response->header('X-Rewritten'));
        Http::assertSent(fn (Request $request) => ! $request->hasHeader('Authorization') && ! $request->hasHeader('X-Internal'));
    }

    public function test_fakes_stray_request_prevention_and_recording_still_apply(): void
    {
        Http::fake(['https://faked.example/*' => Http::response('faked', 200)]);

        $this->assertSame('faked', $this->client()->get('https://faked.example/page')->body());
        Http::assertSent(fn (Request $request) => $request->url() === 'https://faked.example/page');
        Http::assertSentCount(1);

        try {
            $this->client()->get('https://stray.example/');
            $this->fail('a stray request was sent');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('without a matching fake', $e->getMessage());
        }
    }

    public function test_origins_accept_a_bare_host_as_https_and_reject_garbage(): void
    {
        $this->assertSame('https://example.com:443', AuthenticatedHttpClient::origin('example.com'));
        $this->assertSame('https://example.com:8443', AuthenticatedHttpClient::origin('Example.COM:8443'));
        $this->assertSame('http://x.test:80', AuthenticatedHttpClient::origin('http://x.test/path?q=1'));
        $this->assertSame('https://[::1]:443', AuthenticatedHttpClient::origin('https://[::1]/'));

        foreach (['', '   ', 'not a url', '://', 'https://', 'http:///path', 'ftp://example.com/'] as $invalid) {
            try {
                AuthenticatedHttpClient::origin($invalid);
                $this->fail("origin('$invalid') did not throw");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        Http::fake(['*' => Http::response('', 200)]);
        $this->client()->withBearer('t', 'api.example.com')->get('https://api.example.com/x');
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer t'));
    }

    /** An origin on 127.0.0.1 served to real libcurl: /gzip?n=N decodes to about N bytes, /plain?n=N is N bytes uncompressed. */
    private function loopback(): LoopbackOrigin
    {
        $this->clearProxyEnvironment();
        $origin = new LoopbackOrigin(function (string $target): string {
            parse_str((string) parse_url($target, PHP_URL_QUERY), $query);
            $n = (int) ($query['n'] ?? 0);
            $unit = '<p>Absatz mit Text.</p>';

            return match (parse_url($target, PHP_URL_PATH)) {
                '/gzip' => LoopbackOrigin::response(200, ['Content-Type' => 'text/html', 'Content-Encoding' => 'gzip'], LoopbackOrigin::gzip($n, $unit)),
                default => LoopbackOrigin::response(200, ['Content-Type' => 'text/html'], str_repeat($unit, intdiv($n, strlen($unit))), false),
            };
        });
        $origin->install();

        return $origin;
    }

    public function test_compressed_body_over_the_cap_is_aborted_while_decoding(): void
    {
        $origin = $this->loopback();
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage(true);

        try {
            $this->client()->get($origin->url('/gzip?n='.(32 << 20)), maxBytes: 5 << 20);
            $this->fail('Expected ResponseTooLarge.');
        } catch (ResponseTooLarge $e) {
            $this->assertSame(5 << 20, $e->limit);
        }

        $this->assertLessThan(3 * (5 << 20), memory_get_peak_usage(true) - $before);
    }

    public function test_uncompressed_body_over_the_cap_is_still_aborted(): void
    {
        $origin = $this->loopback();

        $this->expectException(ResponseTooLarge::class);
        $this->client()->get($origin->url('/plain?n='.(12 << 20)), maxBytes: 5 << 20);
    }

    public function test_body_under_the_cap_is_returned_unchanged(): void
    {
        $origin = $this->loopback();

        $gzip = $this->client()->get($origin->url('/gzip?n=100000'), maxBytes: 5 << 20);
        $plain = $this->client()->get($origin->url('/plain?n=100000'), maxBytes: 5 << 20);

        $this->assertStringStartsWith('<p>Absatz mit Text.</p>', $gzip->body());
        $this->assertGreaterThanOrEqual(100000, strlen($gzip->body()));
        $this->assertSame(str_repeat('<p>Absatz mit Text.</p>', intdiv(100000, 23)), $plain->body());
        $this->assertSame(200, $gzip->status());
    }

    public function test_faked_response_over_the_cap_is_still_rejected(): void
    {
        Http::fake(['*' => Http::response(str_repeat('a', 1001), 200)]);

        $this->expectException(ResponseTooLarge::class);
        $this->client()->get('https://example.com/', maxBytes: 1000);
    }
}
