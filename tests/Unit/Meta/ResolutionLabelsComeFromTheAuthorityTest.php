<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Only {@see \App\MediaInfo\VideoResolution} turns a width and height into a resolution label, so
 * the Resolution column, its filters and styles, track titles, and Rename from MediaInfo give a file
 * the same answer. Several rules that disagreed once left 2,583 files of one library without a
 * resolution and failed a rename on each.
 *
 * The guard reads the PHP and JavaScript of the app and refuses three shapes of a second rule: a
 * map that ties a line count such as 1080 to a label such as `1080p`, a table whose rows hold a line
 * count and a label side by side, and a label chosen next to a comparison of a width or a height
 * with a number. The few {@see EXEMPT} files answer a different
 * question, each with the reason.
 */
final class ResolutionLabelsComeFromTheAuthorityTest extends TestCase
{
    /** The folders whose code shows a person a resolution. */
    private const array FOLDERS = ['src', 'web/assets/js/app', 'bin'];

    /**
     * The files that may tie a line count to a label, each with why.
     *
     * @var array<string, string>
     */
    private const array EXEMPT = [
        'src/MediaInfo/VideoResolution.php' => 'is the authority',
        'src/MediaInfo/ServarrQuality.php' => "translates the authority's answer into Sonarr's and Radarr's quality names, by their own thresholds, where Tabularr writes a name they read",
        'src/Library/Release/ReleaseFactsParser.php' => 'reads the resolution word written in a release name, and sizes nothing',
        'src/Library/Scanner/TitleMetadataParser.php' => 'reads the resolution word written in a file name, and sizes nothing',
        'src/Streaming/HlsVideoMode.php' => "names the player's streaming qualities, which are encoder settings and no file's resolution",
        'src/Web/Controllers/PlayerPreferencesController.php' => "lists the player's streaming quality choices",
    ];

    /** Database steps keep the rules of their time, because a step never changes once it ran. */
    private const string MIGRATION_STEPS = 'src/Core/Database/Migration/Steps/';

    /** A resolution label as code writes it, quoted. */
    private const string LABEL = '[\'"](?:\d{3,4}[pi]|[2458]K|SD|UHD|FHD)[\'"]';

    /** A line count a resolution label is named for. */
    private const string LINES = '(?:144|240|360|480|540|576|720|900|1080|1440|2160|2880|4320)';

    /** How many lines after a width or height comparison a label still belongs to it. */
    private const int NEARBY_LINES = 3;

    public function testNoCodeOutsideTheAuthorityMapsASizeToAResolutionLabel(): void
    {
        $found = [];
        foreach ($this->files() as $relative => $absolute) {
            $source = file_get_contents($absolute);
            self::assertIsString($source);
            foreach (self::secondRules($source) as $line) {
                $found[] = $relative . ':' . $line;
            }
        }

        self::assertSame([], $found, "These lines turn a width or height into a resolution label outside App\\MediaInfo\\VideoResolution. Call VideoResolution::label() or VideoResolution::labelSql() instead:\n" . implode("\n", $found));
    }

    /** Each shape of a second rule is found, so the guard cannot pass by reading nothing. */
    #[DataProvider('secondRuleShapes')]
    public function testEachShapeOfASecondRuleIsFound(string $source, bool $found): void
    {
        self::assertSame($found, self::secondRules($source) !== []);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function secondRuleShapes(): iterable
    {
        yield 'a PHP map of heights to labels' => ["\$labels = [\n    1080 => '1080p',\n    720 => '720p',\n];", true];
        yield 'a PHP map of labels to heights' => ["\$heights = ['1080p' => 1080];", true];
        yield 'a JavaScript map of heights to labels' => ["const labels = {2160: \"4K\", 1080: \"1080p\"};", true];
        yield 'a table of tiers' => ["['width' => 1920, 'height' => 1080, 'label' => '1080p'],", true];
        yield 'a match on the height' => ["return match (true) {\n    \$height >= 1080 => '1080p',\n    default => 'SD',\n};", true];
        yield 'a conditional on the width' => ["if (\$track->width >= 3840) {\n    return '4K';\n}", true];
        yield 'a JavaScript ternary on the height' => ['const label = h >= 720 || height > 700 ? "720p" : "SD";', true];
        yield 'a SQL CASE on the height' => ["CASE WHEN v.height >= 2160 THEN '4K' WHEN v.height >= 1080 THEN '1080p' END", true];
        yield 'a label alone' => ["\$default = '1080p';", false];
        yield 'a width compared with no label near' => ["if (\$width >= 1920) {\n    \$wide = true;\n}\n\n\n\n\$label = '1080p';", false];
        yield 'a duration of 720 minutes' => ["\$choices = [720 => 'Twelve hours'];", false];
    }

    /**
     * The 1-based lines of `$source` that hold a second rule.
     *
     * @return list<int>
     */
    private static function secondRules(string $source): array
    {
        $lines = preg_split('/\R/', $source) ?: [];
        $found = [];
        $comparedAt = null;
        foreach ($lines as $index => $line) {
            if (preg_match('/' . self::LINES . '\s*(?:=>|:)\s*' . self::LABEL . '|' . self::LABEL . '\s*(?:=>|:)\s*' . self::LINES . '\b/', $line) === 1) {
                $found[] = $index + 1;
                continue;
            }
            $unquoted = (string) preg_replace('/' . self::LABEL . '/', "''", $line);
            if ($unquoted !== $line && preg_match('/(?<![\w.])' . self::LINES . '(?![\w.])/', $unquoted) === 1) {
                $found[] = $index + 1;
                continue;
            }
            if (preg_match('/(?:height|width|\b[hw])\w*\s*(?:>=|<=|>|<|===|==)\s*\d{3,4}\b/i', $line) === 1) {
                $comparedAt = $index;
            }
            if ($comparedAt !== null && $index - $comparedAt <= self::NEARBY_LINES && preg_match('/' . self::LABEL . '/', $line) === 1) {
                $found[] = $index + 1;
                $comparedAt = null;
            }
        }

        return $found;
    }

    /** @return array<string, string> each PHP and JavaScript file outside the exempt ones, by its path from the root */
    private function files(): array
    {
        $root = dirname(__DIR__, 3);
        $files = [];
        foreach (self::FOLDERS as $folder) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $folder, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo || !in_array($file->getExtension(), ['php', 'js'], true)) {
                    continue;
                }
                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                if (isset(self::EXEMPT[$relative]) || str_starts_with($relative, self::MIGRATION_STEPS)) {
                    continue;
                }
                $files[$relative] = $file->getPathname();
            }
        }
        self::assertGreaterThan(1000, count($files), 'The guard reads the whole app.');

        return $files;
    }
}
