<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Analytics;

use Illuminate\Http\Request;

/**
 * Tells a request for a page from the other GET requests a page makes. It goes
 * by headers alone, because a visit is captured before the response exists.
 */
final class PageRequest
{
    /**
     * An Accept header that names an HTML type. Every browser names one when
     * it opens a page, and so does Inertia when it visits one.
     */
    private const string HTML_TYPE = '~(?:^|,)\s*(?:text/html|application/xhtml\+xml)\s*(?:[;,]|$)~i';

    /**
     * Inertia refreshing part of the page the visitor already has. The
     * component travels with every such refresh; the data header is missing
     * from one that names the props to leave out.
     *
     * @var list<string>
     */
    private const array PARTIAL_REFRESH_HEADERS = ['X-Inertia-Partial-Component', 'X-Inertia-Partial-Data'];

    public static function isForPage(Request $request): bool
    {
        return ! self::isPartialRefresh($request) && self::namesHtml($request);
    }

    private static function isPartialRefresh(Request $request): bool
    {
        return array_any(
            self::PARTIAL_REFRESH_HEADERS,
            static fn (string $header): bool => $request->headers->has($header),
        );
    }

    private static function namesHtml(Request $request): bool
    {
        return preg_match(self::HTML_TYPE, (string) $request->headers->get('Accept')) === 1;
    }
}
