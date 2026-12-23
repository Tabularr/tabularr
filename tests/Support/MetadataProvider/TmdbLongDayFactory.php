<?php

declare(strict_types=1);

namespace Tests\Support\MetadataProvider;

use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Connections\Tmdb\TmdbClient;
use App\Connections\Tmdb\TmdbTitles;
use App\Core\Http\HttpClient;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderRateLimiters;
use App\MetadataProvider\MetadataProviderRequests;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingSleeper;

/**
 * Answers for a made-up day of TMDB's movie changes, whose every page names 100 titles of its own, as
 * the longest day would. Each answer is made when it is asked for, so none takes memory before.
 */
final class TmdbLongDayFactory extends HttpClient
{
    private const int TITLES_PER_PAGE = 100;

    private int $asked = 0;

    private function __construct(private readonly int $pages)
    {
        // No parent constructor: every request is answered here.
    }

    /**
     * Reads the day through {@see TmdbTitles} with `$heldMegabytes` of memory taken beside it, as a task
     * worker's own objects take some.
     *
     * @return array{read: bool, titles: int, asked: int, peak_mb: float}
     */
    public static function read(int $pages, int $heldMegabytes): array
    {
        $held = str_repeat('w', $heldMegabytes * 1024 * 1024);
        $day = new self($pages);
        $clock = new RecordingSleeper();
        $limiters = new MetadataProviderRateLimiters($clock->now(...), $clock->sleep(...));
        $titles = new TmdbTitles(new TmdbClient($day, new MetadataProviderRequests($limiters, new SpyLogger())));
        $connection = new Connection('tmdb', 'TMDB', 'themoviedb', true, '', 443, true, '', str_repeat('0', 32), '');

        $result = $titles->changedIds($connection, MediaKind::Movie, '2026-12-20', new MetadataProviderPass());

        return [
            'read'    => $result->isSuccess(),
            'titles'  => $result->isSuccess() ? count($result->getValue()) : 0,
            'asked'   => $day->asked,
            'peak_mb' => round((memory_get_peak_usage(true) - strlen($held)) / 1048576, 1),
        ];
    }

    public function request(string $method, string $url, #[\SensitiveParameter] array $headers = [], array|string|null $jsonBody = null, array $options = []): array
    {
        $this->asked++;
        $page = preg_match('/[?&]page=(\d+)/', $url, $match) === 1 ? (int) $match[1] : 0;
        $results = [];
        for ($row = 0; $row < self::TITLES_PER_PAGE; $row++) {
            $results[] = ['id' => $page * self::TITLES_PER_PAGE + $row, 'adult' => false];
        }

        return [
            'ok' => true, 'status' => 200, 'error' => null, 'errno' => 0, 'content_type' => 'application/json',
            'body' => (string) json_encode(['results' => $results, 'page' => $page, 'total_pages' => $this->pages]),
            'headers' => ['content-type' => 'application/json'],
        ];
    }

    public function getConcurrent(array $urls, #[\SensitiveParameter] array $headers = [], array $options = []): array
    {
        return array_map(fn(string $url): array => $this->request('GET', $url, $headers), $urls);
    }
}
