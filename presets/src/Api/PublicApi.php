<?php

declare(strict_types=1);

namespace PresetSite\Api;

use Closure;
use PresetSite\Catalog\Catalog;
use PresetSite\Catalog\Preset;
use PresetSite\Collections\Collection;
use PresetSite\Collections\Collections;
use PresetSite\Community\PublicPresets;
use PresetSite\Database\Database;
use PresetSite\Database\DatabaseFailure;
use PresetSite\Host\SiteLog;
use PresetSite\Http\WebRequest;
use PresetSite\PageHandler;
use PresetSite\Ratings\Downloads;
use PresetSite\Ratings\Scores;
use Site\Http\Response;

/**
 * Answers Tabularr: the list of every public preset, one preset with its file, one collection, and that one
 * preset was saved.
 *
 * The list holds the presets people made alone, each with its file and its standing, in a few parts that an
 * app fetches together when one would be too big. A request is nobody's. No cookie of it is read, and what it
 * counts has no person. While the site is closed, and without a database, nothing people made is answered.
 */
final readonly class PublicApi implements PageHandler
{
    /** The version of the answers' shape, which every answer names. An app refuses one above what it knows. */
    public const int VERSION = 2;

    /** The list the app's preset browser reads, whose first part it is. */
    public const string LIST = '/api/2/index.json';

    /** The query string key of a later part, which holds the mark of the list it is a part of. */
    public const string MARK = WebRequest::API_KEYS[0];

    /** The most presets people made that the list holds, the latest first. */
    public const int MOST = 2_500;

    /** One preset, and that one was saved. */
    private const string PRESET = '~^/api/2/presets/([0-9a-f]{8})(\.json|/saved)$~D';

    /** One collection with its presets. */
    private const string COLLECTION = '~^/api/2/collections/([0-9a-f]{8})\.json$~D';

    /** A later part of the list, from the second to the 999th. The first part has its own address, `LIST`, alone. */
    private const string PART = '~^/api/2/index/([2-9]|[1-9]\d{1,2})\.json$~D';

    /** How an answer is written as JSON. */
    public const int JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /** A smaller answer is not worth compressing. */
    private const int COMPRESS_FROM = 1_024;

    /**
     * @param PublicPresets|null $community The presets people made, or null while the site is closed.
     * @param Database|null      $database  The database that the readers above share, which an answer of several
     *                                      reads reads at one moment, or null while the site is closed.
     */
    public function __construct(
        private Catalog $catalog,
        private ?PublicPresets $community = null,
        private ?Downloads $downloads = null,
        private ?SiteLog $log = null,
        private ?Scores $scores = null,
        private ?Collections $collections = null,
        private ?Database $database = null,
    ) {}

    /**
     * Every address under /api/, and /api itself, also in another case or with its slash written as `%2F`, so that
     * such an address answers not found as the API's addresses do, and not as a page of the website that is not there.
     */
    public function answers(string $path): bool
    {
        $start = strtolower(str_replace(['%2F', '%2f'], '/', substr($path, 0, 7)));

        return $start === '/api' || str_starts_with($start, '/api/');
    }

    /**
     * An address that is none of the API's answers not found to every method, so that no method makes an unknown
     * address, such as one of the first version's, read as one that exists. A save is posted, and everything else
     * is read.
     */
    public function handle(WebRequest $request): Response
    {
        $answer = self::route($request->path());
        if ($answer === null) {
            $response = self::json($request, 404, ['error' => 'not-found']);

            return $request->method() === 'HEAD' ? $response->withoutBody() : $response;
        }
        [$what, $named] = $answer;
        $isSaved        = $what === 'saved';
        if (!in_array($request->method(), $isSaved ? ['POST'] : ['GET', 'HEAD'], true)) {
            // No cache keeps it, as none keeps any other answer of the API.
            $refused = Response::methodNotAllowed()->with(['Allow' => $isSaved ? 'POST' : 'GET, HEAD', 'Cache-Control' => 'no-store']);

            return $request->method() === 'HEAD' ? $refused->withoutBody() : $refused;
        }
        try {
            $response = match ($what) {
                'list'       => $this->atOneMoment(fn(): Response => $this->list($request, (int) $named)),
                'collection' => $this->atOneMoment(fn(): Response => $this->collection($request, $named)),
                'preset'     => $this->preset($request, $named),
                'saved'      => $this->saved($request, $named),
            };
        } catch (DatabaseFailure $failure) {
            $this->log?->write('Online Presets was not answered. ' . $failure->getMessage());
            $response = self::json($request, 503, ['error' => 'unavailable']);
        }

        return $request->method() === 'HEAD' ? $response->withoutBody() : $response;
    }

    /**
     * What an address asks for, with the number of the part or the id it names, or null for an address that is
     * none of the API's.
     *
     * @return array{'list'|'collection'|'preset'|'saved', string}|null
     */
    private static function route(string $path): ?array
    {
        return match (true) {
            $path === self::LIST                          => ['list', '1'],
            preg_match(self::PART, $path, $m) === 1       => ['list', $m[1]],
            preg_match(self::COLLECTION, $path, $m) === 1 => ['collection', $m[1]],
            preg_match(self::PRESET, $path, $m) === 1     => [$m[2] === '/saved' ? 'saved' : 'preset', $m[1]],
            default                                       => null,
        };
    }

    /**
     * An answer of several reads, which all read the database at one moment, so that an approval or a rating made
     * while they run reaches all of them or none. Without it, a part of the list could name its presets by the mark of
     * the list before an approval and hold the newly approved version, and the app would never be told it changed.
     *
     * @param Closure(): Response $answer
     */
    private function atOneMoment(Closure $answer): Response
    {
        return $this->database === null ? $answer() : $this->database->snapshot($answer);
    }

    /**
     * A part of the list for the app. The first names the others and the collections, and a later one answers only
     * while the list and its collections are the ones its mark names, so that the parts an app fetches together
     * belong together. A later part without a mark is no part of any list.
     */
    private function list(WebRequest $request, int $number): Response
    {
        $collections = $this->collectionEntries();
        $parts       = ListParts::of($this->community?->listed(self::MOST) ?? [], $collections);
        $ids         = $parts->part($number) ?? [];
        $mark        = $request->query(self::MARK);
        if ($number > 1 && ($mark === '' || $ids === [] && $mark === $parts->mark)) {
            return self::json($request, 404, ['error' => 'not-found']);
        }
        if ($number > 1 && $mark !== $parts->mark) {
            return self::json($request, 409, ['error' => 'changed']);
        }
        $mean    = $ids === [] ? 0.0 : $this->scores?->mean() ?? 0.0;
        $presets = array_map(static fn(array $row): array => ListEntry::ofRow($row, $mean, $parts->in[(string) $row['id']] ?? []), $this->community?->listRows($ids) ?? []);
        if ($number > 1) {
            return self::json($request, 200, ['presets' => $presets]);
        }
        $later = [];
        for ($part = 2; $part <= count($parts->parts); $part++) {
            $later[] = '/api/2/index/' . $part . '.json?' . self::MARK . '=' . $parts->mark;
        }

        return self::json($request, 200, ['presets' => $presets, 'parts' => $later, 'collections' => $collections]);
    }

    /**
     * One collection with each of its presets that still show, with their files, which the app imports as one set. Each
     * preset a person made is the entry the list names it by.
     */
    private function collection(WebRequest $request, string $id): Response
    {
        $collection = $this->community === null ? null : $this->collections?->find($id);
        if ($collection === null) {
            return self::json($request, 404, ['error' => 'not-found']);
        }
        $rows    = array_column($this->community?->listRows($collection->presets) ?? [], null, 'id');
        $mean    = $this->scores?->mean() ?? 0.0;
        $in      = ListParts::membersOf($this->collectionEntries());
        $presets = [];
        foreach ($collection->presets as $preset) {
            $own       = $this->catalog->find($preset);
            $presets[] = match (true) {
                $own !== null        => ListEntry::ofOwn($own),
                isset($rows[$preset]) => ListEntry::ofRow($rows[$preset], $mean, $in[$preset] ?? []),
                default              => null,
            };
        }

        return self::json($request, 200, ['collection' => self::collectionEntry($collection), 'presets' => array_values(array_filter($presets))]);
    }

    /**
     * The collections the list for the app names, newest first, and none while the site is closed.
     *
     * @return list<array{id: string, name: string, description: string, author: string, login: string, presets: list<string>, url: string}>
     */
    private function collectionEntries(): array
    {
        return $this->community === null ? [] : array_map(self::collectionEntry(...), $this->collections?->approved() ?? []);
    }

    /**
     * A collection as the list for the app names it.
     *
     * @return array{id: string, name: string, description: string, author: string, login: string, presets: list<string>, url: string}
     */
    private static function collectionEntry(Collection $collection): array
    {
        return ['id' => $collection->id, 'name' => $collection->name, 'description' => $collection->description, 'author' => $collection->by(), 'login' => $collection->login, 'presets' => $collection->presets, 'url' => $collection->url()];
    }

    /**
     * One preset with its file: one a person made with its standing, as the list names it, or one of Tabularr's own
     * without any, which asks the database nothing.
     */
    private function preset(WebRequest $request, string $id): Response
    {
        $own = $this->catalog->find($id);
        if ($own !== null) {
            return self::json($request, 200, ['preset' => ListEntry::ofOwn($own)]);
        }

        return $this->atOneMoment(function () use ($request, $id): Response {
            $row = $this->community?->listRows([$id])[0] ?? null;

            return $row === null
                ? self::json($request, 404, ['error' => 'not-found'])
                : self::json($request, 200, ['preset' => ListEntry::ofRow($row, $this->scores?->mean() ?? 0.0, ListParts::membersOf($this->collectionEntries())[$id] ?? [])]);
        });
    }

    /** Counts that a preset was saved in an app, once a day for an address and apart from its downloads. It answers nothing. */
    private function saved(WebRequest $request, string $id): Response
    {
        if ($this->find($id) === null) {
            return self::json($request, 404, ['error' => 'not-found']);
        }
        $this->downloads?->save($id, $request);

        return new Response(204, '', ['Cache-Control' => 'no-store']);
    }

    private function find(string $id): ?Preset
    {
        return $this->catalog->find($id) ?? $this->community?->find($id);
    }

    /**
     * An answer, compressed when the app takes it so. Some hosts compress nothing a script sends. Where PHP compresses
     * what a script prints, it is left to PHP, which would pack a packed answer again.
     *
     * @param array<string, mixed> $data
     */
    private static function json(WebRequest $request, int $status, array $data): Response
    {
        $json    = json_encode(['version' => self::VERSION] + $data, self::JSON_FLAGS) . "\n";
        // A preset can be taken down, so no cache keeps an answer.
        $headers = ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store', 'Vary' => 'Accept-Encoding'];
        if (strlen($json) >= self::COMPRESS_FROM && self::takesGzip($request) && function_exists('gzencode') && !self::isPhpCompressing()) {
            $packed = gzencode($json, 6);
            if ($packed !== false) {
                return new Response($status, $packed, ['Content-Encoding' => 'gzip'] + $headers);
            }
        }

        return new Response($status, $json, $headers);
    }

    /** Whether PHP compresses what a script prints: zlib.output_compression is on, or names the size of its buffer. */
    private static function isPhpCompressing(): bool
    {
        $setting = strtolower(trim((string) ini_get('zlib.output_compression')));

        return in_array($setting, ['on', 'yes', 'true'], true) || (int) $setting > 0;
    }

    /** Whether the request takes gzip, which a weight of zero refuses. */
    private static function takesGzip(WebRequest $request): bool
    {
        foreach (explode(',', $request->header('accept-encoding')) as $coding) {
            $parts = array_map(trim(...), explode(';', strtolower($coding)));
            if ($parts[0] !== 'gzip') {
                continue;
            }
            $weight = array_find(array_slice($parts, 1), static fn(string $part): bool => str_starts_with($part, 'q='));

            return $weight === null || (float) substr($weight, 2) > 0;
        }

        return false;
    }
}
