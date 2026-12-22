<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Conversion;

use App\Core\Files\FileExtension;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Subtitles\Cleaning\CueTextCorrection;
use App\MediaProcessing\Subtitles\Cleaning\CueTextCorrector;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Cues\CueListAdapter;
use App\MediaProcessing\Subtitles\Formatting\SrtFormattingPolicy;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Parsing\SubtitleParser;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;

/** Converts supplied text without writing a file. */
final readonly class ConvertPreview
{
    public function __construct(
        private SubtitleParser $parser,
        private SubtitleTextNormalizer $normalizer,
        private AssToSrtPolicy $assToSrt,
        private VttToSrtPolicy $vttToSrt,
        private SrtFormattingPolicy $srtFormatter,
        private SrtToAssFormatter $assFormatter,
        private CueListAdapter $cues,
        private TaskRunFileFactory $fileFactory,
        private ResultHandler $resultHandler,
        private CueTextCorrector $corrector,
    ) {}

    /**
     * The After bytes are the bytes the external Convert task writes. An SRT or WebVTT source
     * is converted with every text correction, as the conversion pipelines read it, and each
     * cue changed only by a correction is listed as corrected.
     *
     * @param array<string, mixed> $styleOptions
     * @return Result<array{before: CueList, after: CueList, afterText: string, changes: list<array{index: int, kind: string, reason: string}>, keeps: list<string>, drops: list<string>}>
     */
    public function fromText(string $text, string $name, string $target, array $styleOptions = []): Result
    {
        $target = strtolower($target);
        if (!self::converts(FileExtension::of($name), $target)) {
            return Result::invalidArgumentFailure('This subtitle format conversion is not supported.');
        }
        // An SSA is read, converted, and described by the ASS rules.
        $source = SubtitleFormat::fromExtension(FileExtension::of($name))->parsedAs();
        if (strlen($text) <= 4) {
            return Result::parsingFailure('The subtitle is empty.');
        }

        $file = $this->fileFactory->createSubtitleFile($name);
        $file->setContents($this->normalizer->normalize($text));
        $parsed = $this->parser->parseFile($file)->log($this->resultHandler, __METHOD__);
        if ($parsed->isFailure()) {
            return $parsed;
        }
        if ($file->getLines() === []) {
            return Result::parsingFailure('No cues found to convert.');
        }
        $before = $this->cues->fromSubtitleFile($file);
        $this->corrector->correctFile($file, CueTextCorrection::cases());
        $original = [];
        foreach ($file->getLines() as $line) {
            $original[spl_object_id($line)] = $line->getText();
        }

        if ($source === 'srt') {
            $style = AssStyle::fromOptions($styleOptions);
            if ($style->isFailure()) {
                return $style;
            }
            $formatted = $this->assFormatter->format($file, $style->getValue());
        } else {
            $converted = ($source === 'ass' ? $this->assToSrt : $this->vttToSrt)
                ->convertTextLines($file)->log($this->resultHandler, __METHOD__);
            if ($converted->isFailure()) {
                return $converted;
            }
            $formatResult = $this->srtFormatter->formatToTarget($file)->log($this->resultHandler, __METHOD__);
            if ($formatResult->isFailure()) {
                return $formatResult;
            }
            $formatted = Result::successWithString($file->getContents());
        }
        if ($formatted->isFailure()) {
            return $formatted;
        }
        $afterText = $formatted->getValue();
        $afterName = preg_replace('/\.[^.]+$/', '.' . $target, $name) ?? $name;
        $afterFile = $this->fileFactory->createSubtitleFile($afterName);
        $afterFile->setContents($afterText);
        $reparsed = $this->parser->parseFile($afterFile)->log($this->resultHandler, __METHOD__);
        if ($reparsed->isFailure()) {
            return $reparsed;
        }

        return Result::successWithArray([
            'before' => $before,
            'after' => $this->cues->fromSubtitleFile($afterFile),
            'afterText' => $afterText,
            'changes' => self::changes($source, $file, $original),
            'keeps' => match ($source) {
                'srt' => ['Italics', 'Bold', 'Underline', 'Top position'],
                'ass' => ['Italics', 'Bold', 'Top position'],
                default => ['Italics', 'Bold'],
            },
            'drops' => match ($source) {
                'srt' => ['Font colors'],
                'ass' => ['Fonts', 'Colors', 'Karaoke timing', 'Free positioning', 'Drawings', 'Comments'],
                default => ['Cue positioning', 'Regions'],
            },
        ]);
    }

    /**
     * Whether Convert Subtitle Files writes a file with the extension `$from` to the format `$to`, as
     * {@see SubtitleFormat::convertsTo()} lists it.
     */
    public static function converts(string $from, string $to): bool
    {
        return in_array(SubtitleFormat::fromExtension($to), SubtitleFormat::fromExtension($from)->convertsTo(), true);
    }

    /**
     * One change per cue the conversion rewrote, or else the corrections made to it.
     *
     * @param array<int, string> $original the corrected text of each line, before conversion
     * @return list<array{index: int, kind: string, reason: string}>
     */
    private static function changes(string $source, SubtitleFile $file, array $original): array
    {
        $changes = [];
        foreach ($file->getLines() as $line) {
            $count = count($changes);
            $text = $original[spl_object_id($line)] ?? $line->getText();
            if ($source === 'srt' && str_contains($text, '{\an8}')) {
                $changes[] = ['index' => $line->getIndex(), 'kind' => 'position_kept', 'reason' => 'The top position was kept.'];
            } elseif ($source === 'srt' && preg_match('/<\/?[ibu]>/i', $text) === 1) {
                $changes[] = ['index' => $line->getIndex(), 'kind' => 'tags_converted', 'reason' => 'Text tags were converted.'];
            } elseif ($source === 'ass' && (str_contains($text, '\k') || str_contains($text, '\move(')
                || str_contains($text, '\pos(') || str_contains($text, '\fn') || str_contains($text, '\c&H')
                || preg_match('/\\\\p[1-9]/', $text) === 1)) {
                $changes[] = ['index' => $line->getIndex(), 'kind' => 'effects_dropped', 'reason' => 'ASS styling or timing was dropped.'];
            } elseif ($source === 'ass' && str_contains($text, '\an8')) {
                $changes[] = ['index' => $line->getIndex(), 'kind' => 'position_kept', 'reason' => 'The top position was kept.'];
            } elseif ($source !== 'srt' && $line->getText() !== $text) {
                $changes[] = ['index' => $line->getIndex(), 'kind' => 'tags_converted', 'reason' => 'Text tags were converted.'];
            }
            $corrected = $line->getCleanerData()->getCorrections();
            if (count($changes) === $count && $corrected !== []) {
                $changes[] = ['index' => $line->getIndex(), 'kind' => 'corrected', 'reason' => CueTextCorrection::sentence($corrected)];
            }
        }

        return $changes;
    }
}
