<?php

declare(strict_types=1);

namespace App\Web\Services\Files;

use App\Config\Model\MediaKind;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\NameMark;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\Nfo\Scan\NfoRole;
use App\Nfo\Writing\NfoFillRefusal;
use App\Nfo\Writing\NfoPlan;
use App\Nfo\Writing\NfoPlanKind;
use App\Nfo\Writing\NfoTarget;
use App\Nfo\Writing\NfoTargets;
use App\Nfo\Writing\NfoWriteOptions;
use App\Nfo\Writing\NfoWriter;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\User\Metadata\WriteNfoFiles;
use App\Web\Presenters\MetadataSourceName;
use App\Web\Presenters\NfoCompare\NfoCompareDiff;

/**
 * Works out again what a dry run of Write NFO Files would make of one of its files, with the run's own
 * options and the values and the file as they are now. It writes nothing.
 *
 * A file somebody else wrote is planned as Replace would write it, so a person sees that before they
 * choose it.
 */
class NfoCompareReader
{
    public function __construct(
        private readonly TaskJobRepository $jobs,
        private readonly TaskRegistry $taskRegistry,
        private readonly NfoTargets $targets,
        private readonly NfoWriter $writer,
        private readonly MetadataProviderTitlesRegistry $providers,
    ) {}

    /**
     * @param string $path The video, the `tvshow.nfo`, or the `album.nfo`, as the run names it.
     * @return Result<array{plan: NfoPlan, diff: NfoCompareDiff, name: string, theirs: bool, fills: bool, mtime: int}>
     */
    public function read(int $jobId, string $path): Result
    {
        $job = $this->jobs->getById($jobId);
        if ($job->isFailure()) {
            return Result::databaseFailure('The run could not be read')->withCause($job)->withCategory(LogCategory::forClass(self::class));
        }
        $run = $job->getValue();
        if (!$run instanceof TaskJob || $run->taskKey !== $this->taskRegistry->keyFor(WriteNfoFiles::class) || !$run->isDryRun()) {
            return self::refused(NameMark::fromStars('Only a dry run of *Write NFO Files* can be compared'));
        }
        $options = $this->optionsOf($run);
        $target = $this->target($path, $options->movieNfo);
        if ($target->isFailure()) {
            return $target;
        }
        if (!$target->getValue() instanceof NfoTarget) {
            return self::refused('The file is no movie, series, episode, or album of the library any more');
        }
        // The writer keeps a title's values while one run works, and this is no run.
        $this->writer->forget();
        $planned = $this->writer->plan($target->getValue(), $options);
        $theirs = $planned->isSuccess() && in_array($planned->getValue()->kind, [NfoPlanKind::SomeoneElses, NfoPlanKind::Replace, NfoPlanKind::Fill, NfoPlanKind::Full, NfoPlanKind::Unfillable], true);
        if ($theirs && !$options->replacesOthers && !$options->fillsOthers) {
            $planned = $this->writer->plan($target->getValue(), new NfoWriteOptions($options->movieNfo, true, $options->without, $options->writesChangedIds, false, $options->expiring, false, $options->posters));
        }
        $this->writer->forget();
        if ($planned->isFailure()) {
            return $planned;
        }
        $plan = $planned->getValue();
        if ($plan->blocks === []) {
            return self::refused(match ($plan->kind) {
                NfoPlanKind::Locked   => 'The NFO file is locked, so no run writes it',
                NfoPlanKind::NotAFile => 'Something else is where the NFO file would be',
                NfoPlanKind::Unfillable => $plan->refusal === NfoFillRefusal::NotWhole
                    ? NameMark::fromStars('The NFO file cannot be read whole, so *Fill Missing Tags* leaves it as it is')
                    : NameMark::fromStars('The NFO file\'s encoding cannot hold the tags, so *Fill Missing Tags* leaves it as it is'),
                default               => 'Nothing names it, so no NFO file would be written',
            });
        }
        $kind = match ($plan->target->role) {
            NfoRole::Movie => MediaKind::Movie,
            NfoRole::Album => MediaKind::Music,
            default        => MediaKind::Series,
        };
        $mtime = $plan->foundHash === null ? false : @filemtime(WindowsLongPath::forPhp($plan->target->path));

        return Result::successWithArray([
            'plan'   => $plan,
            'diff'   => NfoCompareDiff::of($plan, static fn(string $source): string => self::sourceName($source, $kind)),
            'name'   => basename($plan->target->path),
            'theirs' => $theirs,
            'fills'  => $theirs && $options->fillsOthers,
            'mtime'  => $mtime === false ? 0 : $mtime,
        ], 'NFO file compared.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    private static function sourceName(string $source, MediaKind $kind): string
    {
        $name = MetadataSourceName::of($source, $kind);

        return $name !== '' ? $name : WriteNfoFiles::sourceLabel($source);
    }

    private function optionsOf(TaskJob $run): NfoWriteOptions
    {
        $options = [...$this->taskRegistry->get($run->taskKey)?->getDefaultOptions() ?? [], ...$run->options];

        return WriteNfoFiles::optionsOf(static fn(string $key, mixed $default): mixed => $options[$key] ?? $default, $this->providers);
    }

    /** @return Result<NfoTarget|null> */
    private function target(string $path, bool $movieNfo): Result
    {
        if (NfoTargets::seriesFile(dirname($path)) === $path) {
            return $this->targets->series(dirname($path));
        }
        if (NfoTargets::albumFile(dirname($path)) === $path) {
            return $this->targets->album(dirname($path));
        }
        $targets = $this->targets->ofVideo($path, $movieNfo);

        return $targets->isFailure() ? $targets : Result::successWithNullableObject($targets->getValue()[0] ?? null, NfoTarget::class, '', LogLevel::Debug);
    }

    /** @return Result<never> */
    private static function refused(string $why): Result
    {
        return Result::invalidArgumentFailure($why, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
