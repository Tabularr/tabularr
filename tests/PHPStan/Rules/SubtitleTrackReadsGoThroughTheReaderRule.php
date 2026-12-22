<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassMethod;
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
 * A method builds such a command when it makes a command line of one of these tools with the tool
 * resolver's `commandLine()` and holds one of the arguments that make it read a subtitle track:
 *
 * - mkvextract with `tracks`, its mode that writes tracks into files;
 * - ffmpeg with a subtitle stream selector, `0:s`, `0:s:N`, or `0:s?`, a subtitle codec option,
 *   `-c:s`, `-codec:s`, or `-scodec`, or a subtitle muxer, `srt`, `ass`, `webvtt`, or `sup`;
 * - mkvmerge with `--subtitle-tracks` together with `-D` and `-A`, a copy of the subtitle tracks
 *   alone out of a video.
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

    private const array SUBTITLE_CODEC_OPTIONS = ['-c:s', '-codec:s', '-scodec'];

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
        $finder = new NodeFinder();
        $read = null;
        foreach ($finder->findInstanceOf($node->getOriginalNode()->stmts, ClassMethod::class) as $method) {
            $read ??= self::readIn($finder, $method);
        }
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
     * The first argument in a method that makes a command line of it read a subtitle track, null when
     * the method builds no such command.
     */
    private static function readIn(NodeFinder $finder, ClassMethod $method): ?String_
    {
        $tools = [];
        foreach ($finder->findInstanceOf($method, MethodCall::class) as $call) {
            $tool = $call->name instanceof Identifier && $call->name->toString() === 'commandLine' ? ($call->getArgs()[0]->value ?? null) : null;
            if ($tool instanceof ClassConstFetch && $tool->class instanceof Name && $tool->name instanceof Identifier
                && $tool->class->toString() === self::EXTERNAL_TOOL) {
                $tools[$tool->name->toString()] = true;
            }
        }
        if ($tools === []) {
            return null;
        }
        /** @var list<String_> $strings */
        $strings = $finder->findInstanceOf($method, String_::class);
        $values = array_map(static fn(String_ $string): string => $string->value, $strings);

        $read = isset($tools['MkvExtract']) ? self::first($strings, static fn(string $value): bool => $value === 'tracks') : null;
        if (isset($tools['Ffmpeg'])) {
            $read ??= self::first($strings, static fn(string $value): bool => preg_match('/(^|\[)0:s(:|\?|\]|$)/', $value) === 1
                || in_array($value, self::SUBTITLE_CODEC_OPTIONS, true));
            $read ??= in_array('-f', $values, true) ? self::first($strings, static fn(string $value): bool => in_array($value, self::SUBTITLE_MUXERS, true)) : null;
        }
        if (isset($tools['MkvMerge']) && in_array('-D', $values, true) && in_array('-A', $values, true)) {
            $read ??= self::first($strings, static fn(string $value): bool => $value === '--subtitle-tracks');
        }

        return $read;
    }

    /**
     * @param list<String_> $strings
     * @param \Closure(string): bool $matches
     */
    private static function first(array $strings, \Closure $matches): ?String_
    {
        foreach ($strings as $string) {
            if ($matches($string->value)) {
                return $string;
            }
        }

        return null;
    }
}
