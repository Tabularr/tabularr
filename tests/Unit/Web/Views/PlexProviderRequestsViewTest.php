<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\MediaServer\ProviderSetup\ProviderRequest;
use App\MediaServer\ProviderSetup\ProviderRequestOutcome;
use App\MediaServer\ProviderSetup\ProviderRequestRow;
use PHPUnit\Framework\TestCase;

/**
 * Recent Requests has a Name or ID column, which shows the name Plex asked for, or the ID it
 * asked by where it gave no name, so a person sees what Tabularr could not find. An ID can be one
 * long string without a space, so the cell breaks it anywhere rather than widen the table.
 */
final class PlexProviderRequestsViewTest extends TestCase
{
    public function testTheListHasANameOrIdColumn(): void
    {
        $html = self::render([
            new ProviderRequestRow(1, 'Attic', ProviderRequest::KIND_MATCH_SHOW, null, null, null, 'Firefly', ProviderRequestOutcome::NotFound, 0),
            new ProviderRequestRow(2, 'Attic', ProviderRequest::KIND_ITEM, null, 2, 5, null, ProviderRequestOutcome::NotFound, 0, askedId: 'episode-4242-2-5'),
            new ProviderRequestRow(3, 'Attic', ProviderRequest::KIND_PROVIDER, null, null, null, null, ProviderRequestOutcome::Answered, 1),
        ]);

        self::assertStringContainsString('<th>Plex Asked For</th>', $html);
        self::assertStringContainsString('<th>Name or ID</th>', $html);
        self::assertStringContainsString('<td class="data-table__wrap data-table__whole">Firefly</td>', $html);
        self::assertStringContainsString('<td class="data-table__wrap data-table__whole">Show 4242, Season 2, Episode 5</td>', $html);
        self::assertStringContainsString('<td class="data-table__wrap data-table__whole data-table__muted">—</td>', $html);
        self::assertStringNotContainsString('by Plex</span>', $html, 'The name has a column of its own, so the request no longer repeats it.');
    }

    /** @param list<ProviderRequestRow> $rows */
    private static function render(array $rows): string
    {
        $total = count($rows);
        $page = 1;
        $perPage = 25;
        $connections = [];
        $serverOptions = [];
        $outcomeOptions = [];
        $server = '';
        $outcome = '';
        $problem = '';
        $dateFormatter = null;
        ob_start();
        require __DIR__ . '/../../../../src/Web/Views/partials/settings/metadata/plex-provider-requests.php';

        return (string) ob_get_clean();
    }
}
