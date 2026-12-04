<?php

declare(strict_types=1);

namespace App\Web\Api\V1;

use App\Web\Api\V1\Controllers\ConnectionController;
use App\Web\Api\V1\Controllers\EventController;
use App\Web\Api\V1\Controllers\FileController;
use App\Web\Api\V1\Controllers\FilterPresetController;
use App\Web\Api\V1\Controllers\LibraryController;
use App\Web\Api\V1\Controllers\TagController;
use App\Web\Api\V1\Controllers\TitleController;
use App\Web\Api\V1\Controllers\VolumeController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Routing\Router;

/**
 * The routes of the library, its files and tags, the events and the connections: the reads,
 * the writes and the searches of docs/API.md "Resources". `api/openapi.yaml` describes each
 * one.
 */
final class V1LibraryRoutes
{
    public static function register(
        Router $router,
        LibraryController $libraries,
        TitleController $titles,
        VolumeController $volumes,
        FileController $files,
        TagController $tags,
        EventController $events,
        ConnectionController $connections,
        FilterPresetController $filterPresets,
    ): void {
        $router->get('/api/v1/libraries', fn(Request $r): Response => $libraries->index($r));
        $router->get('/api/v1/libraries/{key}', fn(Request $r): Response => $libraries->show($r));
        $router->post('/api/v1/libraries/{key}/scan', fn(Request $r): Response => $libraries->scan($r));

        $router->get('/api/v1/titles', fn(Request $r): Response => $titles->index($r));
        $router->post('/api/v1/titles/search', fn(Request $r): Response => $titles->search($r));
        $router->get('/api/v1/titles/{id}', fn(Request $r): Response => $titles->show($r));
        $router->get('/api/v1/titles/{id}/volumes', fn(Request $r): Response => $titles->volumes($r));
        $router->get('/api/v1/titles/{id}/tags', fn(Request $r): Response => $titles->tags($r));
        $router->patch('/api/v1/titles/{id}/tags', fn(Request $r): Response => $titles->updateTags($r));
        $router->get('/api/v1/titles/{id}/files', fn(Request $r): Response => $files->titleFiles($r));
        $router->get('/api/v1/titles/{id}/history', fn(Request $r): Response => $files->titleHistory($r));
        $router->post('/api/v1/titles/{id}/rescan', fn(Request $r): Response => $titles->rescan($r));

        $router->get('/api/v1/volumes/{id}', fn(Request $r): Response => $volumes->show($r));
        $router->get('/api/v1/volumes/{id}/entries', fn(Request $r): Response => $volumes->entries($r));
        $router->get('/api/v1/entries/{id}', fn(Request $r): Response => $volumes->entry($r));

        $router->get('/api/v1/files', fn(Request $r): Response => $files->index($r));
        $router->get('/api/v1/files/lookup', fn(Request $r): Response => $files->lookup($r));
        $router->post('/api/v1/files/search', fn(Request $r): Response => $files->search($r));
        $router->get('/api/v1/files/{id}', fn(Request $r): Response => $files->show($r));
        $router->get('/api/v1/files/{id}/mediainfo', fn(Request $r): Response => $files->mediainfo($r));
        $router->get('/api/v1/files/{id}/content', fn(Request $r): Response => $files->content($r));
        $router->get('/api/v1/files/{id}/history', fn(Request $r): Response => $files->history($r));
        $router->post('/api/v1/files/{id}/trash', fn(Request $r): Response => $files->trash($r));
        $router->post('/api/v1/files/{id}/restore', fn(Request $r): Response => $files->restore($r));

        $router->get('/api/v1/tags', fn(Request $r): Response => $tags->index($r));
        $router->post('/api/v1/tags', fn(Request $r): Response => $tags->create($r));
        $router->get('/api/v1/tags/{key}', fn(Request $r): Response => $tags->show($r));
        $router->patch('/api/v1/tags/{key}', fn(Request $r): Response => $tags->update($r));
        $router->delete('/api/v1/tags/{key}', fn(Request $r): Response => $tags->delete($r));

        $router->get('/api/v1/filter-presets', fn(Request $r): Response => $filterPresets->index($r));
        $router->get('/api/v1/filter-presets/{uid}', fn(Request $r): Response => $filterPresets->show($r));

        $router->get('/api/v1/events', fn(Request $r): Response => $events->index($r));

        $router->get('/api/v1/connections', fn(Request $r): Response => $connections->index($r));
        $router->get('/api/v1/connections/{key}', fn(Request $r): Response => $connections->show($r));
    }
}
