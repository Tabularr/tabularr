<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Tasks\User\Manage\ImportLauncher;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\ImportPlanBuilder;

/**
 * Brings files from outside the library in. It is the server half of the desktop shell's
 * drag-in. See docs/DESKTOP.md "Drop in".
 *
 * There are two endpoints over one builder. POST /ui/import/preview reports what would
 * happen, giving the file count, the byte total and the resolved destination for the
 * confirm dialog. POST /ui/import launches the same expansion as a task.
 *
 * Neither endpoint moves a byte on the request thread. A drop can be a folder of
 * multi-gigabyte files, and a copy on a request is a request that never returns. The page
 * sits on a spinner while a webserver worker is occupied for minutes, with no progress, no
 * cancel and no record if it dies. Import Files runs on the queue like every other file
 * operation, so it reports progress over Mercure and appears in the task monitor.
 *
 * The preview is not a promise, and the task re-validates. Between a preview and a launch
 * the user can delete a source, and between a launch and the worker a library path can be
 * removed from settings. The preview exists so the confirm dialog names real files, and the
 * guards that matter run again in {@see \App\Tasks\User\Manage\ImportFiles}.
 *
 * Neither route is in `PublicRouteRegistry`, so `AuthGuard` covers both. See
 * docs/SECURITY.md. Both are POST and both check CSRF, because a preview walks directories
 * and so is not a read that may be triggered cross-origin.
 */
class ImportController
{
    public function __construct(
        private readonly ImportPlanBuilder $importPlanBuilder,
        private readonly ImportLauncher    $importLauncher,
        private readonly ResultHandler     $resultHandler,
        private readonly LoggerInterface   $logger,
        private readonly MountMapResolver  $mountMapResolver,
    ) {}

    /** POST /ui/import/preview reports what this drop would do, for the confirm dialog. */
    public function preview(Request $request): Response
    {
        $built = $this->buildFromRequest($request)->log($this->resultHandler, __METHOD__);
        if ($built->isFailure()) {
            $this->logger->notice('Import preview refused: ' . $built->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => $this->userFacing(ReaderMessage::of($built))], 400);
        }

        $summary = $built->getValue();
        /** @var array{plan: array<string, mixed>, files: int, bytes: int} $summary */
        $destination = Cast::toString($summary['plan']['destination_dir'] ?? '');

        return Response::json([
            'ok'   => true,
            'data' => [
                'files'       => $summary['files'],
                'bytes'       => $summary['bytes'],
                'mode'        => Cast::toString($summary['plan']['mode'] ?? ''),
                'destination' => self::destinationForDisplay($destination),
            ],
        ]);
    }

    /**
     * The import question's spelling of `$destination`, the folder the plan resolved on disk,
     * which is the stored form through the display form, as Move into Folder, the media table,
     * and the path bar spell a folder. Windows resolves a share as `\\host\share\...`, which the
     * stored form spells `//host/share/...`, so the two questions named the same share two ways.
     */
    public static function destinationForDisplay(string $destination): string
    {
        return PathNormalizer::forDisplay(PathNormalizer::normalize($destination));
    }

    /**
     * POST /ui/import expands, validates and queues the import. A source still being
     * written holds the job back until it settles. See {@see ImportLauncher}.
     */
    public function launch(Request $request): Response
    {
        $built = $this->buildFromRequest($request)->log($this->resultHandler, __METHOD__);
        if ($built->isFailure()) {
            $this->logger->notice('Import refused: ' . $built->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => $this->userFacing(ReaderMessage::of($built))], 400);
        }

        $summary = $built->getValue();
        /** @var array{plan: array<string, mixed>, files: int, bytes: int} $summary */

        $launch = $this->importLauncher->launch(
            $summary['plan'],
        )->asAnswer()->log($this->resultHandler, __METHOD__);

        if ($launch->isFailureOrNoOp()) {
            $this->logger->notice('Import could not be queued: ' . $launch->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($launch)], 400);
        }

        $this->logger->info(sprintf(
            'Queued an import of %s.',
            CountFormatter::withNoun($summary['files'], 'file', 'files'),
        ), LogCategory::forClass(self::class));

        $launched = $launch->getValue();

        // `waiting` counts the sources still being written. The page then says the import
        // waits for them rather than that it is copying, because the job starts after
        // `starts_after`.
        return Response::json([
            'ok'   => true,
            'data' => [
                'files'        => $summary['files'],
                'job'          => $launched['job'],
                'waiting'      => $launched['waiting'],
                'starts_after' => $launched['starts_after'],
            ],
        ]);
    }

    /**
     * @return Result<array{plan: array<string, mixed>, files: int, bytes: int}>
     */
    private function buildFromRequest(Request $request): Result
    {
        $sources = array_values(array_filter(
            array_map(
                fn(mixed $v): string => $this->asServerPath($v),
                (array) $request->getBodyParam('sources', []),
            ),
            static fn(string $s): bool => $s !== '',
        ));

        return $this->importPlanBuilder->build(
            $sources,
            // This is not translated. The destination comes from the page's own DOM,
            // either a folder row's `data-path` or the path bar's hidden input, which the
            // server rendered and which is already in server form. Running it through the
            // map translates a path that was never in client form, and on a deployment
            // whose client root prefixes a server one that rewrites it to the wrong
            // folder.
            trim($request->getStringInput('destination_dir')),
            trim($request->getStringInput('mode')),
        );
    }

    /**
     * A source path as the server spells it.
     *
     * The endpoint is the boundary, and this is the one place the inverse translation
     * lives. A dropped path arrives in the client's form, because it came from the user's
     * file manager on the user's machine, spelled with their drive letters and their
     * separators. The desktop shell and the server are usually the same machine, in which
     * case the map is empty and this is a no-op. When they are not, `Z:\Films\x.mkv` means
     * nothing on a Linux server and every import refuses because the file is no longer on
     * disk.
     *
     * Below here the path is in server form and nothing translates again.
     * {@see \App\Web\Services\ImportPlanBuilder} resolves it, the plan persists it, and the
     * task writes with it. Doing it in the page instead does not work, because a browser has
     * no mount map and a path rewritten there still has to survive the request. See
     * docs/DESKTOP.md "Drop in".
     */
    private function asServerPath(mixed $raw): string
    {
        $trimmed = trim(Cast::toString($raw));

        return $trimmed === '' ? '' : trim($this->mountMapResolver->mapClientToServer($trimmed));
    }

    /**
     * Strip the builder's log prefix so the sentence reaching the page reads as it was
     * written. The prefix belongs in the log, where it says which class refused.
     */
    private function userFacing(string $message): string
    {
        $prefix = '[ImportPlanBuilder] ';

        return str_starts_with($message, $prefix) ? substr($message, strlen($prefix)) : $message;
    }
}
