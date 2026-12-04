<?php

declare(strict_types=1);

namespace Site\Releases;

/**
 * One platform of `releases.yaml`: how the picker, the panel and the home page's band name it,
 * its install steps as Markdown, and its files.
 */
final readonly class Platform
{
    /** The token in `steps` that the published image's address replaces. */
    public const string IMAGE_TOKEN = '{image}';

    /** @var array<string, Fields::*> */
    public const array KEYS = [
        'id'      => Fields::TEXT,
        'name'    => Fields::TEXT,
        'picker'  => Fields::TEXT,
        'band'    => Fields::TEXT,
        'title'   => Fields::TEXT,
        'summary' => Fields::TEXT,
        'tested'  => Fields::BLANK,
        'guide'   => Fields::TEXT,
        'files'   => Fields::LIST,
        'image'   => Fields::OPTIONAL,
        'steps'   => Fields::TEXT,
        'note'    => Fields::BLANK,
    ];

    /**
     * @param string            $tested What the line "Tested on …" names, or blank.
     * @param string            $guide  The install guide's page, as `guides/<group>/<page>`.
     * @param list<ReleaseFile> $files
     * @param string            $image  The published image's address with its tag, or blank.
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $picker,
        public string $band,
        public string $title,
        public string $summary,
        public string $tested,
        public string $guide,
        public array $files,
        public string $image,
        private string $steps,
        public string $note,
    ) {}

    /**
     * The install steps as Markdown, or blank while they name an image that is not published.
     */
    public function steps(): string
    {
        if (!str_contains($this->steps, self::IMAGE_TOKEN)) {
            return $this->steps;
        }

        return $this->image === '' ? '' : str_replace(self::IMAGE_TOKEN, $this->image, $this->steps);
    }

    public static function isDownloadUrl(string $url): bool
    {
        return preg_match('~^https://[^\s"<>]+$~', $url) === 1;
    }

    /**
     * @return self|list<string>
     */
    public static function from(mixed $data, string $where): self|array
    {
        $problems = Fields::check($data, self::KEYS, $where);
        if ($problems !== [] || !is_array($data) || !is_array($data['files'])) {
            return $problems;
        }

        $id = Fields::text($data, 'id');
        if (preg_match('/^[a-z][a-z0-9-]*$/', $id) !== 1) {
            $problems[] = sprintf('%s has an id that is not lowercase letters, digits and hyphens', $where);
        }
        if (preg_match('~^guides/[a-z0-9-]+/[a-z0-9-]+$~', Fields::text($data, 'guide')) !== 1) {
            $problems[] = sprintf('%s has a guide that is not a page under guides/', $where);
        }

        $files = [];
        foreach ($data['files'] as $i => $entry) {
            $file = ReleaseFile::from($entry, sprintf('%s file %d', $where, (int) $i + 1));
            if (is_array($file)) {
                $problems = [...$problems, ...$file];
            } else {
                $files[] = $file;
            }
        }

        if ($problems !== []) {
            return $problems;
        }

        return new self(
            $id,
            Fields::text($data, 'name'),
            Fields::text($data, 'picker'),
            Fields::text($data, 'band'),
            Fields::text($data, 'title'),
            Fields::text($data, 'summary'),
            Fields::text($data, 'tested'),
            Fields::text($data, 'guide'),
            $files,
            Fields::text($data, 'image'),
            Fields::text($data, 'steps'),
            Fields::text($data, 'note'),
        );
    }
}
