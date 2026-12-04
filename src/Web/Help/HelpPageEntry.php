<?php

declare(strict_types=1);

namespace App\Web\Help;

use App\Core\Utils\Cast;

/**
 * One help page as the index lists it: its path, its header and its headings.
 */
final readonly class HelpPageEntry
{
    /**
     * @param string $path The website's path without its leading slash, such as `guides/your-library/add-a-library`, or a group's, such as `manual/subtitle-tasks`.
     * @param list<string> $where The places in the app the page covers.
     * @param list<array{level: int, id: string, text: string}> $toc The `##` and `###` headings.
     * @param list<string> $help The topics the page claims, each with an optional anchor, as `HelpTopic::parse()` reads them.
     * @param int|null $start The page's place in the Help page's Start Here list, or null when it has none.
     * @param string $parent The slug of the page this one sits under, or empty.
     * @param list<string> $folds The labels of the page's folds, which the search reads with the headings.
     */
    public function __construct(
        public string $path,
        public string $sectionTitle,
        public string $groupTitle,
        public string $title,
        public string $description,
        public array $where,
        public int $minutes,
        public array $toc,
        public array $help = [],
        public ?int $start = null,
        public string $parent = '',
        public array $folds = [],
    ) {}

    /**
     * One page of the index, or null when it has no path of two or three segments or no title.
     *
     * @param array<mixed> $data
     */
    public static function fromArray(array $data, string $sectionTitle, string $groupTitle): ?self
    {
        $path = Cast::toString($data['path'] ?? '');
        $title = Cast::toString($data['title'] ?? '');
        if (preg_match('~^[a-z0-9-]+/[a-z0-9-]+(?:/[a-z0-9-]+)?$~', $path) !== 1 || $title === '') {
            return null;
        }

        $toc = [];
        foreach (Cast::toList($data['toc'] ?? []) as $heading) {
            if (is_array($heading)) {
                $toc[] = [
                    'level' => Cast::toInt($heading['level'] ?? 2),
                    'id'    => Cast::toString($heading['id'] ?? ''),
                    'text'  => Cast::toString($heading['text'] ?? ''),
                ];
            }
        }

        return new self(
            $path,
            $sectionTitle,
            $groupTitle,
            $title,
            Cast::toString($data['description'] ?? ''),
            Cast::toStringList($data['where'] ?? []),
            max(1, Cast::toInt($data['minutes'] ?? 1)),
            $toc,
            Cast::toStringList($data['help'] ?? []),
            is_int($data['start'] ?? null) ? $data['start'] : null,
            Cast::toString($data['parent'] ?? ''),
            Cast::toStringList($data['folds'] ?? []),
        );
    }

    /** The page's address in the app, such as `/help/guides/your-library/add-a-library`. */
    public function url(): string
    {
        return HelpPages::PREFIX . '/' . $this->path;
    }
}
