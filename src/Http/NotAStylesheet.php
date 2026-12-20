<?php

namespace ItsJustVita\LaravelBfsg\Http;

use RuntimeException;

/**
 * @internal
 *
 * A URL requested as a stylesheet answered with an HTML page (an error page with status 200): StylesheetInliner turns it into a warning.
 */
final class NotAStylesheet extends RuntimeException
{
    public function __construct(public readonly string $mediaType)
    {
        parent::__construct("answered with {$mediaType}, not CSS");
    }
}
