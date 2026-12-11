<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Http\RequestJson;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\PathDisplay;
use App\Web\Setup\LibrarySuggestions;
use App\Web\Setup\SetupFolderCheck;
use App\Web\Setup\SetupLibraryCreation;
use App\Web\Setup\SetupStep;
use App\Web\Templating\ViewRenderer;

/**
 * The Libraries step of the guided setup: the suggestions, the path check, and the save that
 * creates the checked libraries.
 *
 * The step's page loads the suggestions after it is drawn, because asking every connection
 * waits on the slowest of them. Each folder's check loads on its own for the same reason.
 */
class SetupLibrariesController
{
    public function __construct(
        private readonly LibrarySuggestions   $suggestions,
        private readonly SetupFolderCheck     $folderCheck,
        private readonly SetupLibraryCreation $creation,
        private readonly ConnectionRegistry   $connectionRegistry,
        private readonly ViewRenderer         $viewRenderer,
        private readonly ResultHandler        $resultHandler,
        private readonly PathDisplay          $pathDisplay,
    ) {}

    /**
     * GET /setup/libraries/suggestions: the step's list, built from what the connections report.
     * A first run carries `?run=first`, and only then do the suggestions start checked.
     */
    public function suggestions(Request $request): Response
    {
        return Response::html($this->viewRenderer->render('partials/setup/library-suggestions.php', [
            'set'      => $this->suggestions->build(),
            'apps'     => $this->apps(),
            'firstRun' => $request->getStringQuery(SetupStep::FIRST_RUN_QUERY) === SetupStep::FIRST_RUN_VALUE,
        ]));
    }

    /**
     * POST /setup/libraries/folder: one folder's state and file count. A folder the user
     * chose posts `new`, and a configured library that overlaps it is named.
     */
    public function folder(Request $request): Response
    {
        $body = $request->getBodyParams();
        $path = trim(Cast::toString($body['path'] ?? ''));
        if ($path === '' && is_array($body['map'] ?? null)) {
            $path = trim(Cast::toString(array_values($body['map'])[0] ?? ''));
        }
        if ($path === '') {
            return Response::html('');
        }

        // Nothing below writes the session, and the check waits on the disk, so the browser's
        // other requests go on meanwhile.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        return Response::html($this->viewRenderer->render('partials/setup/folder-check.php', [
            'check' => $this->folderCheck->check($path, ($body['new'] ?? '') === '1'),
        ]));
    }

    /**
     * POST /setup/libraries/create: the step's save. Each checked library posts `library[]`,
     * and each folder chosen for a missing one posts `map[<key>]`.
     */
    public function create(Request $request): Response
    {
        $body = $request->getBodyParams();
        $plans = [];
        foreach (is_array($body['library'] ?? null) ? $body['library'] : [] as $posted) {
            $plans[] = RequestJson::decodeValue(Cast::toString($posted), $jsonError);
        }
        $chosen = is_array($body['map'] ?? null) ? $body['map'] : [];

        $created = $this->creation->create($plans, $chosen)->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($created->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($created, $this->pathDisplay->display(...))], 400);
        }
        $count = count($created->getValue());

        return Response::json([
            'ok'      => true,
            'created' => $count,
            'message' => 'Added ' . CountFormatter::withNoun($count, 'library', 'libraries') . '.',
        ]);
    }

    /**
     * Each connection's name and logo key by its id, for the logos a library row shows.
     *
     * @return array<string, array{name: string, logo: string}>
     */
    private function apps(): array
    {
        $apps = [];
        foreach ($this->connectionRegistry->getConnections() as $connection) {
            $apps[$connection->id] = [
                'name' => $connection->name,
                'logo' => ConnectionTypes::find($connection->type)->logo ?? '',
            ];
        }

        return $apps;
    }
}
