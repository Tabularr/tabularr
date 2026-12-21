<?php

declare(strict_types=1);

namespace App\MediaInfo\Worker;

use App\Config\SettingsRegistry;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;

/**
 * Finds the number of MediaInfo reads at once that reads fastest on the storage a run meets,
 * for a run whose MediaInfo Workers setting is Automatic.
 *
 * It starts at {@see SettingsRegistry::MEDIAINFO_READS_AUTO_START}, measures a step there,
 * and then measures twice as many reads. It keeps the larger number only when that step is
 * clearly faster, goes on doubling while that holds, and never passes the ceiling it is given,
 * which is what the processor and the memory allow. Once a doubled number is not clearly faster
 * it measures one read more than the best, and goes on adding one while that is clearly faster,
 * so the climb to the ceiling of a fast disk takes a few steps where one read at a time took
 * about 37 s of a 95 s run on a quiet disk with 16 processors. The steps of that first climb
 * last a second rather than four, because only a clear gain moves it, so a fast disk has its
 * number about 3 s into a run rather than 12. When one more is not faster it
 * measures two more, because one slow step must not end the search and because storage that
 * gains a little with each read gains clearly with two. Then it measures one fewer once,
 * because a single spinning drive can deliver the most to one read. Once it has settled it
 * keeps measuring. Two steps in a row far from the settled pace start the search again, as
 * when a scan moves on to a library on another drive, and after a number of settled steps that
 * doubles each time it measures more reads again. A search that two slower steps started and
 * that settles lower than before measures more reads again after a few steps, so a slowdown
 * that passes costs little. Only a pace measured in bytes doubles, because counted in files
 * each further number is another chance for cheaper files to pass for a gain.
 *
 * A step is measured in work a second, where a file's work is the bytes its read asked for
 * and the work of opening it. Files a second alone would follow which files came up, because
 * a Standard read asks for 6 MB of a file with no subtitle track and 750 MB of one with 40,
 * and a library holds such files a season at a time. What opening a file is worth in bytes
 * differs a hundredfold between a drive that seeks and storage that answers from memory, so
 * the pace learns it from steps measured at the same number, starting with two steps at the
 * first one, from the guess {@see SettingsRegistry::MEDIAINFO_READS_AUTO_WORK_PER_FILE_BYTES}. On a machine that cannot say how many bytes a read asked for, a step is
 * counted in files, takes more of them, and a gain counts only when it shows twice with the
 * old number measured between, so a run of cheaper files does not pass for a gain. Such a
 * pace searches once and is not watched afterwards.
 *
 * The class holds no clock and starts nothing. {@see MediaInfoReadPool} tells it what has
 * finished and asks it how many reads may run.
 */
final class MediaInfoReadPace
{
    private const string MEASURING = 'measuring';
    private const string MEASURING_AGAIN = 'measuring, a second time';
    private const string DOUBLE = 'twice as many';
    private const string ONE_MORE = 'one more';
    private const string TWO_MORE = 'two more';
    private const string ONE_FEWER = 'one fewer';
    private const string AGAIN = ', measured again';
    private const string TWICE = ', a second time';
    private const string SETTLED = 'settled';

    private readonly int $ceiling;

    /** The number of reads at once the pool may run now. */
    private int $limit;

    /** The best number found so far, which a step beside it is compared with. */
    private int $best;

    /**
     * The step measured at {@see $best}, as files a second and bytes a second.
     *
     * @var array{float, float}
     */
    private array $bestStep = [0.0, 0.0];

    /**
     * The step beside {@see $best} that waits for a second measurement.
     *
     * @var array{float, float}
     */
    private array $besideStep = [0.0, 0.0];

    /**
     * The last step measured at each number, with the count of steps it was measured at.
     *
     * @var array<int, array{float, float, int}>
     */
    private array $lastStepAt = [];

    private int $stepsMeasured = 0;

    /** The sums the work of opening a file is learned from, see {@see learn()}. */
    private float $openingBytesTimesFiles = 0.0;

    private float $openingFilesSquared = 0.0;

    /** How much the first guess at the work of opening a file weighs against what was learned. */
    private float $openingGuessWeight = 0.0;

    private string $state = self::MEASURING;

    /** The number being measured beside {@see $best}. */
    private int $beside = 0;

    /** What the measurement of {@see $beside} is, such as {@see ONE_MORE}. */
    private string $trying = self::ONE_MORE;

    /** Whether the search under way doubles the reads while each doubled number is clearly faster. */
    private bool $doubles;

    /** The number the pace had settled at when two slower steps started the search again, or null. */
    private ?int $slowedFrom = null;

    /**
     * The larger numbers this search measured from {@see $best} and found not clearly faster.
     *
     * @var list<int>
     */
    private array $moreNotFaster = [];

    /** Whether one fewer than {@see $best} was measured and found not clearly faster. */
    private bool $fewerWasNotFaster = false;

    /** The steps measured since the search last stopped. */
    private int $settledSteps = 0;

    /** Whether the search under way is a settled pace measuring more reads again. */
    private bool $looksAgain = false;

    /** After how many settled steps more reads are measured again. */
    private int $lookAgainAfter = SettingsRegistry::MEDIAINFO_READS_AUTO_LOOK_AGAIN_STEPS;

    /** Whether one fewer needs no measuring, because it was measured or a larger number won. */
    private bool $fewerIsDecided = false;

    /** Why the search stopped where it did, as the end of the sentence {@see summary()} gives. */
    private string $because = '';

    /** Whether the search stopped once in this run, after which every step is a long one. */
    private bool $hasSettledOnce = false;

    private ?float $stepStartedAt = null;

    private int $stepFiles = 0;

    private int $stepBytes = 0;

    /** The finished files a step waits for after the number changed, so reads started under the old number are out. */
    private int $measureFromFiles = 0;

    private int $stepsAwayFromSettled = 0;

    private float $usedAt = 0.0;

    /** A sentence for the log that nothing has taken yet. */
    private ?string $news = null;

    /** The last sentence handed out as news. */
    private string $announced = '';

    /**
     * @param int $ceiling The most reads at once, which the processor and the memory allow.
     * @param bool $measuresBytes Whether the machine says how many bytes each read asked for.
     */
    public function __construct(int $ceiling, private readonly bool $measuresBytes)
    {
        $this->ceiling = max(1, $ceiling);
        $this->limit = min(SettingsRegistry::MEDIAINFO_READS_AUTO_START, $this->ceiling);
        $this->best = $this->limit;
        $this->doubles = $measuresBytes;
    }

    /** The number of reads the pool may run at once now. */
    public function limit(): int
    {
        return $this->limit;
    }

    /** The most reads at once this pace was made for. */
    public function ceiling(): int
    {
        return $this->ceiling;
    }

    /** Whether the search has stopped at a number. */
    public function hasSettled(): bool
    {
        return $this->state === self::SETTLED;
    }

    /** Whether nothing has been measured for so long that the next run starts over. */
    public function isStale(float $now): bool
    {
        return $this->usedAt > 0.0 && $now - $this->usedAt > SettingsRegistry::MEDIAINFO_READS_AUTO_KEEP_SECONDS;
    }

    /**
     * Takes the pool's counts as they are right after it filled its free slots.
     *
     * `$files` and `$bytes` count from the start of the pool's run and only grow: the reads
     * that ended, and the bytes every read has asked for so far, the running ones included. A
     * step is set aside while fewer or more reads run than the number being measured, as when
     * the queue ran dry, and while `$stalled` says a read waits without reading, because
     * neither is the pace of the storage.
     *
     * @return string|null One line about the step that just ended, for the verbose log.
     */
    public function observe(float $now, int $running, int $files, int $bytes, bool $stalled = false): ?string
    {
        $this->usedAt = $now;
        if ($stalled || $running !== $this->limit || $files < $this->measureFromFiles) {
            $this->stepStartedAt = null;

            return null;
        }
        if ($this->stepStartedAt === null) {
            $this->stepStartedAt = $now;
            $this->stepFiles = $files;
            $this->stepBytes = $bytes;

            return null;
        }

        $seconds = $now - $this->stepStartedAt;
        $doneFiles = $files - $this->stepFiles;
        $neededFiles = $this->measuresBytes
            ? SettingsRegistry::MEDIAINFO_READS_AUTO_STEP_FILES
            : SettingsRegistry::MEDIAINFO_READS_AUTO_STEP_FILES_UNMEASURED;
        if ($seconds < $this->stepSeconds() || $doneFiles < $neededFiles) {
            return null;
        }

        $doneBytes = max(0, $bytes - $this->stepBytes);
        $step = [$doneFiles / $seconds, $doneBytes / $seconds];
        $measured = $this->limit;
        $this->stepStartedAt = null;
        $this->learn($measured, $step);
        $this->decide($step, $files);

        return sprintf(
            'Automatic measured %s at once: %.1f files a second%s over %.1f s. Next: %s with %d.',
            CountFormatter::withNoun($measured, 'MediaInfo read', 'MediaInfo reads'),
            $doneFiles / $seconds,
            $this->measuresBytes ? ' and ' . new ByteFormatter()->format((int) ($doneBytes / $seconds)) . ' a second' : '',
            $seconds,
            $this->state,
            $this->limit,
        );
    }

    /**
     * The least seconds a step lasts. The climb that doubles the reads at the start of a run
     * takes short steps, because only a clear gain moves it, and every later step is long enough
     * to tell a gain of 5 percent from the files that came up.
     */
    private function stepSeconds(): float
    {
        $climbing = !$this->hasSettledOnce && match ($this->state) {
            self::MEASURING, self::MEASURING_AGAIN, self::DOUBLE => true,
            default => false,
        };

        return $climbing ? SettingsRegistry::MEDIAINFO_READS_AUTO_CLIMB_STEP_SECONDS : SettingsRegistry::MEDIAINFO_READS_AUTO_STEP_SECONDS;
    }

    /**
     * Leaves `$seconds` out of the step being measured, the time the pool spent making its next
     * files ready, in which no read could start. The reads already running went on and are
     * counted when they end, which a step of several seconds and many files hardly notices.
     */
    public function pause(float $seconds): void
    {
        if ($this->stepStartedAt !== null && $seconds > 0.0) {
            $this->stepStartedAt += $seconds;
        }
    }

    /** The sentence about where the search stopped, once for each time it stops somewhere new. */
    public function takeNews(): ?string
    {
        $news = $this->news;
        $this->news = null;

        return $news;
    }

    /** What the task monitor shows beside the count of files: the number in use, and whether it is still being measured. */
    public function note(): string
    {
        $reads = $this->limit === 1 ? '1 read at a time' : $this->limit . ' reads at once';

        return $this->hasSettled() ? $reads . ', ' . $this->because : 'measuring with ' . $reads;
    }

    /** One sentence that says how many reads at once are in use and why. */
    public function summary(): string
    {
        $reads = $this->limit === 1 ? '1 file at a time' : $this->limit . ' files at once';

        return $this->hasSettled()
            ? sprintf('Automatic reads MediaInfo from %s, %s.', $reads, $this->because)
            : sprintf('Automatic reads MediaInfo from %s and is still measuring whether another number is faster.', $reads);
    }

    /**
     * The work a second of a step. Where bytes are measured it is the bytes the reads asked
     * for and, for each file, the work of opening it, which {@see learn()} finds for the
     * storage at hand. Elsewhere it is the files alone.
     *
     * @param array{float, float} $step
     */
    private function work(array $step): float
    {
        if (!$this->measuresBytes) {
            return $step[0];
        }
        $opening = ($this->openingBytesTimesFiles + SettingsRegistry::MEDIAINFO_READS_AUTO_WORK_PER_FILE_BYTES * $this->openingGuessWeight)
            / max(1.0E-9, $this->openingFilesSquared + $this->openingGuessWeight);

        return $step[1] + $step[0] * min(max(0.0, $opening), (float) SettingsRegistry::MEDIAINFO_READS_AUTO_WORK_PER_FILE_BYTES_MOST);
    }

    /**
     * Learns how many bytes of reading the opening of one file is worth on this storage.
     *
     * Two steps at the same number of reads did the same work a second, whichever files came
     * up. When the second finished more files a second and fewer bytes, the bytes it gave up
     * are what its extra files cost, and that ratio is the work of opening a file. On a drive
     * that seeks it is many MB, and on storage that answers from memory it is close to
     * nothing, so no fixed figure fits both, and a wrong one makes a stretch of small files
     * look like a faster or a slower number of reads. Only steps measured close together are
     * paired, because over a longer time the storage itself changes, and a pair that rose or
     * fell in files and bytes together is left out for the same reason.
     *
     * @param array{float, float} $step
     */
    private function learn(int $number, array $step): void
    {
        $this->stepsMeasured++;
        if ($this->openingGuessWeight === 0.0) {
            $this->openingGuessWeight = (0.1 * $step[0]) ** 2;
        }
        $last = $this->lastStepAt[$number] ?? null;
        if ($last !== null && $this->stepsMeasured - $last[2] <= 2) {
            $fewerFiles = $last[0] - $step[0];
            $moreBytes = $step[1] - $last[1];
            // Files and bytes that rose or fell together say the storage itself changed
            // between the two steps, which tells nothing about what a file costs.
            if ($fewerFiles * $moreBytes > 0.0) {
                $this->openingBytesTimesFiles = 0.8 * $this->openingBytesTimesFiles + $moreBytes * $fewerFiles;
                $this->openingFilesSquared = 0.8 * $this->openingFilesSquared + $fewerFiles ** 2;
            }
        }
        $this->lastStepAt[$number] = [$step[0], $step[1], $this->stepsMeasured];
    }

    /** @param array{float, float} $step */
    private function decide(array $step, int $files): void
    {
        $rate = $this->work($step);
        $bestRate = $this->work($this->bestStep);
        $clear = SettingsRegistry::MEDIAINFO_READS_AUTO_CLEAR_GAIN;
        // A gain counts at once only where bytes are measured. Counted in files, a step can
        // gain from cheaper files alone, so the old number is always measured again. A short
        // step of the first climb holds too few files for their sizes to even out, so there
        // only a gain in files and bytes alike counts at once, and any other gain is measured
        // again in long steps. On a share held to 20 MB a second, a step of one second at 4 reads
        // met small files, finished 86 files a second against 15, and passed for a gain.
        $plain = $this->measuresBytes && $this->stepSeconds() >= SettingsRegistry::MEDIAINFO_READS_AUTO_STEP_SECONDS
            ? SettingsRegistry::MEDIAINFO_READS_AUTO_PLAIN_GAIN
            : INF;

        switch ($this->state) {
            case self::MEASURING:
                if ($this->measuresBytes) {
                    // The second step at the first number is what the work of opening a file
                    // is first learned from, before any two numbers are compared.
                    $this->state = self::MEASURING_AGAIN;

                    return;
                }
                $this->bestStep = $step;
                $this->searchFrom($files);

                return;
            case self::MEASURING_AGAIN:
                $this->bestStep = $step;
                $this->searchFrom($files);

                return;
            case self::DOUBLE:
            case self::ONE_MORE:
            case self::TWO_MORE:
            case self::ONE_FEWER:
                if ($rate >= $bestRate * $plain || $this->gainsInBoth($step)) {
                    $this->moveTo($this->beside, $step, $files);
                } elseif ($rate >= $bestRate * $clear) {
                    $this->besideStep = $step;
                    $this->state = $this->tryName() . self::AGAIN;
                    $this->setLimit($this->best, $files);
                } else {
                    $this->noGain($files);
                }

                return;
            case self::DOUBLE . self::AGAIN:
            case self::ONE_MORE . self::AGAIN:
            case self::TWO_MORE . self::AGAIN:
            case self::ONE_FEWER . self::AGAIN:
                $slowest = max($bestRate, $rate);
                $this->bestStep = $step;
                if ($this->work($this->besideStep) < $slowest * $clear) {
                    $this->noGain($files);
                } else {
                    // One faster step between two slower ones still happens by the files alone,
                    // because a stretch of small files finishes more of them, so the gain has
                    // to show twice.
                    $this->state = $this->tryName() . self::TWICE;
                    $this->setLimit($this->beside, $files);
                }

                return;
            case self::DOUBLE . self::TWICE:
            case self::ONE_MORE . self::TWICE:
            case self::TWO_MORE . self::TWICE:
            case self::ONE_FEWER . self::TWICE:
                if ($rate >= $bestRate * $clear) {
                    $this->moveTo($this->beside, $rate <= $this->work($this->besideStep) ? $step : $this->besideStep, $files);
                } else {
                    $this->noGain($files);
                }

                return;
            default:
                // Counted in files, a settled pace swings with the files that come up, so only
                // a pace measured in bytes is watched for a change of storage or looked at again.
                if (!$this->measuresBytes) {
                    return;
                }
                $away = $rate < $bestRate * SettingsRegistry::MEDIAINFO_READS_AUTO_SLOWED
                    || $rate > $bestRate * SettingsRegistry::MEDIAINFO_READS_AUTO_QUICKENED;
                $this->stepsAwayFromSettled = $away ? $this->stepsAwayFromSettled + 1 : 0;
                $this->settledSteps++;
                if ($this->stepsAwayFromSettled >= 2) {
                    $this->stepsAwayFromSettled = 0;
                    $this->slowedFrom = $rate < $bestRate ? $this->best : null;
                    // Only storage that quickened is climbed by doubling. On storage that slowed,
                    // twice the reads load it more for a whole step, which the search would only
                    // measure to leave.
                    $this->doubles = $rate > $bestRate;
                    $this->lookAgainAfter = SettingsRegistry::MEDIAINFO_READS_AUTO_LOOK_AGAIN_STEPS;
                    $this->bestStep = $step;
                    $this->fewerIsDecided = false;
                    $this->fewerWasNotFaster = false;
                    // Other storage opens a file at another cost, so that is learned anew.
                    $this->openingBytesTimesFiles = 0.0;
                    $this->openingFilesSquared = 0.0;
                    $this->lastStepAt = [];
                    $this->searchFrom($files);
                } elseif (!$away && $this->settledSteps >= $this->lookAgainAfter && $this->ceiling > 1) {
                    // One slow step on the way up can end a search too low, and what else uses the
                    // storage changes, so a settled pace measures more reads again, less and less often.
                    $this->lookAgainAfter = min($this->lookAgainAfter * 2, SettingsRegistry::MEDIAINFO_READS_AUTO_LOOK_AGAIN_STEPS_MOST);
                    $this->bestStep = $step;
                    $this->looksAgain = true;
                    // A look also measures one fewer, so a number that was taken too high comes down.
                    $this->fewerIsDecided = false;
                    $this->fewerWasNotFaster = false;
                    $this->searchFrom($files);
                }
        }
    }

    /**
     * Whether a step beat the best one in files a second and in bytes a second alike. Other
     * files can raise one of the two only at the cost of the other, so such a gain is the
     * number's own and needs no second measurement.
     *
     * @param array{float, float} $step
     */
    private function gainsInBoth(array $step): bool
    {
        $both = SettingsRegistry::MEDIAINFO_READS_AUTO_BOTH_GAIN;

        return $this->measuresBytes && $step[0] >= $this->bestStep[0] * $both && $step[1] >= $this->bestStep[1] * $both;
    }

    /** The name of the measurement under way. */
    private function tryName(): string
    {
        return $this->trying;
    }

    /** Measures `$number` beside the best next, as the measurement `$trying` names. */
    private function measureBeside(int $number, int $files, string $trying): void
    {
        $this->beside = $number;
        $this->trying = $trying;
        $this->state = $trying;
        $this->setLimit($number, $files);
    }

    /**
     * Measures more reads than `$from`, twice as many while the search doubles and that is more
     * than one more, and one more otherwise.
     */
    private function measureMoreThan(int $from, int $files): void
    {
        $doubled = min($from * 2, $this->ceiling);
        if ($this->doubles && $doubled > $from + 1) {
            $this->measureBeside($doubled, $files, self::DOUBLE);

            return;
        }
        $this->measureBeside($from + 1, $files, self::ONE_MORE);
    }

    /** Measures more than the best number next, or one fewer, or stops when neither is left to measure. */
    private function searchFrom(int $files): void
    {
        $this->moreNotFaster = [];
        if ($this->looksAgain) {
            // A look measures one more, which a settled pace keeps or leaves at small cost.
            $this->doubles = false;
        }
        if ($this->best < $this->ceiling) {
            $this->measureMoreThan($this->best, $files);

            return;
        }
        if ($this->best > 1 && !$this->fewerIsDecided) {
            $this->fewerIsDecided = true;
            $this->measureBeside($this->best - 1, $files, self::ONE_FEWER);

            return;
        }
        $this->settle(NameMark::fromStars('which is the most that *Automatic* allows on this computer'), $files);
    }

    /**
     * Takes `$number` as the best, and goes on in the same direction while there is room.
     *
     * @param array{float, float} $step
     */
    private function moveTo(int $number, array $step, int $files): void
    {
        $more = $number > $this->best;
        $this->looksAgain = false;
        $this->best = $number;
        $this->bestStep = $step;
        $this->fewerIsDecided = true;
        $this->fewerWasNotFaster = false;
        $this->moreNotFaster = [];
        $this->lookAgainAfter = SettingsRegistry::MEDIAINFO_READS_AUTO_LOOK_AGAIN_STEPS;
        if ($more && $number < $this->ceiling) {
            $this->measureMoreThan($number, $files);

            return;
        }
        if (!$more && $number > 1) {
            $this->measureBeside($number - 1, $files, self::ONE_FEWER);

            return;
        }
        $this->settle(
            $more
                ? NameMark::fromStars('which is the most that *Automatic* allows on this computer')
                : 'because 1 at a time was clearly faster than 2 at once',
            $files,
        );
    }

    /**
     * Goes on after the number beside the best was not clearly faster. One more that shows no
     * gain is followed by two more, because one slow step must not end the search, and because
     * storage that gains a little with each read gains clearly with two. Then one fewer is
     * measured once, and then the search stops.
     */
    private function noGain(int $files): void
    {
        if ($this->beside > $this->best) {
            $this->moreNotFaster[] = $this->beside;
            if ($this->trying === self::DOUBLE) {
                // The best lies between the last clear gain and the doubled number, so the
                // search goes on from the best one read at a time.
                $this->doubles = false;
                $this->measureBeside($this->best + 1, $files, self::ONE_MORE);

                return;
            }
            // Counted in files, every further measurement is another chance for cheaper files
            // to pass for a gain, so only a pace measured in bytes measures two more.
            if ($this->measuresBytes && $this->trying === self::ONE_MORE && $this->best + 2 <= $this->ceiling && !in_array($this->best + 2, $this->moreNotFaster, true)) {
                $this->measureBeside($this->best + 2, $files, self::TWO_MORE);

                return;
            }
            if ($this->best > 1 && !$this->fewerIsDecided) {
                $this->fewerIsDecided = true;
                $this->measureBeside($this->best - 1, $files, self::ONE_FEWER);

                return;
            }
        } else {
            $this->fewerWasNotFaster = true;
        }

        sort($this->moreNotFaster);
        $fewer = $this->best - 1 === 1 ? '1 at a time' : ($this->best - 1) . ' at once';
        $this->settle(match (true) {
            $this->moreNotFaster === []     => sprintf('because %s was not clearly faster', $fewer),
            $this->fewerWasNotFaster        => sprintf('because neither %s at once nor %s was clearly faster', implode(' or ', $this->moreNotFaster), $fewer),
            count($this->moreNotFaster) > 1 => sprintf('because neither %s at once was clearly faster', implode(' nor ', $this->moreNotFaster)),
            default                         => sprintf('because %d at once were not clearly faster', $this->moreNotFaster[0]),
        }, $files);
    }

    private function settle(string $because, int $files): void
    {
        $this->state = self::SETTLED;
        $this->hasSettledOnce = true;
        $this->settledSteps = 0;
        $this->doubles = false;
        if ($this->slowedFrom !== null && $this->best < $this->slowedFrom) {
            // The steps that started this search were slower, and the slowdown may pass soon.
            $this->lookAgainAfter = SettingsRegistry::MEDIAINFO_READS_AUTO_LOOK_AGAIN_AFTER_SLOWDOWN_STEPS;
        }
        $this->slowedFrom = null;
        $this->setLimit($this->best, $files);
        if ($this->looksAgain) {
            // A look that found nothing faster leaves the reason the search gave as it is.
            $this->looksAgain = false;

            return;
        }
        $this->because = $because;
        $summary = $this->summary();
        // A search that stops where the last one did has nothing new to say.
        if ($summary !== $this->announced) {
            $this->announced = $summary;
            $this->news = $summary;
        }
    }

    private function setLimit(int $limit, int $files): void
    {
        if ($limit !== $this->limit) {
            // The reads running now started under the old number, so a step counts from when
            // as many files as that have finished.
            $this->measureFromFiles = $files + max($limit, $this->limit);
        }
        $this->limit = $limit;
    }
}
