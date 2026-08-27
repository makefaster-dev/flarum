<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Flarum\Extend;
use Flarum\User\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Serve guest HTML pages with a short freshness window so repeat visits
 * within it skip the server round trip entirely, while changes still show
 * up within a minute. Logged-in responses are never cached.
 */
class ShortHtmlFreshnessMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);

        $actor = $request->getAttribute('actor');
        $isGuest = ! $actor instanceof User || $actor->isGuest();

        if (
            $request->getMethod() === 'GET'
            && $response->getStatusCode() === 200
            && str_contains($response->getHeaderLine('Content-Type'), 'text/html')
            && $isGuest
            && ! $response->hasHeader('Cache-Control')
        ) {
            return $response->withHeader('Cache-Control', 'private, max-age=60');
        }

        return $response;
    }
}

return [
    // Register extenders here to customize your forum!
    (new Extend\Middleware('forum'))->add(ShortHtmlFreshnessMiddleware::class),

    // Inline the render-blocking stylesheet so first paint does not wait on
    // an extra CSS round trip.
    (new Extend\Frontend('forum'))->content(function (Flarum\Frontend\Document $document) {
        $inline = '';
        $remaining = [];

        foreach ($document->css as $url) {
            $path = parse_url($url, PHP_URL_PATH);
            $file = __DIR__.'/public'.$path;

            if ($path && str_starts_with($path, '/assets/') && is_file($file)) {
                $inline .= file_get_contents($file);
            } else {
                $remaining[] = $url;
            }
        }

        if ($inline !== '') {
            $document->css = $remaining;
            $document->preHead[] = '<style>'.$inline.'</style>';
        }
    }),

    // Drop icon-font preloads: they compete with the app bundle for
    // bandwidth before first paint, and icons are not the largest paint.
    (new Extend\Frontend('forum'))->content(function (Flarum\Frontend\Document $document) {
        $document->preloads = array_values(array_filter($document->preloads, function ($preload) {
            return ($preload['as'] ?? null) !== 'font';
        }));
    }),
];
