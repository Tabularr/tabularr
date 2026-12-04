<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Conversion;

/**
 * Translates one cue's formatting while retaining visible text outside drawing mode.
 *
 * A tag {@see AssTagsKept} keeps is written back as an override block where it stood, and is
 * neither translated nor counted. A kept position tag leaves the cue unplaced, because the cue
 * still carries its position and needs no merge with the cues it overlaps.
 */
final class AssSrtCueText
{
    /** @var array<string, bool> */
    private array $ass = ['i' => false, 'b' => false, 'u' => false];
    /** @var array<string, int> */
    private array $html = ['i' => 0, 'b' => 0, 'u' => 0];
    /** @var list<string> */
    private array $open = [];
    private bool $drawing = false;
    private bool $alignment = false;
    public bool $placed = false;
    public int $rank = 2;
    /** @var array<string, int> */
    public array $translated = [];
    /** @var array<string, int> */
    public array $removed = [];
    private string $output = '';
    /** The kept tags of the blocks read since the last text, written before the next text. */
    private string $keptBlocks = '';

    public function __construct(private readonly AssTagsKept $kept = new AssTagsKept()) {}

    public function convert(string $text): string
    {
        foreach (AssOverrideBlocks::parts($text, true) as $part) {
            if ($part['block'] !== null) {
                $tags = AssOverrideBlocks::tags($part['block']);
                if ($tags === []) {
                    $this->count('override', false);
                }
                $kept = [];
                foreach ($tags as $tag) {
                    $tag = trim($tag);
                    if ($tag !== '' && $this->kept->keeps($tag)) {
                        $kept[] = $tag;
                        continue;
                    }
                    $this->tag($tag);
                }
                if ($kept !== []) {
                    $this->keptBlocks .= '{\\' . implode('\\', $kept) . '}';
                }
                continue;
            }
            if ($this->drawing) {
                continue;
            }
            $plain = preg_replace_callback('/\\\\([Nnh])/', function (array $match): string {
                $this->count($match[1], true);
                return $match[1] === 'N' ? "\n" : ' ';
            }, $part['text']) ?? $part['text'];
            $pieces = preg_split('/(<\/?(?:i|b|u)\s*>|<\/?font\b[^>]*>)/i', $plain, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
            foreach ($pieces as $piece) {
                if (preg_match('/^<(\/?)([ibu])\s*>$/i', $piece, $match)) {
                    $name = strtolower($match[2]);
                    $this->html[$name] = max(0, $this->html[$name] + ($match[1] === '' ? 1 : -1));
                } elseif (!preg_match('/^<\/?font\b/i', $piece) && $piece !== '') {
                    $this->append($piece);
                }
            }
        }
        $this->output .= $this->keptBlocks;
        $this->keptBlocks = '';
        $this->setOpen([]);
        return trim($this->output);
    }

    private function tag(string $tag): void
    {
        if (preg_match('/^([ibu])(-?\d+)$/', $tag, $match)) {
            $value = (int) $match[2];
            $this->ass[$match[1]] = $match[1] === 'b' ? $value === 1 || $value >= 700 : $value === 1;
            $this->count($match[1], true);
            return;
        }
        if (str_starts_with($tag, 'r')) {
            $this->ass = ['i' => false, 'b' => false, 'u' => false];
            $this->html = ['i' => 0, 'b' => 0, 'u' => 0];
            $this->count('r', true);
            return;
        }
        if (preg_match('/^p(\d+)$/', $tag, $match)) {
            $this->drawing = (int) $match[1] > 0;
            $this->count('p', false);
            return;
        }
        if (preg_match('/^(an|a)(\d+)$/', $tag, $match)) {
            $this->placed = true;
            if (!$this->alignment) {
                $value = (int) $match[2];
                $top = $match[1] === 'an' ? $value >= 7 && $value <= 9 : $value >= 5 && $value <= 7;
                $middle = $match[1] === 'an' ? $value >= 4 && $value <= 6 : $value >= 9 && $value <= 11;
                $this->rank = $top ? 0 : ($middle ? 1 : 2);
                $this->alignment = true;
            }
        } elseif (preg_match('/^(pos|move|org)(?:\(|$)/', $tag)) {
            $this->placed = true;
            if (!$this->alignment && !str_starts_with($tag, 'org')) {
                $this->rank = 1;
            }
        }
        $this->count(AssTagsKept::nameOf($tag), false);
    }

    private function count(string $kind, bool $translated): void
    {
        if ($translated) {
            $this->translated[$kind] = ($this->translated[$kind] ?? 0) + 1;
        } else {
            $this->removed[$kind] = ($this->removed[$kind] ?? 0) + 1;
        }
    }

    private function append(string $text): void
    {
        $this->output .= $this->keptBlocks;
        $this->keptBlocks = '';
        $desired = [];
        foreach ($this->ass as $name => $on) {
            if ($on || $this->html[$name] > 0) {
                $desired[] = $name;
            }
        }
        $this->setOpen($desired);
        $this->output .= $text;
    }

    /** @param list<string> $desired */
    private function setOpen(array $desired): void
    {
        $common = 0;
        while (isset($this->open[$common], $desired[$common]) && $this->open[$common] === $desired[$common]) {
            $common++;
        }
        foreach (array_reverse(array_slice($this->open, $common)) as $name) {
            $this->output .= '</' . $name . '>';
        }
        foreach (array_slice($desired, $common) as $name) {
            $this->output .= '<' . $name . '>';
        }
        $this->open = $desired;
    }
}
