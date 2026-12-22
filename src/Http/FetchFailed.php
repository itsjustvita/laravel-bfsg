<?php

namespace ItsJustVita\LaravelBfsg\Http;

use ItsJustVita\LaravelBfsg\Support\Sanitizer;
use RuntimeException;

/**
 * A page could not be fetched as HTML; `status` is the final HTTP status when there was one, `cause` what a page of this
 * application died of (InProcessFetcher), as the message shows it. Credentials in the URL (`user:pass@`) are removed from
 * `url`, `cause` and the message, and so are those of every other URL in them (Sanitizer::redactUrls()).
 */
final class FetchFailed extends RuntimeException
{
    /** Longest URL (in characters) a message shows; a longer one ends in "…". */
    private const MAX_URL_IN_MESSAGE = 200;

    public readonly string $url;

    public readonly ?string $cause;

    public function __construct(string $message, string $url, public readonly ?int $status = null, ?string $cause = null)
    {
        // The exact URL first: redact() reads one as a whole, redactUrls() has to find where it ends
        $redacted = UrlFetcher::redact($url);
        $redact = fn (string $text): string => Sanitizer::redactUrls($url === $redacted ? $text : str_replace($url, $redacted, $text));

        $this->url = Sanitizer::redactUrls($redacted);
        $this->cause = $cause === null ? null : $redact($cause);

        parent::__construct($redact($message));
    }

    public static function invalidUrl(string $url): self
    {
        return new self("Invalid URL: {$url} (expected an http(s) URL or a path of this application).", $url);
    }

    public static function hostNotAllowed(string $url, string $host): self
    {
        return new self("The host {$host} is not in the list of allowed hosts.", $url);
    }

    public static function privateAddress(string $url, string $host, string $address): self
    {
        return new self("The host {$host} resolves to {$address}, a non-public address (loopback, private, link-local, reserved or unspecified). List it in bfsg.mcp.allowed_hosts to allow it.", $url);
    }

    /**
     * A guarded fetch (MCP) would go through a proxy, which resolves the host itself, so the vetted addresses cannot be
     * pinned. The URL (possibly a redirect target the page chose) is shown without control characters, shortened.
     */
    public static function proxyNotAllowed(string $url): self
    {
        $shown = Sanitizer::truncate(Sanitizer::terminal(UrlFetcher::redact($url)), self::MAX_URL_IN_MESSAGE);

        return new self("Refusing to fetch {$shown} through a proxy: address pinning cannot be enforced. Set bfsg.mcp.allow_proxy to true to allow it.", $url);
    }

    public static function malformedAddress(string $url, string $host): self
    {
        return new self("The host {$host} looks like a numeric address but is not a valid IPv4 address.", $url);
    }

    public static function unsupportedHost(string $url, string $host): self
    {
        return new self("The host {$host} is not a plain ASCII host name (letters, digits, dots and hyphens; give internationalized names in punycode).", $url);
    }

    public static function unresolvable(string $url, string $host): self
    {
        return new self("The host {$host} does not resolve to any address.", $url);
    }

    public static function status(string $url, int $status, ?string $cause = null): self
    {
        return new self("Fetching {$url} failed with HTTP {$status}.".($cause === null ? '' : " Cause: {$cause}"), $url, $status, $cause);
    }

    /** The application died of $cause without an answer (InProcessFetcher). */
    public static function inProcess(string $url, string $cause): self
    {
        return new self("Fetching {$url} failed: {$cause}", $url, cause: $cause);
    }

    public static function notHtml(string $url, string $contentType): self
    {
        return new self("{$url} is not an HTML page (Content-Type: {$contentType}).", $url, 200);
    }

    public static function tooLarge(string $url, int $limit): self
    {
        return new self("{$url} is larger than {$limit} bytes.", $url);
    }

    public static function tooManyRedirects(string $url): self
    {
        return new self("Fetching {$url} stopped after ".UrlFetcher::MAX_REDIRECTS.' redirects.', $url);
    }

    public static function error(string $url, string $detail): self
    {
        return new self("Fetching {$url} failed: {$detail}", $url);
    }

    public static function connection(string $url, string $detail): self
    {
        return new self("Could not connect to {$url}: {$detail}", $url);
    }
}
