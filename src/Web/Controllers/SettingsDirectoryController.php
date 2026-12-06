<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Backup\LibraryList\LibraryListFolder;
use App\Config\SettingsRegistry;
use App\Core\Files\FileTransfer;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\Logger;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\PathReachability;
use App\Core\Utils\ResultHandler;
use App\Web\Config\Icon;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\ViewEscape;
use App\Web\Security\CsrfService;

/**
 * The inline status beside each directory setting, and the button that creates a folder
 * that does not exist yet.
 */
final class SettingsDirectoryController
{
    public function __construct(
        private readonly CsrfService   $csrfService,
        private readonly Logger        $logger,
        private readonly FileTransfer  $fileTransfer,
        private readonly ResultHandler $resultHandler,
        private readonly UnreachableRootGuard $rootGuard,
        private readonly LibraryListFolder $libraryListFolder,
    ) {}

    /**
     * POST /settings/validate-directory
     *
     * Validates a directory path for an HTMX-triggered field and returns an inline status partial.
     * If the path exists: green check. If the path is missing: red warning
     * with an optional "Create this directory" button.
     */
    public function validateDirectory(Request $request): Response
    {
        $path = $this->extractDirectoryPath($request);
        $csrfToken = $this->csrfService->ensureSessionToken();

        if ($path === '') {
            $this->logger->debug('→ status=missing (empty path)', LogCategory::forClass(self::class));
            return Response::html($this->directoryStatusHtml('missing', '', $csrfToken));
        }

        // A share is asked from a child, so a silent one answers at once.
        $exists = $this->rootGuard->directoryExists($path);
        $this->logger->debug(sprintf('path="%s" is_dir=%s', LogText::path($path), $exists === null ? 'no answer' : ($exists ? 'true' : 'false')), LogCategory::forClass(self::class));
        if ($exists === null) {
            return Response::html($this->directoryStatusHtml('silent', $path, $csrfToken));
        }

        if ($exists) {
            $this->logger->debug('→ status=ok', LogCategory::forClass(self::class));
            return Response::html($this->directoryStatusHtml('ok', $path, $csrfToken) . $this->libraryListFolderNote($request, $path));
        }

        $this->logger->debug('→ status=not-found', LogCategory::forClass(self::class));
        return Response::html($this->directoryStatusHtml('not-found', $path, $csrfToken));
    }

    /**
     * Extract the exact directory field that triggered the HTMX request.
     *
     * HTMX normally includes the enclosing form, so several directory values may be
     * present. HX-Trigger-Name is therefore the authority; choosing the first non-empty
     * field makes one input display another input's filesystem status.
     */
    private function extractDirectoryPath(Request $request): string
    {
        $bodyParams = $request->getBodyParams();

        // Explicit "path" key takes priority (used by the create-directory button).
        $explicit = trim($request->getStringInput('path'));
        if ($explicit !== '') {
            $this->logger->debug('-> using explicit path="' . $explicit . '"', LogCategory::forClass(self::class));
            return $explicit;
        }

        $triggerName = trim((string) $request->getHeader('HX-Trigger-Name', ''));
        if (in_array($triggerName, SettingsRegistry::DIRECTORY_SETTING_KEYS, true)) {
            $candidate = trim(Cast::toString($bodyParams[$triggerName] ?? ''));
            $this->logger->debug('-> using HTMX trigger "' . LogText::name($triggerName) . '" value="' . $candidate . '"', LogCategory::forClass(self::class));
            return $candidate;
        }

        $submittedDirectoryKeys = [];
        foreach (SettingsRegistry::DIRECTORY_SETTING_KEYS as $directoryKey) {
            if (array_key_exists($directoryKey, $bodyParams)) {
                $submittedDirectoryKeys[] = $directoryKey;
            }
        }

        if (count($submittedDirectoryKeys) === 1) {
            $directoryKey = $submittedDirectoryKeys[0];
            $candidate = trim(Cast::toString($bodyParams[$directoryKey]));
            $this->logger->debug('-> using sole folder field "' . $directoryKey . '" value="' . $candidate . '"', LogCategory::forClass(self::class));
            return $candidate;
        }

        if (count($submittedDirectoryKeys) > 1) {
            $this->logger->notice('Ambiguous folder validation request without HX-Trigger-Name.', LogCategory::forClass(self::class));
        } else {
            $this->logger->debug('-> empty (no supported folder field)', LogCategory::forClass(self::class));
        }

        return '';
    }

    /**
     * The refusal or the same-disk warning for a typed Library List Folder, or an empty string
     * for every other field and for a folder with nothing to say.
     */
    private function libraryListFolderNote(Request $request, string $path): string
    {
        if (trim((string) $request->getHeader('HX-Trigger-Name', '')) !== 'library_list_dir') {
            return '';
        }
        $refusal = $this->libraryListFolder->refusal($path);
        if ($refusal !== null) {
            return ' <span class="dir-status--error"><i class="' . Icon::StatusNegative->classes() . '"></i> ' . ViewEscape::escape($refusal) . '</span>';
        }
        $warning = $this->libraryListFolder->sameDiskWarning($path);

        return $warning === null ? '' : ' <span class="dir-status--warn"><i class="' . Icon::StatusWarning->classes() . '"></i> ' . ViewEscape::escape($warning) . '</span>';
    }

    /**
     * POST /settings/create-directory
     *
     * Creates the directory specified by the user. Only called after
     * validation confirms the path doesn't exist yet. It goes through
     * {@see FileTransfer::createDirectory()}, so a folder made outside the data root takes
     * its parent's group and mode.
     */
    public function createDirectory(Request $request): Response
    {
        $csrfToken = $this->csrfService->ensureSessionToken();

        $path = trim($request->getStringInput('path'));
        if ($path === '') {
            $this->logger->notice('createDirectory rejected: path is empty.', LogCategory::forClass(self::class));
            return Response::html($this->directoryStatusHtml('missing', '', $csrfToken));
        }

        // The share is asked first, so the folder is made only on one that has just answered.
        $exists = $this->rootGuard->directoryExists($path);
        if ($exists === null) {
            return Response::html($this->directoryStatusHtml('silent', $path, $csrfToken));
        }
        if ($exists) {
            return Response::html($this->directoryStatusHtml('ok', $path, $csrfToken));
        }

        $created = $this->fileTransfer->createDirectory($path);
        if ($created->isFailure()) {
            // The page shows the reason to whoever asked for the folder.
            $created->withLogLevel(LogLevel::Notice)->log($this->resultHandler, __METHOD__);
            $this->logger->notice('createDirectory failed path="' . LogText::path($path) . '": ' . $created->getMessage(), LogCategory::forClass(self::class));
            return Response::html($this->directoryStatusHtml('error', $path, $csrfToken, ReaderMessage::of($created)));
        }

        $this->logger->info('Created folder "' . LogText::path($path) . '".', LogCategory::forClass(self::class));
        return Response::html($this->directoryStatusHtml('ok', $path, $csrfToken));
    }

    private function directoryStatusHtml(string $status, string $path, #[\SensitiveParameter] string $csrfToken, string $errorMessage = ''): string
    {
        $creationValues = null;
        if ($status === 'not-found') {
            $creationValues = Json::encodeValue(['path' => $path, '_csrf' => $csrfToken]);
            if ($creationValues === null) {
                $this->logger->notice('Folder creation action cannot encode path=' . Json::encodeDisplayValue($path) . '.', LogCategory::forClass(self::class));
                return $this->directoryStatusHtml('error', $path, $csrfToken, 'This path cannot be created from here.');
            }
        }
        $errorEsc = ViewEscape::escape($errorMessage);

        return match ($status) {
            'ok' => sprintf(
                '<span class="dir-status--ok"><i class="' . Icon::ActionSucceeded->classes() . '"></i> This folder exists.</span>',
            ),
            'not-found' => sprintf(
                '<span class="dir-status--warn">'
                . '<i class="' . Icon::StatusWarning->classes() . '"></i> This folder does not exist. '
                . '<button type="button" class="btn btn--link"'
                . ' hx-post="/settings/create-directory"'
                . ' hx-vals=\'%s\''
                . ' hx-params="path,_csrf"'
                . ' hx-target="closest .dir-status"'
                . ' hx-swap="innerHTML">'
                . '<i class="' . Icon::AddItem->classes() . '"></i> Create Folder</button>'
                . '</span>',
                ViewEscape::escape($creationValues),
            ),
            'missing' => '<span class="dir-status--muted">' . Icon::StatusInfo->html() . ' Type the path of a folder.</span>',
            'silent' => '<span class="dir-status--warn"><i class="' . Icon::StatusWarning->classes() . '"></i> '
                . ViewEscape::escape(PathReachability::silentMessage($path, SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS)) . '</span>',
            'error' => sprintf(
                '<span class="dir-status--error"><i class="' . Icon::StatusNegative->classes() . '"></i> %s</span>',
                $errorEsc,
            ),
            default => '',
        };
    }
}
