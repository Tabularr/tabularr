<?php

declare(strict_types=1);

/**
 * Writes the tables of the manual's MediaInfo fields page from the column catalog and a dated
 * measurement of the Misc and Extra keys a real library holds.
 *
 * The page's written part ends at its first track kind heading, and everything from there is
 * generated. `MediaInfoFieldReferenceTest` builds the page in memory and compares it, so a
 * catalog change fails the build until this runs. The Misc keys cannot come from code, since
 * MediaInfo reports what each file carries. `--measure` reads them from a local database copy,
 * opened immutable so nothing is written or locked, into `site/data/mediainfo-misc-keys.json`
 * with the date, each file and track count divided by five. The page names no date, because a
 * reader takes one for an internal note, and every count is rounded, so neither file describes
 * the library measured. It never reads a server's database over a network mount.
 *
 *     php tools/export-mediainfo-field-reference.php
 *     php tools/export-mediainfo-field-reference.php --measure=/path/to/tabularr.db
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Connections\Registry\ConnectionTypes;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\MediaInfo\Parsing\MediaInfoFieldNames;
use App\MediaInfo\Parsing\MediaInfoJsonParser;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;

/** The page, from the repository root. */
const MEDIAINFO_REFERENCE_PAGE = 'site/content/manual/reference/mediainfo-fields.md';

/** The measurement, from the repository root. */
const MEDIAINFO_REFERENCE_MEASUREMENT = 'site/data/mediainfo-misc-keys.json';

/** The committed measurement holds each file and track count divided by this. */
const MEDIAINFO_REFERENCE_SCALE = 5;

/** A Misc or Extra key on fewer tracks than this is counted and not listed. */
const MEDIAINFO_REFERENCE_MIN_TRACKS = 10;

/**
 * Each track kind by its group, with the source name the builders show and the track type a
 * task condition names. The builders call `text` Subtitle, as `SOURCE_MENU_LABELS` in
 * `web/assets/js/app/source-options.js` says, and MediaInfo calls it Text.
 */
const MEDIAINFO_REFERENCE_KINDS = [
    'general' => ['source' => 'General', 'type' => 'General'],
    'video'   => ['source' => 'Video', 'type' => 'Video'],
    'audio'   => ['source' => 'Audio', 'type' => 'Audio'],
    'text'    => ['source' => 'Subtitle', 'type' => 'Text'],
];

/**
 * The page as it should read: its written part, then the generated tables.
 */
function mediainfo_reference_page(string $repository): string
{
    $page = (string) file_get_contents($repository . '/' . MEDIAINFO_REFERENCE_PAGE);
    $written = mediainfo_reference_written_part($page);

    return $written . mediainfo_reference_tables(mediainfo_reference_measurement($repository));
}

/** Everything before the first track kind heading, which ends the written part. */
function mediainfo_reference_written_part(string $page): string
{
    $boundary = "\n## " . MEDIAINFO_REFERENCE_KINDS['general']['source'] . "\n";
    $at = strpos($page, $boundary);

    return $at === false ? rtrim($page, "\n") . "\n" : substr($page, 0, $at + 1);
}

/**
 * The committed measurement.
 *
 * @return array{measured_on: string, files: int, kinds: array<string, array{tracks: int, misc: array<string, int>, extra: array<string, int>, extra_names: int}>}
 */
function mediainfo_reference_measurement(string $repository): array
{
    $file = $repository . '/' . MEDIAINFO_REFERENCE_MEASUREMENT;
    $decoded = json_decode((string) file_get_contents($file), true);
    if (!is_array($decoded)) {
        throw new RuntimeException($file . ' is not a measurement. Run the tool with --measure.');
    }

    /** @var array{measured_on: string, files: int, kinds: array<string, array{tracks: int, misc: array<string, int>, extra: array<string, int>, extra_names: int}>} $decoded */
    return $decoded;
}

/**
 * Opens a database copy so that nothing is written or locked anywhere.
 *
 * A plain read-only open of a WAL database still creates its `-shm` and `-wal` files and
 * takes the WAL locks, which over a network mount can corrupt a database another machine is
 * writing. An immutable open reads the file alone. It skips a journal, so a copy whose
 * `-wal` or `-journal` holds pages is refused until the app checkpoints it.
 */
function mediainfo_reference_open(string $database): PDO
{
    if (!is_file($database)) {
        throw new RuntimeException($database . ' is not a database file.');
    }
    foreach (['-wal', '-journal'] as $suffix) {
        if (is_file($database . $suffix) && filesize($database . $suffix) > 0) {
            throw new RuntimeException($database . $suffix . ' holds changes the measure would skip. Close the app on that copy, or measure a copy made with VACUUM INTO.');
        }
    }
    $path = str_replace(['%', '?', '#'], ['%25', '%3F', '%23'], str_replace('\\', '/', $database));

    return new Pdo\Sqlite('sqlite:file:' . $path . '?mode=ro&immutable=1', null, null, [
        PDO::ATTR_ERRMODE          => PDO::ERRMODE_EXCEPTION,
        Pdo\Sqlite::ATTR_OPEN_FLAGS => Pdo\Sqlite::OPEN_READONLY,
    ]);
}

/**
 * Counts the tracks holding each Misc and Extra key in a database copy. The General Extra
 * document holds a file's free tags, so only how many names it holds is kept. A key that
 * starts with `_` is the app's own marker and is left out. So is a Misc key that now has a
 * column or that the parser drops, since a row read before that change still holds it. Each file
 * and track count is divided by $scale, and every count is rounded.
 *
 * @return array{measured_on: string, files: int, kinds: array<string, array{tracks: int, misc: array<string, int>, extra: array<string, int>, extra_names: int}>}
 */
function mediainfo_reference_measure(string $database, string $date, int $scale = 1): array
{
    $pdo = mediainfo_reference_open($database);
    $count = static fn(string $sql): int => mediainfo_reference_scaled((int) $pdo->query($sql)->fetchColumn(), $scale);
    $keys = static function (string $table, string $column) use ($pdo, $scale): array {
        $sql = "SELECT j.key, COUNT(*) FROM {$table}, json_each({$table}.{$column}) j"
            . " WHERE json_valid({$table}.{$column}) AND json_type({$table}.{$column}) = 'object'"
            . " AND substr(j.key, 1, 1) <> '_' GROUP BY j.key ORDER BY COUNT(*) DESC, j.key";
        $out = [];
        foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_NUM) as [$key, $tracks]) {
            $out[(string) $key] = mediainfo_reference_scaled((int) $tracks, $scale);
        }

        return $out;
    };

    $kinds = [];
    foreach (array_keys(MEDIAINFO_REFERENCE_KINDS) as $group) {
        $table = 'mediainfo_' . $group . '_tracks';
        $extra = $keys($table, 'extra_json');
        $settled = [...array_keys(MediaInfoFieldNames::forGroup($group)), ...MediaInfoJsonParser::IGNORE_MISC_FIELDS];
        $kinds[$group] = [
            'tracks'      => $count("SELECT COUNT(*) FROM {$table}"),
            'misc'        => array_diff_key($keys($table, 'misc_json'), array_flip($settled)),
            'extra'       => $group === 'general' ? [] : $extra,
            'extra_names' => mediainfo_reference_rounded(count($extra)),
        ];
    }

    return ['measured_on' => $date, 'files' => $count('SELECT COUNT(*) FROM media_files'), 'kinds' => $kinds];
}

/** A measured count divided by $scale, then rounded to two digits. */
function mediainfo_reference_scaled(int $count, int $scale): int
{
    return mediainfo_reference_rounded((int) round($count / $scale));
}

/** A count to two digits, such as 144,000, which still shows how common a key is. */
function mediainfo_reference_rounded(int $count): int
{
    return (int) round($count, 2 - strlen((string) $count));
}

/**
 * The generated tables: each track kind's fields, then the Misc and Extra keys it holds.
 *
 * @param array{measured_on: string, files: int, kinds: array<string, array{tracks: int, misc: array<string, int>, extra: array<string, int>, extra_names: int}>} $measurement
 */
function mediainfo_reference_tables(array $measurement): string
{
    $columns = MediaColumnReferenceCatalog::columns();
    $groupColumns = MediaColumnReferenceCatalog::groupColumns();
    $filters = MediaTableMetadata::filterFields();
    $sections = [];

    foreach (MEDIAINFO_REFERENCE_KINDS as $group => $kind) {
        $names = MediaInfoFieldNames::forGroup($group);
        $rows = [];
        $fields = [...$groupColumns[$group], ...array_values(array_diff($names, $groupColumns[$group]))];
        foreach ($fields as $field) {
            $key = $group . '.' . $field;
            $isColumn = isset($columns[$key]);
            $label = mediainfo_reference_label($columns, $group, $field);
            $filter = $filters[$key] ?? null;
            $mediaInfoKey = MediaInfoFieldNames::keyFor($group, $field);
            $condition = match (true) {
                $mediaInfoKey !== null                => '`' . $kind['type'] . '.' . $mediaInfoKey . '`',
                $field === 'extra' || $field === 'misc' => 'Each key, by its name',
                default                                => 'No',
            };
            $rows[] = sprintf(
                '| %s | %s | %s | %s | %s |',
                mediainfo_reference_cell($label),
                $isColumn ? '`' . $key . '`' : 'None',
                $isColumn ? 'Yes' : 'No, stored only',
                $filter === null ? 'No' : (($filter['json_blob'] ?? false) === true ? 'Text search' : 'Yes'),
                $condition,
            );
        }

        $section = '## ' . $kind['source'] . "\n\n"
            . mediainfo_reference_kind_lede($group, $kind) . "\n\n"
            . "| Field | Key | Column | *Media Table* filter | Task condition |\n"
            . "|---|---|---|---|---|\n"
            . implode("\n", $rows) . "\n";

        $measured = $measurement['kinds'][$group];
        $section .= "\n" . mediainfo_reference_key_table('Misc', $kind, $measured['misc'], $measured['tracks'], $measurement);
        if ($group === 'general') {
            $section .= "\n### Extra on General\n\n"
                . sprintf(
                    'The General Extra document holds the file\'s own tags, such as an encoder\'s note or a music file\'s credits, %s different names in the measured library. The music tags among them also fill the *Music Tags* source.',
                    number_format($measured['extra_names']),
                ) . "\n";
        } else {
            $section .= "\n" . mediainfo_reference_key_table('Extra', $kind, $measured['extra'], $measured['tracks'], $measurement);
        }
        $sections[] = $section;
    }

    return implode("\n", $sections);
}

/**
 * The sentence under a track kind's heading.
 *
 * @param array{source: string, type: string} $kind
 */
function mediainfo_reference_kind_lede(string $group, array $kind): string
{
    $what = match ($group) {
        'general' => 'The file as a whole, one row per file. MediaInfo calls it the General track, and the *Media Table* lists its fields under *Container*',
        'video'   => 'Each video track, one row per track',
        'audio'   => 'Each audio track, one row per track',
        default   => 'Each subtitle track, one row per track',
    };
    $type = $kind['type'] === $kind['source']
        ? ''
        : sprintf(' A task condition names these tracks `%s`, as MediaInfo does.', $kind['type']);

    return $what . '.' . $type;
}

/**
 * A `###` section listing the keys of one document on one track kind, with how many tracks
 * held each when it was measured.
 *
 * @param array{source: string, type: string} $kind
 * @param array<string, int> $keys
 * @param array{measured_on: string, files: int, kinds: array<string, mixed>} $measurement
 */
function mediainfo_reference_key_table(string $document, array $kind, array $keys, int $tracks, array $measurement): string
{
    $listed = array_filter($keys, static fn(int $count): bool => $count >= MEDIAINFO_REFERENCE_MIN_TRACKS);
    $lede = sprintf(
        'In a measured library of %s files, the %s %s tracks held %s different %s keys. The %s on at least %d tracks are listed.',
        number_format($measurement['files']),
        number_format($tracks),
        $kind['source'] === 'General' ? 'General' : strtolower($kind['source']),
        number_format(count($keys)),
        $document,
        count($listed) === count($keys) ? 'keys' : number_format(count($listed)),
        MEDIAINFO_REFERENCE_MIN_TRACKS,
    );
    $rows = [];
    foreach ($listed as $key => $count) {
        $rows[] = sprintf('| `%s` | %s |', $key, number_format($count));
    }

    return '### ' . $document . ' on ' . $kind['source'] . "\n\n" . $lede . "\n\n"
        . "| Key | Tracks |\n|---|---|\n"
        . implode("\n", $rows) . "\n";
}

/**
 * A field's label as the builders show it. A stored field that is no column here takes the
 * label the same field has on another track kind, such as Unique ID.
 *
 * @param array<string, array<string, mixed>> $columns
 */
function mediainfo_reference_label(array $columns, string $group, string $field): string
{
    foreach ([$group, ...array_keys(MEDIAINFO_REFERENCE_KINDS)] as $candidate) {
        $label = $columns[$candidate . '.' . $field]['label'] ?? null;
        if (is_string($label)) {
            return $label;
        }
    }

    return ucwords(str_replace('_', ' ', $field));
}

/** A table cell's text, with its pipes escaped. */
function mediainfo_reference_cell(string $text): string
{
    return str_replace('|', '\\|', $text);
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    ConnectionTypes::install(ConnectionsDefinitions::MODULES);
    $repository = dirname(__DIR__);
    $options = getopt('', ['measure:', 'date:']);
    $database = $options['measure'] ?? null;
    if (is_string($database)) {
        $date = is_string($options['date'] ?? null) ? $options['date'] : gmdate('Y-m-d');
        $json = json_encode(mediainfo_reference_measure($database, $date, MEDIAINFO_REFERENCE_SCALE), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        file_put_contents($repository . '/' . MEDIAINFO_REFERENCE_MEASUREMENT, $json);
        fwrite(STDOUT, 'Wrote ' . MEDIAINFO_REFERENCE_MEASUREMENT . "\n");
    }
    file_put_contents($repository . '/' . MEDIAINFO_REFERENCE_PAGE, mediainfo_reference_page($repository));
    fwrite(STDOUT, 'Wrote ' . MEDIAINFO_REFERENCE_PAGE . "\n");
}
