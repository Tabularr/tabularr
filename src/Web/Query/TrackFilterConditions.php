<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\Cast;
use App\MediaInfo\Display\MediaInfoDisplayLabels;
use App\MediaInfo\VideoResolution;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;

/**
 * Compiles filters on the video, audio and text track tables as an EXISTS over a file's
 * tracks, grouping the Same rules on one source, or the positive rules on one position, so
 * a single track satisfies all of them.
 */
final class TrackFilterConditions
{
    public const array FILTER_MULTI_TRACK_MAP = [
        'video' => ['table' => 'mediainfo_video_tracks', 'alias' => '_fmv'],
        'audio' => ['table' => 'mediainfo_audio_tracks', 'alias' => '_fma'],
        'text'  => ['table' => 'mediainfo_text_tracks', 'alias' => '_fmt'],
    ];

    /**
     * The file has been read by MediaInfo, which writes its general row with the tracks it found.
     * A read file with no track of a kind has none, a known fact, but the tracks of a file
     * MediaInfo has not read are unknown, so a rule that holds where no track matches, a No track
     * group or a negated rule on any track, holds only for a read file.
     */
    public const string READ_BY_MEDIAINFO = 'EXISTS (SELECT 1 FROM mediainfo_general_tracks _read WHERE _read.media_file_id = mf.id)';

    /** `$condition` on a file MediaInfo has read, as {@see READ_BY_MEDIAINFO} says. */
    public static function onReadFile(SqlFragment $condition): SqlFragment
    {
        return new SqlFragment('(' . self::READ_BY_MEDIAINFO . ' AND ' . $condition->sql . ')', $condition->bindings);
    }

    /**
     * One rule compiled on its own. On any track a negated rule means no track matches. On
     * a numbered or last track it means that track exists and does not match, so a NULL
     * value on it counts as a mismatch.
     *
     * @param string[] $values
     */
    public static function buildMultiTrackRuleCondition(
        string $source,
        string $field,
        string $operator,
        array $values,
        SqlPlaceholderAllocator $alloc,
        int|string|null $position = null,
    ): ?SqlFragment {
        $trackInfo = self::FILTER_MULTI_TRACK_MAP[$source];
        $table = $trackInfo['table'];
        $a = $trackInfo['alias'];
        $col = FilterColumns::qualifiedColumn($a, $source, $field);
        $fieldMeta = FilterValueConditions::resolveFilterFieldMeta($source, $field);

        $innerCond = self::buildMultiTrackFieldCondition(
            $source,
            $a,
            $field,
            $col,
            FilterValueConditions::positiveOperator($operator),
            $values,
            $fieldMeta,
            $alloc,
        );
        if ($innerCond === null) {
            return null;
        }

        $negative = FilterValueConditions::isNegativeOperator($operator);
        if ($position !== null) {
            $match = $negative ? "NOT COALESCE(({$innerCond->sql}), 0)" : $innerCond->sql;
            $positionSql = self::positionSql($source, $a, $position);
            $scope = MediaColumnReferenceCatalog::trackRowCondition($source, $a);

            return new SqlFragment(
                "EXISTS (SELECT 1 FROM {$table} {$a} WHERE {$a}.media_file_id = mf.id{$scope} AND {$positionSql} AND {$match})",
                $innerCond->bindings,
            );
        }

        $exists = self::existsOver($source) . "{$innerCond->sql})";
        $sql = $negative ? "NOT {$exists}" : $exists;

        return new SqlFragment($sql, $innerCond->bindings);
    }

    /**
     * The condition one track's row meets for a rule on any track of a file, with the table and the
     * alias it reads the track by, as {@see buildMultiTrackRuleCondition()} tests each track of a
     * file, so the tracks that meet it belong to the files the rule marks. Null for a negated rule,
     * whose files are those with no such track, and for a source with no track table.
     *
     * @param string[] $values
     * @return array{table: string, alias: string, condition: SqlFragment}|null
     */
    public static function anyTrackCondition(string $source, string $field, string $operator, array $values, SqlPlaceholderAllocator $alloc): ?array
    {
        $trackInfo = self::FILTER_MULTI_TRACK_MAP[$source] ?? null;
        if ($trackInfo === null || FilterValueConditions::isNegativeOperator($operator)) {
            return null;
        }
        $a = $trackInfo['alias'];
        $condition = self::buildMultiTrackFieldCondition(
            $source,
            $a,
            $field,
            FilterColumns::qualifiedColumn($a, $source, $field),
            $operator,
            $values,
            FilterValueConditions::resolveFilterFieldMeta($source, $field),
            $alloc,
        );

        if ($condition === null) {
            return null;
        }
        $scope = MediaColumnReferenceCatalog::trackRowCondition($source, $a);

        return ['table' => $trackInfo['table'], 'alias' => $a, 'condition' => $scope === '' ? $condition : new SqlFragment('(' . $condition->sql . ')' . $scope, $condition->bindings)];
    }

    /**
     * Alternatives with each EXISTS over one track table joined into one EXISTS whose track meets
     * any of them, which matches the same files, because a file has a track that meets A or a
     * track that meets B exactly when it has a track that meets A or B. The joined EXISTS looks up
     * the file's tracks once where the alternatives looked them up once each: Premium Audio Marks
     * tests six conditions on a file's audio tracks, and its count read the files three times as
     * fast with them joined. An alternative of any other shape stays as it is, in its place.
     *
     * @param list<SqlFragment> $alternatives Conditions joined by OR.
     * @return list<SqlFragment>
     */
    public static function joinAlternatives(array $alternatives): array
    {
        // Each place holds an alternative of another shape, or the start of the EXISTS whose
        // alternatives join there.
        $places = [];
        $inners = [];
        foreach ($alternatives as $alternative) {
            $over = self::trackTableOf($alternative->sql);
            if ($over === null) {
                $places[] = $alternative;
                continue;
            }
            [$prefix, $inner] = $over;
            if (!isset($inners[$prefix])) {
                $inners[$prefix] = ['first' => $alternative, 'sql' => [], 'bindings' => []];
                $places[] = $prefix;
            }
            $inners[$prefix]['sql'][] = '(' . $inner . ')';
            $inners[$prefix]['bindings'] += $alternative->bindings;
        }

        return array_map(static function (SqlFragment|string $place) use ($inners): SqlFragment {
            if ($place instanceof SqlFragment) {
                return $place;
            }
            $found = $inners[$place];

            return count($found['sql']) === 1 ? $found['first'] : new SqlFragment($place . '(' . implode(' OR ', $found['sql']) . '))', $found['bindings']);
        }, $places);
    }

    /**
     * `$condition` that also holds `$fileCondition`, a test of the file alone. When the condition is
     * one EXISTS over a track table, the test goes inside it, which matches the same files, because
     * it reads no column of the track, and {@see joinAlternatives()} can then join the EXISTS with
     * the other alternatives over the same tracks.
     */
    public static function alsoOfTheFile(SqlFragment $condition, string $fileCondition): SqlFragment
    {
        $over = self::trackTableOf($condition->sql);
        if ($over === null) {
            return new SqlFragment('(' . $condition->sql . ' AND ' . $fileCondition . ')', $condition->bindings);
        }

        return new SqlFragment($over[0] . '(' . $over[1] . ') AND ' . $fileCondition . ')', $condition->bindings);
    }

    /**
     * The start of the EXISTS a rule on a file's tracks of `$source` compiles to, up to the rule's
     * own condition, over the rows that are the source's tracks.
     */
    private static function existsOver(string $source): string
    {
        ['table' => $table, 'alias' => $alias] = self::FILTER_MULTI_TRACK_MAP[$source];
        $scope = MediaColumnReferenceCatalog::trackRowCondition($source, $alias);

        return "EXISTS (SELECT 1 FROM {$table} {$alias} WHERE {$alias}.media_file_id = mf.id{$scope} AND ";
    }

    /**
     * The start and the condition of `$sql` when it is one EXISTS over a track table as
     * {@see existsOver()} starts it, whose own closing parenthesis ends it, alone or in one pair
     * of parentheses, as an OR group of one condition is.
     *
     * @return array{string, string}|null
     */
    private static function trackTableOf(string $sql): ?array
    {
        if (str_starts_with($sql, '(') && self::closesAtTheEnd($sql, 1)) {
            $sql = substr($sql, 1, -1);
        }
        foreach (array_keys(self::FILTER_MULTI_TRACK_MAP) as $source) {
            $prefix = self::existsOver($source);
            if (str_starts_with($sql, $prefix) && self::closesAtTheEnd($sql, strlen('EXISTS ('))) {
                return [$prefix, substr($sql, strlen($prefix), -1)];
            }
        }

        return null;
    }

    /**
     * Whether the parenthesis opened just before `$from` closes at the last character of `$sql`
     * and not before, counted outside quoted text.
     */
    private static function closesAtTheEnd(string $sql, int $from): bool
    {
        $depth = 1;
        $quote = null;
        $length = strlen($sql);
        for ($at = $from; $at < $length; $at++) {
            $character = $sql[$at];
            if ($quote !== null) {
                $quote = $character === $quote ? null : $quote;
                continue;
            }
            if ($character === "'" || $character === '"') {
                $quote = $character;
                continue;
            }
            $depth += match ($character) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };
            if ($depth === 0) {
                return $at === $length - 1;
            }
        }

        return false;
    }

    /**
     * The condition that keeps only the track at `$position` among the file's tracks of
     * this kind. `stream_kind_order` is the 0-based position within the kind, and the
     * table cells list tracks in the same order.
     */
    private static function positionSql(string $source, string $alias, int|string $position): string
    {
        if (is_int($position)) {
            return "{$alias}.stream_kind_order = " . ($position - 1);
        }
        $table = self::FILTER_MULTI_TRACK_MAP[$source]['table'];

        return "{$alias}.stream_kind_order = (SELECT MAX(_last.stream_kind_order) FROM {$table} _last"
            . " WHERE _last.media_file_id = {$alias}.media_file_id" . MediaColumnReferenceCatalog::trackRowCondition($source, '_last') . ')';
    }

    /**
     * One inner condition of a multi-track EXISTS. Identical to
     * {@see FilterValueConditions::buildColumnCondition()} except for an equality on a `format` column, which is
     * expanded through the friendly-label map first. See
     * {@see buildTrackFormatEqualityCondition()}.
     *
     * @param string $alias The track alias inside the EXISTS (`_fma`, `_fmt`, `_fmv`).
     * @param string $col   Fully-qualified, already-sanitized column reference.
     * @param string[] $values
     * @param array<string, mixed>|null $fieldMeta
     */
    private static function buildMultiTrackFieldCondition(
        string $source,
        string $alias,
        string $field,
        string $col,
        string $operator,
        array $values,
        ?array $fieldMeta,
        SqlPlaceholderAllocator $alloc,
    ): ?SqlFragment {
        if (self::takesToken($source, $field, $operator)) {
            return self::buildSpaceSeparatedTokenCondition($col, $values, $alloc);
        }

        if (MediaInfoDisplayLabels::translates($source, $field) && $operator === 'eq') {
            return self::buildTrackFormatEqualityCondition($source, $alias, $col, $values, $alloc);
        }
        if (MediaInfoDisplayLabels::translates($source, $field) && $operator !== 'is_null' && $operator !== 'is_not_null') {
            return self::buildStoredOrLabelCondition($source, $alias, $col, $operator, $values, $fieldMeta, $alloc);
        }

        return FilterValueConditions::buildColumnCondition($col, $operator, $values, $fieldMeta, $alloc);
    }

    /**
     * A condition on a track's `format` that its stored value or the label the table shows for it
     * meets, so `contains "MP3"` finds a stored "MPEG Audio" of Layer 3 as a style on the cell marks
     * it. An empty value has no label, so the empty checks read the stored value alone.
     *
     * @param string[] $values
     * @param array<string, mixed>|null $fieldMeta
     */
    private static function buildStoredOrLabelCondition(
        string $source,
        string $alias,
        string $col,
        string $operator,
        array $values,
        ?array $fieldMeta,
        SqlPlaceholderAllocator $alloc,
    ): ?SqlFragment {
        $stored = FilterValueConditions::buildColumnCondition($col, $operator, $values, $fieldMeta, $alloc);
        if ($stored === null) {
            return null;
        }
        $shown = self::labelMeetsCondition($source, $alias, $col, $operator, $values, $fieldMeta, $alloc);
        if ($shown === null) {
            return $stored;
        }

        return new SqlFragment('(' . $stored->sql . ' OR ' . $shown->sql . ')', $stored->bindings + $shown->bindings);
    }

    /**
     * The tracks whose label, as {@see MediaInfoDisplayLabels::label()} gives it, meets the rule, or
     * null when no label does. The labels are a fixed few, so each is read here by
     * {@see FilterValueMatch}, which reads a value as SQLite does, and only the stored names that
     * show a label meeting the rule are compared on each track, so `contains "AAC"` costs no more
     * than a LIKE. A track whose label is its stored value is left to the stored condition. Every
     * name is bound.
     *
     * @param string[] $values
     * @param array<string, mixed>|null $fieldMeta
     */
    private static function labelMeetsCondition(
        string $source,
        string $alias,
        string $col,
        string $operator,
        array $values,
        ?array $fieldMeta,
        SqlPlaceholderAllocator $alloc,
    ): ?SqlFragment {
        $rules = MediaInfoDisplayLabels::rules($source);
        $asked = array_values($values);
        $meets = static fn(string $label): bool => FilterValueMatch::matches($operator, $asked, $label, $fieldMeta);
        $profile = FilterColumns::qualifiedColumn($alias, $source, 'format_profile');
        $bindings = [];
        $padding = null;
        $trimmedProfile = static function () use ($profile, $alloc, &$padding, &$bindings): string {
            if ($padding === null) {
                $padding = $alloc->next();
                $bindings[$padding] = [MediaInfoDisplayLabels::PROFILE_PADDING, SQLITE3_TEXT];
            }

            return "TRIM({$profile}, {$padding})";
        };
        $parts = [];
        /** @var array<string, list<string>> $layers the profiles that give each format a label of its own */
        $layers = [];
        foreach ($rules['profiled'] as $rule) {
            $layers[$rule['format']][] = $rule['profile'];
            if (!$meets($rule['label'])) {
                continue;
            }
            [$format, $profileName] = [$alloc->next(), $alloc->next()];
            $bindings += [$format => [$rule['format'], SQLITE3_TEXT], $profileName => [$rule['profile'], SQLITE3_TEXT]];
            $parts[] = "({$col} = {$format} AND {$trimmedProfile()} = {$profileName})";
        }
        foreach ($rules['formats'] as $raw => $label) {
            if (!$meets($label)) {
                continue;
            }
            $format = $alloc->next();
            $bindings[$format] = [(string) $raw, SQLITE3_TEXT];
            if (!isset($layers[$raw])) {
                $parts[] = "{$col} = {$format}";
                continue;
            }
            // A layer's label comes first, so the format's own label shows on a track whose
            // profile names no layer, and on one with no profile, which IN reads as NULL.
            $names = [];
            foreach ($layers[$raw] as $layer) {
                $name = $alloc->next();
                $bindings[$name] = [$layer, SQLITE3_TEXT];
                $names[] = $name;
            }
            $parts[] = "({$col} = {$format} AND COALESCE({$trimmedProfile()} IN (" . implode(', ', $names) . '), 0) = 0)';
        }
        if ($parts === []) {
            return null;
        }

        return new SqlFragment(count($parts) === 1 ? $parts[0] : '(' . implode(' OR ', $parts) . ')', $bindings);
    }

    /**
     * Whether a rule asks for one word of a service kind, such as `HI` in `CM HI`. The statistics'
     * links ask so, and the builder does not offer it.
     */
    public static function takesToken(string $source, string $field, string $operator): bool
    {
        return $operator === 'contains_token' && $field === 'service_kind' && isset(self::FILTER_MULTI_TRACK_MAP[$source]);
    }

    /**
     * Matches complete tokens in a space-separated text column.
     *
     * @param string[] $values
     */
    private static function buildSpaceSeparatedTokenCondition(
        string $col,
        array $values,
        SqlPlaceholderAllocator $alloc,
    ): ?SqlFragment {
        if ($values === []) {
            return null;
        }

        $bindings = [];
        $parts = [];
        foreach ($values as $value) {
            $name = $alloc->next();
            $bindings[$name] = [' ' . trim($value) . ' ', SQLITE3_TEXT];
            $parts[] = "INSTR(' ' || TRIM({$col}) || ' ', {$name}) > 0";
        }

        $sql = count($parts) === 1 ? $parts[0] : '(' . implode(' OR ', $parts) . ')';
        return new SqlFragment($sql, $bindings);
    }

    /**
     * Positive equality on a track's `format`, widened to every raw mediainfo value that
     * displays under the requested name: `= 'SRT'` matches the raw `UTF-8` (Matroska's SRT)
     * and `SubRip` (an external .srt) rows as well.
     *
     * It is not gated on `ui.mediainfo_friendly_labels`. The label is what the user sees in
     * the table, in the stats panel and in a stats click-through link, and a filter that
     * worked only while a display preference was on would be a trap. Nothing is lost with
     * the preference off, because a raw value reverses to itself through
     * {@see MediaInfoDisplayLabels::reverse()}, so an existing filter compiles to the same
     * condition.
     *
     * A rule whose label comes from a layer, such as MP3, compiles to a format and profile
     * pair rather than a bare format match, so filtering MP3 does not sweep in the MP2 and
     * MP1 tracks sharing the format "MPEG Audio". Both sides of the pair are bound rather
     * than interpolated.
     *
     * `neq` reaches here as its positive form inside a `NOT EXISTS` wrapper, which
     * {@see buildMultiTrackRuleCondition()} builds, and that negates the widened set as a whole,
     * which is the wanted meaning. `contains` reads the stored value and the label in
     * {@see buildStoredOrLabelCondition()}. The profile is read without the padding
     * {@see MediaInfoDisplayLabels::label()} leaves out.
     *
     * @param string[] $values
     */
    private static function buildTrackFormatEqualityCondition(
        string $source,
        string $alias,
        string $col,
        array $values,
        SqlPlaceholderAllocator $alloc,
    ): ?SqlFragment {
        /** @var list<string> $formats */
        $formats = [];
        /** @var list<array{format: string, profile: string}> $profiled */
        $profiled = [];

        foreach ($values as $value) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                continue;
            }
            $reverse = MediaInfoDisplayLabels::reverse($source, $trimmed);
            foreach ($reverse['formats'] as $rawFormat) {
                if (!in_array($rawFormat, $formats, true)) {
                    $formats[] = $rawFormat;
                }
            }
            foreach ($reverse['profiled'] as $pair) {
                if (!in_array($pair, $profiled, true)) {
                    $profiled[] = $pair;
                }
            }
        }

        if ($formats === []) {
            return null;
        }

        /** @var list<SqlFragment> $parts */
        $parts = [];

        $inCondition = FilterValueConditions::buildInCondition($col, $formats, false, $alloc);
        if ($inCondition !== null) {
            $parts[] = $inCondition;
        }

        $formatProfile = FilterColumns::qualifiedColumn($alias, $source, 'format_profile');

        foreach ($profiled as $pair) {
            $formatName = $alloc->next();
            $profileName = $alloc->next();
            $padding = $alloc->next();
            $parts[] = new SqlFragment(
                "({$col} = {$formatName} AND TRIM({$formatProfile}, {$padding}) = {$profileName})",
                [
                    $formatName  => [$pair['format'], SQLITE3_TEXT],
                    $profileName => [$pair['profile'], SQLITE3_TEXT],
                    $padding     => [MediaInfoDisplayLabels::PROFILE_PADDING, SQLITE3_TEXT],
                ],
            );
        }

        if (count($parts) === 1) {
            return $parts[0];
        }

        $merged = SqlFragment::merge(' OR ', ...$parts);

        return new SqlFragment('(' . $merged->sql . ')', $merged->bindings);
    }

    /**
     * Combine the rules of one track group, the Same rules on one multi-track source or
     * the positive rules on one track position, into a single EXISTS subquery. All inner
     * conditions are AND-ed, so they must all be true on the same track row.
     *
     * @param array<int, array<string, mixed>> $rules
     */
    public static function buildMultiTrackGroupCondition(
        string $source,
        array $rules,
        SqlPlaceholderAllocator $alloc,
        int|string|null $position = null,
    ): SqlFragment {
        return self::multiTrackGroupPredicate($source, $rules, $alloc, $position)->existsFragment();
    }

    /**
     * The No track rules on one multi-track source as one NOT EXISTS, so a file matches when
     * none of its tracks satisfies all of them, a file without such tracks included. A negated
     * rule in the group is a test on that row in which a NULL value counts as a mismatch, as in
     * a Same group, so `Forced ≠ Yes` holds on a track whose Forced value is empty.
     *
     * @param array<int, array<string, mixed>> $rules
     */
    public static function buildNoTrackGroupCondition(string $source, array $rules, SqlPlaceholderAllocator $alloc): SqlFragment
    {
        $exists = self::multiTrackGroupPredicate($source, $rules, $alloc)->existsFragment();

        return new SqlFragment('NOT ' . $exists->sql, $exists->bindings);
    }

    /**
     * The same group in the child-scoped form. Every rule in it must hold on the SAME track
     * row, which the key set preserves: one row of the track table satisfying all of them
     * yields that row's `media_file_id`. A position narrows the candidate rows to the one
     * track at that position. A negated rule, which only a Same group holds, is a test on
     * that row in which a NULL value counts as a mismatch, as on a position. A rule that compiles
     * to nothing matches no row.
     *
     * @param array<int, array<string, mixed>> $rules
     */
    public static function multiTrackGroupPredicate(
        string $source,
        array $rules,
        SqlPlaceholderAllocator $alloc,
        int|string|null $position = null,
    ): ChildScopedPredicate {
        $trackInfo = self::FILTER_MULTI_TRACK_MAP[$source];
        $table = $trackInfo['table'];
        $a = $trackInfo['alias'];
        $allowed = MediaTableMetadata::allowedFilterFields();
        /** @var list<SqlFragment> $innerConds */
        $innerConds = [];

        foreach ($rules as $rule) {
            $field = Cast::toString($rule['field'] ?? '');
            $operator = Cast::toString($rule['operator'] ?? '');
            $values = array_values(array_filter(
                array_map(fn(mixed $v): string => Cast::toString($v), (array) ($rule['values'] ?? [])),
                static fn(string $v): bool => $v !== '',
            ));

            if (!isset($allowed[$source]) || !in_array($field, $allowed[$source], true)) {
                $innerConds[] = SqlFragment::raw('1 = 0');
                continue;
            }
            if ($source === 'video' && $field === 'resolution') {
                $innerConds[] = SqlFragment::raw(self::resolutionMatchSql($a, $operator, $values) ?? '1 = 0');
                continue;
            }

            $col = FilterColumns::qualifiedColumn($a, $source, $field);
            $fieldMeta = FilterValueConditions::resolveFilterFieldMeta($source, $field);
            $cond = self::buildMultiTrackFieldCondition($source, $a, $field, $col, FilterValueConditions::positiveOperator($operator), $values, $fieldMeta, $alloc);
            if ($cond === null) {
                $innerConds[] = SqlFragment::raw('1 = 0');
                continue;
            }
            $innerConds[] = FilterValueConditions::isNegativeOperator($operator)
                ? new SqlFragment("NOT COALESCE(({$cond->sql}), 0)", $cond->bindings)
                : $cond;
        }

        if ($innerConds === []) {
            $innerConds[] = SqlFragment::raw('1 = 0');
        }
        if ($position !== null) {
            $innerConds[] = SqlFragment::raw(self::positionSql($source, $a, $position));
        }
        $scope = MediaColumnReferenceCatalog::trackRowCondition($source, $a);
        if ($scope !== '') {
            $innerConds[] = SqlFragment::raw(substr($scope, strlen(' AND ')));
        }
        $combined = SqlFragment::merge(' AND ', ...$innerConds);

        return new ChildScopedPredicate('id', $a . '.media_file_id', $table . ' ' . $a, '', $combined->sql, $combined->bindings);
    }

    /**
     * Builds a filter condition for the derived video.resolution column: a file matches a label
     * when one of its video streams has that label by {@see VideoResolution}, the rule the column
     * shows, and a negated label when none has.
     *
     * Every label is a {@see VideoResolution::LABELS} value, digits and ASCII letters, so the
     * condition carries no bound parameters and returns a raw {@see SqlFragment}. A value that is
     * no label is dropped. A position pins every operator to that one track, as on the other
     * track fields.
     *
     * @param string[] $values
     */
    public static function buildVideoResolutionFilterCondition(string $operator, array $values, int|string|null $position = null): ?SqlFragment
    {
        ['table' => $table, 'alias' => $a] = self::FILTER_MULTI_TRACK_MAP['video'];
        $scope = MediaColumnReferenceCatalog::trackRowCondition('video', $a);

        if ($position !== null) {
            $match = self::resolutionMatchSql($a, $operator, $values);
            if ($match === null) {
                return null;
            }
            $positionSql = self::positionSql('video', $a, $position);

            return SqlFragment::raw("EXISTS (SELECT 1 FROM {$table} {$a} WHERE {$a}.media_file_id = mf.id{$scope} AND {$positionSql} AND {$match})");
        }

        if ($operator === 'is_null') {
            return SqlFragment::raw("NOT EXISTS (SELECT 1 FROM {$table} {$a} WHERE {$a}.media_file_id = mf.id{$scope} AND ({$a}.width IS NOT NULL OR {$a}.height IS NOT NULL))");
        }
        if ($operator === 'is_not_null') {
            return SqlFragment::raw("EXISTS (SELECT 1 FROM {$table} {$a} WHERE {$a}.media_file_id = mf.id{$scope} AND ({$a}.width IS NOT NULL OR {$a}.height IS NOT NULL))");
        }

        $labelCond = self::resolutionLabelInSql($a, $values);
        if ($labelCond === null) {
            return null;
        }

        $exists = "EXISTS (SELECT 1 FROM {$table} {$a} WHERE {$a}.media_file_id = mf.id{$scope} AND {$labelCond})";

        return SqlFragment::raw(($operator === 'neq') ? "NOT {$exists}" : $exists);
    }

    /**
     * The resolution rule as a test on one track row, as a position and a Same group read
     * it. The null tests ask whether that track has dimensions, and a negated label matches
     * that track when it carries another label or none.
     *
     * @param string[] $values
     */
    private static function resolutionMatchSql(string $a, string $operator, array $values): ?string
    {
        $hasDimensions = "({$a}.width IS NOT NULL OR {$a}.height IS NOT NULL)";
        if ($operator === 'is_null' || $operator === 'is_not_null') {
            return $operator === 'is_null' ? "NOT {$hasDimensions}" : $hasDimensions;
        }
        $labelCond = self::resolutionLabelInSql($a, $values);
        if ($labelCond === null) {
            return null;
        }

        return $operator === 'neq' ? "NOT COALESCE({$labelCond}, 0)" : $labelCond;
    }

    /**
     * The test that a track's label is one of the labels in `$values`, or null when none of them
     * is a label.
     *
     * @param string[] $values
     */
    private static function resolutionLabelInSql(string $a, array $values): ?string
    {
        $labels = array_values(array_intersect(VideoResolution::LABELS, $values));
        if ($labels === []) {
            return null;
        }
        $label = VideoResolution::labelSql(
            FilterColumns::qualifiedColumn($a, 'video', 'width'),
            FilterColumns::qualifiedColumn($a, 'video', 'height'),
            FilterColumns::qualifiedColumn($a, 'video', 'frame_rate'),
        );

        return "({$label}) IN ('" . implode("', '", $labels) . "')";
    }
}
