<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Model\PathMapper;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\ConnectionPathMappingStore;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\ConnectionPathMappingReport;
use App\Web\Services\ConnectionRootFolderProbe;

/**
 * HTTP boundary for the per-connection remote-to-local path mapping editor.
 *
 * It addresses connections by their key throughout. See
 * {@see ConnectionPathMappingStore} for why the mirror's integer id is not identity.
 */
final class ConnectionPathMappingController
{
    public function __construct(
        private readonly ConnectionPathMappingStore  $mappingStore,
        private readonly ConnectionRegistry          $connectionRegistry,
        private readonly ConnectionRootFolderProbe   $rootFolderProbe,
        private readonly ConnectionPathMappingReport $mappingReport,
        private readonly LibraryRegistry             $libraryRegistry,
        private readonly ResultHandler               $resultHandler,
        private readonly LoggerInterface             $logger,
    ) {}

    /** GET /settings/path-mappings */
    public function index(Request $request): Response
    {
        return Response::redirect('/settings/connections');
    }

    /** GET /settings/connections/path-mappings */
    public function data(Request $request): Response
    {
        $connections = [];
        foreach ($this->mappingStore->listAll() as $row) {
            $connections[] = [
                'key'         => $row['key'],
                'name'        => $row['name'],
                'type'        => $row['type'],
                'mappings'    => $row['mappings'],
                // Offered only to a connection that has none of its own, so the editor
                // never has to decide whether a suggestion would overwrite real work.
                'suggestions' => $row['mappings'] === [] ? $this->mappingStore->suggestionsFor($row['key']) : [],
            ];
        }

        return Response::json(['ok' => true, 'connections' => $connections]);
    }

    /**
     * GET /settings/connections/path-mappings/folders?connection=<key>
     *
     * The folders the service reports, plus the local paths this app knows about. Those
     * are the two halves the editor pairs, so the user confirms a pairing rather than
     * inventing both sides of it.
     */
    public function folders(Request $request): Response
    {
        $configKey = trim(Cast::toString($request->getQueryParam('connection', '')));
        $connection = $this->connectionRegistry->getConnection($configKey);
        if ($connection === null) {
            $this->logger->notice('folders: unknown connection key=' . $configKey, LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Connection not found.'], 404);
        }

        $rootsResult = $this->rootFolderProbe->rootsFor($connection);

        return Response::json([
            'ok' => true,
            // Not an error field: a service that is off is a normal state, and the editor
            // still has to work for it. The note is shown beside the rows, not instead
            // of them.
            'remote_folders' => $rootsResult->isSuccess() ? $rootsResult->getValue() : [],
            'remote_note'    => $rootsResult->isSuccess() ? '' : ReaderMessage::of($rootsResult),
            'local_paths'    => $this->localPathSuggestions(),
        ]);
    }

    /**
     * GET /settings/connections/path-mappings/report?connection=<key>
     *
     * What the configured rules resolve to, counted against the index. See
     * {@see ConnectionPathMappingReport} for why a rule that translates nothing otherwise
     * looks like one that translates everything.
     */
    public function report(Request $request): Response
    {
        $configKey = trim(Cast::toString($request->getQueryParam('connection', '')));
        $result = $this->mappingReport->forConnection($configKey)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return Response::json(['ok' => false, 'error' => 'Connection not found.'], 404);
        }

        return Response::json(['ok' => true, ...$result->getValue()]);
    }

    /** POST /settings/connections/path-mappings/save */
    public function save(Request $request): Response
    {
        $connectionKey = trim(Cast::toString($request->getBodyParam('connection_key', '')));
        if ($connectionKey === '') {
            $this->logger->notice('save: no connection key', LogCategory::forClass(self::class));

            return Response::json(['ok' => false, 'error' => 'Connection not found.'], 404);
        }

        $remotes = $this->bodyList($request, 'remote');
        $locals = $this->bodyList($request, 'local');
        $mappings = [];
        $count = max(count($remotes), count($locals));
        for ($index = 0; $index < $count; $index++) {
            $remote = $remotes[$index] ?? '';
            $local = $locals[$index] ?? '';
            if ($remote === '' && $local === '') {
                continue;
            }
            if ($remote === '' || $local === '') {
                $this->logger->notice('save: a mapping is missing one side', LogCategory::forClass(self::class));

                return Response::json([
                    'ok'    => false,
                    'error' => 'Each mapping needs both a remote path and a local path.',
                ], 400);
            }
            $mappings[] = ['remote' => $remote, 'local' => $local];
        }

        $result = $this->mappingStore->replaceFor($connectionKey, $mappings)
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            // A key that names no connection is the caller's answer to correct rather
            // than a fault on this side, and it is what a dialog left open across a delete
            // in another tab posts. Reporting it as a 500 sends the reader looking for a
            // broken server.
            if ($result->getSubtype() === ResultSubtype::InvalidArgumentFailure) {
                return Response::json(['ok' => false, 'error' => 'Connection not found.'], 404);
            }

            return Response::json(['ok' => false, 'error' => 'Failed to save path mappings.'], 500);
        }

        // The STORED rules, not the posted ones: normalization rewrites prefixes into
        // their canonical spelling and drops duplicates, so echoing the request back
        // would leave the editor showing values the file does not contain.
        $saved = $result->getValue();

        return Response::json([
            'ok'       => true,
            'message'  => sprintf('Saved %s.', CountFormatter::withNoun(count($saved), 'path mapping', 'path mappings')),
            'count'    => count($saved),
            'mappings' => $saved,
        ]);
    }

    /**
     * Every configured library path plus each of its ancestors, as the local half's
     * suggestion list.
     *
     * The ancestors matter as much as the paths: a mapping is usually made at the MOUNT
     * (`Z:`), not at the library path (`Z:/Videos/Anime`), because one rule at the mount
     * covers every library under it. Offering only the leaf would push people toward the
     * narrow rule that stops working the moment they add a second folder.
     *
     * @return list<string>
     */
    private function localPathSuggestions(): array
    {
        $suggestions = [];
        foreach ($this->libraryRegistry->getLibraries() as $library) {
            foreach ($library->paths as $libraryPath) {
                foreach ($this->selfAndAncestors($libraryPath->path) as $candidate) {
                    if (!in_array($candidate, $suggestions, true)) {
                        $suggestions[] = $candidate;
                    }
                }
            }
        }

        return $suggestions;
    }

    /**
     * A path and every prefix above it, longest first, stopping at the root.
     *
     * `//server/share` stops at the SHARE, not at `//server`: a UNC host on its own is
     * not a path anything can be mounted at, so offering it would be offering a value
     * that cannot work.
     *
     * @return list<string>
     */
    private function selfAndAncestors(string $path): array
    {
        $normalized = PathMapper::normalizePrefix($path);
        if ($normalized === '') {
            return [];
        }

        $isUnc = str_starts_with($normalized, '//');
        $out = [$normalized];
        while (true) {
            $slash = strrpos($normalized, '/');
            if ($slash === false || $slash === 0) {
                break;
            }
            $parent = substr($normalized, 0, $slash);
            // "//server" alone, or the "" left of a leading "//".
            if ($isUnc && substr_count($parent, '/') < 3) {
                break;
            }
            if ($parent === '' || str_ends_with($parent, ':')) {
                // A drive root: keep "Z:" itself and stop.
                if ($parent !== '' && !in_array($parent, $out, true)) {
                    $out[] = $parent;
                }
                break;
            }
            $out[] = $parent;
            $normalized = $parent;
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function bodyList(Request $request, string $field): array
    {
        $raw = $request->getBodyParam($field, null);
        if (is_array($raw)) {
            return Cast::toStringList($raw, trim: true);
        }
        $value = trim(Cast::toString($raw));
        return $value === '' ? [] : [$value];
    }
}
