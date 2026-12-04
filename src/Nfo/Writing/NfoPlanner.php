<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Merge\MergeExplanation;
use App\Library\Merge\PickedRow;
use App\Nfo\Reading\NfoBlock;
use App\Nfo\Reading\NfoParser;
use App\Nfo\Reading\NfoRoot;
use App\Nfo\Scan\NfoRole;

/**
 * Decides what is to become of one NFO file, from what stands there, what Tabularr recorded of it, and
 * the values of its title. It writes nothing. See docs/NFO_FILES.md "Writing".
 *
 * A tag stays until a source gives it another value, or until the source it came from answers and holds
 * none. A file keeps the id it was first written with.
 */
class NfoPlanner
{
    /** The fields that say what a block is of, which no earlier file decides. */
    private const array STRUCTURE = ['season', 'episode'];

    /** The tags of people. */
    private const array PEOPLE = ['actor', 'credits', 'director', 'producer'];

    /** The order the tags of a block stand in. A tag kept from before that has no place here goes last. */
    private const array ORDER = [
        'title', 'albumArtistCredits', 'originaltitle', 'rating', 'season', 'episode', 'plot', 'tagline', 'runtime', 'mpaa', 'uniqueid', 'genre',
        'type', 'review', 'country', 'set', 'credits', 'director', 'producer', 'premiered', 'releasedate', 'year', 'status', 'aired', 'namedseason',
        'seasonplot', 'label', 'studio', 'actor', 'musicbrainzalbumid', 'musicbrainzreleasegroupid', 'musicbrainzartistid',
    ];

    public function __construct(
        private readonly NfoDisk $disk,
        private readonly NfoWrittenRepository $written,
    ) {}

    /** @return Result<NfoPlan> */
    public function plan(NfoTarget $target, NfoSheet $sheet, NfoWriteOptions $options): Result
    {
        $read = $this->disk->read($target->path);
        if ($read->isFailure()) {
            return $read;
        }
        $found = $read->getValue();
        if ($found->notAFile) {
            return self::planned(new NfoPlan(NfoPlanKind::NotAFile, $target));
        }
        if ($found->bytes !== null && self::isLocked($found->bytes)) {
            return self::planned(new NfoPlan(NfoPlanKind::Locked, $target, foundHash: $found->hash()));
        }
        $byTabularr = $found->byTabularr();
        if ($options->ownOnly && !$byTabularr) {
            // The tags Tabularr filled into somebody else's file are its own, and are kept current too.
            return $found->bytes === null
                ? self::planned(new NfoPlan(NfoPlanKind::NotOwn, $target))
                : $this->filling($target, $sheet, $options, $found->bytes, (string) $found->hash(), adds: false, anotherInstallation: $found->byAnotherInstallation());
        }
        if ($found->bytes !== null && !$byTabularr && $options->fillsOthers) {
            return $this->filling($target, $sheet, $options, $found->bytes, (string) $found->hash());
        }
        if ($found->bytes !== null && !$byTabularr && !$options->replacesOthers) {
            return self::planned(new NfoPlan(NfoPlanKind::SomeoneElses, $target, foundHash: $found->hash(), byAnotherInstallation: $found->byAnotherInstallation()));
        }
        $record = $this->written->find($target->path, $byTabularr ? $found->hash() : null);
        if ($record->isFailure()) {
            return $record;
        }
        $blocks = $this->blocks($target, $sheet, $options, $found, $record->getValue() ?? new NfoWritten());
        if ($blocks === []) {
            return self::planned(new NfoPlan(NfoPlanKind::NoValues, $target, foundHash: $found->hash(), byTabularr: $byTabularr));
        }
        $bytes = self::bytes($target->role->root(), $blocks, $found->installation, $found->place);

        return self::planned(new NfoPlan(
            match (true) {
                $found->bytes === null   => NfoPlanKind::Create,
                !$byTabularr             => NfoPlanKind::Replace,
                $found->bytes === $bytes => NfoPlanKind::Same,
                default                  => NfoPlanKind::Change,
            },
            $target,
            $blocks,
            $bytes,
            $found->hash(),
            $byTabularr,
            self::sources($blocks, $sheet),
            byAnotherInstallation: $found->byAnotherInstallation(),
        ));
    }

    /**
     * What Fill Missing Tags makes of somebody else's file. A tag it filled before is planned as a tag of a file
     * Tabularr wrote is: it changes with its source, and it stays until that source answers and holds none.
     *
     * @return Result<NfoPlan>
     */
    private function filling(NfoTarget $target, NfoSheet $sheet, NfoWriteOptions $options, string $bytes, string $hash, bool $adds = true, bool $anotherInstallation = false): Result
    {
        $filled = $this->written->filled($target->path, $hash, $target->titleId);
        if ($filled->isFailure()) {
            return $filled;
        }
        if (!$adds && $filled->getValue() === []) {
            return self::planned(new NfoPlan(NfoPlanKind::NotOwn, $target, foundHash: $hash, byAnotherInstallation: $anotherInstallation));
        }
        $fileBlocks = NfoFieldReader::blocks($bytes);
        if ($fileBlocks === null) {
            return self::planned(new NfoPlan(NfoPlanKind::Unfillable, $target, foundHash: $hash, refusal: NfoFillRefusal::NotWhole));
        }
        $keys = array_map(static fn(array $fields): string => array_key_first(self::blocksByKey($target->role, [$fields])) ?? '', $fileBlocks);
        $before = self::blocksByKey($target->role, $fileBlocks);
        $wanted = [];
        if ($target->role !== NfoRole::Episode) {
            $fields = $target->role === NfoRole::Album ? NfoComposer::album($sheet) : NfoComposer::title($sheet, $target->role->root());
            $wanted[''] = $this->wanted('', 0, $fields, $before[''] ?? [], $sheet->picked->title, $sheet, $options, $filled->getValue()[''] ?? []);
        }
        foreach ($target->role === NfoRole::Episode ? $target->entries : [] as $entry) {
            $key = NfoTarget::keyOf($entry['season'], $entry['episode']);
            $row = $sheet->picked->entries[$entry['id']] ?? new PickedRow([], []);
            $wanted[$key] = $this->wanted($key, $entry['id'], NfoComposer::episode($sheet, $entry['id'], $entry['season'], $entry['episode']), $before[$key] ?? [], $row, $sheet, $options, $filled->getValue()[$key] ?? []);
        }
        $fill = NfoFiller::fill($bytes, $target->role->root(), $keys, $wanted, $filled->getValue(), $adds);
        if ($fill->refusal !== null) {
            return self::planned(new NfoPlan(NfoPlanKind::Unfillable, $target, foundHash: $hash, refusal: $fill->refusal));
        }
        $after = NfoFieldReader::blocks($fill->bytes) ?? [];
        $blocks = [];
        foreach ($fileBlocks as $i => $fields) {
            $key = $keys[$i];
            $now = $after[$i] ?? $fields;
            foreach ($fill->filled[$key] ?? [] as $tag => $record) {
                if (isset($now[$tag])) {
                    $now[$tag] = $now[$tag]->withSource($record['source']);
                }
            }
            $blocks[] = new NfoBlockPlan($key, $fields, $now);
        }

        return self::planned(new NfoPlan(
            $fill->changes() ? NfoPlanKind::Fill : NfoPlanKind::Full,
            $target,
            $blocks,
            $fill->changes() ? $fill->bytes : '',
            $hash,
            false,
            self::sources($blocks, $sheet),
            $fill->filled,
        ));
    }

    /**
     * What a block of somebody else's file may hold now: what the sources give, and a tag filled before that
     * no source gives and whose own does not answer.
     *
     * @param array<string, NfoField> $fields What the sources give.
     * @param array<string, NfoField> $file What the file's block says.
     * @param array<string, array{source: string, text: string}> $filled What a fill added to it.
     * @return array<string, NfoField>
     */
    private function wanted(string $key, int $entryId, array $fields, array $file, PickedRow $row, NfoSheet $sheet, NfoWriteOptions $options, array $filled): array
    {
        $sources = array_map(static fn(array $record): string => $record['source'], $filled);

        return $this->block($key, $entryId, $fields, array_intersect_key($file, $filled), $row, $sheet, $options, new NfoWritten([$key => $sources]), true)->after;
    }

    /**
     * Whether a file says its tool may not change it. One that cannot be read as an NFO file is asked
     * for the tag alone.
     */
    private static function isLocked(string $bytes): bool
    {
        $document = NfoParser::parse($bytes);

        return array_any($document->blocks, static fn(NfoBlock $block): bool => $block->locked)
            || ($document->blocks === [] && preg_match('~<(?:lockdata|tmm_locked)>\s*true\s*<~i', $bytes) === 1);
    }

    /** @return list<NfoBlockPlan> none where nothing names the title or the episode, and Tabularr wrote no file that a value has to leave */
    private function blocks(NfoTarget $target, NfoSheet $sheet, NfoWriteOptions $options, NfoFound $found, NfoWritten $record): array
    {
        $before = self::blocksByKey($target->role, $found->bytes === null ? [] : NfoFieldReader::blocks($found->bytes) ?? []);
        $byTabularr = $found->byTabularr();
        if ($target->role !== NfoRole::Episode) {
            $fields = $target->role === NfoRole::Album ? NfoComposer::album($sheet) : NfoComposer::title($sheet, $target->role->root());

            $block = $this->block('', 0, $fields, $before[''] ?? [], $sheet->picked->title, $sheet, $options, $record, $byTabularr);

            return $byTabularr || isset($block->after['title']) ? [$block] : [];
        }
        $blocks = [];
        foreach ($target->entries as $entry) {
            $key = NfoTarget::keyOf($entry['season'], $entry['episode']);
            $fields = NfoComposer::episode($sheet, $entry['id'], $entry['season'], $entry['episode']);
            $row = $sheet->picked->entries[$entry['id']] ?? new PickedRow([], []);
            $blocks[] = $this->block($key, $entry['id'], $fields, $before[$key] ?? [], $row, $sheet, $options, $record, $byTabularr);
        }

        return $byTabularr || array_any($blocks, static fn(NfoBlockPlan $block): bool => isset($block->after['title'])) ? $blocks : [];
    }

    /**
     * @param list<array<string, NfoField>> $blocks
     * @return array<string, array<string, NfoField>>
     */
    private static function blocksByKey(NfoRole $role, array $blocks): array
    {
        $byKey = [];
        foreach ($blocks as $fields) {
            $key = $role === NfoRole::Episode ? NfoTarget::keyOf((int) ($fields['season'] ?? null)?->shown(), (int) ($fields['episode'] ?? null)?->shown()) : '';
            $byKey[$key] ??= $fields;
        }

        return $byKey;
    }

    /**
     * @param int $entryId The episode of the block, or 0 for a title's.
     * @param array<string, NfoField> $fields What the sources give.
     * @param array<string, NfoField> $before What the file says.
     */
    private function block(string $key, int $entryId, array $fields, array $before, PickedRow $row, NfoSheet $sheet, NfoWriteOptions $options, NfoWritten $record, bool $byTabularr): NfoBlockPlan
    {
        $sources = $record->sources[$key] ?? null;
        $fields = self::withKnownSources($fields, $byTabularr ? $before : [], $sources ?? []);
        $kept = [];
        foreach ($byTabularr ? array_diff_key($before, $fields) : [] as $name => $field) {
            $source = $sources[$name] ?? '';
            if (!in_array($name, self::STRUCTURE, true) && self::staysWithout($name, $source, $entryId, $row, $sheet, $options->without, $options->expiring)) {
                $fields[$name] = $field->withSource($source);
                $kept[] = $name;
            }
        }
        [$fields, $pin, $keptPin] = self::pinned($fields, $before, $record->pins[$key] ?? '', $sources ?? [], $options);

        return new NfoBlockPlan($key, $before, self::ordered($fields), $kept, $pin, $keptPin);
    }

    /**
     * A stored value that the file was written with keeps the source it came from then.
     *
     * @param array<string, NfoField> $fields
     * @param array<string, NfoField> $before
     * @param array<string, string> $sources
     * @return array<string, NfoField>
     */
    private static function withKnownSources(array $fields, array $before, array $sources): array
    {
        foreach ($fields as $name => $field) {
            $source = $sources[$name] ?? '';
            if ($field->source === MergeExplanation::STORED && $source !== '' && isset($before[$name]) && $before[$name]->shown() === $field->shown()) {
                $fields[$name] = $field->withSource($source);
            }
        }

        return $fields;
    }

    /**
     * Whether a value no source gives now stays. It goes once the source it came from holds a row and
     * nothing of it, and where a run leaves that source out. A source that is off, gone, or unreachable,
     * and one whose sync failed, answers nothing, so nothing of it goes. A value whose source was not
     * recorded stays unless a provider is left out. A metadata provider's value goes with the provider's row,
     * because its data may stand only as long as it is fetched again, and the row is gone at 180 days.
     *
     * @param list<string> $without
     * @param list<string> $expiring
     */
    private static function staysWithout(string $name, string $source, int $entryId, PickedRow $row, NfoSheet $sheet, array $without, array $expiring): bool
    {
        if ($source === '') {
            return $without === [];
        }
        if (in_array($source, $without, true) || in_array($source, $expiring, true)) {
            return false;
        }
        $answering = match (true) {
            preg_match('/^(?:namedseason|seasonplot):(\d+)$/', $name, $match) === 1 => ($sheet->picked->volumes[(int) $match[1]] ?? null)->answering ?? [],
            // A row of the title says nothing of its people, who are asked for apart.
            in_array($name, self::PEOPLE, true) => $sheet->peopleSources($entryId),
            default => $row->answering,
        };

        return !in_array($source, $answering, true);
    }

    /**
     * The fields with the id Plex knows the block by marked, that id, and its kind where it is another
     * one than the title's is now.
     *
     * @param array<string, NfoField> $fields
     * @param array<string, NfoField> $before
     * @param array<string, string> $sources
     * @return array{0: array<string, NfoField>, 1: string, 2: string}
     */
    private static function pinned(array $fields, array $before, string $recorded, array $sources, NfoWriteOptions $options): array
    {
        $pin = $recorded !== '' ? $recorded : NfoPins::of($before);
        [$kind, $id] = [...explode(':', $pin, 2), ''];
        $name = 'uniqueid:' . $kind;
        $isOurs = $recorded !== '' || isset($sources[$name]);
        $keptKind = '';
        $now = isset($fields[$name]) ? trim($fields[$name]->elements[0]->text) : '';
        if ($pin !== '' && $now !== $id) {
            // Another tool's id is not one this file was written with, and neither is a left out provider's.
            $keeps = $isOurs && !$options->writesChangedIds && !in_array($sources[$name] ?? '', $options->without, true);
            if ($keeps) {
                $fields[$name] = new NfoField($name, [NfoXml::element('uniqueid', $id, ['type' => $kind])], $sources[$name] ?? ($fields[$name]->source ?? ''));
                $keptKind = $kind;
            } else {
                $pin = '';
            }
        }
        $default = $pin !== '' ? $name : array_find(array_keys($fields), static fn(string $field): bool => str_starts_with($field, 'uniqueid:')) ?? '';
        foreach ($fields as $field => $value) {
            if (str_starts_with($field, 'uniqueid:')) {
                $text = trim($value->elements[0]->text);
                $type = substr($field, strlen('uniqueid:'));
                $fields[$field] = new NfoField($field, [NfoXml::element('uniqueid', $text, $field === $default ? ['type' => $type, 'default' => 'true'] : ['type' => $type])], $value->source);
                $pin = $field === $default ? $type . ':' . $text : $pin;
            }
        }

        return [$fields, $default === '' ? '' : $pin, $keptKind];
    }

    /**
     * The fields in the order a file has them.
     *
     * @param array<string, NfoField> $fields
     * @return array<string, NfoField>
     */
    public static function ordered(array $fields): array
    {
        $place = static function (string $name): int {
            $place = array_search(explode(':', $name, 2)[0], self::ORDER, true);

            return $place === false ? count(self::ORDER) : $place;
        };
        uksort($fields, static fn(string $a, string $b): int => [$place($a), strnatcmp($a, $b)] <=> [$place($b), 0]);

        return $fields;
    }

    /** @param list<NfoBlockPlan> $blocks */
    private static function bytes(NfoRoot $root, array $blocks, string $installation, string $place): string
    {
        $body = '';
        foreach ($blocks as $block) {
            $body .= '<' . $root->value . ">\n";
            $inRatings = false;
            foreach ($block->after as $name => $field) {
                $isRating = str_starts_with($name, 'rating:');
                if ($isRating !== $inRatings) {
                    $body .= $isRating ? "  <ratings>\n" : "  </ratings>\n";
                    $inRatings = $isRating;
                }
                foreach ($field->elements as $element) {
                    $body .= NfoXml::write($element, $isRating ? 2 : 1);
                }
            }
            $body .= ($inRatings ? "  </ratings>\n" : '') . '</' . $root->value . ">\n";
        }

        return NfoMark::marked(NfoXml::DECLARATION, $body, $installation, $place);
    }

    /**
     * @param list<NfoBlockPlan> $blocks
     * @return list<string>
     */
    private static function sources(array $blocks, NfoSheet $sheet): array
    {
        $count = [];
        foreach ($blocks as $block) {
            foreach ($block->after as $field) {
                if ($field->source !== '') {
                    $name = $sheet->sourceName($field->source);
                    $count[$name] = ($count[$name] ?? 0) + 1;
                }
            }
        }
        arsort($count);

        return array_map(strval(...), array_keys($count));
    }

    /** @return Result<NfoPlan> */
    private static function planned(NfoPlan $plan): Result
    {
        return Result::successWithObject($plan, '', LogLevel::Debug);
    }
}
