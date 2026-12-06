<?php

declare(strict_types=1);

namespace App\MetadataProvider\Calibration;

use App\Config\Config;
use App\Config\Registry\ProviderAvailability;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\MissingApiKeyText;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\Scanner\FolderIdParser;
use App\Library\Scanner\TitleMetadataParser;
use App\MetadataProvider\Matching\MatchQuery;
use App\MetadataProvider\Matching\MetadataProviderMatcher;
use App\MetadataProvider\Matching\PortMatchLookup;
use App\MetadataProvider\MetadataProviderAnchors;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\MetadataProviderTitleSync;
use App\MetadataProvider\Models\MetadataProviderLocale;
use App\MetadataProvider\Models\MetadataProviderTitleSources;
use App\MetadataProvider\Repositories\MetadataProviderSourceIdRepository;

/**
 * Runs the metadata provider matcher blind over titles whose ids are known, and grades each
 * answer against those ids.
 *
 * The ids are hidden from the matcher only. At Full level no id reaches it. At Folder level the
 * title folder's id tokens are cut from the path {@see MetadataProviderAnchors} reads, so the
 * sources' ids answer first as a pass would and the matcher runs for the rest. The answer key is
 * built from every id, and grades the run.
 *
 * Every provider answer is recorded in `runtime.db`, and a rescore answers its searches from
 * that record alone, so a change of weights costs no search. A title's record the run did not
 * record is asked for once and recorded, so a rescore reads the details a live match reads. A run writes only to its own `runtime` tables:
 * no provider row, no match and no review row.
 */
class MatcherCalibration
{
    public function __construct(
        private readonly MetadataProviderTitlesRegistry $titlesRegistry,
        private readonly ProviderAvailability $availability,
        private readonly MetadataProviderSourceIdRepository $sourceIds,
        private readonly MetadataSourcePrecedence $precedence,
        private readonly MetadataProviderAnchors $anchors,
        private readonly MetadataProviderMatcher $matcher,
        private readonly CalibrationAnswerKey $answerKey,
        private readonly CalibrationTitleRepository $titleRows,
        private readonly CalibrationAnswerRepository $answers,
        private readonly CalibrationRunRepository $runs,
        private readonly Config $config,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Runs a calibration and answers its run, scored.
     *
     * @param callable(int, int): bool $progress Told the titles done and the total; false stops the run.
     * @return Result<CalibrationRun>
     */
    public function run(CalibrationOptions $options, ?int $jobId, callable $progress): Result
    {
        $refusal = $options->refusal();
        if ($refusal !== '') {
            return Result::invalidArgumentFailure($refusal, LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }
        $service = $this->service($options->provider);
        if ($service instanceof Result) {
            return $service;
        }
        $this->answers->deleteExpired()->log($this->resultHandler, __METHOD__);

        $paths = $this->titleRows->libraryPaths()->log($this->resultHandler, __METHOD__);
        if ($paths->isFailure()) {
            return $paths;
        }
        $titleIds = $this->scope($options, $paths->getValue());
        if ($titleIds instanceof Result) {
            return $titleIds;
        }

        $runId = $this->runs->start($service['connection']->type, $options->level, $options->describeScope(), $options->styles, $jobId)->log($this->resultHandler, __METHOD__);
        if ($runId->isFailure()) {
            return $runId;
        }

        return $this->work($runId->getValue(), $service, $options->level, $options->styles, $titleIds, $paths->getValue(), false, $progress);
    }

    /**
     * Grades a run's titles again from the record of answers, with the weights and thresholds
     * the registry holds now. A title's record the run lacks is asked for, as {@see CachedProviderTitles} says.
     *
     * @param callable(int, int): bool $progress
     * @return Result<CalibrationRun>
     */
    public function rescore(int $runId, callable $progress): Result
    {
        $run = $this->runs->run($runId)->log($this->resultHandler, __METHOD__);
        if ($run->isFailure()) {
            return $run;
        }
        $stored = $run->getValue();
        if ($stored === null) {
            return Result::invalidArgumentFailure('No calibration run ' . $runId . ' exists to rescore.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }
        $service = $this->service($stored->provider);
        $paths = $this->titleRows->libraryPaths()->log($this->resultHandler, __METHOD__);
        $titleIds = $this->runs->titleIds($runId)->log($this->resultHandler, __METHOD__);
        if ($service instanceof Result) {
            return $service;
        }
        if ($paths->isFailure() || $titleIds->isFailure()) {
            return Result::databaseFailure('The titles of calibration run ' . $runId . ' could not be read.')->withCategory(LogCategory::forClass(self::class));
        }

        return $this->work($runId, $service, $stored->level, $stored->styles, $titleIds->getValue(), $paths->getValue(), true, $progress);
    }

    /**
     * Grades titles chunk by chunk, writes their rows and the summary, and ends the run.
     *
     * @param array{connection: Connection, titles: MetadataProviderTitles} $service
     * @param list<NameStyle> $styles
     * @param list<int> $titleIds
     * @param array<int, string> $libraryPaths
     * @param callable(int, int): bool $progress
     * @return Result<CalibrationRun>
     */
    private function work(int $runId, array $service, CalibrationLevel $level, array $styles, array $titleIds, array $libraryPaths, bool $recordOnly, callable $progress): Result
    {
        $connection = $service['connection'];
        $cached = new CachedProviderTitles($service['titles'], $this->answers, $this->resultHandler, $connection->type, $recordOnly);
        $pass = new MetadataProviderPass();
        $locale = new MetadataProviderLocale(
            $this->config->settingString('metadata.provider_language'),
            $this->config->settingString('metadata.certification_country'),
        );
        $lookup = new PortMatchLookup($cached, $connection, $locale, $pass, $this->resultHandler);
        $sourceOrder = MetadataProviderTitleSync::sourceOrderOf($this->precedence);

        $total = count($titleIds);
        $done = 0;
        $state = CalibrationRun::FINISHED;
        foreach (array_chunk($titleIds, SettingsRegistry::METADATA_PROVIDER_CALIBRATION_CHUNK) as $chunk) {
            if ($pass->isOver() || !$progress($done, $total)) {
                $state = CalibrationRun::STOPPED;
                break;
            }
            $titles = $this->titleRows->titles($chunk, $libraryPaths)->log($this->resultHandler, __METHOD__);
            $sources = $this->sourceIds->sourcesFor($chunk, $sourceOrder)->log($this->resultHandler, __METHOD__);
            if ($titles->isFailure() || $sources->isFailure()) {
                $state = CalibrationRun::STOPPED;
                break;
            }
            $truths = $this->answerKey->truths($cached, $connection, $locale, $pass, $sources->getValue());
            $answered = $level === CalibrationLevel::Folder ? $this->sourceAnswers($cached, $connection, $pass, $sources->getValue()) : [];
            $results = [];
            foreach ($styles as $style) {
                array_push($results, ...$this->gradeStyle($runId, $style, $titles->getValue(), $truths, $answered, $lookup));
            }
            $written = $this->runs->writeResults($results)->log($this->resultHandler, __METHOD__);
            if ($written->isFailure()) {
                return $written;
            }
            $done += count($chunk);
        }
        $progress($done, $total);
        if ($pass->isOver()) {
            $this->logger->warning('The calibration pass ended early: ' . (LogText::name($pass->endedBy()->name ?? 'unknown')) . '.', LogCategory::forClass(self::class));
        }

        $summary = new CalibrationSummary();
        $read = $this->runs->eachResult($runId, $summary->add(...))->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }
        $this->runs->saveSummary($runId, $summary->toArray())->log($this->resultHandler, __METHOD__);
        $this->runs->finish($runId, $state, $done, $cached->sent, $cached->recorded, $cached->missing)->log($this->resultHandler, __METHOD__);

        $run = $this->runs->run($runId)->log($this->resultHandler, __METHOD__);
        if ($run->isFailure()) {
            return $run;
        }
        $value = $run->getValue();

        return $value === null
            ? Result::databaseFailure('Calibration run ' . $runId . ' vanished.')->withCategory(LogCategory::forClass(self::class))
            : Result::successWithObject($value, sprintf('Calibration run %d graded %d titles, %d requests sent.', $runId, $done, $cached->sent), LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The rows of one name style for a chunk: a source's answer where one answered at Folder
     * level, else the matcher's verdict.
     *
     * @param list<CalibrationTitle> $titles
     * @param array<int, CalibrationTruth> $truths
     * @param array<int, array{source: string, id: string}> $answered
     * @return list<CalibrationResult>
     */
    private function gradeStyle(int $runId, NameStyle $style, array $titles, array $truths, array $answered, PortMatchLookup $lookup): array
    {
        $results = [];
        $queries = [];
        $byId = [];
        foreach ($titles as $title) {
            $name = $style->apply($title);
            if ($name === null) {
                continue;
            }
            ['title' => $searched, 'year' => $year] = TitleMetadataParser::folderTitleAndYear($name);
            $truth = $truths[$title->mediaTitleId] ?? new CalibrationTruth(CalibrationTruthState::Unknown, '', '', []);
            $source = $answered[$title->mediaTitleId] ?? null;
            if ($source !== null) {
                $results[] = CalibrationResult::fromSource($runId, $title, $style, $searched, $year, $truth, $source['source'], $source['id']);
                continue;
            }
            $queries[$title->mediaTitleId] = MatchQuery::named($title->kind, $searched, $year, $title->evidence);
            $byId[$title->mediaTitleId] = $title;
        }

        foreach ($this->matcher->matchMany($queries, $lookup) as $titleId => $verdict) {
            $truth = $truths[$titleId] ?? new CalibrationTruth(CalibrationTruthState::Unknown, '', '', []);
            $results[] = CalibrationResult::fromVerdict($runId, $byId[$titleId], $style, $truth, $verdict);
        }

        return $results;
    }

    /**
     * The ids the sources answer for each title at Folder level, with the folder's id tokens
     * cut from the path the anchors read, keyed by title.
     *
     * @param array<int, MetadataProviderTitleSources> $sources
     * @return array<int, array{source: string, id: string}>
     */
    private function sourceAnswers(MetadataProviderTitles $titles, Connection $connection, MetadataProviderPass $pass, array $sources): array
    {
        $answered = [];
        $conversions = [];
        foreach ($sources as $titleId => $title) {
            $blind = new MetadataProviderTitleSources($title->mediaTitleId, $title->kind, self::withoutFolderIds($title->titlePath), $title->idsBySource);
            $resolved = $this->anchors->resolve($titles, $connection, $blind, null, null, $conversions, $pass);
            $anchor = $resolved['anchor'];
            if ($anchor !== null) {
                $answered[$titleId] = ['source' => $anchor->source ?? 'unknown', 'id' => $anchor->providerId];
            }
        }

        return $answered;
    }

    /** A title path whose last component has its id tokens cut, as a folder named without them. */
    public static function withoutFolderIds(string $titlePath): string
    {
        $path = PathNormalizer::normalize($titlePath);
        $parent = dirname($path);
        $folder = FolderIdParser::stripTokens(basename($path));
        $folder = trim(preg_replace('/\s+/', ' ', $folder) ?? $folder);

        return ($parent === '.' || $parent === '' ? '' : rtrim($parent, '/') . '/') . $folder;
    }

    /**
     * The provider's title service and its connection, or the failure that says why there is none.
     *
     * @return array{connection: Connection, titles: MetadataProviderTitles}|Result<never>
     */
    private function service(string $provider): array|Result
    {
        $types = $provider === '' ? ConnectionRole::MetadataProvider->types() : [$provider];
        foreach ($types as $type) {
            $titles = $this->titlesRegistry->forType($type);
            $connection = $this->availability->usableConnections($type)[0] ?? null;
            if ($titles !== null && $connection !== null) {
                return ['connection' => $connection, 'titles' => $titles];
            }
        }

        $keyless = MissingApiKeyText::clause($this->availability->keylessConnections($types));

        return Result::invalidArgumentFailure($keyless !== ''
            ? 'Nothing to calibrate against, because ' . $keyless . '.'
            : 'No enabled metadata provider connection' . ($provider === '' ? '' : ' of type ' . $provider) . ' exists to calibrate against.', LogLevel::Error)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The titles a run's scope covers, or the failure that kept them from being read.
     *
     * @param array<int, string> $libraryPaths
     * @return list<int>|Result<never>
     */
    private function scope(CalibrationOptions $options, array $libraryPaths): array|Result
    {
        $pathId = $options->libraryPathId();
        if ($pathId !== null && !isset($libraryPaths[$pathId])) {
            return Result::invalidArgumentFailure('No movie or series library path ' . $pathId . ' exists.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }
        $strata = $this->titleRows->strata($libraryPaths, $pathId === null ? '' : $libraryPaths[$pathId])->log($this->resultHandler, __METHOD__);
        if ($strata->isFailure()) {
            return Result::databaseFailure('The calibration titles could not be read.')->withCategory(LogCategory::forClass(self::class));
        }

        return $options->scope === CalibrationOptions::SCOPE_SAMPLE
            ? CalibrationSampler::sample($strata->getValue(), $options->sampleSize, $options->seed)
            : array_map(static fn(array $title): int => $title['id'], $strata->getValue());
    }
}
