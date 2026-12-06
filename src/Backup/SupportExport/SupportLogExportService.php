<?php

declare(strict_types=1);

namespace App\Backup\SupportExport;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\AppVersion;
use App\Core\Database\MainDatabase;
use App\Core\Files\FileRead;
use App\Core\Files\PhpErrorMessage;
use App\Core\Logging\BootErrorLog;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\AddressRedactor;
use App\Core\Net\AddressStandIns;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\GzipFile;

/**
 * Builds a small, shareable diagnostic archive from the two logs that cover the whole app.
 *
 * `app.log` is the configured aggregate sink, so exporting every process and task log would
 * mostly duplicate it and could turn a quick support attachment into hundreds of megabytes.
 * The fallback boot log is the exception: it records failures that happened before the
 * configured log directory was usable. Both inputs are tailed to fixed byte budgets, and no
 * database, rotated log or per-task log is included.
 *
 * Every line loses the credentials that have a shape, such as an `X-Api-Key:` header, and the value
 * of every secret Tabularr stores, which {@see StoredSecrets} reads from the library database and from
 * the files of the data root that keep one. When one of them cannot be read the archive is still
 * written, because a broken database is when the logs are needed most, and its header says that a
 * credential without a shape may still be in it.
 */
final readonly class SupportLogExportService
{
    public const string NAME_PREFIX = 'support-logs_';
    private const string SCRATCH_SUFFIX = '.tmp';

    /** The archive's header line, and the end of the task's line, when the stored secrets could not be read. */
    public const string UNREAD_SECRETS_NOTE = 'Some of the stored keys, tokens, and secrets could not be read,'
        . ' so a credential without a recognizable shape may still be in the archive. Review the archive before sharing it.';

    public function __construct(
        private Config          $config,
        private BootErrorLog    $bootErrorLog,
        private LoggerInterface $logger,
        private AddressRedactor $addressRedactor,
        private MainDatabase    $mainDatabase,
    ) {}

    public function getExportDir(): string
    {
        return AppDataRoot::supportExportDir();
    }

    /** @return Result<array{path: string, size_bytes: int, app_bytes: int, boot_bytes: int, stored_secrets_read: bool}> */
    public function createExport(): Result
    {
        $dir = $this->getExportDir();
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            return Result::fileSystemFailure('Failed to create the support export folder: ' . LogText::path($dir))
                ->withCategory(LogCategory::forClass(self::class));
        }

        $app = $this->tail($this->config->getMainLogFile(), SettingsRegistry::SUPPORT_LOG_EXPORT_APP_LIMIT_BYTES);
        $boot = $this->tail($this->bootErrorLog->path(), SettingsRegistry::SUPPORT_LOG_EXPORT_BOOT_LIMIT_BYTES);
        $name = self::NAME_PREFIX . AppVersion::display() . '_' . gmdate('Ymd_His') . '.log';
        $scratch = $dir . '/' . $name . '.' . bin2hex(random_bytes(4)) . self::SCRATCH_SUFFIX;
        $target = $dir . '/' . $name . GzipFile::SUFFIX;

        $storedSecrets = new StoredSecrets();
        $secretsRead = $storedSecrets->readFromLiveDatabase($this->mainDatabase->getDb(), $this->logger);
        $secretsRead = $storedSecrets->readFiles(AppDataRoot::configJsonPath(), AppDataRoot::plexProviderKeyPath(), AppDataRoot::claimCodePath()) && $secretsRead;
        if (!$secretsRead) {
            $this->logger->warning(
                'Could not read the stored secrets for the support log export, so only credentials with a shape are removed from it.',
                LogCategory::forClass(self::class),
            );
        }

        $standIns = new AddressStandIns();
        $body = $this->header($secretsRead)
            . $this->section('app.log', $app, $standIns, $storedSecrets)
            . $this->section('boot-error.log', $boot, $standIns, $storedSecrets);
        if (@file_put_contents($scratch, $body, LOCK_EX) === false) {
            return Result::fileSystemFailure('Failed to write the support log export.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        $compressed = GzipFile::compress($scratch, $target, SettingsRegistry::ARCHIVE_COMPRESSION_LEVEL);
        @unlink($scratch);
        if (!$compressed) {
            @unlink($target);
            return Result::fileSystemFailure('Failed to compress the support log export.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        $this->pruneSupersededExports($dir, $target);
        $size = (int) (@filesize($target) ?: 0);
        $this->logger->info('Support log export created: ' . $target . ' (' . $size . ' bytes)', LogCategory::forClass(self::class));

        return Result::successWithArray([
            'path'       => $target,
            'size_bytes' => $size,
            'app_bytes'  => strlen($app['contents']),
            'boot_bytes' => strlen($boot['contents']),
            'stored_secrets_read' => $secretsRead,
        ], 'Support log export created.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    private function header(bool $secretsRead): string
    {
        return AppVersion::NAME . ' support log export' . PHP_EOL
            . 'Created (UTC): ' . gmdate('c') . PHP_EOL
            . 'Tabularr version: ' . AppVersion::display() . PHP_EOL
            . "Scope: Tabularr's recent aggregate log and last-resort boot errors only; no database,"
            . ' rotated logs, process logs, or task logs.' . PHP_EOL
            . ($secretsRead ? '' : self::UNREAD_SECRETS_NOTE . PHP_EOL) . PHP_EOL;
    }

    /**
     * @param array{contents: string, source_bytes: int, truncated: bool} $tail
     */
    private function section(string $name, array $tail, AddressStandIns $standIns, StoredSecrets $storedSecrets): string
    {
        $state = $tail['truncated']
            ? 'last ' . strlen($tail['contents']) . ' of ' . $tail['source_bytes'] . ' bytes'
            : $tail['source_bytes'] . ' bytes';
        $contents = $tail['contents'] !== '' ? $tail['contents'] : '[No entries]' . PHP_EOL;
        if (!str_ends_with($contents, "\n")) {
            $contents .= PHP_EOL;
        }

        return '===== ' . $name . ' (' . $state . ') =====' . PHP_EOL
            // The logger keeps a refused caller's address whole for fail2ban, and the export
            // hides it. Lines written before the logger redacted are covered too.
            // The stored values go first, because a shape can take half of one and leave the rest unfound.
            . $this->addressRedactor->redactForSharing(UrlRedactor::redactText($storedSecrets->redact($contents)), $standIns) . PHP_EOL;
    }

    /** @return array{contents: string, source_bytes: int, truncated: bool} */
    private function tail(string $path, int $limit): array
    {
        if (!is_file($path)) {
            return ['contents' => '', 'source_bytes' => 0, 'truncated' => false];
        }

        $size = (int) (@filesize($path) ?: 0);
        $offset = max(0, $size - $limit);
        $handle = @fopen($path, 'rb');
        if ($handle === false || ($offset > 0 && fseek($handle, $offset) !== 0)) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            return ['contents' => '', 'source_bytes' => $size, 'truncated' => $offset > 0];
        }

        $contents = FileRead::bytes($handle, $limit);
        $reason = $contents === null ? PhpErrorMessage::last('the system gave no reason') : '';
        fclose($handle);
        if ($offset > 0 && is_string($contents)) {
            // A first line cut short can hold half an address, which nothing recognizes.
            $lineEnd = strpos($contents, "\n");
            $contents = $lineEnd === false ? $contents : substr($contents, $lineEnd + 1);
        }

        return [
            'contents'     => $contents ?? '[Could not be read: ' . $reason . ']' . PHP_EOL,
            'source_bytes' => $size,
            'truncated'    => $offset > 0,
        ];
    }

    private function pruneSupersededExports(string $dir, string $keep): void
    {
        $matches = glob($dir . '/' . self::NAME_PREFIX . '*.log' . GzipFile::SUFFIX);
        if ($matches === false) {
            return;
        }
        foreach ($matches as $path) {
            if ($path !== $keep && is_file($path)) {
                @unlink($path);
            }
        }
    }
}
