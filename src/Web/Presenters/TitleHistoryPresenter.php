<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\TitleYear;
use App\Library\Identity\TitleMerge;
use App\Library\TitleHistory\TitleChangeCause;
use App\Library\TitleHistory\TitleEvent;
use App\Library\TitleHistory\TitleEventAction;
use App\Library\TitleHistory\TitleHistoryRepository;
use App\MediaManager\TitleFolders\MediaTitleFolderChoice;
use App\Tasks\Execution\TaskRegistry;
use App\Web\ValueCatalogs\ProviderLocaleCatalog;

/**
 * Turns a title's Title History into the lines its dialog shows, newest first: one sentence each,
 * when it happened, and who made the change, with the changes a merge or a split made listed
 * under it. A merge whose other title is still merged into this one offers Split Apart, and a
 * split a person made offers Merge Again while the other title still holds no file. See
 * docs/MEDIA_IDENTITY.md "Title History".
 */
final class TitleHistoryPresenter
{
    public function __construct(
        private readonly TitleHistoryRepository $history,
        private readonly TaskRegistry           $taskRegistry,
        private readonly DateFormatter          $dates,
        private readonly ResultHandler          $resultHandler,
        private readonly ProviderLocaleCatalog  $locales,
    ) {}

    /**
     * The dialog's model of one title, or a failure when the title is not there. A title found
     * before the Title History began has no first folder, because the history never saw it, and
     * `historySince` says since when the history is kept, as "since 2026-12-14". For any other
     * title it is ''.
     *
     * @return Result<array{titleId: int, name: string, path: string, found: string, firstFolder: string, historySince: string, lines: list<array{id: int, when: string, sentence: string, who: string, details: list<string>, detailsLabel: string, split: int, mergeAgain: int, blocked: string, log: int}>}>
     */
    public function model(int $titleId): Result
    {
        $events = $this->history->events($titleId);
        if ($events->isFailure()) {
            return $events;
        }
        $others = array_values(array_filter(array_map(static fn(TitleEvent $event): ?int => $event->otherTitleId, $events->getValue())));
        $titles = $this->history->titles([$titleId, ...$others]);
        if ($titles->isFailure()) {
            return $titles;
        }
        $title = $titles->getValue()[$titleId] ?? null;
        if ($title === null) {
            return Result::invalidArgumentFailure('This title is no longer in the library.');
        }
        $began = $this->history->began();
        if ($began->isFailure()) {
            return $began;
        }
        $foundAt = strtotime($title['found_at'] . ' UTC');
        $beganAt = $began->getValue();
        $foundBefore = $beganAt !== null && $foundAt !== false && $foundAt < $beganAt;
        $labels = $this->labels($events->getValue());
        $folders = new TitleFolderTimeline($titles->getValue(), $this->read($this->history->folderRows(array_keys($titles->getValue()))));

        $byParent = [];
        $top = [];
        foreach ($events->getValue() as $event) {
            if ($event->partOf !== null && in_array($event->partOf, array_map(static fn(TitleEvent $e): int => $e->id, $events->getValue()), true)) {
                $byParent[$event->partOf][] = $event;
                continue;
            }
            $top[] = $event;
        }

        $lines = [];
        $newerFolder = $title['path'];
        $firstFolder = $title['path'];
        $seenPairs = [];
        foreach ($top as $event) {
            $details = array_values(array_filter(array_map(fn(TitleEvent $child): string => $this->sentence($child, $folders, $labels, $title['kind']), array_reverse($byParent[$event->id] ?? []))));
            $line = [
                'id'         => $event->id,
                'when'       => $this->dates->event($event->at),
                'sentence'   => $this->sentence($event, $folders, $labels, $title['kind'], $newerFolder, $this->keptTitleThen($event, $top)),
                'who'        => $this->who($event, $labels['jobs']),
                'log'        => $event->jobId !== null && isset($labels['jobs'][$event->jobId]) ? $event->jobId : 0,
                'details'    => $details,
                'detailsLabel' => $event->action === TitleEventAction::Merged ? 'What came along' : 'What it changed',
                'split'      => 0,
                'mergeAgain' => 0,
                'blocked'    => '',
            ];
            $other = $event->otherTitleId === null ? null : ($titles->getValue()[$event->otherTitleId] ?? null);
            $pair = $event->otherTitleId ?? 0;
            if ($event->action === TitleEventAction::Merged && !isset($seenPairs[$pair])) {
                if ($other !== null && $other['merged_into'] === $titleId) {
                    $line['split'] = $pair;
                } else {
                    $line['blocked'] = $other === null ? 'The other title was removed, so the merge cannot be split apart.' : '';
                }
            }
            if ($event->action === TitleEventAction::Split && !isset($seenPairs[$pair]) && $event->actor === TitleChangeCause::PERSON
                && $other !== null && $other['merged_into'] === null && !$other['live'] && $title['merged_into'] === null && $title['live']) {
                $line['mergeAgain'] = $pair;
            }
            if (in_array($event->action, [TitleEventAction::Merged, TitleEventAction::Split], true)) {
                $seenPairs[$pair] = true;
            }
            if ($event->action === TitleEventAction::Folder) {
                $newerFolder = $event->value;
                $firstFolder = $event->value;
            }
            $lines[] = $line;
        }

        return Result::successWithArray([
            'titleId'     => $titleId,
            'name'        => TitleYear::name($title['title'], $title['year']),
            'path'        => $title['path'],
            'found'       => $this->dates->event($title['found_at']),
            'firstFolder' => $foundBefore ? '' : $firstFolder,
            'historySince' => $foundBefore ? $this->dates->sinceDay($this->dates->localDate($beganAt)) : '',
            'lines'       => $lines,
        ]);
    }

    /**
     * The title that this title was merged into when `$event` happened, or null when it was merged
     * into none then.
     *
     * @param list<TitleEvent> $events The title's own rows, newest first.
     */
    private function keptTitleThen(TitleEvent $event, array $events): ?int
    {
        $last = array_find($events, static fn(TitleEvent $earlier): bool => $earlier->id < $event->id
            && in_array($earlier->action, [TitleEventAction::MergedInto, TitleEventAction::SplitFrom], true));

        return $last !== null && $last->action === TitleEventAction::MergedInto ? $last->otherTitleId : null;
    }

    /**
     * The names the rows need, read once for all of them.
     *
     * @param list<TitleEvent> $events
     * @return array{tags: array<int, string>, links: array<int, string>, episodes: array<int, string>, jobs: array<int, string>}
     */
    private function labels(array $events): array
    {
        $tagIds = [];
        $linkIds = [];
        $entryIds = [];
        $jobIds = [];
        foreach ($events as $event) {
            match ($event->action) {
                TitleEventAction::TagOn, TitleEventAction::TagOff => $tagIds[] = (int) $event->value,
                TitleEventAction::TagLinkHidden => $linkIds[] = RowCast::int(Json::decodeArrayOrEmpty($event->value)['m'] ?? null),
                TitleEventAction::EpisodeMatch => $entryIds[] = RowCast::int(Json::decodeArrayOrEmpty($event->value)['e'] ?? null),
                default => null,
            };
            if ($event->jobId !== null) {
                $jobIds[] = $event->jobId;
            }
        }
        $jobs = [];
        foreach ($this->read($this->history->jobTaskKeys($jobIds)) as $jobId => $taskKey) {
            $jobs[$jobId] = $this->taskRegistry->labelFor($taskKey);
        }

        return [
            'tags'     => $this->read($this->history->tagLabels($tagIds)),
            'links'    => $this->read($this->history->linkLabels($linkIds)),
            'episodes' => $this->read($this->history->episodeLabels($entryIds)),
            'jobs'     => $jobs,
        ];
    }

    /**
     * What a read of names or folders found, by id, or nothing when it failed, which leaves the rows
     * with their own words.
     *
     * @template T
     * @param Result<array<int, T>> $read
     * @return array<int, T>
     */
    private function read(Result $read): array
    {
        $logged = $read->log($this->resultHandler, __METHOD__);

        return $logged->isSuccess() ? $logged->getValue() : [];
    }

    /**
     * Who made the change. A folder a scan found renamed or moved says the run found it, and says
     * Tabularr found it once the run is deleted, because another app or a person moved it.
     *
     * @param array<int, string> $jobs
     */
    private function who(TitleEvent $event, array $jobs): string
    {
        $run = $event->jobId !== null && isset($jobs[$event->jobId]) ? $jobs[$event->jobId] : null;

        return match (true) {
            TitleChangeCause::isFound($event->actor)             => 'Found by ' . ($run ?? 'Tabularr'),
            $run !== null                                        => 'By ' . $run,
            $event->actor === TitleChangeCause::PERSON           => 'By you',
            default                                              => 'By Tabularr',
        };
    }

    /**
     * The row's sentence. `$titleKind` is the dialog title's kind, which names its media manager,
     * and `$newerFolder` the folder the title moved to next, for a folder row. `$keptTitleId` is
     * the title this one was merged into then.
     *
     * A merge and a split name the folder the other title had then, because a title merged into one
     * whose folder took its name back has another folder since.
     *
     * @param array{tags: array<int, string>, links: array<int, string>, episodes: array<int, string>, jobs: array<int, string>} $labels
     */
    private function sentence(TitleEvent $event, TitleFolderTimeline $folders, array $labels, string $titleKind, string $newerFolder = '', ?int $keptTitleId = null): string
    {
        $value = Json::decodeArrayOrEmpty($event->value);
        $other = $event->otherTitleId === null ? null : $folders->folderAt($event->otherTitleId, $event->id);
        $otherFolder = $other === null ? 'a title that was removed' : '“' . $other . '”';

        return match ($event->action) {
            TitleEventAction::Folder => $keptTitleId !== null && $folders->folderAt($keptTitleId, $event->id) === $newerFolder
                ? self::tradeSentence($event->value, $newerFolder)
                : self::folderSentence($event->value, $newerFolder) . ($event->actor === TitleChangeCause::FOUND_LISTED ? self::listedSentence($titleKind) : ''),
            TitleEventAction::Merged => 'Merged with the title that was at ' . $otherFolder . ', because ' . match (RowCast::string($value['evidence'] ?? null)) {
                'away'    => 'its files were found here while their drive was away.',
                'manager' => 'Sonarr, Radarr, or Lidarr lists it here.',
                'person'  => 'you merged them again.',
                TitleMerge::EVIDENCE_LOCATION => 'the media location of its library moved there, and that title held no files.',
                default   => 'every file it still had moved here.',
            },
            TitleEventAction::MergedInto => 'Merged into the title at ' . $otherFolder . '.',
            TitleEventAction::Split      => 'Split apart from the title at ' . $otherFolder . '.',
            TitleEventAction::SplitFrom  => 'Split apart from the title at ' . $otherFolder . '.',
            TitleEventAction::TagOn      => 'Tag “' . ($labels['tags'][(int) $event->value] ?? 'a tag since deleted') . '” turned on.',
            TitleEventAction::TagOff     => 'Tag “' . ($labels['tags'][(int) $event->value] ?? 'a tag since deleted') . '” turned off.',
            TitleEventAction::ProviderChoice => self::providerSentence($value),
            TitleEventAction::MetadataChoice => $this->metadataSentence($value),
            TitleEventAction::FolderNameKept => match (true) {
                !is_string($value['n'] ?? null) => 'Folder name no longer kept on purpose.',
                ($value['r'] ?? null) === MediaTitleFolderChoice::REASON_SHORTENED => 'Folder name shortened to “' . $value['n'] . NameMark::fromStars('” by *Shorten Long Paths for Windows*, which keeps it.'),
                MediaTitleFolderChoice::optionsOf(RowCast::string($value['r'] ?? null)) !== null => 'Folder name “' . $value['n'] . '” given by ' . MediaTitleFolderChoice::optionsOf(RowCast::string($value['r'] ?? null)) . ', which keeps it.',
                default => 'Folder name “' . $value['n'] . '” kept on purpose.',
            },
            TitleEventAction::TagLinkHidden => (RowCast::int($value['h'] ?? null) === 1 ? 'App tag link “' : 'App tag link shown again: “')
                . ($labels['links'][RowCast::int($value['m'] ?? null)] ?? 'a link since deleted')
                . (RowCast::int($value['h'] ?? null) === 1 ? '” hidden on this title.' : '”.'),
            TitleEventAction::EpisodeMatch => self::episodeSentence($value, $labels['episodes']),
        };
    }

    /**
     * What happened to a merged title's folder when the title it was merged into took the name
     * back: that title's earlier folder went to this one, and nothing was renamed for this one.
     */
    private static function tradeSentence(string $old, string $new): string
    {
        return 'The title this one was merged into took back the folder “' . $old . '”, so this one has the folder that title left, “' . $new . '”.';
    }

    private static function folderSentence(string $old, string $new): string
    {
        if ($new === '' || $new === $old) {
            return 'Folder changed from “' . $old . '”.';
        }

        return dirname($old) === dirname($new)
            ? 'Folder renamed from “' . basename($old) . '” to “' . basename($new) . '”.'
            : 'Folder moved from “' . $old . '” to “' . $new . '”.';
    }

    /**
     * The sentence a found folder's row adds when the title's media manager lists it at the new
     * folder, with its leading space, which names the media manager by the kind its libraries hold.
     */
    private static function listedSentence(string $titleKind): string
    {
        $kind = MediaKind::fromTitleKind($titleKind);
        $labels = [];
        foreach (ConnectionTypes::typesOf(ConnectionRole::MediaManager) as $type) {
            $descriptor = ConnectionTypes::find($type);
            if ($kind !== null && $descriptor !== null && $descriptor->libraryKind === $kind) {
                $labels[] = $descriptor->label;
            }
        }

        return ' ' . ($labels === [] ? 'Its media manager' : implode(' or ', $labels)) . ' lists the title at this folder.';
    }

    /** @param array<array-key, mixed> $value */
    private static function providerSentence(array $value): string
    {
        $provider = ConnectionTypes::find(RowCast::string($value['s'] ?? null))->label ?? RowCast::string($value['s'] ?? null);
        $old = is_array($value['o'] ?? null) ? $value['o'] : [];
        $new = is_array($value['n'] ?? null) ? $value['n'] : [];
        $parts = [];
        $flag = static fn(array $row, string $key): bool => RowCast::int($row[$key] ?? null) === 1;
        if ($flag($new, 'c') && (!$flag($old, 'c') || ($old['id'] ?? null) !== ($new['id'] ?? null))) {
            $parts[] = 'Match confirmed on ' . $provider . ': ' . RowCast::string($new['id'] ?? null) . '.';
        } elseif ($flag($old, 'c') && !$flag($new, 'c')) {
            $parts[] = 'Confirmed ' . $provider . ' match cleared.';
        }
        if ($flag($old, 'np') !== $flag($new, 'np')) {
            $parts[] = $flag($new, 'np') ? 'Marked as not on ' . $provider . '.' : 'No longer marked as not on ' . $provider . '.';
        }
        if (($old['eo'] ?? null) !== ($new['eo'] ?? null)) {
            $order = RowCast::string($new['eon'] ?? null) !== '' ? RowCast::string($new['eon'] ?? null) : RowCast::string($new['eo'] ?? null);
            $parts[] = $order === '' ? 'Episode order on ' . $provider . ' cleared.' : 'Episode order set to ' . $order . ' on ' . $provider . '.';
        }
        foreach ([
            'h'  => [NameMark::fromStars('Hidden from *Metadata Matches* for '), NameMark::fromStars('Shown again on *Metadata Matches* for ')],
            'oh' => ['Episode orders hidden for ', 'Episode orders shown again for '],
            'nh' => ['Next episode hidden for ', 'Next episode shown again for '],
        ] as $key => [$hidden, $shown]) {
            if ($flag($old, $key) !== $flag($new, $key)) {
                $parts[] = ($flag($new, $key) ? $hidden : $shown) . $provider . '.';
            }
        }

        return $parts === [] ? 'Choices on ' . $provider . ' changed.' : implode(' ', $parts);
    }

    /**
     * The sentence of a metadata choice, which names a language and a country as the Provider
     * Language and Certification Country pickers name them, such as Chinese for `zh`.
     *
     * @param array<array-key, mixed> $value
     */
    private function metadataSentence(array $value): string
    {
        $old = is_array($value['o'] ?? null) ? $value['o'] : [];
        $new = is_array($value['n'] ?? null) ? $value['n'] : [];
        $parts = [];
        $names = ['fs' => 'First source', 'pl' => 'Provider language', 'cc' => 'Certification country'];
        foreach ($names as $key => $name) {
            if (($old[$key] ?? null) === ($new[$key] ?? null)) {
                continue;
            }
            $shown = RowCast::string($new[$key] ?? null);
            $shown = match ($key) {
                'fs'    => MetadataSource::tryFrom($shown)?->label() ?? $shown,
                'pl'    => self::pickerLabel($this->locales->languageChoice($shown), $shown),
                default => self::pickerLabel($this->locales->countryChoice($shown), $shown),
            };
            $parts[] = $shown === '' ? $name . ' cleared.' : $name . ' set to ' . $shown . '.';
        }
        if (($old['ot'] ?? null) !== ($new['ot'] ?? null)) {
            $parts[] = match (RowCast::nullableInt($new['ot'] ?? null)) {
                1       => NameMark::fromStars('*Original title* used.'),
                0       => 'Title in the chosen language used.',
                default => NameMark::fromStars('*Original title* choice cleared.'),
            };
        }

        return $parts === [] ? 'Metadata choices changed.' : implode(' ', $parts);
    }

    /**
     * A picker's name for a stored value, or the value itself when the picker offers no such choice.
     *
     * @param array{options: list<array{value: string, label: string, group: string}>, value: string} $choice
     */
    private static function pickerLabel(array $choice, string $stored): string
    {
        foreach ($choice['options'] as $option) {
            if ($stored !== '' && $option['value'] === $stored) {
                return $option['label'];
            }
        }

        return $stored;
    }

    /**
     * @param array<array-key, mixed> $value
     * @param array<int, string> $episodes
     */
    private static function episodeSentence(array $value, array $episodes): string
    {
        $episode = $episodes[RowCast::int($value['e'] ?? null)] ?? 'An episode';
        $provider = ConnectionTypes::find(RowCast::string($value['s'] ?? null))->label ?? RowCast::string($value['s'] ?? null);
        $new = RowCast::string($value['n'] ?? null);

        return $new === ''
            ? 'Match by hand of ' . $episode . ' on ' . $provider . ' cleared.'
            : $episode . ' matched by hand to ' . $provider . ' episode ' . $new . '.';
    }

    /** How many lines the dialog shows, for its heading. */
    public static function count(int $lines): string
    {
        return CountFormatter::withNoun($lines, 'change', 'changes');
    }
}
