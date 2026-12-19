<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Model\LibraryPath;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\LibraryPathMetadata;
use App\Web\Services\SelectedLibraryPaths;
use App\Web\Templating\ViewRenderer;

/**
 * The Metadata fields of the path dialog. Each endpoint reads the dialog's fields as they stand, unsaved,
 * and writes nothing. The path's own save stores them. A dialog of several selected paths posts them as
 * `targets`, and each endpoint answers for all of them.
 */
final class LibraryPathMetadataController
{
    public function __construct(
        private readonly LibraryPathMetadata $metadata,
        private readonly ViewRenderer $viewRenderer,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /** POST /settings/libraries/path/metadata, the fields. */
    public function panel(Request $request): Response
    {
        return $this->answer($request, function (?LibraryPath $before, LibraryPath $after): Result|Response {
            $panel = $this->metadata->panel($before, $after);

            return $panel->isFailure() ? $panel : Response::html($this->viewRenderer->render('partials/settings/libraries/path-metadata.php', ['panel' => $panel->getValue()]));
        }, function (array $paths, array $chosen): Result|Response {
            $panel = $this->metadata->severalPanel($paths, $chosen);

            return $panel->isFailure() ? $panel : Response::html($this->viewRenderer->render('partials/settings/libraries/path-metadata.php', ['panel' => $panel->getValue()]));
        });
    }

    /** POST /settings/libraries/path/metadata/changes, what saving the fields would change. */
    public function changes(Request $request): Response
    {
        return $this->answer($request, function (?LibraryPath $before, LibraryPath $after): Result|Response {
            $changes = $this->metadata->changes($before, $after);

            return $changes->isFailure() ? $changes : Response::html($this->viewRenderer->render('partials/settings/libraries/path-metadata-changes.php', [
                'changes'   => $changes->getValue(),
                'outOfBand' => true,
            ]));
        }, function (array $paths, array $chosen): Result|Response {
            $changes = $this->metadata->severalLines($paths, $chosen);

            return $changes->isFailure() ? $changes : Response::html($this->viewRenderer->render('partials/settings/libraries/path-metadata-changes.php', [
                'changes'   => $changes->getValue(),
                'outOfBand' => true,
            ]));
        });
    }

    /** POST /settings/libraries/path/metadata/summary, what the dialog's Metadata row says. */
    public function summary(Request $request): Response
    {
        return $this->answer(
            $request,
            fn(?LibraryPath $before, LibraryPath $after): Response => Response::html(ViewEscape::escape($this->metadata->summary($after))),
            fn(array $paths, array $chosen): Response => Response::html(ViewEscape::escape($this->metadata->severalSummary($paths, $chosen))),
        );
    }

    /**
     * The answer for several selected paths, which the dialog posts as `targets` with the fields the person
     * changed. A selected path that is gone is left out, and none left is refused.
     *
     * @param array<array-key, mixed> $body
     * @param \Closure(non-empty-list<LibraryPath>, array<string, string>): (Result<mixed>|Response) $answer
     * @return Result<mixed>|Response
     */
    private function answerSeveral(array $body, \Closure $answer): Result|Response
    {
        $paths = [];
        foreach (SelectedLibraryPaths::targets($body) ?? [] as $target) {
            $stored = $this->metadata->stored($target['path']);
            if ($stored !== null) {
                $paths[] = $stored;
            }
        }
        if ($paths === []) {
            return Result::invalidArgumentFailure('The selected paths are no longer in ' . NameMark::of(SettingsPath::Libraries->value) . '. Close the dialog and select the paths again.', LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return $answer($paths, SelectedLibraryPaths::chosen($body));
    }

    /**
     * @param \Closure(?LibraryPath, LibraryPath): (Result<mixed>|Response) $answer
     * @param \Closure(non-empty-list<LibraryPath>, array<string, string>): (Result<mixed>|Response) $several
     */
    private function answer(Request $request, \Closure $answer, \Closure $several): Response
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $body = $request->getBodyParams();
        if (SelectedLibraryPaths::targets($body) !== null) {
            $response = $this->answerSeveral($body, $several);
        } else {
            $after = $this->metadata->described($body)->log($this->resultHandler, __METHOD__);
            $response = $after->isFailure() ? $after : $answer($this->metadata->stored(Cast::toString($body['orig_path'] ?? '')), $after->getValue());
        }
        if ($response instanceof Response) {
            return $response;
        }
        $response->log($this->resultHandler, __METHOD__);
        $this->logger->notice('The path\'s metadata choices were not answered: ' . $response->getMessage(), LogCategory::forClass(self::class));

        return Response::html(InlineStatus::error(ReaderMessage::of($response)), $response->isInvalidArgumentFailure() ? 400 : 500);
    }
}
