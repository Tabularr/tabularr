<?php

declare(strict_types=1);

use App\Core\Utils\PathNormalizer;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleRegexProfile;

/**
 * What the SubCleaner ad profile does to a line, and which pattern decided it.
 *
 *     php tools/subcleaner-score.php "Gdje su titlovi za ovaj film?"
 *     php tools/subcleaner-score.php --file=path/to/Show.hr.srt
 *     php tools/subcleaner-score.php --dir=var/local/subtitle-corpus/dirty --edges=4
 *     php tools/subcleaner-score.php --profile=var/local/edited.php -
 *
 * This is the feedback loop for editing the shipped profile, `SubtitleCleanerRegex.php` in
 * `src/MediaProcessing/Subtitles/Cleaning/`. It prints each cue's score, the verdict the app
 * would reach, and the section and key of every pattern that fired, so a false positive names
 * the line that has to change.
 *
 * Positional arguments are cues, judged one at a time. `-` reads cues from standard input,
 * one per line, with a blank line separating a cue that spans two lines. `--file` reads a
 * real subtitle and judges the whole thing in order, which is the only way to see the
 * neighbor rule and the opening grace apply. `--dir` judges every subtitle under a folder
 * that way and ends with a count for the whole folder. A cue given as an argument is judged
 * in a document of its own, so the answer is about its text and nothing else.
 *
 * Options:
 *     --profile=PATH   score against this profile instead of the shipped one
 *     --threshold=N    points that delete a line (default 3)
 *     --gap=S          ad-block gap in seconds (default 1.0)
 *     --grace=S        opening grace in seconds (default 2.0)
 *     --ext=srt|ass    how to prepare cue text (default srt, or the file's own extension)
 *     --all            print clean cues too
 *     --edges=N        also print the first and last N cues of each file, where a missed ad sits
 *
 * Exit codes: 0 nothing would be deleted, 1 something would be, 2 the tool could not do
 * its job. A regex edit can therefore be checked from a script.
 *
 * The scoring lives in tools/subcleaner-scoring.php so `SubcleanerScoringTest` reads the
 * code this script runs.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/subcleaner-scoring.php';

exit(subcleaner_score_main(array_slice($argv, 1)));

/**
 * Runs the report and prints it.
 *
 * @param list<string> $args
 */
function subcleaner_score_main(array $args): int
{
    $root = dirname(__DIR__);

    if ($args === [] || in_array($args[0], ['-h', '--help', 'help'], true)) {
        fwrite(STDOUT, subcleaner_score_usage());

        return $args === [] ? 2 : 0;
    }

    $profilePath = $root . '/' . SubtitleRegexProfile::SHIPPED;
    $file = null;
    $folder = null;
    $edges = 0;
    $extension = 'srt';
    $showAll = false;
    $threshold = SubtitleCleaningOptions::DEFAULT_PURGE_THRESHOLD;
    $gap = SubtitleCleaningOptions::DEFAULT_AD_BLOCK_GAP_SECONDS;
    $grace = SubtitleCleaningOptions::DEFAULT_OPENING_GRACE_SECONDS;
    $cueTexts = [];

    foreach ($args as $arg) {
        if ($arg === '-') {
            $cueTexts = array_merge($cueTexts, subcleaner_score_read_stdin());
            continue;
        }
        if (str_starts_with($arg, '--profile=')) {
            $profilePath = substr($arg, 10);
            continue;
        }
        if (str_starts_with($arg, '--file=')) {
            $file = substr($arg, 7);
            continue;
        }
        if (str_starts_with($arg, '--dir=')) {
            $folder = substr($arg, 6);
            continue;
        }
        if (str_starts_with($arg, '--edges=')) {
            $edges = max(0, (int) substr($arg, 8));
            continue;
        }
        if (str_starts_with($arg, '--ext=')) {
            $extension = strtolower(substr($arg, 6));
            continue;
        }
        if (str_starts_with($arg, '--threshold=')) {
            $threshold = (int) substr($arg, 12);
            continue;
        }
        if (str_starts_with($arg, '--gap=')) {
            $gap = (float) substr($arg, 6);
            continue;
        }
        if (str_starts_with($arg, '--grace=')) {
            $grace = (float) substr($arg, 8);
            continue;
        }
        if ($arg === '--all') {
            $showAll = true;
            continue;
        }
        if (str_starts_with($arg, '--')) {
            fwrite(STDERR, 'subcleaner-score: no such option "' . $arg . '".' . PHP_EOL);

            return 2;
        }

        $cueTexts[] = $arg;
    }

    $options = new SubtitleCleaningOptions($threshold, $gap, $grace);

    if ($folder !== null && ($file !== null || $cueTexts !== [])) {
        fwrite(STDERR, 'subcleaner-score: --dir scores a folder, so it takes no --file and no cues.' . PHP_EOL);

        return 2;
    }

    try {
        $scoring = SubcleanerScoring::fromProfile($profilePath);

        if ($folder !== null) {
            $found = SubcleanerScoring::subtitlesIn($folder);
            fwrite(STDOUT, subcleaner_score_header($scoring, $profilePath, $root, null, $options));

            return subcleaner_score_folder($scoring, $folder, $found, $options, $showAll, $edges);
        }

        if ($file !== null) {
            $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            $cues = SubcleanerScoring::readSubtitle($file);

            if ($cues === []) {
                fwrite(STDERR, 'subcleaner-score: nothing to score.' . PHP_EOL);

                return 2;
            }

            $report = $scoring->judge($cues, $extension, $options);
        } else {
            if ($cueTexts === []) {
                fwrite(STDERR, 'subcleaner-score: nothing to score.' . PHP_EOL);

                return 2;
            }

            // Each cue is judged in a document of its own, on its own text. The neighbor
            // rule and the opening grace need a real run of cues, which is what --file
            // gives them. Ten seconds keeps the grace out of it.
            $report = [];
            foreach ($cueTexts as $index => $text) {
                $one = $scoring->judge(
                    [['text' => $text, 'start' => 10.0, 'end' => 12.0]],
                    $extension,
                    $options,
                );
                $line = $one[0];
                $line['number'] = $index + 1;
                $report[] = $line;
            }
        }
    } catch (RuntimeException $e) {
        fwrite(STDERR, 'subcleaner-score: ' . $e->getMessage() . PHP_EOL);

        return 2;
    }

    fwrite(STDOUT, subcleaner_score_header($scoring, $profilePath, $root, $file, $options));
    fwrite(STDOUT, subcleaner_score_body(SubcleanerScoring::shown($report, $showAll, $edges), $file !== null));

    $deleted = 0;
    foreach ($report as $line) {
        if ($line['verdict'] === 'DELETE') {
            $deleted++;
        }
    }

    fwrite(STDOUT, PHP_EOL . $deleted . ' of ' . count($report) . ' cues would be deleted.' . PHP_EOL);

    return $deleted === 0 ? 0 : 1;
}

function subcleaner_score_usage(): string
{
    return <<<'TEXT'
    usage: php tools/subcleaner-score.php [options] "<cue>" ...
           php tools/subcleaner-score.php [options] --file=<subtitle.srt>
           php tools/subcleaner-score.php [options] --dir=<folder>
           php tools/subcleaner-score.php [options] -          (cues on stdin)

      --profile=PATH   score against this profile instead of the shipped one
      --threshold=N    points that delete a line (default 3)
      --gap=S          ad-block gap in seconds (default 1.0)
      --grace=S        opening grace in seconds (default 2.0)
      --ext=srt|ass    how to prepare cue text (default srt)
      --all            print clean cues too
      --edges=N        also print the first and last N cues of each file

    Exit code 1 means at least one cue would be deleted.

    TEXT;
}

/**
 * The run's settings, and what the language gate would say about a file.
 */
function subcleaner_score_header(
    SubcleanerScoring       $scoring,
    string                  $profilePath,
    string                  $root,
    ?string                 $file,
    SubtitleCleaningOptions $options,
): string {
    $counts = $scoring->patternCounts();
    $total = array_sum($counts);
    $shown = str_starts_with($profilePath, $root)
        ? ltrim(substr($profilePath, strlen($root)), '/\\')
        : $profilePath;

    $header = 'profile   ' . $shown . ' (' . $total . ' patterns: ';
    $parts = [];
    foreach ($counts as $section => $count) {
        $parts[] = strtolower(str_replace('_REGEX', '', $section)) . ' ' . $count;
    }
    $header .= implode(', ', $parts) . ')' . PHP_EOL;
    $header .= 'settings  threshold ' . $options->purgeThreshold
        . ', gap ' . $options->adBlockGapSeconds . 's'
        . ', grace ' . $options->openingGraceSeconds . 's' . PHP_EOL;

    if ($file !== null) {
        $language = SubcleanerScoring::languageOf(basename($file));
        $header .= 'subtitle  ' . basename($file) . ' -- ';
        $header .= match (true) {
            $language === null => 'no recognized language in the name, so the default und selection includes it',
            $language === 'EN' => 'English, so the default language selection includes it',
            default            => SubcleanerScoring::languageName($language)
                . ', so the default language selection skips this file unless its language is included or Languages to clean is blank',
        };
        $header .= PHP_EOL;
    }

    return $header . PHP_EOL;
}

/**
 * Judges every subtitle of a folder in turn and prints each one's cues, then the counts for
 * the whole folder. A file that cannot be read is listed at the end rather than stopping the run.
 *
 * @param array{subtitles: list<string>, skipped: list<string>} $found
 */
function subcleaner_score_folder(
    SubcleanerScoring       $scoring,
    string                  $folder,
    array                   $found,
    SubtitleCleaningOptions $options,
    bool                    $showAll,
    int                     $edges,
): int {
    $prefix = PathNormalizer::normalize($folder) . '/';
    $relative = static function (string $path) use ($prefix): string {
        $path = PathNormalizer::normalize($path);

        return str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path;
    };

    $files = 0;
    $cueCount = 0;
    $counts = ['DELETE' => 0, 'warn' => 0, 'allow' => 0];
    $filesWith = ['DELETE' => 0, 'warn' => 0, 'allow' => 0];
    $unreadable = [];

    foreach ($found['subtitles'] as $path) {
        try {
            $cues = SubcleanerScoring::readSubtitle($path);
        } catch (RuntimeException $e) {
            $unreadable[] = $relative($path) . ': ' . $e->getMessage();
            continue;
        }
        if ($cues === []) {
            $unreadable[] = $relative($path) . ': no cues';
            continue;
        }

        $report = $scoring->judge($cues, strtolower(pathinfo($path, PATHINFO_EXTENSION)), $options);
        $files++;
        $cueCount += count($report);
        foreach (array_keys($counts) as $verdict) {
            $matching = count(array_filter($report, static fn(array $line): bool => $line['verdict'] === $verdict));
            $counts[$verdict] += $matching;
            $filesWith[$verdict] += $matching > 0 ? 1 : 0;
        }

        $shown = SubcleanerScoring::shown($report, $showAll, $edges);
        if ($shown !== []) {
            fwrite(STDOUT, '== ' . $relative($path) . ' (' . count($report) . ' cues)' . PHP_EOL);
            fwrite(STDOUT, subcleaner_score_body($shown, true) . PHP_EOL);
        }
    }

    fwrite(STDOUT, sprintf(
        'folder    %s: %d subtitles, %s cues' . PHP_EOL
        . '          %d deleted in %d files, %d warned in %d files, %d on the keep list in %d files' . PHP_EOL,
        $folder,
        $files,
        number_format($cueCount),
        $counts['DELETE'],
        $filesWith['DELETE'],
        $counts['warn'],
        $filesWith['warn'],
        $counts['allow'],
        $filesWith['allow'],
    ));
    if ($found['skipped'] !== []) {
        fwrite(STDOUT, 'skipped   ' . count($found['skipped']) . ' files the cleaner has no reader for, or macOS ._ files' . PHP_EOL);
    }
    if ($unreadable !== []) {
        fwrite(STDOUT, 'unread    ' . count($unreadable) . ' subtitles:' . PHP_EOL);
        foreach ($unreadable as $reason) {
            fwrite(STDOUT, '          ' . $reason . PHP_EOL);
        }
    }

    return $counts['DELETE'] === 0 ? 0 : 1;
}

/**
 * One block per cue: the verdict, the score, the text, then what matched. The start
 * time is printed for a real subtitle, where the cue has one of its own.
 *
 * @param list<array{
 *     number: int,
 *     text: string,
 *     start: float,
 *     score: int,
 *     verdict: string,
 *     attribution: array<string, array<string, list<string>>>,
 *     disagreement: string|null,
 * }> $report
 */
function subcleaner_score_body(array $report, bool $showTimes): string
{
    $out = '';
    foreach ($report as $line) {
        $out .= sprintf(
            '%-6s %4s  #%-4d %s%s' . PHP_EOL,
            $line['verdict'],
            (string) $line['score'],
            $line['number'],
            $showTimes ? str_pad(number_format($line['start'], 1) . 's', 9, ' ', STR_PAD_LEFT) . '  ' : '',
            str_replace("\n", ' / ', $line['text']),
        );

        $matched = false;
        foreach ($line['attribution'] as $section => $matches) {
            foreach ($matches as $text => $keys) {
                $matched = true;
                $out .= sprintf(
                    '           %-18s "%s"  <- %s' . PHP_EOL,
                    strtolower(str_replace('_REGEX', '', $section)),
                    $text,
                    implode(', ', array_unique($keys)),
                );
            }
        }

        if (!$matched && $line['verdict'] === 'DELETE') {
            $out .= '           nothing of its own: deleted for sitting beside a deleted cue' . PHP_EOL;
        }

        if ($line['disagreement'] !== null) {
            $out .= '           NOTE: ' . $line['disagreement'] . PHP_EOL;
        }
    }

    return $out;
}

/**
 * Cues from standard input, one per line, with a blank line separating a two-line cue.
 *
 * @return list<string>
 */
function subcleaner_score_read_stdin(): array
{
    $raw = stream_get_contents(STDIN);
    if ($raw === false || trim($raw) === '') {
        return [];
    }

    $cues = [];
    foreach (preg_split('/\R{2,}/', str_replace("\r\n", "\n", $raw)) ?: [] as $block) {
        $block = trim($block, "\n");
        if (trim($block) === '') {
            continue;
        }
        $cues[] = $block;
    }

    return $cues;
}
