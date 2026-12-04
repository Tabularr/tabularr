<?php

declare(strict_types=1);

namespace Site\Content;

/**
 * The open source projects the app thanks and the ones it learned from, read from
 * `content/credits.json`, which `tools/export-site-credits.php` writes from the app's
 * `App\Web\About\ProjectCredits`.
 *
 * @phpstan-type CreditArray array{name: string, url: string, license: string, role: string, homepage: bool}
 */
final readonly class Credits
{
    public const string FILE = 'credits.json';

    /**
     * @param list<CreditArray> $thanks
     * @param list<CreditArray> $inspiredBy
     */
    public function __construct(
        public array $thanks,
        public array $inspiredBy,
    ) {}

    /** The credits in a content folder, or none when the file is missing or unreadable. */
    public static function load(string $contentDir): self
    {
        $data = json_decode((string) @file_get_contents($contentDir . '/' . self::FILE), true);

        return is_array($data)
            ? new self(self::list($data['thanks'] ?? null), self::list($data['inspired_by'] ?? null))
            : new self([], []);
    }

    /**
     * The projects the home page's "Built with" strip names.
     *
     * @return list<CreditArray>
     */
    public function homepage(): array
    {
        return array_values(array_filter($this->thanks, static fn(array $credit): bool => $credit['homepage']));
    }

    /** @return list<CreditArray> */
    private static function list(mixed $entries): array
    {
        $list = [];
        foreach (is_array($entries) ? $entries : [] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $list[] = [
                'name'     => is_string($entry['name'] ?? null) ? $entry['name'] : '',
                'url'      => is_string($entry['url'] ?? null) ? $entry['url'] : '',
                'license'  => is_string($entry['license'] ?? null) ? $entry['license'] : '',
                'role'     => is_string($entry['role'] ?? null) ? $entry['role'] : '',
                'homepage' => ($entry['homepage'] ?? false) === true,
            ];
        }

        return $list;
    }
}
