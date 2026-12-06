<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Analysis;

use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\StringUtils;

class AssSubtitleAnalyzer
{
    public function __construct(private readonly LoggerInterface $logger, private readonly StringUtils $stringUtils) {}

    /**
     * @param array{Events: array<string, array<int, array{Text: string, Start: string, End: string, Layer?: string, Actor?: string, MarginL?: string, MarginR?: string, MarginV?: string, Effect?: string}>>, 'V4 Styles'?: array<string, array<string, mixed>>, 'V4+ Styles'?: array<string, array<string, mixed>>} $assArray
     * @return Result<bool>
     */
    public function canConvertAss($assArray): Result
    {
        $styling = $this->styling($assArray);
        if ($styling->isFailure()) {
            return $styling;
        }

        return Result::successWithBool(!$this->warnUnconvertible($styling->getValue()), '', LogLevel::Debug);
    }

    /** Logs why a script cannot be converted, and answers whether it said anything. */
    public function warnUnconvertible(AssStyling $styling): bool
    {
        $warning = match ($styling) {
            AssStyling::Plain => '',
            AssStyling::NoEvents => 'Parsed ASS array is empty',
            AssStyling::NonStandardTags => 'Skipping. Subtitle has non-standard ASS tags.',
            AssStyling::PositionedOverlap => 'Skipping. Subtitle has ASS positioning tags and overlapping times.',
            AssStyling::NonDefaultStyles => 'Skipping. Subtitle has non-default ASS properties.',
        };
        if ($warning !== '') {
            $this->logger->warning($warning);
        }

        return $warning !== '';
    }

    /**
     * What the script holds that SRT cannot show, the first finding in the order
     * {@see canConvertAss()} checks. It logs no warning, so a preview can ask without adding
     * a row to the Events page.
     *
     * @param array{Events: array<string, array<int, array{Text: string, Start: string, End: string, Layer?: string, Actor?: string, MarginL?: string, MarginR?: string, MarginV?: string, Effect?: string}>>, 'V4 Styles'?: array<string, array<string, mixed>>, 'V4+ Styles'?: array<string, array<string, mixed>>} $assArray
     * @return Result<AssStyling>
     */
    public function styling($assArray): Result
    {
        // An Events section with only its Format line, or only comments, holds no dialogue.
        if (empty($assArray) || ($assArray['Events']['Dialogue'] ?? []) === []) {
            return Result::successWithObject(AssStyling::NoEvents, '', LogLevel::Debug);
        }

        $nonStandardResult = $this->hasNonStandardAssTags($assArray);
        if ($nonStandardResult->isFailure()) {
            return $nonStandardResult;
        }
        if ($nonStandardResult->getValue()) {
            return Result::successWithObject(AssStyling::NonStandardTags, '', LogLevel::Debug);
        }

        $positioningResult = $this->hasAssPositioningTags($assArray);
        if ($positioningResult->isFailure()) {
            return $positioningResult;
        }
        $overlappingResult = $this->hasOverlappingTimes($assArray);
        if ($overlappingResult->isFailure()) {
            return $overlappingResult;
        }
        if ($positioningResult->getValue() && $overlappingResult->getValue()) {
            return Result::successWithObject(AssStyling::PositionedOverlap, '', LogLevel::Debug);
        }

        $nonDefaultsResult = $this->hasNonDefaults($assArray);
        if ($nonDefaultsResult->isFailure()) {
            return $nonDefaultsResult;
        }

        return Result::successWithObject($nonDefaultsResult->getValue() ? AssStyling::NonDefaultStyles : AssStyling::Plain, '', LogLevel::Debug);
    }


    /**
     * @param array{Events: array<string, array<int, array{Text: string, Start: string, End: string, Layer?: string, Actor?: string, MarginL?: string, MarginR?: string, MarginV?: string, Effect?: string}>>, 'V4 Styles'?: array<string, array<string, mixed>>, 'V4+ Styles'?: array<string, array<string, mixed>>} $assArray
     * @return Result<bool>
     */
    public function hasNonDefaults($assArray): Result
    {
        if (empty($assArray) || !isset($assArray['Events'])) {
            return Result::invalidArgumentFailure('Parsed ASS array is empty', LogLevel::Error);
        }

        $hasLayers = false;
        $hasActors = false;
        $hasMargins = false;
        $hasEffects = false;

        $hasNonDefaultHeaders = false;
        $hasNonDefaultStyles = false;

        $defaultHeaders = ['Script Info', 'V4 Styles', 'V4+ Styles', 'Events'];
        foreach ($assArray as $header => $array) {
            if (!in_array($header, $defaultHeaders, true)) {
                $this->logger->verbose('Non-default headers: ' . $header);
                $hasNonDefaultHeaders = true;
            }
            if ($hasNonDefaultHeaders) {
                return Result::successWithBool(true, '', LogLevel::Debug);
            }
        }

        if (isset($assArray['V4 Styles'])) {
            $styles = $assArray['V4 Styles'];
        } elseif (isset($assArray['V4+ Styles'])) {
            $styles = $assArray['V4+ Styles'];
        } else {
            return Result::unexpectedValueFailure('Unexpected ASS style version.');
        }

        $default = [
            'Fontname'        => ['sans-serif', 'Arial'],
            'PrimaryColour'   => ['&H00FFFFFF', '&Hffffff'],
            'SecondaryColour' => ['&H00FFFFFF', '&Hffffff'],
            'OutlineColour'   => ['&H000F0F0F', '&H0'],
            'BackColour'      => ['&H000F0F0F', '&H0'],
            'Bold'            => [0],
            'Italic'          => [0],
            'Underline'       => [0],
            'StrikeOut'       => [0],
            'BorderStyle'     => [1],
        ];

        foreach ($styles as $styleName => $style) {
            if ($styleName !== 'Default') {
                $this->logger->verbose('Non-default style name: ' . LogText::name($styleName));
                $hasNonDefaultStyles = true;
            }

            foreach ($default as $defaultKey => $defaultValue) {
                if (!isset($style[$defaultKey])) {
                    continue;
                }
                $styleValue = $style[$defaultKey];
                /** @var string $styleValue */
                if (!in_array($styleValue, $defaultValue, false)) {
                    $this->logger->verbose('Non-default ' . $defaultKey . ': ' . $styleValue
                        . ' (valid defaults: ' . implode(', ', $defaultValue) . ')');
                    $hasNonDefaultStyles = true;
                }
            }

            if ($hasNonDefaultStyles) {
                return Result::successWithBool(true, '', LogLevel::Debug);
            }
        }

        //v4+
        $validLineKeys = ['Name', 'Layer', 'Start', 'End', 'Style', 'Actor', 'MarginL', 'MarginR', 'MarginV', 'Effect', 'Text'];
        //v4
        $validLineKeys = array_merge($validLineKeys, ['Marked']);

        foreach ($assArray['Events'] as $eventName => $lines) {
            if ($eventName !== 'Dialogue') {
                return Result::unexpectedValueFailure('Unexpected event name : ' . LogText::name($eventName));
            }

            foreach ($lines as $lineNum => $line) {
                foreach ($line as $lineKey => $lineValue) {
                    if (!in_array($lineKey, $validLineKeys, true)) {
                        return Result::unexpectedValueFailure('Unexpected line key : ' . $lineKey);
                    }
                }

                if (!isset($line['Text'])) {
                    return Result::unexpectedValueFailure('No text field for line : ' . $lineNum);
                }

                if (isset($line["Layer"]) && (int) $line["Layer"] !== 0) {
                    $this->logger->verbose('Layer Found in line ' . $lineNum . ' : ' . $line['Layer']);
                    $hasLayers = true;
                }
                if (isset($line['Actor'], $line['Effect']) && $line['Effect'] !== '') {
                    $this->logger->verbose('Actor Found in line ' . $lineNum . ' : ' . $line['Actor']);
                    $hasActors = true;
                }
                if (((isset($line['MarginL']) && (int) $line['MarginL'] !== 0)
                    || (isset($line['MarginR']) && (int) $line['MarginR'] !== 0)
                    || (isset($line['MarginV']) && (int) $line['MarginV'] !== 0))) {
                    $this->logger->verbose('Margins Found in line ' . $lineNum . ' : ' . $line['Text']);
                    $hasMargins = true;
                }
                if (isset($line['Effect']) && $line['Effect'] !== '') {
                    $this->logger->verbose('Effect Found in line ' . $lineNum . ' : ' . $line['Effect']);
                    $hasEffects = true;
                }

                if ($hasLayers || $hasActors || $hasMargins || $hasEffects) {
                    return Result::successWithBool(true, '', LogLevel::Debug);
                }
            }
        }
        return Result::successWithBool(false, '', LogLevel::Debug);
    }

    /**
     * @param array{Events: array<string, array<int, array{Text: string, Start: string, End: string, Layer?: string, Actor?: string, MarginL?: string, MarginR?: string, MarginV?: string, Effect?: string}>>, 'V4 Styles'?: array<string, array<string, mixed>>, 'V4+ Styles'?: array<string, array<string, mixed>>} $assArray
     * @param string $regex
     * @param string $type
     * @return Result<bool>
     */
    private function hasAssTags(array $assArray, string $regex, string $type): Result
    {
        if (empty($assArray) || !isset($assArray['Events'])) {
            return Result::invalidArgumentFailure("Parsed ASS array is empty", LogLevel::Error);
        }

        foreach ($assArray['Events'] as $eventName => $lines) {
            if ($eventName !== 'Dialogue') {
                return Result::unexpectedValueFailure('Unexpected event name : ' . LogText::name($eventName));
            }

            foreach ($lines as $lineNum => $line) {
                if (preg_match('/' . $regex . '/im', $line["Text"])) {
                    $text = $this->extractAssTaggedContent($line['Text']);
                    $this->logger->verbose('Found ASS ' . $type . ' Tags at line ' . $lineNum + 1 . ' : ' . $text);
                    return Result::successWithBool(true, '', LogLevel::Debug);
                }
            }
        }
        return Result::successWithBool(false, '', LogLevel::Debug);
    }

    private function extractAssTaggedContent(string $str, int $maxLength = 50): string
    {

        if (preg_match('/\{\\\\.*?}/', $str, $matches)) {
            $str = implode($matches);
        }
        if (strlen($str) > $maxLength) {
            $str = substr($str, 0, $maxLength - 3) . "...";
        }
        return mb_trim($str);
    }

    /**
     * @param array{Events: array<string, array<int, array{Text: string, Start: string, End: string, Layer?: string, Actor?: string, MarginL?: string, MarginR?: string, MarginV?: string, Effect?: string}>>, 'V4 Styles'?: array<string, array<string, mixed>>, 'V4+ Styles'?: array<string, array<string, mixed>>} $assArray
     * @return Result<bool>
     */
    public function hasNonStandardAssTags(array $assArray): Result
    {
        return $this->hasAssTags($assArray, '\{\\\\(?!an\d*(?=\})|i[0-1]?(?=\})|b\d*(?=\})).+?\}', 'Non-Standard');
    }

    /**
     * @param array{Events: array<string, array<int, array{Text: string, Start: string, End: string, Layer?: string, Actor?: string, MarginL?: string, MarginR?: string, MarginV?: string, Effect?: string}>>, 'V4 Styles'?: array<string, array<string, mixed>>, 'V4+ Styles'?: array<string, array<string, mixed>>} $assArray
     * @return Result<bool>
     */
    public function hasAssPositioningTags(array $assArray): Result
    {
        return $this->hasAssTags($assArray, '\{\\\\an\d}', 'Positioning');
    }

    /**
     * @param array{Events: array<string, array<int, array{Text: string, Start: string, End: string, Layer?: string, Actor?: string, MarginL?: string, MarginR?: string, MarginV?: string, Effect?: string}>>, 'V4 Styles'?: array<string, array<string, mixed>>, 'V4+ Styles'?: array<string, array<string, mixed>>} $assArray
     * @return Result<bool>
     */
    public function hasOverlappingTimes(array $assArray): Result
    {
        // The Events section and a Dialogue must both be present.
        if (!isset($assArray['Events']['Dialogue']) || count($assArray['Events']['Dialogue']) < 2) {
            return Result::successWithBool(false, '', LogLevel::Debug); // Need at least 2 lines to check for overlap
        }

        $dialogues = $assArray['Events']['Dialogue'];

        // `StringUtils` is the one subtitle-time parser. A second copy here disagrees with
        // it on the input its own docblock says arrives routinely: an ASS event whose
        // `Start` is empty or carries no fractional part, which a mangled `Format:` line
        // produces. `StringUtils` reads that as 0.0, while a blind
        // `[$h, $m, $s] = explode(':', $time)` raises "Undefined array key 1", measured as
        // three warnings for `''` and one for a time with no `.`, for every ASS track
        // `canConvertAss()` inspects. The unit is seconds rather than milliseconds, which
        // changes nothing the comparison asks, because both sides convert the same way and
        // equal times stay equal.
        $seconds = fn(string $time): float => $this->stringUtils->convertSubtitleTimeToSeconds($time);

        // Sort by start time, for chronological order.
        usort($dialogues, static fn(array $a, array $b): int => $seconds($a['Start']) <=> $seconds($b['Start']));

        // Check each consecutive pair for an overlap.
        for ($i = 0; $i < count($dialogues) - 1; $i++) {
            $currentEnd = $seconds($dialogues[$i]['End']);
            $nextStart = $seconds($dialogues[$i + 1]['Start']);

            // An overlap is a current end time past the next start time. Equal times are
            // allowed, so currentEnd === nextStart is not an overlap.
            if ($currentEnd > $nextStart) {
                return Result::successWithBool(true, '', LogLevel::Debug);
            }
        }

        return Result::successWithBool(false, '', LogLevel::Debug);
    }
}
