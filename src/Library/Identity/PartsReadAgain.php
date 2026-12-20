<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Config\Model\MediaKind;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Library\Scanner\MediaPartParser;

/**
 * Gives the files of one folder the parts their names stack to now, once a file that arrived beside
 * them changed the stack, for a film's and an episode's files alike.
 *
 * Each file's line takes the new part. A part scanned before the others of its film reads as a whole
 * film, so it continues the line of a gone file there, which can be the gone part 1 where the file is
 * the new part 2. The gone file's rows then stay on that line for the new part 1 to continue, and the
 * file's own rows go to the line of its part. The names tell them apart, because a gone file whose
 * name gives another part is never an earlier version of this one. See docs/MEDIA_IDENTITY.md "Split
 * files".
 */
final readonly class PartsReadAgain
{
    public function __construct(
        private MediaIdentityRepository $identity,
        private MediaPartParser $parser,
        private LoggerInterface $logger,
    ) {}

    /**
     * Writes the part of each line whose file reads as another part now.
     *
     * @param array<int, array{held: int, read: int}> $parts By line, the part it holds and the part its live file's name reads as.
     * @return Result<int> The lines whose part changed.
     */
    public function renumber(int $titleId, array $parts, MediaKind $kind, string $now): Result
    {
        $changed = 0;
        foreach ($parts as $lineId => ['held' => $held, 'read' => $read]) {
            if ($held === $read) {
                continue;
            }
            $rows = $this->identity->rowsOfLine($lineId);
            if ($rows->isFailure()) {
                return $rows;
            }
            $own = $this->parser->namedPart($rows->getValue()[0]['filename'] ?? '', $kind);
            $staying = array_filter($rows->getValue(), function (array $row) use ($own, $kind): bool {
                $named = $row['live'] ? null : $this->parser->namedPart($row['filename'], $kind);

                return $named !== null && $named !== $own;
            });
            $taken = $this->identity->lineTakesPart($lineId, $read, array_values(array_column($staying, 'id')), $now);
            if ($taken->isFailure()) {
                return $taken;
            }
            $this->logger->verbose(sprintf('The file of line %d of title %d is part %d now, not part %d, on line %d.', $lineId, $titleId, $read, $held, $taken->getValue()), LogCategory::forClass(self::class));
            $changed++;
        }

        return Result::successWithInt($changed);
    }
}
