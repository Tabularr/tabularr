<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags a span of time written by hand in `src/` outside `DurationFormatter`, which owns how a
 * person reads an elapsed time, a time left, a runtime, a playback position, and a column's style.
 *
 * Two forms are reported:
 *
 * - a string literal that holds a clock's `sprintf` pattern, such as `%d:%02d` or `%02d:%02d:%02d`,
 * - a concatenation that puts a unit, `h`, `m`, `s`, `min` or `hr`, or a time left such as
 *   `m left`, after arithmetic on 60 or 3600, or after `intdiv()`, `floor()` or `round()`.
 *
 * A time a file format dictates, such as a subtitle cue's `00:01:02,345` or a chapter's
 * `00:01:02.000000000`, is that format's own, and its class is on {@see FILE_FORMATS} with the
 * format it writes. `DateFormatter` writes ages of instants, which are its own.
 *
 * @implements Rule<Node\Expr>
 */
final class DurationTextMustUseFormatterRule implements Rule
{
    /** @var list<string> the authorities, which spell the styles */
    public const array AUTHORITIES = ['App\Core\Utils\DurationFormatter', 'App\Core\Utils\DateFormatter'];

    /** @var array<string, string> classes that write a time a file format or a clock of the day dictates, with what it is */
    public const array FILE_FORMATS = [
        'App\MediaProcessing\Joining\JoinedChapters' => 'A Matroska chapter time, 00:01:02.000000000.',
        'App\MediaProcessing\Subtitles\Conversion\AssSrtTextConverter' => 'An SRT cue time.',
        'App\MediaProcessing\Subtitles\Conversion\SrtToAssFormatter' => 'An ASS cue time.',
        'App\MediaProcessing\Subtitles\Cover\CoverAssWriter' => 'An ASS cue time.',
        'App\MediaProcessing\Subtitles\Formatting\AssFormattingPolicy' => 'An ASS cue time.',
        'App\MediaProcessing\Subtitles\Formatting\SrtFormattingPolicy' => 'An SRT cue time.',
        'App\MediaProcessing\Subtitles\Timing\SubtitleRetimer' => 'The cue times of SRT, WebVTT, and ASS.',
        'App\MediaProcessing\Subtitles\Timing\VobSubCutter' => 'A VobSub index time, 00:01:02:345.',
        'App\MediaProcessing\Subtitles\Trimming\SubtitleLineTrimmer' => 'An ffmpeg time, 00:01:02.345.',
        'App\Tasks\User\Check\CheckSubtitleLanguages' => 'The SRT cue time of the line a report quotes, as the file holds it.',
        'App\Web\Presenters\SubtitlePreviewPresenter' => 'The SRT cue time the preview shows beside the cue, as the file holds it.',
        'App\Web\Services\Files\SubtitleVttConverter' => 'A WebVTT cue time.',
        'App\Scheduling\Models\ScheduleCadence' => 'A time of the day, 14:30, which is no span.',
    ];

    private const string CLOCK_PATTERN = '/%0?\d*d:%02d/';

    private const string UNIT = '/^\s*(?:h|m|s|min|hr|[hms] left)\s*$/';

    public function getNodeType(): string
    {
        return Node\Expr::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!($node instanceof String_ || $node instanceof BinaryOp\Concat) || !self::isChecked($scope)) {
            return [];
        }

        if ($node instanceof String_) {
            return preg_match(self::CLOCK_PATTERN, $node->value) === 1
                ? [self::error('A clock is written by hand with sprintf. Use DurationFormatter, which writes each kind of span in its named style.')]
                : [];
        }

        if (!$node->right instanceof String_ || preg_match(self::UNIT, $node->right->value) !== 1 || !self::isTimeArithmetic($node->left)) {
            return [];
        }

        return [self::error(sprintf(
            'A span is written by hand with the unit "%s". Use DurationFormatter, which writes each kind of span in its named style.',
            trim($node->right->value),
        ))];
    }

    private static function isTimeArithmetic(Node\Expr $expr): bool
    {
        $finder = new NodeFinder();
        if ($finder->findFirst($expr, static fn(Node $node): bool => $node instanceof Node\Expr\FuncCall
            && $node->name instanceof Node\Name
            && in_array(strtolower(ltrim($node->name->toString(), '\\')), ['intdiv', 'floor', 'round'], true)) !== null) {
            return true;
        }

        return $finder->findFirst($expr, static fn(Node $node): bool => ($node instanceof BinaryOp\Div || $node instanceof BinaryOp\Mod)
            && $node->right instanceof Node\Scalar\Int_
            && in_array($node->right->value, [60, 3600], true)) !== null;
    }

    private static function isChecked(Scope $scope): bool
    {
        $file = str_replace('\\', '/', $scope->getFile());
        if (!self::isAppSource($file)) {
            return false;
        }
        $class = $scope->getClassReflection()?->getName();

        return $class === null || (!in_array($class, self::AUTHORITIES, true) && !array_key_exists($class, self::FILE_FORMATS));
    }

    private static function error(string $message): \PHPStan\Rules\IdentifierRuleError
    {
        return RuleErrorBuilder::message($message)->identifier('duration.writtenByHand')->build();
    }

    /** Whether the file is Tabularr's own source, which the websites under site/, presets/, and feedback/ are not. */
    private static function isAppSource(string $file): bool
    {
        return str_contains($file, '/src/') && preg_match('#/(?:site|presets|feedback)/src/#', $file) !== 1;
    }
}
