<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Config\SettingsStoreReader;
use App\Core\Models\ReaderMessage;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolAvailability;
use App\Core\Process\ToolLocator;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\InstallExternalToolsSystemTask;
use App\Tools\Provisioning\HostPackage;
use App\Tools\Provisioning\HostPackageManager;
use App\Tools\Provisioning\InstallInstruction;
use App\Tools\Provisioning\OcrModel;
use App\Tools\Provisioning\OcrModelCatalog;
use App\Tools\Provisioning\OcrModels;
use App\Tools\Provisioning\OcrModelSet;
use App\Tools\Provisioning\ToolDownload;
use App\Tools\Provisioning\ToolInstallState;
use App\Tools\Provisioning\ToolInstallStatus;
use App\Tools\Provisioning\ToolInventory;
use App\Tools\Provisioning\ToolPackage;
use App\Tools\Provisioning\UnfinishedDownloads;
use App\Web\Config\Icon;
use App\Web\Config\SettingsPage;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\TaskLaunchNotice;
use App\Web\Presenters\ViewEscape;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;

/**
 * The Media Tools settings page: the external tool paths, the inline status under each
 * one, and the card that installs the managed packages.
 *
 * The page's form saves through {@see SettingsSaveController::saveToolsPage()}.
 */
final class SettingsToolsController
{
    public function __construct(
        private readonly ViewRenderer        $viewRenderer,
        private readonly CsrfService         $csrfService,
        private readonly MercureSettings     $mercureSettings,
        private readonly Config              $config,
        private readonly SettingsStoreReader $settingsStoreReader,
        private readonly ToolLocator         $toolLocator,
        private readonly ToolInventory       $toolInventory,
        private readonly TaskHandler         $taskHandler,
        private readonly ResultHandler       $resultHandler,
        private readonly ByteFormatter       $byteFormatter,
        private readonly HostPackageManager  $packageManager,
        private readonly TaskRegistry $taskRegistry,
        private readonly OcrModels $ocrModels,
        private readonly OcrModelCatalog $ocrModelCatalog,
    ) {}

    /**
     * Load values for a list of setting keys from each key's owning store.
     *
     * @param string[] $keys
     * @return array<string, string>
     */
    private function loadSettingsForPage(array $keys): array
    {
        return $this->settingsStoreReader->loadForPage($keys);
    }

    public function toolsSettings(Request $request): Response
    {
        $values = $this->loadSettingsForPage(SettingsPage::Tools->keys());
        $content = $this->viewRenderer->render('pages/settings/tools.php', [
            'values' => $values,
            'defaults' => SettingsRegistry::definitions(),
            'external_tools' => $this->externalToolRows($values),
            'showAdvancedSettings' => $this->config->settingBool('ui.show_advanced_settings'),
        ]);

        return $this->settingsLayout('Media Tools', 'tools', $content);
    }

    private function settingsLayout(string $title, string $activeNav, string $content): Response
    {
        $html = $this->viewRenderer->render('layout.php', [
            'pageTitle' => $title,
            'activeNav' => $activeNav,
            'contentHtml' => $content,
            'csrfToken' => $this->csrfService->ensureSessionToken(),
            'mercureUrl' => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        ]);

        return Response::html($html);
    }

    /**
     * One render-ready row per external tool.
     *
     * The label and the line saying what stops working come from {@see ExternalTool}
     * rather than a table here. The health list names the same six tools, and a second copy
     * of that vocabulary is a copy that drifts.
     *
     * @param array<string, mixed> $values The page's loaded settings.
     * @return array<string, array{label: string, desc: string, path: string, resolved: string, status: string}>
     */
    private function externalToolRows(array $values): array
    {
        $rows = [];
        foreach (ExternalTool::cases() as $tool) {
            $key = $tool->settingKey();
            $configured = trim(Cast::toString($values[$key] ?? ''));

            // Where the empty field's PATH lookup lands, or '' when nothing is there. It
            // is the honest answer to what this will run, so it becomes the in-field hint
            // and the status line under the field stands down. See toolStatusHtml(). It is
            // asked only for the field's own state, and a field the user has typed into
            // gets the status line back, because the verdict is then about what they typed
            // rather than about a fallback.
            $located = $this->toolLocator->locateCandidate($tool, $configured);
            $hintPath = $configured === '' && $located !== null && !$this->isEmptyFile($located) ? $located : '';

            $rows[$key] = [
                'label'    => $tool->label(),
                'desc'     => $tool->purpose(),
                'path'     => $configured,
                // What the empty field will actually run, so the hint describes the real
                // fallback rather than inviting a path that is not needed. The full
                // location when there is one, the bare binary name when the lookup found
                // nothing, so "ffmpeg" beside a warning that it is not on PATH.
                'resolved' => $hintPath !== '' ? 'Found: ' . $hintPath : $tool->value,
                'status'   => $this->toolStatusHtml($tool, $configured, $located),
            ];
        }

        return $rows;
    }

    /**
     * POST /settings/validate-tool
     *
     * Reports whether the path being typed into an External tools field would actually
     * run, the same way {@see SettingsDirectoryController::validateDirectory()} does for a directory. HX-Trigger-Name
     * names the field (each input posts only itself via hx-params, but the trigger
     * header is what keeps the answer tied to the right field either way).
     */
    public function validateTool(Request $request): Response
    {
        $triggerName = trim((string) $request->getHeader('HX-Trigger-Name', ''));
        $tool = $this->toolForSettingKey($triggerName);
        if ($tool === null) {
            return Response::html('');
        }

        // This uses getInputParam() rather than getBodyParams(), because PHP rewrites '.'
        // to '_' in $_POST keys, so the raw body carries `tools_ffmpeg_path` and a direct
        // lookup of the real key finds nothing. It fails in the worst direction, because an
        // empty value reads as no path configured, so every field reports a PATH lookup
        // while the user watches their typing have no effect. The neighboring directory
        // fields get away with the raw array only because their keys have no dots.
        $candidate = Cast::toString($request->getInputParam($triggerName, ''));

        return Response::html($this->toolStatusHtml(
            $tool,
            $candidate,
            $this->toolLocator->locateCandidate($tool, $candidate),
        ));
    }

    /** The tool a `tools.*_path` key belongs to, or null when the key is not one. */
    private function toolForSettingKey(string $key): ?ExternalTool
    {
        foreach (ExternalTool::cases() as $tool) {
            if ($tool->settingKey() === $key) {
                return $tool;
            }
        }

        return null;
    }

    /**
     * The inline status for one tool field.
     *
     * An empty field is not an error, because it means the tool is found on PATH, which is
     * the shipped default. It is still probed, because a PATH lookup that finds nothing is
     * the state a user needs to see and would otherwise meet as a failing task hours
     * later.
     *
     * @param string|null $located Where {@see ToolLocator::locateCandidate()} says this
     *        candidate lands. Passed in rather than looked up here because the page render
     *        needs the same answer for the in-field hint, and probing the filesystem twice
     *        per tool for one verdict is a probe too many.
     */
    private function toolStatusHtml(ExternalTool $tool, string $candidate, ?string $located): string
    {
        $candidate = trim($candidate);

        // A found tool with an empty field says so inside the field. The hint is the
        // located path from externalToolRows(), laid where a placeholder sits and gone the
        // moment the field is focused or typed into. Repeating it as a status line under
        // the control gives each of the six rows a second line saying what the first said.
        // Typing brings the line back, because the verdict is then about the path being
        // typed and has to be visible while the hint is not.
        // An empty program is there and cannot run, as an antivirus leaves one it removed, so the
        // field names it with the sentence Status shows rather than saying it was found. The copy
        // Tabularr installed is one too when the search passed it by and found nothing else,
        // rather than a program that is not on the PATH.
        $empty = $located !== null
            ? ($this->isEmptyFile($located) ? $located : null)
            : ($candidate === '' ? $this->toolLocator->emptiedManagedCopy($tool) : null);
        if ($empty !== null) {
            // The path is code, which breaks anywhere under a field, because the path of the copy
            // Tabularr installed has no space to break at and would run past the box.
            $escapedPath = ViewEscape::escape($empty);
            $sentence = str_replace($escapedPath, '<code>' . $escapedPath . '</code>', ViewEscape::escape(ToolAvailability::emptyProgramSentence($tool, $empty)));

            return Callout::html($sentence, CalloutTone::Warning, Icon::StatusWarning, small: true, bodyTag: 'div');
        }

        if ($located !== null && $candidate === '') {
            return '';
        }

        if ($located !== null) {
            // The path is truncated to one line rather than wrapped, and carries the full
            // string as a tooltip. A found tool's location is a confirmation rather than
            // something to read character by character, and wrapped, a long
            // `C:\Program Files` path pushes each of the six rows to two lines and leaves
            // the column ragged. The `title` is on the span, so hovering anywhere on the
            // line shows all of it.
            return sprintf(
                '<span class="dir-status--ok dir-status--single-line" data-tooltip="Found: %s">'
                . '<i class="' . Icon::ActionSucceeded->classes() . '"></i>'
                . ' Found: <code class="dir-status-path">%s</code></span>',
                ViewEscape::escape($located),
                ViewEscape::escape($located),
            );
        }

        // Ahead of the wordings below, because the file is there and the app refuses to start it.
        $refusal = $this->toolLocator->refusal($tool, $candidate);
        if ($refusal !== null) {
            return Callout::html(ViewEscape::escape($refusal), CalloutTone::Warning, Icon::StatusWarning, small: true, bodyTag: 'div');
        }

        $downloadLink = sprintf(
            '<a class="tool-download-link" href="%s" target="_blank" rel="noopener noreferrer">Download %s</a>',
            ViewEscape::escape($tool->downloadUrl()),
            ViewEscape::escape($tool->downloadProjectLabel()),
        );

        // This comes ahead of both wordings that report nothing found, because the file is
        // there and both of them contradict the user about their own install. MediaInfo is
        // the case that matters: the desktop installer writes a `MediaInfo.exe` with the
        // name the CLI zip uses, and the app refuses it because running it opens a window
        // instead of returning JSON.
        $gui = $this->toolLocator->locateGuiCandidate($tool, $candidate);
        if ($gui !== null) {
            // This uses the app's callout from base.css rather than a status line, and it
            // is the one verdict here that earns one. The other two are notes about a
            // field, and this is a working install the app will not use, so the reader has
            // to stop and change something. `--sm` is the field-sized variant, so it
            // sits under a control without reading as heavier than the control itself.
            //
            // The path wraps rather than truncating on one line. `dir-status-path` is for a
            // line that confirms something, and here the path is the finding, because it is
            // how the reader knows which of their two MediaInfo installs was refused.
            return Callout::html(
                sprintf(
                    'That is the <strong>%s desktop app</strong> at <code>%s</code>, not the'
                    . ' command-line build, and it opens a window instead of returning data. %s',
                    ViewEscape::escape($tool->label()),
                    ViewEscape::escape($gui),
                    $downloadLink,
                ),
                CalloutTone::Warning,
                Icon::StatusWarning,
                small: true,
                bodyTag: 'div',
            );
        }

        if ($candidate === '') {
            return sprintf(
                '<span class="dir-status--warn"><i class="' . Icon::StatusWarning->classes() . '"></i> '
                . 'Not on PATH. Give a full path to <code>%s</code>, or install it. %s</span>',
                ViewEscape::escape($tool->value),
                $downloadLink,
            );
        }

        return '<span class="dir-status--warn"><i class="' . Icon::StatusWarning->classes() . '"></i> '
            . 'No file at that path. ' . $downloadLink . '</span>';
    }

    /**
     * GET /partials/settings/managed-tools
     *
     * The install card under External tools. It is fetched rather than rendered inline
     * because it is also the refresh target after an install finishes, so one piece of
     * markup and one route keep what the page opens with and what it re-renders to from
     * drifting.
     *
     * It is re-read on every request and has no cache of its own. A marker file and
     * {@see \App\Core\Process\ToolAvailability} answer what is installed and whether it
     * runs, and the moment anybody looks at this card is the moment after something changed
     * one of them.
     */
    public function managedToolsPartial(Request $request): Response
    {
        $statuses = $this->toolInventory->statuses();

        // The rows are the packages Tabularr installs here, every one on Windows, and dovi_tool and
        // the speech language model on Linux and macOS, where the package manager provides the rest.
        $installed = array_values(array_filter(
            $statuses,
            fn(ToolInstallStatus $status): bool => $this->toolInventory->installsOnThisHost($status->package),
        ));

        return Response::html($this->viewRenderer->render('partials/settings-managed-tools.php', [
            'supported'       => $this->toolInventory->supportsThisPlatform(),
            'rows'            => $this->managedToolRows($installed),
            'anythingMissing' => $this->anythingMissing(array_values(array_filter(
                $installed,
                static fn(ToolInstallStatus $status): bool => $status->package->isMediaTool(),
            ))),
            'instruction'     => $this->missingToolsInstruction($statuses),
            'emptyPrograms'   => $this->emptyPrograms($statuses),
            'reinstallInstruction' => $this->reinstallInstruction($statuses),
            'ocrRows'         => $this->ocrRows($statuses),
        ]));
    }

    /**
     * The rows of Tesseract and of the other subtitle languages, which every system shows, because
     * Tabularr downloads the language models itself on every system. Tesseract's program comes from
     * the system, so its row says how to install it where it does not run, and its button installs
     * its English model. A badge is a tone, an icon, a text, and its attributes.
     *
     * @param list<ToolInstallStatus> $statuses
     * @return list<array{package: string, label: string, badge: array{0: BadgeTone, 1: Icon, 2: string, 3: array<string, string>}, desc: string, instruction: ?InstallInstruction, actionable: bool, size: string, downloaded: string, homepageUrl: string, version: string}>
     */
    private function ocrRows(array $statuses): array
    {
        $program = null;
        foreach ($statuses as $status) {
            if ($status->package === ToolPackage::Tesseract) {
                $program = $status;
            }
        }
        $runs = $program !== null && $program->isRunnable();
        $emptied = $program !== null && !$runs && self::onlyEmptied($program);
        $english = $this->ocrModels->setInstalled(OcrModelSet::English);
        $runsFrom = $runs && $program->resolvedPath !== null ? ['data-tooltip' => 'Runs from ' . $program->resolvedPath] : [];

        $badge = match (true) {
            $emptied => [BadgeTone::Warning, Icon::StatusWarning, 'Not available', []],
            !$runs => [BadgeTone::Info, Icon::StatusInfo, 'Not installed', []],
            !$english => [BadgeTone::Info, Icon::StatusInfo, 'English model not installed', $runsFrom],
            default => [BadgeTone::Success, Icon::ActionSucceeded, 'Ready', $runsFrom],
        };
        $instruction = null;
        $desc = '';
        if ($emptied) {
            $desc = $program->emptyTools === [] ? '' : ToolAvailability::emptyProgramsSentence($program->emptyTools);
            $instruction = $this->packageManager->distribution === \App\Tools\Provisioning\HostDistribution::Windows
                ? self::windowsTesseractInstruction()
                : $this->packageManager->reinstallInstruction([HostPackage::Tesseract]);
        } elseif (!$runs) {
            $desc = NameMark::fromStars('Optional. The four tasks that read image-based subtitles as text need it, such as *Add SRT Files from Image-Based Subtitles*.');
            $instruction = $this->packageManager->distribution === \App\Tools\Provisioning\HostDistribution::Windows
                ? self::windowsTesseractInstruction()
                : $this->packageManager->instruction([HostPackage::Tesseract]);
        } elseif (!$english) {
            $desc = NameMark::fromStars('Optional. *Install* downloads the model Tesseract reads English image-based subtitles with.');
        }

        return [
            [
                'package' => OcrModelSet::English->value,
                'label' => OcrModelSet::English->label(),
                'badge' => $badge,
                'desc' => $desc,
                'instruction' => $instruction,
                'actionable' => !$english,
                'size' => $this->byteFormatter->format($this->ocrModelCatalog->bytes(OcrModelSet::English)),
                'downloaded' => $this->downloaded($this->bytesOfModels(OcrModelSet::English)),
                'homepageUrl' => ToolPackage::Tesseract->homepageUrl(),
                // Tabularr reads no version of Tesseract, so the row says up to date alone.
                'version' => '',
            ],
            $this->otherLanguagesRow(),
        ];
    }

    /**
     * The Other Subtitle Languages line: ready with every model installed, not installed with none,
     * and with some, as after a download that stopped partway, how many are installed, which
     * languages they read, which ones Install adds, and the size of the rest, because the tasks
     * already read with the models that are there.
     *
     * @return array{package: string, label: string, badge: array{0: BadgeTone, 1: Icon, 2: string, 3: array<string, string>}, desc: string, instruction: ?InstallInstruction, actionable: bool, size: string, downloaded: string, homepageUrl: string, version: string}
     */
    private function otherLanguagesRow(): array
    {
        $all = $this->ocrModelCatalog->set(OcrModelSet::OtherLanguages);
        $missing = $this->ocrModels->missing(OcrModelSet::OtherLanguages);
        $installed = array_values(array_filter($all, fn(OcrModel $model): bool => $this->ocrModels->isInstalled($model)));
        [$badge, $desc] = match (true) {
            $missing === [] => [[BadgeTone::Success, Icon::ActionSucceeded, 'Ready, installed by Tabularr', []], ''],
            $installed === [] => [[BadgeTone::Info, Icon::StatusInfo, 'Not installed', []], 'Optional. Reads image-based subtitles in ' . self::languagesOf($all) . '.'],
            default => [
                [BadgeTone::Info, Icon::StatusInfo, count($installed) . ' of ' . count($all) . ' installed', []],
                'Reads image-based subtitles in ' . self::languagesOf($installed) . '. ' . NameMark::of('Install') . ' downloads the ' . CountFormatter::noun(count($missing), 'model', 'models') . ' of ' . self::languagesOf($missing) . '.',
            ],
        };

        return [
            'package' => OcrModelSet::OtherLanguages->value,
            'label' => OcrModelSet::OtherLanguages->label(),
            'badge' => $badge,
            'desc' => $desc,
            'instruction' => null,
            'actionable' => $missing !== [],
            'size' => $this->byteFormatter->format(array_sum(array_map(static fn(OcrModel $model): int => $model->bytes, $missing === [] ? $all : $missing))),
            'downloaded' => $this->downloaded($this->bytesOfModels(OcrModelSet::OtherLanguages)),
            'homepageUrl' => 'https://github.com/tesseract-ocr/tessdata_best',
            // The version of the models, which the row gives beside up to date once every model is there.
            'version' => $missing === [] ? OcrModelCatalog::VERSION : '',
        ];
    }

    /** The bytes an install of the set that stopped left of the models that are missing. */
    private function bytesOfModels(OcrModelSet $set): int
    {
        return UnfinishedDownloads::bytesOf(array_map(static fn(OcrModel $model): ToolDownload => $model->download(), $this->ocrModels->missing($set)));
    }

    /** The size of what is downloaded already, or '' where nothing is. */
    private function downloaded(int $bytes): string
    {
        return $bytes > 0 ? $this->byteFormatter->format($bytes) : '';
    }

    /**
     * The languages of the models as words joined with "and", such as Spanish, French, and German.
     *
     * @param list<OcrModel> $models
     */
    private static function languagesOf(array $models): string
    {
        return ListWords::joined(array_map(static fn(OcrModel $model): string => $model->language, $models));
    }

    /**
     * How a person installs Tesseract's program on Windows, where its project publishes only an
     * installer, which Tabularr does not run. The installer puts it in Program Files, where
     * Tabularr looks for it.
     */
    private static function windowsTesseractInstruction(): InstallInstruction
    {
        return new InstallInstruction('Install the program with', ['winget install UB-Mannheim.TesseractOCR'], '');
    }

    /**
     * The labels of the programs that are there and empty, which the callout of a platform whose
     * system provides the tools names, because Advanced hides the fields that name them.
     *
     * @param list<ToolInstallStatus> $statuses
     * @return list<string>
     */
    private function emptyPrograms(array $statuses): array
    {
        $labels = [];
        foreach ($statuses as $status) {
            array_push($labels, ...$status->emptyTools);
        }

        return $labels;
    }

    /**
     * The commands that install again the packages whose every program that does not run is an
     * empty file, or null when there are none.
     *
     * @param list<ToolInstallStatus> $statuses
     */
    private function reinstallInstruction(array $statuses): ?InstallInstruction
    {
        $emptied = [];
        foreach ($statuses as $status) {
            $hostPackage = $status->package->isMediaTool() ? HostPackage::forToolPackage($status->package) : null;
            if ($hostPackage !== null && !$status->isRunnable() && self::onlyEmptied($status)) {
                $emptied[] = $hostPackage;
            }
        }

        return $emptied === [] ? null : $this->packageManager->reinstallInstruction($emptied);
    }

    /** Whether every program of the package that does not run is there and empty, so installing it again fixes it. */
    private static function onlyEmptied(ToolInstallStatus $status): bool
    {
        return $status->missingTools !== [] && array_diff($status->missingTools, $status->emptyTools) === [];
    }

    /** Whether the program at this path is there and holds nothing. */
    private function isEmptyFile(string $path): bool
    {
        return ($this->toolLocator->fileStamp($path)['size'] ?? null) === 0;
    }

    /**
     * The commands that install the packages that do not run here, or null when every package
     * runs. A callout that named a present tool would tell the user to install what they have.
     *
     * @param list<ToolInstallStatus> $statuses
     */
    private function missingToolsInstruction(array $statuses): ?InstallInstruction
    {
        $missing = [];
        foreach ($statuses as $status) {
            // A package whose programs are only emptied is installed, so the command that
            // installs it would do nothing, and reinstallInstruction() names it instead.
            $hostPackage = $status->package->isMediaTool() ? HostPackage::forToolPackage($status->package) : null;
            if ($hostPackage !== null && !$status->isRunnable() && !self::onlyEmptied($status)) {
                $missing[] = $hostPackage;
            }
        }

        return $missing === [] ? null : $this->packageManager->instruction($missing);
    }

    /**
     * Whether "Install Everything Missing" has anything to do.
     *
     * This is not the same as any row being actionable. A package the user installed
     * themselves reads as not installed by this app and keeps its own Install button, and
     * pressing that asks to replace it with the app's copy, which they are allowed to want.
     * It is not missing, and the all-run skips it, so a button offering to install
     * everything missing on a box where nothing is missing does nothing and says nothing
     * about why.
     *
     * A managed copy that has stopped running, through a deleted tree or a quarantine,
     * counts as missing, because something has to be re-fetched for the app to work.
     *
     * @param list<ToolInstallStatus> $statuses
     */
    private function anythingMissing(array $statuses): bool
    {
        foreach ($statuses as $status) {
            if (!$status->isRunnable() || $status->state() === ToolInstallState::UpdateAvailable) {
                return true;
            }
        }

        return false;
    }

    /**
     * POST /partials/settings/install-tool
     *
     * Queues {@see \App\Tasks\System\InstallExternalToolsSystemTask} for one package, or
     * for all three when `package` is empty. The response is the shared status banner
     * carrying the job id, which is what lets the page correlate the Mercure progress
     * events that follow. It is the contract the database actions use.
     *
     * The launch is not the install. It returns as soon as the job is queued, because a
     * 34 MB download inside a request would hold PHP's session lock for its duration and
     * freeze every other tab in that browser.
     */
    public function installToolPartial(Request $request): Response
    {
        // The refusals below answer 200 and are swapped in as the banner text they are,
        // because each is an answer to the user's question. A request thrown out for a bad
        // token is not, and it never reaches here: CsrfGuard answers it 403 from the kernel,
        // which the front end treats as a transport failure through `htmx:responseError`, so
        // the buttons re-arm instead of waiting for progress events that never come.
        // Empty is a real value here, meaning every media tool this machine installs, so an
        // unrecognized name must not be normalized into it. The task validates the same way and
        // refuses, and a mistyped name should not cost the user a queued job to find that out.
        $requested = trim($request->getStringInput('package'));
        $modelSet = OcrModelSet::tryFrom($requested);
        if ($requested !== '' && $modelSet === null && ToolPackage::tryFrom($requested) === null) {
            return Response::html($this->toolInstallStatusHtml('Unknown tool package: ' . $requested, 'error'));
        }

        $installsHere = match (true) {
            $modelSet !== null => true,
            $requested === '' => $this->toolInventory->mediaToolsInstalledOnThisHost() !== [],
            default => $this->toolInventory->installsOnThisHost(ToolPackage::from($requested)),
        };
        if (!$installsHere) {
            $instruction = $this->missingToolsInstruction($this->toolInventory->statuses());

            return Response::html($this->toolInstallStatusHtml(
                'Tabularr installs these tools only on Windows. '
                    . ($instruction === null ? 'Every tool is already available' : $instruction->sentence()) . '.',
                'error',
            ));
        }

        $result = $this->taskHandler->launch([
            'task_key'        => $this->taskRegistry->keyFor(InstallExternalToolsSystemTask::class),
            'trigger_source' => 'manual',
            'options'        => ['package' => $requested],
        ])->asAnswer()->log($this->resultHandler, __METHOD__);

        if ($result->isFailure()) {
            return Response::html($this->toolInstallStatusHtml(
                'The install could not be queued: ' . ReaderMessage::of($result),
                'error',
            ));
        }

        /** @var array<string, mixed> $payload */
        $payload = $result->getValue();
        $jobId = Cast::toInt($payload['job_id'] ?? 0);
        $state = TaskLaunchNotice::state($payload);

        $label = match (true) {
            $modelSet !== null => $modelSet->downloadName(),
            $requested === '' => 'the external tools',
            default => ToolPackage::from($requested)->label(),
        };

        return Response::html($this->toolInstallStatusHtml(
            $state === 'queued' ? 'Installing ' . $label . ' is queued.' : 'Downloading and installing ' . $label . '…',
            $state,
            $jobId,
        ));
    }

    /** The shared settings status banner, scoped to the tool-install card. */
    private function toolInstallStatusHtml(string $message, string $state, int $jobId = 0): string
    {
        return $this->viewRenderer->render('partials/settings-tools-status.php', [
            'message'  => $message,
            'isError'  => $state === 'error',
            'state'    => $state,
            'targetId' => 'managed-tools-status',
            'action'   => 'tool-install',
            'jobId'    => $jobId,
        ]);
    }

    /**
     * One render-ready row per installable package.
     *
     * The view gets strings and booleans rather than the DTOs, for the same reason every
     * other settings partial does: a template that calls methods on a domain object ends
     * up being where domain decisions are made, and this one already has enough to say.
     *
     * @param list<ToolInstallStatus> $statuses
     * @return list<array<string, mixed>>
     */
    private function managedToolRows(array $statuses): array
    {
        $rows = [];
        foreach ($statuses as $status) {
            $state = $status->state();
            // A copy at the pinned version whose program an antivirus emptied or removed is not
            // up to date in any sense a person means, so its row offers to install it again.
            $reinstall = !$state->isActionable() && !$status->isRunnable();

            $rows[] = [
                'package'          => $status->package->value,
                'label'            => $status->package->label(),
                'state'            => $state->value,
                'actionLabel'      => $reinstall ? ToolInstallState::NotInstalled->actionLabel() : $state->actionLabel(),
                'actionable'       => $state->isActionable() || $reinstall,
                'installedVersion' => $status->installedVersion ?? '',
                'availableVersion' => $status->availableVersion,
                'size'             => $this->byteFormatter->format($status->downloadBytes),
                'downloaded'       => $this->downloaded($status->downloadedBytes),
                'runnable'         => $status->isRunnable(),
                'resolvedPath'     => $status->resolvedPath ?? '',
                'missing'          => implode(', ', array_values(array_diff($status->missingTools, $status->emptyTools))),
                'empty'            => $status->emptyTools,
                'providedBySystem' => $status->isProvidedBySystem(),
                'runsManagedCopy'  => $status->runsManagedCopy,
                // The version of the copy that runs, which Tabularr knows only of a copy it installed, and
                // none for a copy that cannot run, so the row never names the version of a broken copy.
                'version'          => $status->isRunnable() ? $status->runningVersion() : '',
                'homepageUrl'      => $status->package->homepageUrl(),
                'optional'         => !$status->package->isMediaTool(),
                'optionalPurpose'  => $status->package->optionalPurpose(),
            ];
        }

        return $rows;
    }
}
