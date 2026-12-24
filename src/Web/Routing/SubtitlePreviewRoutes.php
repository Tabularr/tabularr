<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Web\Controllers\SubtitleCueImagesController;
use App\Web\Controllers\SubtitlePreviewController;
use App\Web\Controllers\SubtitleWaveformController;
use App\Web\Http\Request;
use App\Web\Http\Response;

/** The preview column of Edit Subtitles, and the waveform of its Edit step. */
final class SubtitlePreviewRoutes
{
    public static function register(Router $router, SubtitlePreviewController $previewController, SubtitleWaveformController $waveformController, SubtitleCueImagesController $cueImagesController): void
    {
        $router->get('/partials/subtitles/preview', fn(Request $request): Response => $previewController->preview($request));
        $router->get('/partials/subtitles/preview/raw', fn(Request $request): Response => $previewController->raw($request));
        $router->get('/ui/subtitles/source-file', fn(Request $request): Response => $previewController->sourceFile($request));
        $router->get('/ui/subtitles/cue-images', fn(Request $request): Response => $cueImagesController->images($request));
        $router->get('/ui/subtitles/waveform', fn(Request $request): Response => $waveformController->waveform($request));
        $router->post('/ui/subtitles/waveform/release', fn(Request $request): Response => $waveformController->release($request));
    }
}
