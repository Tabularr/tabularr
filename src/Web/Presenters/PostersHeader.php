<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\Cast;
use App\MediaTable\Fields\PageResolvedFields;
use App\Web\Query\PostersViewColumns;
use App\Web\Query\TitleColumnValues;

/**
 * One header of the Posters view: the column's name, whether titles sort by it, its tooltip, and
 * whether it is one of the view's fixed columns, which read the names
 * {@see PostersViewColumns::FIXED} gives them.
 */
final readonly class PostersHeader
{
    private function __construct(
        public string $key,
        public string $label,
        public string $tooltip,
        public bool $sorts,
        public bool $fixed,
    ) {}

    /**
     * @param list<array<string, mixed>> $configs the view's columns, see {@see PostersViewColumns::compose()}
     * @param array<string, array<string, mixed>> $metadataByKey catalog rows
     * @return list<self>
     */
    public static function of(array $configs, array $metadataByKey): array
    {
        $byKey = [];
        foreach ($configs as $config) {
            $byKey[Cast::toString($config['key'] ?? '')] = $config;
        }
        $labels = (new HeaderLabelResolver())->resolve(array_keys($byKey), $byKey, $metadataByKey);
        $headers = [];
        foreach ($labels as $key => ['label' => $label, 'tooltip' => $tooltip]) {
            $fixed = ($byKey[$key]['fixed'] ?? false) === true;
            $name = $fixed ? (PostersViewColumns::FIXED[$key] ?? $label) : $label;
            if ($key === TitleColumnValues::TITLE_COLUMN) {
                $headers[] = new self($key, $name, 'Sorts by the name of the title', true, $fixed);
                continue;
            }
            $sorts = TitleColumnValues::canSort($key);
            $headers[] = new self($key, $name, $sorts ? $tooltip : self::whyNoSort($key, $name), $sorts, $fixed);
        }

        return $headers;
    }

    /** Why titles do not sort by a column, which its gray name's tooltip says. */
    private static function whyNoSort(string $key, string $name): string
    {
        return PageResolvedFields::isKey($key)
            ? $name . ' is worked out after the page is read, so titles cannot be sorted by it'
            : $name . ' differs from file to file';
    }
}
