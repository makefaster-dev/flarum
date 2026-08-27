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

    // Drop icon-font preloads: they compete with the app bundle for
    // bandwidth before first paint, and icons are not the largest paint.
    // The fonts still load on demand through CSS font-face rules.
    (new Extend\Frontend('forum'))->content(function (Flarum\Frontend\Document $document) {
        $document->preloads = array_values(array_filter($document->preloads, function ($preload) {
            return ($preload['as'] ?? null) !== 'font';
        }));
    }),

    // Defer webfont loading until the app has booted. The browser starts
    // font downloads as soon as it parses the font-face rules, and those
    // bytes compete with the critical app bundle for bandwidth. Serve a
    // generated variant of the stylesheet with the font-face rules removed,
    // and re-inject them at the end of the body, after the boot scripts, so
    // fonts download once the largest paint is already on screen.
    (new Extend\Frontend('forum'))->content(function (Flarum\Frontend\Document $document) {
        $rewritten = [];

        foreach ($document->css as $url) {
            $path = parse_url($url, PHP_URL_PATH);
            $file = __DIR__.'/public'.$path;

            if (! $path || ! str_starts_with($path, '/assets/') || ! is_file($file) || ! str_ends_with($path, '.css')) {
                $rewritten[] = $url;
                continue;
            }

            $css = file_get_contents($file);
            preg_match_all('~@font-face\s*\{[^}]*\}~', $css, $matches);

            if (! $matches[0]) {
                $rewritten[] = $url;
                continue;
            }

            $variantPath = preg_replace('~\.css$~', '.deferred-fonts.css', $path);
            $variantFile = __DIR__.'/public'.$variantPath;

            // (Re)generate the variant whenever the compiled source is newer,
            // so republished assets pick it up automatically.
            if (! is_file($variantFile) || filemtime($variantFile) < filemtime($file)) {
                $stripped = str_replace($matches[0], '', $css);
                file_put_contents($variantFile, $stripped);
                file_put_contents($variantFile.'.gz', gzencode($stripped, 9));
            }

            $rewritten[] = preg_replace('~'.preg_quote($path, '~').'~', $variantPath, $url, 1);

            // Anchor relative url() references before the rules leave the
            // stylesheet's own directory.
            $fontCss = implode('', array_map(function ($rule) use ($path) {
                return preg_replace(
                    '~url\((["\']?)(?:\./)?(?!/|https?:|data:)~i',
                    'url($1'.rtrim(dirname($path), '/').'/',
                    $rule
                );
            }, $matches[0]));

            $document->foot[] = '<style>'.$fontCss.'</style>';
        }

        $document->css = $rewritten;
    }),
];
