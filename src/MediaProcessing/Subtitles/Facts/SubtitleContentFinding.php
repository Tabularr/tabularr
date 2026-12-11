<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

use App\Core\Utils\Json;

/**
 * What one {@see SubtitleContentCheck} found in a subtitle's content: how many cues, and the text
 * of one of them as an example. A check that found nothing has no finding.
 */
final readonly class SubtitleContentFinding
{
    /** The most characters of an example, so a long cue does not fill the tooltip. */
    public const int EXAMPLE_LENGTH = 80;

    /**
     * @param int $count the cues the check found, above zero
     * @param string $example the text of one of them on one line, at most {@see EXAMPLE_LENGTH} characters, or empty
     */
    public function __construct(
        public SubtitleContentCheck $check,
        public int $count,
        public string $example,
    ) {}

    /** A finding whose example is a cue's text brought to one line and cut to {@see EXAMPLE_LENGTH} characters. */
    public static function of(SubtitleContentCheck $check, int $count, string $cueText): self
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', strip_tags($cueText)));
        if (mb_strlen($line) > self::EXAMPLE_LENGTH) {
            $line = rtrim(mb_substr($line, 0, self::EXAMPLE_LENGTH - 1)) . '…';
        }

        return new self($check, $count, $line);
    }

    /**
     * The alert's whole sentence, which its tooltip shows.
     *
     * @param bool $inEditSubtitles whether the sentence stands in Edit Subtitles, which it then does not name
     */
    public function sentence(bool $inEditSubtitles = false): string
    {
        return $this->check->sentence($this->count, $this->example, $inEditSubtitles);
    }

    /**
     * The findings a kept row holds, from the JSON {@see toJson()} wrote. A finding of a check
     * this version does not know, and one that is malformed, is left out.
     *
     * @return list<self>
     */
    public static function listFromJson(?string $json): array
    {
        $findings = [];
        foreach (Json::decodeArrayOrEmpty((string) $json) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $check = is_string($row['check'] ?? null) ? SubtitleContentCheck::tryFrom($row['check']) : null;
            $count = $row['count'] ?? null;
            if ($check === null || !is_int($count) || $count < 1) {
                continue;
            }
            $findings[] = new self($check, $count, is_string($row['example'] ?? null) ? $row['example'] : '');
        }

        return $findings;
    }

    /**
     * @param list<self> $findings
     */
    public static function toJson(array $findings): string
    {
        return Json::encodeValue(
            array_map(static fn(self $finding): array => ['check' => $finding->check->value, 'count' => $finding->count, 'example' => $finding->example], $findings),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        ) ?? '[]';
    }
}
