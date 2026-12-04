<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Web\Controllers\SubtitlePreviewController;
use App\Web\Http\Request;
use App\Web\Http\Response;

/** The preview column of Edit Subtitles. */
final class SubtitlePreviewRoutes
{
    public static function register(Router $router, SubtitlePreviewController $previewController): void
    {
        $router->get('/partials/subtitles/preview', fn(Request $request): Response => $previewController->preview($request));
        $router->get('/partials/subtitles/preview/raw', fn(Request $request): Response => $previewController->raw($request));
        $router->get('/ui/subtitles/source-file', fn(Request $request): Response => $previewController->sourceFile($request));
    }
}
