<?php

declare(strict_types=1);

namespace App\Library\Libraries;

use App\Config\AppSettingsRepository;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;

/**
 * Recomputes the file library affinity on a scan launch only when the library paths moved.
 *
 * The recompute costs about 0.3 s on a 138,000-file library when nothing changes, and a scan
 * launch spends it on the request path. Each recompute through here stamps a hash of the
 * active library paths it resolved against, and a launch whose paths hash the same skips it.
 * A file inserted or restored between launches resolves its own library, so the stamp holds.
 */
class LibraryAffinityRefresh
{
    public const string STAMP_KEY = 'config_sync.affinity_paths_hash';

    public function __construct(
        private readonly LibraryRepository     $libraryRepository,
        private readonly AppSettingsRepository $appSettingsRepository,
        private readonly ResultHandler         $resultHandler,
    ) {}

    /**
     * Recomputes the affinity unless the active library paths hash to the last stamp. A skip is
     * a no-op, and a failed stamp read or write costs a recompute rather than a refusal.
     *
     * @return Result<mixed>
     */
    public function recomputeIfPathsMoved(): Result
    {
        $inputs = $this->libraryRepository->affinityInputs()->log($this->resultHandler, __METHOD__);
        if ($inputs->isFailure()) {
            return $inputs;
        }
        $hash = self::hashOf($inputs->getValue());

        $stamp = $this->appSettingsRepository->getByKey(self::STAMP_KEY)->log($this->resultHandler, __METHOD__);
        if ($stamp->isSuccess() && Cast::toString($stamp->getValue()['value'] ?? '') === $hash) {
            return Result::noOp(
                'No library path moved since the last recompute, so the file library affinity stands.',
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $recompute = $this->libraryRepository->recomputeMediaFileLibraryAffinity();
        if ($recompute->isFailure()) {
            return $recompute;
        }
        $this->appSettingsRepository->upsertRaw(self::STAMP_KEY, $hash)->log($this->resultHandler, __METHOD__);

        return $recompute;
    }

    /** @param list<array{library_id: int, path: string}> $inputs */
    private static function hashOf(array $inputs): string
    {
        $lines = array_map(static fn(array $input): string => $input['library_id'] . "\t" . $input['path'], $inputs);

        return hash('sha256', implode("\n", $lines));
    }
}
