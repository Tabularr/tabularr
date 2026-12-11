<?php

declare(strict_types=1);

namespace App\Core\Models;

use App\Core\Logging\LogText;
use App\Core\Utils\PathNormalizer;

/**
 * A sentence that names paths, with each path kept apart from the words, so the code that shows
 * the sentence decides how a path is spelled.
 *
 * A message written below `App\Web`, such as a refused library save, can spell a path only as
 * the server holds it, because the mount map that turns it into the path a person's own computer
 * uses is applied by the web layer's path display. A failure that carries one of
 * these with {@see Result::withPathMessage()} lets {@see ReaderMessage::of()} spell its paths
 * through the speller the answer hands it, so the message names a path as the Libraries page
 * shows it.
 *
 * The template names each path and each other value by a placeholder such as `{path}`, and one
 * pass replaces them all, so a library name that happens to hold a placeholder's text is left as
 * it is.
 */
final class PathMessage
{
    /**
     * @param array<string, string> $paths placeholder => path as the server holds it
     * @param array<string, string> $words placeholder => text shown as it is
     */
    private function __construct(
        private readonly string $template,
        private readonly array  $paths,
        private readonly array  $words,
    ) {}

    /**
     * @param array<string, string> $paths placeholder => path as the server holds it
     * @param array<string, string> $words placeholder => text shown as it is
     */
    public static function of(string $template, array $paths, array $words = []): self
    {
        return new self($template, $paths, $words);
    }

    /**
     * This sentence and then `$next`, joined by `$separator`, with the paths and words of both.
     * Each placeholder names one value, so the two sentences use placeholders of their own.
     */
    public function followedBy(string $separator, self $next): self
    {
        return new self($this->template . $separator . $next->template, $this->paths + $next->paths, $this->words + $next->words);
    }

    /** Whether the sentence has no words, as a reason with nothing to add has none. */
    public function isEmpty(): bool
    {
        return $this->template === '';
    }

    /**
     * The sentence with each path spelled by `$spell`. A path keeps its names in reading order
     * through {@see LogText::path()}, so a right-to-left folder name does not turn the words
     * around it.
     *
     * @param \Closure(string): string $spell
     */
    public function spelled(\Closure $spell): string
    {
        $paths = array_map(static fn(string $path): string => LogText::path($spell($path)), $this->paths);

        return strtr($this->template, $paths + $this->words);
    }

    /**
     * The sentence with each path spelled as the server holds it, with the separators its root
     * calls for, which is what the log and every reader without a mount map read.
     */
    public function text(): string
    {
        return $this->spelled(PathNormalizer::forDisplay(...));
    }
}
