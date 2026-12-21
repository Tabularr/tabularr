<?php

declare(strict_types=1);

namespace App\Kernel\Definitions;

use App\Backup\BackupRunLock;
use App\Backup\BackupService;
use App\Backup\ConfigRestoreSection;
use App\Backup\ConnectionServingSave;
use App\Backup\LandingBackup;
use App\Backup\LibraryList\LibraryListArchive;
use App\Backup\LibraryList\LibraryListExporter;
use App\Backup\LibraryList\LibraryListFolder;
use App\Backup\LibraryList\LibraryListTitleFacts;
use App\Backup\PendingRestoreReport;
use App\Backup\Recovery\BackgroundRestore;
use App\Backup\Recovery\BackgroundRestoreLauncher;
use App\Backup\RestoreLock;
use App\Backup\RestoreReportService;
use App\Backup\SettingsBundle\ConfigBundleSection;
use App\Backup\SettingsBundle\SettingsBundleService;
use App\Backup\StoppedBackups;
use App\Backup\SupportExport\SupportExportFiles;
use App\Backup\SupportExport\SupportExportSanitizer;
use App\Backup\SupportExport\SupportExportService;
use App\Backup\SupportExport\SupportLogExportService;
use App\Backup\WaitingRestore;
use App\Backup\WaitingRestoreHealthCheck;
use App\Config\AppDataRoot;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\Logger;
use App\Core\Utils\ResultHandler;
use App\Web\Services\ConnectionFirstFill;

use function DI\autowire;

use DI\Container;

use function DI\factory;
use function DI\get;

/**
 * The DI definitions for the {@see \App\Backup} domain: backup and restore, the settings
 * bundle and the support exports.
 *
 * It is composition-root data, and only {@see \App\Kernel\Bootstrap} references it. Entries
 * are grouped by the defined class's namespace, like every other provider. See
 * docs/CODING_STANDARDS.md "Dependency Injection".
 */
final class BackupDefinitions
{
    use ResolvesFromContainer;

    /** @return array<string, mixed> */
    public static function definitions(): array
    {
        return [
            BackupService::class                => autowire(),
            // The restore's config half. It is separate from the bundle section because a
            // backup is private and carries API keys while a bundle is shareable and strips
            // them. They share the portable-key allowlist and the write path.
            ConfigRestoreSection::class         => autowire(),
            // A restore and a bundle import bracket their connection and library saves with
            // the calls the settings pages make, so a connection they turn on gets its first
            // fill.
            ConnectionServingSave::class        => get(ConnectionFirstFill::class),
            // Applies a restore's settings on the boot after a deferred Windows swap. It is
            // registered so Bootstrap can resolve it rather than autowire it.
            // The reporting sibling, on the same boot and for the same swap.
            PendingRestoreReport::class         => autowire(),
            // Backs up the database a waiting restore replaces, before the start opens anything.
            LandingBackup::class                => autowire(),
            // The waiting restore that Settings → Status shows and cancels.
            WaitingRestore::class               => autowire(),
            WaitingRestoreHealthCheck::class    => autowire(),
            RestoreLock::class                  => static fn(): RestoreLock => RestoreLock::in(AppDataRoot::runtimeDir()),
            // The record of a restore a gate page started in the background, which the restore's own process writes.
            BackgroundRestore::class            => static fn(): BackgroundRestore => BackgroundRestore::in(AppDataRoot::runtimeDir()),
            BackgroundRestoreLauncher::class    => autowire(),
            // Held by every backup that runs, so a settle in any process tells a stopped run's
            // row from a running one's.
            BackupRunLock::class                => static fn(): BackupRunLock => BackupRunLock::in(AppDataRoot::runtimeDir()),
            // Settles the rows stopped backups left, at every start and before a list or a restore.
            StoppedBackups::class               => autowire(),
            // The post-restore report. It is explicit only for its file, which lives under
            // the runtime directory beside the epoch and power-intent markers. For the
            // reason the epoch does: a report kept inside the database would be swapped away
            // by the restore it reports.
            RestoreReportService::class         => factory(function (Container $container): RestoreReportService {
                return new RestoreReportService(
                    AppDataRoot::runtimeDir() . '/' . AppDataRoot::RESTORE_REPORT,
                    self::resolve($container, MainDatabase::class),
                    self::resolve($container, SqliteRunnerFactory::class),
                    self::resolve($container, ResultHandler::class),
                    self::resolve($container, Logger::class),
                );
            }),
            SettingsBundleService::class        => autowire(),
            ConfigBundleSection::class          => autowire(),
            // The backup's shareable counterpart, which is the same copy with every
            // credential removed. It is separate from BackupService because the two
            // artifacts make opposite promises: a backup comes back whole, and an export
            // carries no key.
            SupportExportService::class         => autowire(),
            SupportLogExportService::class      => autowire(),
            SupportExportFiles::class           => autowire(),
            SupportExportSanitizer::class       => autowire(),
            // Library lists: the titles and files of a day, for a rebuild after losing the media.
            LibraryListExporter::class          => autowire(),
            LibraryListArchive::class           => autowire(),
            LibraryListFolder::class            => autowire(),
            LibraryListTitleFacts::class        => autowire(),
        ];
    }
}
