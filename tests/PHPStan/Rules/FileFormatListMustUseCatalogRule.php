<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags a hand-written list of the file types a feature works on, in `src/`, outside the two
 * catalogs: `VideoContainers`, which names the containers each feature takes, and `SubtitleFormat`,
 * whose capability methods name the subtitle formats each feature reads.
 *
 * A list is an array literal of lowercase strings without keys. It is a list of containers when
 * it holds `mkv` and another video container, and a list of subtitle formats when it holds two of
 * SRT, WebVTT, and the ASS family. A list of one family, such as the MP4 family `['mp4', 'm4v']`
 * or the ASS family `['ass', 'ssa']`, says how a file is written or styled rather than what a
 * feature takes, so it is not one, and MediaInfo's format names, such as `SRT`, are another
 * vocabulary.
 *
 * Two places keep a list on purpose. A task's default, a value under `include_extensions` or
 * `exclude_extensions` or a constant whose name starts with `DEFAULT_`, is an option a person
 * changes, and it names a catalog list when it is one. The classes on {@see OTHER_QUESTIONS}
 * answer another question with their list, each with its reason, and the migration steps keep
 * the lists they shipped with.
 *
 * @implements Rule<Array_>
 */
final class FileFormatListMustUseCatalogRule implements Rule
{
    /** @var list<string> the catalogs, which spell the lists */
    public const array CATALOGS = [
        'App\MediaProcessing\Formats\VideoContainers',
        'App\MediaProcessing\Subtitles\Inventory\SubtitleFormat',
    ];

    /** @var array<string, string> classes whose list answers another question, with that question */
    public const array OTHER_QUESTIONS = [
        'App\Library\Extensions\ExtensionGroupDefaults' => 'The extensions a new library scans, which is a setting\'s default.',
        'App\Library\FileUse\MediaCompletenessInspector' => 'The extensions whose files a person may be writing, which a scan waits for.',
        'App\Core\Process\ToolInputFormats' => 'The extensions a managed tool is handed as input, which the process layer checks below the domain.',
        'App\Tasks\Facts\SubtitleFiles' => 'The sidecars that move with their video, VobSub\'s .sub and PGS included.',
        'App\MediaProcessing\Joining\PartJoiner' => 'The Matroska family, which mkvmerge joins.',
        'App\MediaProcessing\Pipeline\Services\FileInstaller' => 'The Matroska family, whose files mkvmerge writes.',
        'App\MediaProcessing\Pipeline\Services\UnreadSource' => 'The Matroska family, whose outputs mkvmerge writes.',
        'App\Tasks\User\Check\CheckSubtitleLanguages' => 'The Matroska family, whose tracks mkvextract reads.',
        'App\Tasks\Extraction\TrackExtractionSelection' => 'The Matroska family, whose tracks mkvextract reads.',
        'App\Tasks\User\Fix\FixIsStreamable' => 'The Matroska family, whose index is its track list.',
        'App\Web\Controllers\FileSubtitleController' => 'The formats the player receives a track in, which the browser decides.',
        'App\Tasks\User\Subtitles\ExtractSubtitles' => 'The extracted formats it cleans, WebVTT among them, which Clean Subtitle Files does not take. An OPEN_PICKS row of 616 asks which is right.',
    ];

    private const array CONTAINERS = ['mp4', 'm4v', 'mov', 'avi', 'webm'];

    /** Each text subtitle format by its family, so the ASS family counts once. */
    private const array SUBTITLE_FAMILIES = ['srt' => 'srt', 'vtt' => 'vtt', 'ass' => 'ass', 'ssa' => 'ass'];

    /** The option keys whose value is a task's default file types. */
    private const array OPTION_KEYS = ['include_extensions', 'exclude_extensions'];

    public function getNodeType(): string
    {
        return Array_::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!self::isChecked($scope) || self::isTaskDefault($node, $scope)) {
            return [];
        }

        $values = [];
        foreach ($node->items as $item) {
            if ($item->key !== null || !$item->value instanceof String_) {
                return [];
            }
            $values[] = $item->value->value;
        }

        $isContainerList = in_array('mkv', $values, true) && array_intersect($values, self::CONTAINERS) !== [];
        $families = array_unique(array_values(array_intersect_key(self::SUBTITLE_FAMILIES, array_flip($values))));
        $isSubtitleList = count($families) >= 2;
        if (!$isContainerList && !$isSubtitleList) {
            return [];
        }

        return [RuleErrorBuilder::message($isContainerList
            ? 'A list of video containers is written by hand. Use the list of VideoContainers that names what the feature takes.'
            : 'A list of subtitle formats is written by hand. Ask the capability of SubtitleFormat that names what the feature reads.')
            ->identifier('fileFormat.listByHand')
            ->build()];
    }

    /**
     * Whether the list is a task's default: the value of an option key on its own line, or a
     * constant whose name starts with `DEFAULT_`.
     */
    private static function isTaskDefault(Array_ $node, Scope $scope): bool
    {
        $lines = file($scope->getFile());
        $line = $lines === false ? '' : ($lines[$node->getStartLine() - 1] ?? '');
        foreach (self::OPTION_KEYS as $key) {
            if (str_contains($line, "'" . $key . "'")) {
                return true;
            }
        }

        return preg_match('/\bconst\s+(?:array\s+)?DEFAULT_\w*\s*=/', $line) === 1;
    }

    private static function isChecked(Scope $scope): bool
    {
        if (!self::isAppSource(str_replace('\\', '/', $scope->getFile()))) {
            return false;
        }
        if (str_starts_with($scope->getNamespace() ?? '', 'App\\Core\\Database\\Migration')) {
            return false;
        }
        $class = $scope->getClassReflection()?->getName();

        return $class === null || (!in_array($class, self::CATALOGS, true) && !array_key_exists($class, self::OTHER_QUESTIONS));
    }

    /** Whether the file is Tabularr's own source, which the websites under site/, presets/, and feedback/ are not. */
    private static function isAppSource(string $file): bool
    {
        return str_contains($file, '/src/') && preg_match('#/(?:site|presets|feedback)/src/#', $file) !== 1;
    }
}
