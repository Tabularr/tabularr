<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Paths\TitlePathResolver;

/**
 * Gives a title that has no kind the kind of the Movie or Series path that holds it, which a path
 * first scanned as Other and then set to Movie or Series leaves its titles without.
 *
 * A title's kind is written when the title is made, from its path's type, and the matching with
 * TMDB and TheTVDB reads only titles whose kind is movie or series. A title made under Other has
 * none, so without this it would never be matched after its path's type changed. A title that has
 * a kind keeps it, and a title that holds no live file keeps none until a file comes back to it,
 * because a provider would be asked about a title nothing is in. Music is left alone, because an
 * album title sits at another depth than a file of an Other path does. See docs/MEDIA_IDENTITY.md
 * "A title's kind after its path's type changes".
 *
 * A title that takes its kind has its live files placed again by {@see TitleFileRelinker}, in
 * the same transaction as the kind, so a film made under Other joins the title's own item and an
 * episode the item of its episode. A scan stopped before the commit leaves the title without a
 * kind, so the next scan does both again.
 *
 * Each read is one range of the title path index per folder of the scan, which visits every title
 * of that folder and returns those that have no kind and hold a live file. A full scan of a Movie
 * path of a large library spends 10 ms on it, and a path whose titles all have a kind writes nothing.
 */
class TitleKindFill
{
    public function __construct(
        private readonly MediaIdentityRepository $repository,
        private readonly LibraryRegistry         $libraryRegistry,
        private readonly TitleFileRelinker       $relinker,
        private readonly MediaWriteTransaction   $transaction,
        private readonly TitlePathResolver       $titlePathResolver,
        private readonly LoggerInterface         $logger,
    ) {}

    /**
     * Fills the kind of each title without one at, below, or holding the folders, and returns
     * the title paths it filled, which the caller enters in the changed-title ledger.
     *
     * A walk names the folders that hold files, so a series whose episodes lie in season folders
     * arrives as its season folders. Each folder below a title is therefore read from its title's
     * path, which the range of that path covers along with the folder.
     *
     * @param list<string> $folders The scan's folders, or every library path for a scan of everything.
     * @param (\Closure(string): bool)|null $isLeft Whether the scan leaves a title folder to a running run that moves its files.
     * @return Result<list<string>>
     */
    public function fill(array $folders, string $now, ?\Closure $isLeft = null): Result
    {
        $filled = [];
        foreach (array_values(array_unique(array_map($this->readFrom(...), $folders))) as $folder) {
            if ($folder === '' || !$this->mayHoldKindlessTitles($folder)) {
                continue;
            }
            $titles = $this->repository->findLiveTitlesWithoutKindAt($folder);
            if ($titles->isFailure()) {
                return $titles;
            }
            foreach ($titles->getValue() as $id => $titlePath) {
                $kind = $this->libraryRegistry->getMediaKindForPath($titlePath);
                if (($kind !== MediaKind::Movie && $kind !== MediaKind::Series) || ($isLeft !== null && $isLeft($titlePath))) {
                    continue;
                }
                $written = $this->transaction->run(fn(): Result => $this->fillAndRelink($id, $titlePath, $kind, $now));
                if ($written === null) {
                    return Result::databaseFailure('The kind of ' . LogText::path($titlePath) . ' could not be written.')->withCategory(LogCategory::forClass(self::class));
                }
                if ($written->isFailure()) {
                    return $written;
                }
                if ($written->getValue() > 0) {
                    $filled[] = $titlePath;
                }
            }
        }
        if ($filled !== []) {
            $this->logger->info(self::filledLine(count($filled)), LogCategory::forClass(self::class));
        }

        return Result::successWithArray($filled, 'Titles without a kind filled.', LogLevel::Debug);
    }

    /**
     * The folder the read of `$folder` starts at: the title that holds it when the folder lies
     * below a title folder, and otherwise the folder itself, such as a library path.
     */
    private function readFrom(string $folder): string
    {
        $folder = PathNormalizer::normalize($folder);
        $titlePath = $folder === '' ? '' : $this->titlePathResolver->getTitlePath($folder);

        return $titlePath !== '' && PathNormalizer::isAncestorOrEqualOnDisk($titlePath, $folder) ? $titlePath : $folder;
    }

    /**
     * Writes the kind of one title and places its files again, and returns 1 when the kind was
     * written, or 0 when the title took a kind meanwhile and nothing changed.
     *
     * @return Result<int>
     */
    private function fillAndRelink(int $titleId, string $titlePath, MediaKind $kind, string $now): Result
    {
        $written = $this->repository->fillTitleKind($titleId, $kind->titleKind(), $now);
        if ($written->isFailure() || $written->getValue() === 0) {
            return $written;
        }
        $moved = $this->relinker->relinkTitle($titleId, $titlePath, $now);
        if ($moved->isFailure()) {
            return $moved;
        }
        if ($moved->getValue() > 0) {
            $this->logger->verbose(sprintf('Placed %s of "%s" again for its new kind.', CountFormatter::withNoun($moved->getValue(), 'file row', 'file rows'), LogText::path($titlePath)), LogCategory::forClass(self::class));
        }

        return Result::successWithInt(1);
    }

    /**
     * Whether a folder may hold a title that takes a kind here, which is a folder of a Movie or
     * Series path. A folder of an Other path is passed by without a read, so a scan of a path of
     * home videos reads none of its titles, and a Movie or Series path inside it is a folder of the
     * scan of its own.
     */
    private function mayHoldKindlessTitles(string $folder): bool
    {
        $kind = $this->libraryRegistry->getMediaKindForPath($folder);

        return $kind === MediaKind::Movie || $kind === MediaKind::Series;
    }

    /** The line of the titles without a kind that took the type of their path. */
    private static function filledLine(int $titles): string
    {
        return sprintf('%s without a kind took the type of %s, so %s matched now.', CountFormatter::withNoun($titles, 'title', 'titles'), CountFormatter::noun($titles, 'its path', 'their paths'), CountFormatter::noun($titles, 'it is', 'they are'));
    }
}
