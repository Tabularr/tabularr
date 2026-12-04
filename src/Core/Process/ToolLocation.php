<?php

declare(strict_types=1);

namespace App\Core\Process;

/**
 * A tool that will run: where its file is, and how it was found.
 *
 * The pair travels together because either half alone is half an answer. The path is what a
 * command names when the operating system cannot find the tool on its own, and the source is
 * the only thing that says whether that is the case. See {@see ToolSource}.
 */
final readonly class ToolLocation
{
    public function __construct(
        public string $path,
        public ToolSource $source,
    ) {}

    /**
     * The program a command names for this tool.
     *
     * It is the bare name when the operating system will find the same file itself, and the
     * absolute path otherwise. See {@see ToolSource::isFoundByTheOperatingSystem()}.
     */
    public function program(ExternalTool $tool): string
    {
        return $this->source->isFoundByTheOperatingSystem() ? $tool->value : $this->path;
    }

    /** @return array{path: string, source: string} */
    public function toArray(): array
    {
        return ['path' => $this->path, 'source' => $this->source->value];
    }

    /**
     * Rebuilds from {@see toArray()}, and returns null when the stored shape is not one.
     *
     * It is tolerant rather than strict, because it crosses a cache that outlives the code
     * that wrote it. An entry stored by an older build is discarded and re-probed at the
     * cost of one PATH walk, where a type error would take down the request.
     */
    public static function fromArray(mixed $stored): ?self
    {
        if (!is_array($stored) || !is_string($stored['path'] ?? null) || !is_string($stored['source'] ?? null)) {
            return null;
        }

        $source = ToolSource::tryFrom($stored['source']);

        return $source === null ? null : new self($stored['path'], $source);
    }
}
