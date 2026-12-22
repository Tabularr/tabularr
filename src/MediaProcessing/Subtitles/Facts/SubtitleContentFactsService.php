<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Checks\SubtitleContentHash;
use App\MediaProcessing\Subtitles\SubtitleBytes;

/**
 * The one way the New Subtitles page learns what a subtitle holds: its cues' extent and how many
 * cues the cleaner would remove, kept by the hash of the subtitle's whole content.
 *
 * A source that adds a subtitle to the page already holds its bytes, because it hashed them, so
 * it hands them to {@see remember()} and nothing reads the file a second time. The page reads
 * what is kept through {@see known()} and never opens a file while it draws. A row whose facts
 * are missing, because runtime.db lost them or the cleaner's patterns changed, asks
 * {@see readMissing()} in a request of its own after the page has drawn, which reads at most
 * {@see READ_LIMIT} files.
 */
class SubtitleContentFactsService
{
    /** The most files one request reads, so a page of a hundred rows answers within a second or two. */
    public const int READ_LIMIT = 40;

    /** What joins a row's content hash to the size and modified time of the file it names in a {@see versionKey()}. */
    private const string VERSION_SEPARATOR = '@';

    /** The character that sorts right after {@see VERSION_SEPARATOR}, which ends the range of a file's version keys. */
    private const string AFTER_VERSION_SEPARATOR = 'A';

    public function __construct(
        private readonly SubtitleContentFactsReader $reader,
        private readonly SubtitleContentFactsRepository $repository,
        private readonly SubtitleComparisonRepository $comparisons,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Works out and keeps the facts of bytes a source holds, unless facts under the current rules
     * are kept already, and answers them.
     */
    public function remember(string $hash, string $bytes, string $extension): SubtitleContentFacts
    {
        $kept = $this->known([$hash]);
        if (isset($kept[$hash])) {
            return $kept[$hash];
        }
        $facts = $this->reader->read($bytes, $extension);
        $this->repository->save($hash, $this->reader->rulesKey(), $facts, time())->log($this->resultHandler, __METHOD__);

        return $facts;
    }

    /**
     * Keeps facts a caller read itself, such as the cues of a track inside a video, under the
     * key the store of checks gives that subtitle.
     */
    public function keep(string $hash, SubtitleContentFacts $facts): void
    {
        $this->repository->save($hash, $this->reader->rulesKey(), $facts, time())->log($this->resultHandler, __METHOD__);
    }

    /**
     * The kept facts of each hash that has them under the current rules. A read that fails
     * answers none, so the page shows its rows as not read yet rather than failing.
     *
     * @param list<string> $hashes
     * @return array<string, SubtitleContentFacts>
     */
    public function known(array $hashes): array
    {
        if ($hashes === []) {
            return [];
        }
        $found = $this->repository->find($hashes, $this->reader->rulesKey())->log($this->resultHandler, __METHOD__);

        return $found->isSuccess() ? $found->getValue() : [];
    }

    /**
     * The key of the rules the facts are worked out by, the facts' version and the hash of the
     * cleaner's shipped patterns, under which what a read of a subtitle found is kept.
     */
    public function rulesKey(): string
    {
        return $this->reader->rulesKey();
    }

    /**
     * The key of a subtitle file that another program rewrote in place, so its size or modified
     * time, `$stamp`, is not what the library holds, while its row still holds the hash of its old
     * content until the next scan. Each version of the file gets a key of its own, so what the
     * page shows is of the text the file holds now.
     */
    public static function versionKey(string $contentHash, string $stamp): string
    {
        return $contentHash . self::VERSION_SEPARATOR . $stamp;
    }

    /**
     * Reads the files of the keys that have no current facts, at most {@see READ_LIMIT} of them,
     * and answers the facts of every key it now knows.
     *
     * A key is the row's subtitle hash in the store of checks: the xxh128 of the file's content,
     * or for a row listed from a whole library the edge key {@see SubtitleChecks::edgeKey()} until
     * a mark reads the content. A file whose bytes no longer hash to the row's content hash has
     * changed since it was listed, so its facts are not kept under the old hash, and the source
     * that sees the change lists it again. An edge key names the content as the store does, so
     * the facts are kept under it and under the content hash, which a later mark gives the row. A
     * {@see versionKey()} names the file as it is now, which another program rewrote in place
     * before a scan gave the row its new hash, so its facts are kept under it and under the content
     * hash too.
     *
     * @param array<string, string> $pathsByHash the file of each row's subtitle hash
     * @return Result<array<string, SubtitleContentFacts>>
     */
    public function readMissing(array $pathsByHash): Result
    {
        $known = $this->known(array_map('strval', array_keys($pathsByHash)));
        $read = 0;
        foreach ($pathsByHash as $hash => $path) {
            $hash = (string) $hash;
            if (isset($known[$hash])) {
                continue;
            }
            if ($read >= self::READ_LIMIT) {
                break;
            }
            $read++;
            $bytes = SubtitleBytes::load($path);
            if ($bytes->isFailure()) {
                $this->logger->verbose(NameMark::fromStars('*New Subtitles* could not read ') . LogText::path($path) . ': ' . $bytes->getMessage(), LogCategory::forClass(self::class));
                continue;
            }
            $contentHash = SubtitleContentHash::ofBytes($bytes->getValue());
            $aliased = str_starts_with($hash, SubtitleChecks::EDGE_KEY_PREFIX) || str_contains($hash, self::VERSION_SEPARATOR);
            if (!$aliased && !hash_equals($hash, $contentHash)) {
                $this->logger->verbose(NameMark::fromStars('*New Subtitles* found ') . LogText::path($path) . ' changed since it was listed, so its facts wait for the source to list it again.', LogCategory::forClass(self::class));
                continue;
            }
            $facts = $this->remember($contentHash, $bytes->getValue(), TempDirectoryNames::extensionOf($path));
            if ($aliased) {
                $this->repository->save($hash, $this->reader->rulesKey(), $facts, time())->log($this->resultHandler, __METHOD__);
                $this->forgetOtherVersions($hash);
            }
            $known[$hash] = $facts;
        }

        return Result::successWithArray($known, 'Read the facts of ' . $read . ' subtitles.', LogLevel::Debug);
    }

    /**
     * Deletes the facts and the timing comparisons of every other version of the file a
     * {@see versionKey()} names, which share its content hash and differ in their stamp, because the
     * page shows only the version the file holds now and a file rewritten again and again would
     * otherwise leave a row for each version until it leaves the list. The facts kept under each
     * version's content hash stay, because another file may hold the same text. A key that names no
     * version deletes nothing.
     */
    private function forgetOtherVersions(string $key): void
    {
        $at = strpos($key, self::VERSION_SEPARATOR);
        if ($at === false) {
            return;
        }
        // Every version key of the file starts with its hash and the separator, so they sort
        // together from that prefix up to the prefix that ends in the next character instead.
        $from = substr($key, 0, $at + 1);
        $to = substr($key, 0, $at) . self::AFTER_VERSION_SEPARATOR;
        $this->repository->deleteBetween($from, $to, $key)->log($this->resultHandler, __METHOD__);
        $this->comparisons->deleteBetween($from, $to, $key)->log($this->resultHandler, __METHOD__);
    }
}
