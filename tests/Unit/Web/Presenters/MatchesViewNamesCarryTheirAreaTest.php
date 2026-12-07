<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\CompareSide;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\MatchesArea;
use App\Web\Presenters\MatchesViewName;
use App\Web\Presenters\ReviewMatchesQuery;
use PHPUnit\Framework\TestCase;

/**
 * A view of Metadata Matches named anywhere outside the Matches list carries its area's short name
 * and a colon, such as "Title: Missing TVDB", because a term such as No Match names a view in two
 * areas and reads as nothing alone. This test reads every string the views, presenters, services,
 * controllers, and scripts write, and fails on a view's name without its area, so a sentence, a
 * button, a tooltip, or a notice that names a view says where it is. CODING_STANDARDS "Prose — text
 * the user reads" states the rule.
 *
 * A term that is also an everyday word or another control's name, such as Hidden, Moved, Matched,
 * and Set in Plex, is left out, because the test could not tell the view from the word.
 */
final class MatchesViewNamesCarryTheirAreaTest extends TestCase
{
    private const string REPOSITORY = __DIR__ . '/../../../..';

    /** The folders whose strings a person reads. */
    private const array FOLDERS = ['src/Web/Views', 'src/Web/Presenters', 'src/Web/Services', 'src/Web/Controllers', 'web/assets/js/app'];

    /**
     * The files that hold the list's own names, and the files that name a state rather than a view,
     * each with why.
     */
    private const array ALLOWED = [
        'src/Web/Presenters/MatchesViewName.php'   => 'It defines every name and the legend.',
        'src/Web/Presenters/EpisodeOrderGroup.php' => 'Its label() is the name of each group of Episode Matching in the list.',
        'src/Web/Presenters/ReviewMatchRow.php'    => 'Its states are the badge a row of a Missing view shows, the state of one title on one provider.',
        'src/Web/Views/partials/provider-match-block.php' => 'Its badges are the state of one title on one provider in the media panel.',
        'src/Web/Presenters/EpisodeCompareRow.php' => 'Its states are how sure the match of one file in Compare Episodes is.',
    ];

    public function testNoViewIsNamedWithoutItsArea(): void
    {
        self::assertSame([], self::bareNames(self::REPOSITORY));
    }

    /** The check finds a bare name and lets a name with its area pass. */
    public function testTheCheckTellsABareNameFromANamedOne(): void
    {
        $root = sys_get_temp_dir() . '/matches-view-names-' . getmypid();
        @mkdir($root . '/src/Web/Views', 0o777, true);
        file_put_contents($root . '/src/Web/Views/a.php', "<?php\n// Potential Match in a comment is no text a person reads.\necho 'Choose it on Potential Match.';\necho 'Choose it on Title: Potential Match.';\n?>\n<p>Open Order Found</p>\n");
        try {
            self::assertSame(['src/Web/Views/a.php:3 names Potential Match', 'src/Web/Views/a.php:6 names Order Found'], self::bareNames($root));
        } finally {
            unlink($root . '/src/Web/Views/a.php');
            @rmdir($root . '/src/Web/Views');
            @rmdir($root . '/src/Web');
            @rmdir($root . '/src');
            @rmdir($root);
        }
    }

    /**
     * Each place under a folder of {@see self::FOLDERS} below `$root` that writes a view's name
     * without its area, as "file:line names Name".
     *
     * @return list<string>
     */
    public static function bareNames(string $root): array
    {
        $prefixes = array_map(static fn(MatchesArea $area): string => $area->shortName() . ': ', MatchesArea::cases());
        $found = [];
        foreach (self::FOLDERS as $folder) {
            if (!is_dir($root . '/' . $folder)) {
                continue;
            }
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $folder, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file instanceof \SplFileInfo) {
                    continue;
                }
                $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                if (isset(self::ALLOWED[$path]) || !preg_match('/\.(php|js)$/', $path)) {
                    continue;
                }
                foreach (self::texts((string) file_get_contents($file->getPathname()), str_ends_with($path, '.js')) as [$line, $text]) {
                    foreach (self::names() as $name) {
                        $offset = 0;
                        while (($at = strpos($text, $name, $offset)) !== false) {
                            $offset = $at + strlen($name);
                            $before = substr($text, 0, $at);
                            $named = array_any($prefixes, static fn(string $prefix): bool => str_ends_with($before, $prefix));
                            $word = preg_match('/[\pL\pN]$/u', $before) === 1 || preg_match('/^[\pL\pN]/u', substr($text, $offset)) === 1;
                            if (!$named && !$word) {
                                $found[] = $path . ':' . $line . ' names ' . $name;
                            }
                        }
                    }
                }
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * The names a test can tell from ordinary words: every view's name of two or more words but Set
     * in Plex, which is also a button.
     *
     * @return list<string>
     */
    private static function names(): array
    {
        $names = [];
        foreach ([ReviewMatchesQuery::NEEDS_REVIEW, ReviewMatchesQuery::NOT_FOUND, ReviewMatchesQuery::YOURS, ReviewMatchesQuery::WRONG, ReviewMatchesQuery::WRONG_WAITING, ReviewMatchesQuery::COMPARE_RECORDS, ReviewMatchesQuery::COMPARE_SEASONS] as $view) {
            $names[] = MatchesViewName::label($view);
        }
        foreach (['TMDB', 'TVDB'] as $provider) {
            $names[] = MatchesViewName::label(ReviewMatchesQuery::MISSING_PREFIX . 'x', provider: $provider);
            $names[] = MatchesViewName::label(ReviewMatchesQuery::MATCHED_PREFIX . 'x', provider: $provider);
        }
        foreach (CompareSide::cases() as $side) {
            $names[] = MatchesViewName::label(ReviewMatchesQuery::COMPARE_TITLES, side: $side);
        }
        foreach (EpisodeOrderGroup::cases() as $group) {
            $names[] = $group->label();
        }

        return array_values(array_unique(array_filter($names, static fn(string $name): bool => str_contains($name, ' ') && $name !== EpisodeOrderGroup::Changed->label())));
    }

    /**
     * The texts a file writes, each with its line: a PHP file's strings and its HTML, and a script's
     * lines with their comments taken out.
     *
     * @return list<array{0: int, 1: string}>
     */
    private static function texts(string $code, bool $script): array
    {
        if ($script) {
            $code = (string) preg_replace_callback('~/\*.*?\*/~s', static fn(array $hit): string => str_repeat("\n", substr_count($hit[0], "\n")), $code);
            $texts = [];
            foreach (explode("\n", $code) as $index => $line) {
                $texts[] = [$index + 1, (string) preg_replace('~(^|\s)//.*$~', '', $line)];
            }

            return $texts;
        }
        $texts = [];
        foreach (token_get_all($code) as $token) {
            if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true)) {
                foreach (explode("\n", $token[1]) as $offset => $line) {
                    $texts[] = [$token[2] + $offset, $line];
                }
            }
        }

        return $texts;
    }
}
