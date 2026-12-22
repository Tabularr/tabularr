<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Fails a class that builds a command line reading a subtitle track out of a video anywhere but in
 * {@see \App\MediaProcessing\Subtitles\Extraction\EmbeddedSubtitleReader}, the one reader of embedded
 * subtitle tracks, which reads a Matroska track by its index where it can.
 *
 * A class builds such a command when one of its methods makes a command line of one of these tools
 * with the tool resolver's `commandLine()` and the class holds one of the arguments that make it read
 * a subtitle track, in a string, an interpolated string, or a constant, so a command made in one
 * method and finished in another is read as one:
 *
 * - mkvextract with `tracks`, its mode that writes tracks into files;
 * - ffmpeg with a subtitle stream selector of any input, such as `0:s`, `1:s:N`, or `0:s?`, a subtitle
 *   codec option, `-c:s`, `-codec:s`, `-scodec`, or one with a stream specifier such as `-c:s:0`, or a
 *   subtitle muxer, `srt`, `ass`, `webvtt`, or `sup`;
 * - mkvmerge with `--subtitle-tracks` together with `-D` or `--no-video` and `-A` or `--no-audio`, a
 *   copy of the subtitle tracks alone out of a video.
 *
 * A class that copies subtitle tracks into a new video, burns them into a picture, or reads a track of
 * another kind with these tools is allowlisted in `phpstan.neon` with its reason. A negative map such
 * as `-0:s` drops subtitle tracks and is not a read.
 *
 * @implements Rule<InClassNode>
 */
final class SubtitleTrackReadsGoThroughTheReaderRule implements Rule
{
    private const string EXTERNAL_TOOL = 'App\\Core\\Process\\ExternalTool';

    /** A subtitle codec option, with or without a stream specifier, such as `-c:s` or `-c:s:0`. */
    private const string SUBTITLE_CODEC_OPTION = '/^-(?:(?:c|codec):s(?::\d+)?|scodec)$/';

    /** A stream selector of the subtitle streams of any input, such as `0:s`, `1:s:2`, or `[0:s:0]`. */
    private const string SUBTITLE_SELECTOR = '/(^|\[)\d+:s(:|\?|\]|$)/';

    private const array SUBTITLE_MUXERS = ['srt', 'ass', 'webvtt', 'sup'];

    /**
     * @param string $namespacePrefix only classes in this namespace are read
     * @param list<string> $allowlistedClasses the reader, and the classes that copy, burn, or read other tracks
     */
    public function __construct(
        private readonly string $namespacePrefix = 'App\\',
        private readonly array $allowlistedClasses = [],
    ) {}

    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $class = $node->getClassReflection()->getName();
        if (!str_starts_with($class, $this->namespacePrefix) || in_array($class, $this->allowlistedClasses, true)) {
            return [];
        }
        $read = self::readIn(new NodeFinder(), $node->getOriginalNode()->stmts);
        if ($read === null) {
            return [];
        }

        return [
            RuleErrorBuilder::message(sprintf(
                '%s builds a command line that reads a subtitle track out of a video. Read embedded subtitle tracks through '
                . 'App\MediaProcessing\Subtitles\Extraction\EmbeddedSubtitleReader, which reads a Matroska track by its index where it can. '
                . 'A class that copies subtitle tracks into a new video, burns them into a picture, or reads a track of another kind '
                . 'is allowlisted in phpstan.neon with its reason.',
                $class,
            ))
                ->identifier('subtitleRead.outsideTheReader')
                ->line($read->getStartLine())
                ->build(),
        ];
    }

    /**
     * The first argument in a class that makes a command line of it read a subtitle track, null when
     * the class builds no such command.
     *
     * @param array<Node> $statements the class's statements
     */
    private static function readIn(NodeFinder $finder, array $statements): ?Node
    {
        $tools = [];
        foreach ($finder->findInstanceOf($statements, MethodCall::class) as $call) {
            $tool = $call->name instanceof Identifier && $call->name->toString() === 'commandLine' ? ($call->getArgs()[0]->value ?? null) : null;
            if ($tool instanceof ClassConstFetch && $tool->class instanceof Name && $tool->name instanceof Identifier
                && $tool->class->toString() === self::EXTERNAL_TOOL) {
                $tools[$tool->name->toString()] = true;
            }
        }
        if ($tools === []) {
            return null;
        }
        // Every literal of the class, a constant's included, and each literal part of an interpolated string.
        $strings = [
            ...$finder->findInstanceOf($statements, String_::class),
            ...$finder->findInstanceOf($statements, InterpolatedStringPart::class),
        ];
        usort($strings, static fn(Node $one, Node $other): int => $one->getStartFilePos() <=> $other->getStartFilePos());
        $values = array_map(static fn(String_|InterpolatedStringPart $string): string => $string->value, $strings);

        $read = isset($tools['MkvExtract']) ? self::first($strings, static fn(string $value): bool => $value === 'tracks') : null;
        if (isset($tools['Ffmpeg'])) {
            $read ??= self::first($strings, static fn(string $value): bool => preg_match(self::SUBTITLE_SELECTOR, $value) === 1
                || preg_match(self::SUBTITLE_CODEC_OPTION, $value) === 1);
            $read ??= in_array('-f', $values, true) ? self::first($strings, static fn(string $value): bool => in_array($value, self::SUBTITLE_MUXERS, true)) : null;
        }
        if (isset($tools['MkvMerge']) && array_intersect(['-D', '--no-video'], $values) !== [] && array_intersect(['-A', '--no-audio'], $values) !== []) {
            $read ??= self::first($strings, static fn(string $value): bool => $value === '--subtitle-tracks');
        }

        return $read;
    }

    /**
     * @param list<String_|InterpolatedStringPart> $strings
     * @param \Closure(string): bool $matches
     */
    private static function first(array $strings, \Closure $matches): String_|InterpolatedStringPart|null
    {
        foreach ($strings as $string) {
            if ($matches($string->value)) {
                return $string;
            }
        }

        return null;
    }
}
