<?php

declare(strict_types=1);

namespace Tests\Support\Views;

/**
 * The string literals of one expression, joined into one piece of markup.
 *
 * HoverOverlapScanner feeds it literals and the code between them. The code between two
 * literals, and each `${…}` of a template, becomes a `\x01N\x02` hole whose code is kept, so
 * the scanner can read what it writes. The piece keeps its literals' line breaks and starts
 * on its first literal's line.
 */
final class MarkupRun
{
    private string $masked = '';

    /** @var list<string> */
    private array $holes = [];

    private string $gap = '';
    private bool $started = false;
    private int $line = 1;

    /**
     * @param list<string> $templateHoles the code for each `\x03N\x04` marker in the text
     */
    public function literal(string $text, int $line, array $templateHoles = []): void
    {
        if (!$this->started) {
            $this->started = true;
            $this->line = $line;
        } elseif (trim($this->gap) !== '') {
            $this->masked .= $this->hole($this->gap);
        }
        $this->masked .= str_repeat("\n", substr_count($this->gap, "\n"));
        $this->gap = '';
        $this->masked .= (string) preg_replace_callback(
            '/\x03(\d+)\x04/',
            fn(array $m): string => $this->hole($templateHoles[(int) $m[1]] ?? ''),
            $text,
        );
    }

    /** Code between two literals, kept only once the piece has begun. */
    public function code(string $code): void
    {
        if ($this->started) {
            $this->gap .= $code;
        }
    }

    /**
     * Ends the piece and starts the next.
     *
     * @return array{0: string, 1: list<string>}|null the masked markup and its holes, or null
     *         when the literals held no tag
     */
    public function finish(): ?array
    {
        $piece = $this->started && str_contains($this->masked, '<')
            ? [str_repeat("\n", $this->line - 1) . $this->masked, $this->holes]
            : null;
        $this->masked = '';
        $this->holes = [];
        $this->gap = '';
        $this->started = false;

        return $piece;
    }

    private function hole(string $code): string
    {
        $this->holes[] = $code;

        return "\x01" . (count($this->holes) - 1) . "\x02";
    }
}
