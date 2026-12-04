<?php

declare(strict_types=1);

namespace App\Config\Migration;

use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Writing\ConfigJsonStore;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;

/**
 * Stamps `library_read_only: false` into a config.json written before the key existed.
 *
 * The registry default is read only, which is what a new install gets from the shipped
 * template. An upgrade must not inherit that default, because it would stop a schedule that
 * has been renaming files every night, with the only notice being a refusal nobody is
 * watching for. Writing the key once records what the install was already doing.
 *
 * The key's own absence is the marker, as it is for {@see MercureLegacyKeyMigration}. There
 * is nothing to remember, nothing that could travel in a settings bundle and suppress the
 * migration on a machine where it has not run, and a config.json restored from an older
 * backup is stamped on the next boot. A document that already carries the key, in either
 * value, is left alone.
 *
 * It runs from {@see \App\Kernel\Bootstrap::initialize()} before the settings hydrator, so the
 * value it writes is what this boot reads. A failure is logged and never fatal: the install
 * then reads the read-only default for one boot, which refuses file changes rather than
 * making any.
 *
 * See docs/LIBRARY_ACCESS.md "The two settings".
 */
final class LibraryReadOnlyMigration
{
    private const string KEY = 'library_read_only';

    public function __construct(
        private readonly ConfigJsonStore      $configJsonStore,
        private readonly ConfigDocumentLoader $configDocumentLoader,
        private readonly Config               $config,
        private readonly ResultHandler        $resultHandler,
    ) {}

    /** @return Result<bool> true when the key was written on this run */
    public function run(): Result
    {
        $documentResult = $this->configDocumentLoader->load($this->config->getConfigJsonPath());
        if ($documentResult->isFailure()) {
            // The loader's own Result is returned unwrapped, as the other config migrations
            // do. Re-wrapping flattens malformed JSON and an unreadable file into one
            // failure and throws away the distinction the log reader needs.
            return $documentResult;
        }

        if ($this->hasKey($documentResult->getValue())) {
            // The outcome on every boot past the first, so it is Debug. At Info it would be
            // a permanent per-boot line reporting that nothing happened.
            return Result::successWithBool(false, 'Library access is already declared in config.json.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $written = false;
        $mutateResult = $this->configJsonStore->mutate(
            $this->config->getConfigJsonPath(),
            static function (array $document) use (&$written): array {
                /** @var array<string, mixed> $globalConfig */
                $globalConfig = is_array($document['global_config'] ?? null) ? $document['global_config'] : [];
                // Decided against the document `mutate()` re-read under its own lock rather
                // than the one loaded above, so a writer between the two reads does not have
                // its value overwritten.
                if (!array_key_exists(self::KEY, $globalConfig)) {
                    $globalConfig[self::KEY] = false;
                    $written = true;
                }
                $document['global_config'] = $globalConfig;

                return $document;
            },
        )->log($this->resultHandler, __METHOD__);
        if ($mutateResult->isFailure()) {
            return Result::runtimeFailure(
                'Could not record library access in config.json: ' . $mutateResult->getMessage(),
            )->withCategory(LogCategory::forClass(self::class));
        }

        if (!$written) {
            return Result::successWithBool(false, 'Another worker declared library access first.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        // Notice rather than info. The install now carries a setting it did not have, and an
        // operator reading the log should be able to see which value it got and why.
        return Result::successWithBool(
            true,
            'Recorded library access as read and write, which is what this install was already doing.',
            LogLevel::Notice,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** @param array<string, mixed> $document */
    private function hasKey(array $document): bool
    {
        $globalConfig = $document['global_config'] ?? null;

        return is_array($globalConfig) && array_key_exists(self::KEY, $globalConfig);
    }
}
