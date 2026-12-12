<?php

declare(strict_types=1);

namespace App\MediaInfo\Services;

use App\Config\Cli\RunOptions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\DetailedMediaInfoField;
use App\MediaInfo\DetailedMediaInfoNeed;
use App\MediaInfo\Filter\FilterCondition;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Parsing\MediaInfoFieldNames;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;

class FilterEvaluator
{
    /** @var string[] */
    private array $fieldsToPrint = [];   // Clean expressions that carried :print, such as "Audio[1].Language".
    /** @var array<string, string> condition expression to printed field */
    private array $printConditions = [];
    /** @var array<string, string> */
    private array $matchedValues = [];   // "Audio[1].Language" maps to "eng", captured during evaluation.

    public function __construct(
        private readonly RunOptions        $runOptions,
        private readonly MediaInfoService  $mediainfoService,
        private readonly LoggerInterface   $logger,
        private readonly ResultHandler     $resultHandler,
        private readonly LanguageMatcher   $languageMatcher,
    ) {}

    /**
     * Whether the file passes the run's filters, with a file that cannot be read counted as not
     * passing. A second call can answer otherwise, because a detailed read stored in between
     * changes what the filters read.
     *
     * @phpstan-impure
     */
    public function passesFilters(TaskRunFile $taskRunFile): bool
    {
        $evaluation = $this->evaluate($taskRunFile);

        return $evaluation->isSuccess() && $evaluation->getValue() === true;
    }

    /**
     * The fields the run's filters test that a fast read can get wrong, of every track of their
     * kind, because a condition may name any track.
     *
     * A file that fails such a filter by its stored MediaInfo is not known to fail it while that
     * MediaInfo comes from a fast read that can hide a value of the field, such as a DTS-HD Master
     * Audio track a fast read stores as plain DTS. The run then asks
     * {@see \App\Tasks\Batch\DetailedMediaInfoCheck} about the file with this need, so the file
     * waits for its Detailed MediaInfo and the run names it, rather than the filter leaving it out
     * as a file it excluded.
     */
    public function detailedMediaInfoNeed(): DetailedMediaInfoNeed
    {
        $fields = [];
        foreach (FilterCondition::expand($this->runOptions->getFilters())['conditions'] as $filter) {
            if (!str_starts_with($filter, 'mediainfo:')) {
                continue;
            }
            $condition = FilterCondition::parse(substr($filter, 10));
            $field = $condition->problem === null ? DetailedMediaInfoField::forFilterKey($condition->trackType, $condition->key) : null;
            if ($field !== null) {
                $fields[] = $field;
            }
        }

        return $fields === [] ? DetailedMediaInfoNeed::none() : DetailedMediaInfoNeed::ofEveryTrack(...$fields);
    }

    /**
     * Whether the file passes the run's filters, or a failure when its media information cannot
     * be read. A run with no filters passes every file without reading anything.
     *
     * @return Result<bool>
     */
    public function evaluate(TaskRunFile $taskRunFile): Result
    {
        $this->logger->debug('passesFilters: evaluating filters for ' . LogText::name($taskRunFile->getBaseName()), LogCategory::forClass(self::class));

        $rawFilters = $this->runOptions->getFilters();

        if (empty($rawFilters) || (count($rawFilters) > 0 && count(array_filter($rawFilters, static fn(string $s): bool => $s !== '')) === 0)) {
            $this->logger->debug('passesFilters: no filters configured, pass-through', LogCategory::forClass(self::class));
            $this->fieldsToPrint = [];
            $this->printConditions = [];
            $this->matchedValues = [];
            return Result::successWithBool(true, '', LogLevel::Debug);
        }

        $expansion = FilterCondition::expand($rawFilters);
        $this->printConditions = $expansion['printed'];
        $this->fieldsToPrint = array_values($expansion['printed']);
        $this->matchedValues = [];
        foreach ($expansion['unknownPresets'] as $name) {
            $this->logger->warning("Unknown preset: '" . LogText::name($name) . "'", LogCategory::forClass(self::class));
        }
        $resolvedFilters = $expansion['conditions'];
        if ($resolvedFilters === [] && $expansion['unknownPresets'] === []) {
            $this->logger->debug('passesFilters: all filters empty after resolution, pass-through', LogCategory::forClass(self::class));
            return Result::successWithBool(true, '', LogLevel::Debug);
        }
        $this->logger->debug('passesFilters: filters resolved to ' . count($resolvedFilters) . ' expressions', LogCategory::forClass(self::class));

        try {
            $mediainfoResult = $this->mediainfoService->getMediaInfoWithInMemoryFallback($taskRunFile)
                ->log($this->resultHandler, __METHOD__);
            if ($mediainfoResult->isFailure()) {
                return Result::invalidMetadataFailure('Could not read the media information')->withCause($mediainfoResult);
            }
            $data = $this->recordToFilterData($mediainfoResult->getValue());

            foreach ($resolvedFilters as $filter) {
                if (!str_starts_with($filter, 'mediainfo:')) {
                    $this->logger->warning("Global filters currently only support mediainfo: and preset:. Got: '{$filter}'", LogCategory::forClass(self::class));
                    return Result::successWithBool(false, '', LogLevel::Debug);
                }

                $expr = substr($filter, 10);
                // Decide whether to capture the value for printing.
                $wantValue = isset($this->printConditions[$expr]);

                $result = $this->evaluateMediaInfoCondition($expr, $data, $wantValue);

                if (!$result['passed']) {
                    return Result::successWithBool(false, '', LogLevel::Debug);
                }

                // It passed and the value was wanted, so store it.
                if ($wantValue && $result['value'] !== null) {
                    $this->matchedValues[$this->printConditions[$expr]] = $result['value'];
                }
            }

            return Result::successWithBool(true, '', LogLevel::Debug);
        } catch (\Exception $e) {
            $this->logger->debug('passesFilters: exception caught — returning false: ' . $e->getMessage(), LogCategory::forClass(self::class));
            $this->logger->error('Filter evaluation error: ' . $e->getMessage(), LogCategory::forClass(self::class));
            return Result::runtimeFailure('Could not evaluate the filter conditions: ' . $e->getMessage());
        }
    }

    /** @return array<string, string|null> */
    public function getPrintedValues(): array
    {
        if (empty($this->fieldsToPrint)) {
            return [];
        }

        $results = [];
        foreach ($this->fieldsToPrint as $expr) {
            $results[$expr] = $this->matchedValues[$expr] ?? null;
        }

        return $results;
    }

    /**
     * Evaluates the condition and optionally returns the matched value.
     *
     * @param array{media: array{track: array<int, array<string, mixed>>}} $mediaData
     * @return array{passed: bool, value: string|null}
     */
    private function evaluateMediaInfoCondition(string $expr, array $mediaData, bool $wantValue = false): array
    {
        $condition = FilterCondition::parse($expr);
        if ($condition->problem !== null) {
            $this->logger->warning($condition->problem, LogCategory::forClass(self::class));
            return ['passed' => false, 'value' => null];
        }
        $trackType = $condition->trackType;
        $key = $condition->key;

        $matchingTracks = [];
        foreach ($mediaData['media']['track'] as $track) {
            if (isset($track['@type']) && strcasecmp(Cast::toString($track['@type']), $trackType) === 0) {
                $matchingTracks[] = $track;
            }
        }

        if (empty($matchingTracks)) {
            $passed = $condition->passes('', $this->languageMatcher);
            return ['passed' => $passed, 'value' => $wantValue && $passed ? '' : null];
        }

        // A wildcard tests every matching track and passes when any one of them does.
        if ($condition->wildcard) {
            $passedAny = false;
            $collectedValues = [];

            foreach ($matchingTracks as $trackData) {
                $actualValue = null;
                foreach ($trackData as $k => $v) {
                    if (strcasecmp($k, $key) === 0) {
                        $actualValue = $v;
                        break;
                    }
                }
                if ($actualValue === null) {
                    $this->logger->debug("MediaInfo field '{$key}' is absent on {$trackType}.", LogCategory::forClass(self::class));
                }
                $actualValue = $actualValue ?? '';

                if ($condition->passes($actualValue, $this->languageMatcher)) {
                    $passedAny = true;
                    if ($wantValue) {
                        $displayValue = is_array($actualValue) ? implode(', ', array_map(fn(mixed $v): string => Cast::toString($v), $actualValue)) : Cast::toString($actualValue);
                        if ($displayValue !== '') {
                            $collectedValues[] = $displayValue;
                        }
                    } else {
                        // With no printed value wanted, the first match ends the search.
                        return ['passed' => true, 'value' => null];
                    }
                }
            }

            if (!$passedAny) {
                return ['passed' => false, 'value' => null];
            }

            if ($wantValue) {
                // Deduplicate, preserving order.
                $collectedValues = array_values(array_unique($collectedValues));
                $value = empty($collectedValues) ? null : implode(', ', $collectedValues);
                return ['passed' => true, 'value' => $value];
            }

            return ['passed' => true, 'value' => null];
        }

        // Without a wildcard, use the numeric index, which defaults to 1.
        $trackIndex = $condition->index === null ? -1 : $condition->index - 1;
        if (!isset($matchingTracks[$trackIndex])) {
            return ['passed' => false, 'value' => null];
        }

        $trackData = $matchingTracks[$trackIndex];

        $actualValue = null;
        foreach ($trackData as $k => $v) {
            if (strcasecmp($k, $key) === 0) {
                $actualValue = $v;
                break;
            }
        }

        if ($actualValue === null) {
            $this->logger->debug("MediaInfo field '{$key}' is absent on {$trackType}.", LogCategory::forClass(self::class));
        }

        $actualValue = $actualValue ?? '';

        $passed = $condition->passes($actualValue, $this->languageMatcher);

        if (!$wantValue || !$passed) {
            return ['passed' => $passed, 'value' => null];
        }

        // The raw value is what is displayed.
        $displayValue = is_array($actualValue) ? implode(', ', array_map(fn(mixed $v): string => Cast::toString($v), $actualValue)) : Cast::toString($actualValue);

        return ['passed' => true, 'value' => $displayValue];
    }

    /** @return array{media: array{track: list<array<string, mixed>>}} */
    private function recordToFilterData(MediaInfoRecord $record): array
    {
        $tracks = [];
        if ($record->general !== null) {
            $tracks[] = $this->modelToFilterTrack($record->general, 'General', MediaInfoFieldNames::GENERAL);
        }
        foreach ($record->videoTracks as $track) {
            $tracks[] = $this->modelToFilterTrack($track, 'Video', MediaInfoFieldNames::VIDEO);
        }
        foreach ($record->audioTracks as $track) {
            $tracks[] = $this->modelToFilterTrack($track, 'Audio', MediaInfoFieldNames::AUDIO);
        }
        foreach ($record->textTracks as $track) {
            $tracks[] = $this->modelToFilterTrack($track, 'Text', MediaInfoFieldNames::TEXT);
        }
        return ['media' => ['track' => $tracks]];
    }

    /**
     * One track as the conditions read it: every stored column under its MediaInfo key, then
     * each `misc` and `extra` key no column holds. A yes-or-no column reads `Yes` or `No`.
     *
     * @param array<string, string> $columns MediaInfo key to stored column
     * @return array<string, mixed>
     */
    private function modelToFilterTrack(object $model, string $type, array $columns): array
    {
        $properties = get_object_vars($model);
        $track = ['@type' => $type];
        foreach ($columns as $field => $column) {
            $property = MediaInfoFieldNames::property($column);
            if (array_key_exists($property, $properties)) {
                $value = $properties[$property];
                $track[$field] = is_bool($value) ? ($value ? 'Yes' : 'No') : $value;
            }
        }
        foreach (['misc', 'extra'] as $fallback) {
            $values = $properties[$fallback] ?? [];
            if (is_array($values)) {
                foreach ($values as $field => $value) {
                    if (is_string($field) && !array_key_exists($field, $track)) {
                        $track[$field] = $value;
                    }
                }
            }
        }
        return $track;
    }
}
