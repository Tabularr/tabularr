<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing;

use App\Core\Models\WorkStops;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A command a time limit ended says so on its failure, and {@see WorkStops::in()} finds that along
 * the chain of causes. A failure that a caller words anew therefore carries the command's failure as
 * its cause, because without it the file would be logged as an error for a stop the limit asked for.
 * {@see \App\MediaProcessing\Joining\PartJoiner}'s exact cut is the exception: its failure is never the
 * file's, because the join goes on with keyframe cuts, whose first command says the limit passed.
 */
final class CommandFailureKeepsItsCauseTest extends TestCase
{
    /** A call of a tool, by the name of the property that runs it. */
    private const string CALL = '/\$(\w+) = \$this->\w*(?:[rR]unner|execCommand|ffprobe)->\w+\(/';

    #[DataProvider('files')]
    public function testAFailureWordedAnewCarriesTheCommandsFailure(string $path): void
    {
        $code = (string) file_get_contents($path);
        $dropped = [];
        preg_match_all(self::CALL, $code, $calls, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($calls as $call) {
            $variable = $call[1][0];
            $start = $call[0][1];
            $method = substr($code, $start, (int) strpos($code, "\n    }\n", $start) - $start);
            preg_match_all('/\n( *)if \([^\n]*\$' . $variable . '->isFailure(?:OrNoOp)?\(\)[^\n]*\{\n(.*?)\n\1\}/s', $method, $branches);
            foreach ($branches[2] as $branch) {
                preg_match_all('/return (?:Result::\w+Failure|self::failed)\([^;]*;/', $branch, $returns);
                foreach ($returns[0] as $return) {
                    if (!str_contains($return, 'self::EXACT_FAILED') && !str_contains($return, 'withCause($' . $variable . ')') && !str_contains($return, ', $' . $variable . ')')) {
                        $dropped[] = $return;
                    }
                }
            }
        }

        self::assertSame([], $dropped);
    }

    /**
     * The places that word a failure of another class which ran the command, or of one that failed
     * further up in the same method, which the rule above does not see.
     */
    #[DataProvider('places')]
    public function testAFailurePassedOnByAnotherClassCarriesItsCause(string $path, string $start, string $variable): void
    {
        $code = (string) file_get_contents(dirname(__DIR__, 3) . '/src/MediaProcessing/' . $path);
        $offset = 0;
        $found = 0;
        while (($at = strpos($code, $start, $offset)) !== false) {
            $offset = (int) strpos($code, ';', $at);
            $found++;
            self::assertStringContainsString('->withCause($' . $variable . ')', substr($code, $at, $offset - $at));
        }
        self::assertGreaterThan(0, $found);
    }

    /** @return iterable<string, array{string, string, string}> The file, the start of the statement, and the failure's variable. */
    public static function places(): iterable
    {
        yield 'the new audio track' => ['Audio/MetadataProviders/AudioTrackProvider.php', 'return Result::commandFailure($createResult', 'createResult'];
        yield 'the audio streams' => ['Audio/Processors/AudioExtractorProcessor.php', "return Result::commandFailure('Could not retrieve audio streams", 'probeResult'];
        yield 'the truncation check' => ['Pipeline/Processors/FfmpegProcessor.php', "return Result::commandFailure('FFmpeg could not run the truncation check", 'execResult'];
        yield 'the MediaInfo of an MP4' => ['Pipeline/Processors/FfmpegProcessor.php', "return Result::invalidMetadataFailure('Failed to load MediaInfo for MP4", 'mediainfoResult'];
        yield 'a step of a track rewrite' => ['Subtitles/Embedding/EmbeddedTrackRewriter.php', 'return Result::commandFailure($step . ', 'run'];
        yield 'the titles of a container' => ['Subtitles/Embedding/Rewrite/ContainerLayoutReader.php', '. $titles->getMessage()', 'titles'];
        yield 'a text extraction' => ['Subtitles/Extraction/EmbeddedText/EmbeddedTextExtractor.php', 'return Result::commandFailure($message)', 'from'];
    }

    /** @return iterable<string, array{string}> */
    public static function files(): iterable
    {
        $source = dirname(__DIR__, 3) . '/src/';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source . 'MediaProcessing', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = $file instanceof \SplFileInfo ? str_replace('\\', '/', $file->getPathname()) : '';
            if (str_ends_with($path, '.php') && preg_match(self::CALL, (string) file_get_contents($path)) === 1) {
                yield substr($path, strlen(str_replace('\\', '/', $source))) => [$path];
            }
        }
    }
}
