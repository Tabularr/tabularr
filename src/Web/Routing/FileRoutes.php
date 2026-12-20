<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Web\Controllers\FileActionsController;
use App\Web\Controllers\FileCompareController;
use App\Web\Controllers\FileMediaInfoController;
use App\Web\Controllers\FileServeController;
use App\Web\Controllers\FileStreamController;
use App\Web\Controllers\FileSubtitleController;
use App\Web\Controllers\SubtitleApplyController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\Files\CurrentFile;
use App\Web\Services\Files\PlaybackSource;
use App\Web\Http\PlayedFile;

final class FileRoutes
{
    public static function register(
        Router $router,
        FileActionsController $actionsController,
        FileServeController $serveController,
        FileStreamController $streamController,
        FileSubtitleController $subtitleController,
        FileMediaInfoController $mediainfoController,
        \App\Web\Controllers\PlayerPreferencesController $playerPreferencesController,
        SubtitleApplyController $subtitleApplyController,
        FileCompareController $compareController,
        CurrentFile $current,
    ): void {
        // File operations
        $router->post('/ui/files/{mediaFileId}/restore', fn(Request $request): Response => $actionsController->restore($request));

        // File preview streaming. A page goes on with the file that took the place of the one it opened,
        // and a player with the one it plays.
        $router->get('/ui/files/{mediaFileId}/serve', fn(Request $request): Response => $serveController->serve($request->getStringQuery(PlayedFile::QUERY) === '1' ? $request : $current->routed($request)));
        $router->get('/ui/files/{mediaFileId}/download', fn(Request $request): Response => $serveController->download($current->routed($request)));
        $router->get('/ui/files/{mediaFileId}/trashed-serve', fn(Request $request): Response => $serveController->serveTrashedVersion($request));
        $router->get('/ui/files/{mediaFileId}/trashed-mediainfo', fn(Request $request): Response => $mediainfoController->trashedVersionMediaInfo($request));
        $router->get('/ui/trash-copies/{id}/serve', fn(Request $request): Response => $serveController->serveTrashCompanion($request));
        $router->get('/ui/trash-copies/{id}/mediainfo', fn(Request $request): Response => $mediainfoController->trashCompanionMediaInfo($request));
        // What changed between two versions of one file, read only.
        $router->get('/partials/files/{beforeId}/compare/{afterId}', fn(Request $request): Response => $compareController->compare($request));
        $router->get('/partials/staged/{id}/compare', fn(Request $request): Response => $compareController->staged($request));
        // A subtitle track a run wrote, beside the track it was made from, in a library video or a staged output.
        $router->get('/partials/files/{mediaFileId}/subtitle-tracks/compare', fn(Request $request): Response => $compareController->subtitleTracks($request, PlaybackSource::LibraryFile));
        $router->get('/partials/staged/{id}/outputs/{index}/subtitle-tracks/compare', fn(Request $request): Response => $compareController->subtitleTracks($request, PlaybackSource::StagedOutput));
        $router->get('/partials/tasks/{id}/nfo-compare', fn(Request $request): Response => $compareController->nfo($request));
        $router->get('/partials/tasks/{id}/written/{eventId}', fn(Request $request): Response => $compareController->written($request));
        $router->get('/partials/tasks/{id}/written-row/{rowId}', fn(Request $request): Response => $compareController->writtenRow($request));
        $router->get('/ui/files/{mediaFileId}/mediainfo', fn(Request $request): Response => $mediainfoController->mediainfo($current->routed($request)));
        $router->get('/ui/files/{mediaFileId}/subtitles', fn(Request $request): Response => $subtitleController->subtitles($current->routed($request)));
        $router->get('/ui/files/{mediaFileId}/subtitle-vtt', fn(Request $request): Response => $subtitleController->subtitleVtt($current->routed($request)));
        $router->get('/ui/files/{mediaFileId}/hls/{audioTrack}/probe', fn(Request $request): Response => $streamController->hlsProbe($request));
        // POST, not GET. Stopping a session kills a process and deletes its files, and a
        // GET that does that is reachable from an <img> tag on any page sharing this
        // host's cookie jar, which is the reasoning that made /logout POST only.
        $router->post('/ui/files/{mediaFileId}/hls/{audioTrack}/stop', fn(Request $request): Response => $streamController->hlsStop($request));
        $router->post('/ui/files/{mediaFileId}/hls/{audioTrack}/alive', fn(Request $request): Response => $streamController->hlsAlive($request));
        $router->post('/ui/hls/stop-all', fn(Request $request): Response => $streamController->hlsStopAll($request));
        $router->post('/ui/player/video-transcode', fn(Request $request): Response => $playerPreferencesController->saveVideoTranscode($request));
        $router->get('/ui/files/{mediaFileId}/hls/{audioTrack}/{asset}', fn(Request $request): Response => $streamController->hlsAsset($request));
        $router->get('/ui/files/{mediaFileId}/stream', fn(Request $request): Response => $streamController->stream($request));
        $router->get('/ui/files/{mediaFileId}/embedded-subtitle', fn(Request $request): Response => $subtitleController->embeddedSubtitle($request));

        // A staged output and a trash copy play as a library file plays: converted when the
        // browser cannot decode them, and with their embedded subtitles. Each is found by the
        // authority its own serve route uses, which PlaybackSubjects holds.
        $staged = PlaybackSource::StagedOutput;
        $router->get('/ui/staged/{id}/outputs/{index}/hls/{audioTrack}/probe', fn(Request $request): Response => $streamController->hlsProbe($request, $staged));
        $router->post('/ui/staged/{id}/outputs/{index}/hls/{audioTrack}/stop', fn(Request $request): Response => $streamController->hlsStop($request, $staged));
        $router->post('/ui/staged/{id}/outputs/{index}/hls/{audioTrack}/alive', fn(Request $request): Response => $streamController->hlsAlive($request, $staged));
        $router->get('/ui/staged/{id}/outputs/{index}/hls/{audioTrack}/{asset}', fn(Request $request): Response => $streamController->hlsAsset($request, $staged));
        $router->get('/ui/staged/{id}/outputs/{index}/embedded-subtitle', fn(Request $request): Response => $subtitleController->embeddedSubtitle($request, $staged));
        $copy = PlaybackSource::TrashCopy;
        $router->get('/ui/trash-copies/{id}/hls/{audioTrack}/probe', fn(Request $request): Response => $streamController->hlsProbe($request, $copy));
        $router->post('/ui/trash-copies/{id}/hls/{audioTrack}/stop', fn(Request $request): Response => $streamController->hlsStop($request, $copy));
        $router->post('/ui/trash-copies/{id}/hls/{audioTrack}/alive', fn(Request $request): Response => $streamController->hlsAlive($request, $copy));
        $router->get('/ui/trash-copies/{id}/hls/{audioTrack}/{asset}', fn(Request $request): Response => $streamController->hlsAsset($request, $copy));
        $router->get('/ui/trash-copies/{id}/embedded-subtitle', fn(Request $request): Response => $subtitleController->embeddedSubtitle($request, $copy));
        $router->get('/ui/staged/{id}/outputs/{index}/subtitles', fn(Request $request): Response => $subtitleController->stagedSubtitles($request));
        $router->get('/ui/staged/{id}/outputs/{index}/subtitle-vtt', fn(Request $request): Response => $subtitleController->stagedSubtitleVtt($request));
        $router->get('/ui/subtitles/cues', fn(Request $request): Response => $subtitleController->cues($request));
        $router->post('/ui/subtitles/apply/{action}/check', fn(Request $request): Response => $subtitleApplyController->check($request));
        $router->post('/ui/subtitles/apply/{action}', fn(Request $request): Response => $subtitleApplyController->apply($request));
        $router->get('/ui/subtitles/trash/waited', fn(Request $request): Response => $subtitleApplyController->trashWaited($request));
        $router->get('/ui/subtitles/changed', fn(Request $request): Response => $subtitleApplyController->changedFiles($request));
    }
}
