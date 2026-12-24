<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;

/**
 * Keeps the embedded text cache inside its age and size limits.
 *
 * It deletes entries unread for longer than the age limit, every entry of an older version of the
 * video just extracted, and then the least recently read entries until the total fits. An entry
 * with a running extraction is never deleted.
 */
final class EmbeddedTextCachePruner
{
    /**
     * @param int $maxBytes      A seam for tests. Production takes the registry value.
     * @param int $maxAgeSeconds A seam for tests. Production takes the registry value.
     */
    public function __construct(
        private readonly EmbeddedTextStore $store,
        private readonly int               $maxBytes = SettingsRegistry::EMBEDDED_TEXT_CACHE_MAX_BYTES,
        private readonly int               $maxAgeSeconds = SettingsRegistry::EMBEDDED_TEXT_CACHE_MAX_AGE_SECONDS,
    ) {}

    /** @return Result<int> The number of entries deleted. */
    public function prune(EmbeddedTextKey $keep): Result
    {
        $now = time();
        $removed = 0;
        $total = $this->store->bytes($keep);

        /** @var list<array{key: EmbeddedTextKey, used: int, bytes: int}> $candidates */
        $candidates = [];
        foreach ($this->store->keys() as $key) {
            if ($key->equals($keep) || $this->store->isExtractionRunning($key)) {
                continue;
            }

            $used = $this->store->lastUsed($key);
            if (($key->mediaFileId === $keep->mediaFileId && !$key->isOfSameFile($keep)) || $now - $used > $this->maxAgeSeconds) {
                $removed += $this->store->delete($key) ? 1 : 0;
                continue;
            }

            $bytes = $this->store->bytes($key);
            $total += $bytes;
            $candidates[] = ['key' => $key, 'used' => $used, 'bytes' => $bytes];
        }

        usort($candidates, static fn(array $a, array $b): int => $a['used'] <=> $b['used']);
        foreach ($candidates as $candidate) {
            if ($total <= $this->maxBytes) {
                break;
            }
            if ($this->store->delete($candidate['key'])) {
                $removed++;
                $total -= $candidate['bytes'];
            }
        }

        return Result::successWithInt($removed, 'Pruned ' . CountFormatter::withNoun($removed, 'embedded text entry', 'embedded text entries') . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
