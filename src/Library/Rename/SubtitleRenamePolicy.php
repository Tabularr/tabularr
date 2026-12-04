<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaProcessing\Subtitles\Naming\SubtitleFileNamer;

/** Preserves subtitle filename tags while rename rules change the title portion. */
final readonly class SubtitleRenamePolicy
{
    public function __construct(
        private SubtitleNameParser $parser,
        private RenameRuleEngine $engine,
    ) {}

    /** The recognized subtitle suffix, including its leading dots. */
    public function tags(string $filename): string
    {
        return in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), SubtitleFormat::EXTENSIONS, true)
            ? $this->parser->tagSuffix($filename)
            : '';
    }

    /** @return array{extensions: list<string>, words: list<string>, flags: list<string>} The vocabulary for the browser preview. */
    public function previewVocabulary(): array
    {
        return ['extensions' => SubtitleFormat::EXTENSIONS, 'words' => $this->parser->tagWords(), 'flags' => $this->parser->flagWords()];
    }

    /** Applies rules to the title and extension while keeping the original tags. */
    public function computeName(string $filename, RenameRules $rules, int $index, bool $preserve): string
    {
        $tags = $preserve ? $this->tags($filename) : '';
        $name = $this->engine->computeName($this->withoutTags($filename, $tags), $rules, $index);

        return $this->restore($name, $filename, $preserve);
    }

    /** Keeps the source's tags on an entered or rendered name without duplicating them. */
    public function restore(string $name, string $source, bool $preserve): string
    {
        $tags = $preserve ? $this->tags($source) : '';
        if ($tags === '') {
            return $name;
        }
        $bare = $this->withoutTags($name, $this->tags($name));
        $extension = pathinfo($bare, PATHINFO_EXTENSION);
        $dot = strrpos($bare, '.');
        if ($dot === false || $dot === 0) {
            return $bare . $tags;
        }

        return substr($bare, 0, $dot) . $tags . '.' . $extension;
    }

    /** Places a conflict counter before preserved tags and the extension. */
    public function numbered(string $name, int $counter, bool $preserve): string
    {
        return SubtitleFileNamer::numbered($name, $this->stemBeforeCounter($name, $preserve), $counter);
    }

    /**
     * The end of the name {@see numbered()} gives, from the counter on and without the dot
     * before it, as `2.mkv` or `2.en.srt`. A shortener that is told to keep this end cuts the
     * title in front of it, so the counter stays.
     */
    public function numberedEnd(string $name, int $counter, bool $preserve): string
    {
        return $counter . substr($name, strlen($this->stemBeforeCounter($name, $preserve)));
    }

    /** The part of the name a conflict counter follows: the name without its tags and extension. */
    private function stemBeforeCounter(string $name, bool $preserve): string
    {
        $tags = $preserve ? $this->tags($name) : '';
        $bare = $this->withoutTags($name, $tags);
        $dot = strrpos($bare, '.');

        return $dot !== false && $dot > 0 ? substr($bare, 0, $dot) : $bare;
    }

    /** Removes a recognized tag suffix while keeping the final extension. */
    private function withoutTags(string $name, string $tags): string
    {
        if ($tags === '') {
            return $name;
        }
        $dot = strrpos($name, '.');
        if ($dot === false || $dot === 0) {
            return $name;
        }

        return substr($name, 0, $dot - strlen($tags)) . substr($name, $dot);
    }
}
