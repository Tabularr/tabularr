<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Config\Cli\FinishedOutput;
use App\Config\Config;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\ScanRequests;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Services\LibrariesAndConnectionsSave;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackage;
use App\Tools\Provisioning\HostPackageManager;
use App\Tools\Provisioning\InstallInstruction;
use App\Tools\Provisioning\ToolInventory;
use App\Tools\Provisioning\ToolPackage;
use App\Web\Config\Icon;
use App\Web\Presenters\SafetyChoices;

/**
 * What the setup's Safety step shows: Library Access, Tasks Outside Libraries, Finished Output,
 * Media Tools and Trash Directory, read from the settings.
 *
 * The three choices post to the General page's save and the folder to the Trash page's. Where
 * the Media Tools installer downloads builds, on Windows, each tool is a box and the save
 * starts the checked downloads through it. Anywhere else the step lists what is installed and
 * the one command that adds the rest. Read Only hides no tool.
 *
 * @phpstan-type SafetyChoice array{value: string, label: string, desc: string, iconHtml: string, checked: bool}
 * @phpstan-type SafetyTool array{package: string, label: string, desc: string, readOnlyUse: string, installed: bool, size: string, checked: bool, followsAccess: bool}
 * @phpstan-type ScanRequestServer array{id: string, name: string}
 */
final readonly class SetupSafetyStep
{
    /** The tools in the order the step lists them, MediaInfo first because the first scan needs it. */
    private const array TOOL_ORDER = [ToolPackage::MediaInfo, ToolPackage::Ffmpeg, ToolPackage::MkvToolNix];

    public function __construct(
        private Config             $config,
        private ToolInventory      $toolInventory,
        private HostPackageManager $packageManager,
        private ByteFormatter      $byteFormatter,
        private ConnectionRegistry $connectionRegistry,
        private VersionedCache     $cache,
        private ResultHandler      $resultHandler,
        private LibrariesAndConnectionsSave $librariesAndConnectionsSave,
    ) {}

    /**
     * The step's values for its partial.
     *
     * On a first run a missing tool starts checked, except MKVToolNix under Read Only, which
     * uses it for little. Opened again, a missing tool starts unchecked, because Save there writes only what
     * the user changed.
     *
     * @return array{
     *     readOnly: bool,
     *     access: list<SafetyChoice>,
     *     outside: list<SafetyChoice>,
     *     finishedOutput: list<SafetyChoice>,
     *     trashDir: string,
     *     installable: bool,
     *     tools: list<SafetyTool>,
     *     instruction: InstallInstruction|null,
     *     toolsFrom: string,
     *     scanRequestServers: list<ScanRequestServer>
     * }
     */
    public function view(bool $firstRun): array
    {
        $readOnly = $this->config->fileSettingBool('library_read_only');
        $outside = $this->config->fileSettingBool('tasks_outside_libraries');
        $this->lookAgainForToolsTheSystemInstalls();

        return [
            'readOnly'           => $readOnly,
            'access'             => self::cards(
                SafetyChoices::libraryAccess(),
                $readOnly ? '1' : '0',
                [Icon::LibraryReadOnly, Icon::LibraryReadWrite],
            ),
            'outside'            => self::cards(
                SafetyChoices::tasksOutsideLibraries(),
                $outside ? '1' : '0',
                [Icon::OutsideLibrariesRefused, Icon::OutsideLibrariesAllowed],
            ),
            'finishedOutput'     => self::cards(
                SafetyChoices::finishedOutput(),
                (FinishedOutput::fromStored($this->config->settingString(FinishedOutput::SETTING)) ?? FinishedOutput::registered())->value,
                [Icon::AutomaticRule, Icon::StagedNeedsLook, Icon::StagedFiles],
            ),
            'trashDir'           => $this->config->fileSettingString('trash_dir'),
            'installable'        => $this->toolInventory->supportsThisPlatform(),
            'tools'              => $this->tools($firstRun, $readOnly),
            'instruction'        => $this->instruction(),
            'toolsFrom'          => $this->toolsFrom(),
            // Turning Read and Write on asks these servers to rescan a folder this app
            // changed, so only a step that starts in Read Only offers it.
            'scanRequestServers' => $readOnly ? $this->serversWithoutScanRequests() : [],
        ];
    }

    /**
     * Each choice as a card with its icon, checked when it is the stored value.
     *
     * @param list<array{value: string, label: string, effect: string}> $choices
     * @param list<Icon> $icons One per choice, in the same order.
     * @return list<SafetyChoice>
     */
    private static function cards(array $choices, string $stored, array $icons): array
    {
        $cards = [];
        foreach ($choices as $at => $choice) {
            $cards[] = [
                'value'   => $choice['value'],
                'label'   => $choice['label'],
                'desc'    => $choice['effect'],
                'iconHtml' => ($icons[$at] ?? Icon::StatusInfo)->html(),
                'checked' => $choice['value'] === $stored,
            ];
        }

        return $cards;
    }

    /**
     * Drops every worker's answer on where the tools run while one is missing on a system whose
     * package manager installs them.
     *
     * The answer is cached until a config.json write, and a package manager writes none, so a
     * long-lived worker would keep saying Not installed after the step's command ran. The step
     * says to open it again after the command, and this is what makes that true.
     */
    private function lookAgainForToolsTheSystemInstalls(): void
    {
        if ($this->toolInventory->supportsThisPlatform()) {
            return;
        }
        foreach (self::TOOL_ORDER as $package) {
            if (!$this->toolInventory->status($package)->isRunnable()) {
                $this->cache->bump(CacheNamespace::CONFIG_GLOBAL)->log($this->resultHandler, __METHOD__);

                return;
            }
        }
    }

    /** @return list<SafetyTool> */
    private function tools(bool $firstRun, bool $readOnly): array
    {
        $tools = [];
        foreach (self::TOOL_ORDER as $package) {
            $status = $this->toolInventory->status($package);
            $installed = $status->isRunnable();
            $followsAccess = $package === ToolPackage::MkvToolNix;
            $tools[] = [
                'package'    => $package->value,
                'label'      => $package->label(),
                'desc'       => self::purpose($package),
                'readOnlyUse' => self::readOnlyUse($package),
                'installed'  => $installed,
                'size'       => $this->byteFormatter->format($status->downloadBytes),
                'checked'    => $installed || ($firstRun && (!$followsAccess || !$readOnly)),
                'followsAccess' => $followsAccess,
            ];
        }

        return $tools;
    }

    /** What each tool does for the user, in the step's words. */
    private static function purpose(ToolPackage $package): string
    {
        return match ($package) {
            ToolPackage::MediaInfo  => "Reads each file's tracks during a scan, so the first scan needs it.",
            ToolPackage::Ffmpeg     => 'Plays files in the browser, checks them for damage, converts audio and video, and burns in subtitles.',
            ToolPackage::MkvToolNix => 'Edits and extracts tracks in MKV files.',
            ToolPackage::DoviTool   => 'Converts Dolby Vision profile 7 to profile 8.1.',
            ToolPackage::SpeechLanguageModel => 'Hears which language an undetermined audio track speaks.',
            ToolPackage::Tesseract  => 'Reads image-based subtitles as text.',
        };
    }

    /** What still uses the tool while Library Access is Read Only, or '' for the one a scan needs. */
    private static function readOnlyUse(ToolPackage $package): string
    {
        return match ($package) {
            ToolPackage::MediaInfo  => '',
            ToolPackage::Ffmpeg     => NameMark::fromStars('With *Library Access* on *Read Only*, Tabularr still uses it to play files and to check them.'),
            ToolPackage::MkvToolNix => NameMark::fromStars('With *Library Access* on *Read Only*, Tabularr still uses it to read the subtitles and the track details of MKV files.'),
            ToolPackage::DoviTool, ToolPackage::SpeechLanguageModel, ToolPackage::Tesseract => '',
        };
    }

    /** Where the tools come from on a system whose installer downloads none. */
    private function toolsFrom(): string
    {
        return $this->packageManager->distribution === HostDistribution::Container
            ? 'The container image includes the media tools, and a newer image updates them.'
            : 'On this system the media tools come from its package manager, which also updates them.';
    }

    /** The command that installs the tools that do not run, where the installer downloads none, or null. */
    private function instruction(): ?InstallInstruction
    {
        if ($this->toolInventory->supportsThisPlatform()) {
            return null;
        }

        $missing = [];
        foreach (self::TOOL_ORDER as $package) {
            $hostPackage = HostPackage::forToolPackage($package);
            if ($hostPackage !== null && !$this->toolInventory->status($package)->isRunnable()) {
                $missing[] = $hostPackage;
            }
        }

        return $missing === [] ? null : $this->packageManager->instruction($missing);
    }

    /**
     * The enabled media servers whose Scan Requests is Off.
     *
     * @return list<ScanRequestServer>
     */
    private function serversWithoutScanRequests(): array
    {
        $servers = [];
        foreach ($this->connectionRegistry->getConnections() as $connection) {
            if (self::scanRequestsAreOff($connection)) {
                $servers[] = ['id' => $connection->id, 'name' => ConnectionTypeCatalog::displayName($connection->name, $connection->type)];
            }
        }

        return $servers;
    }

    /**
     * Stores Scan Requests at This App's Changes on one media server, and nothing else of it.
     * A server that was deleted, turned off, or given another Scan Requests since the step
     * loaded is left as it is.
     *
     * @return Result<mixed>
     */
    public function saveScanRequests(string $id): Result
    {
        $connection = $this->connectionRegistry->getConnection($id);
        if ($connection === null || !self::scanRequestsAreOff($connection)) {
            return Result::success(NameMark::fromStars('*Scan Requests* needs no change.'), LogLevel::Debug);
        }
        $connections = [];
        foreach ($this->connectionRegistry->getConnections() as $each) {
            $connections[] = $each->id === $id ? [...$each->toArray(), 'scan_requests' => ScanRequests::App->value] : $each->toArray();
        }

        return $this->librariesAndConnectionsSave->saveConnections($connections)->asAnswer()->log($this->resultHandler, __METHOD__);
    }

    /** Whether turning Read and Write on changes this connection's Scan Requests. */
    private static function scanRequestsAreOff(Connection $connection): bool
    {
        return $connection->enabled
            && ConnectionRole::forType($connection->type) === ConnectionRole::MediaServer
            && ConnectionTypeCatalog::supportsScanRequests($connection->type)
            && $connection->scanRequests === ScanRequests::Off;
    }
}
