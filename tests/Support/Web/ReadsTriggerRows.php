<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\Web\Http\JsonResponseHeader;
use App\Web\Http\Response;
use PHPUnit\Framework\Assert;

/**
 * Reads an answer's event as the page reads it, with the run from the header and the rows from
 * the body, which app/htmx-trigger-body puts together before any listener runs.
 */
trait ReadsTriggerRows
{
    /**
     * The detail a listener of `$event` reads. It fails when the header names a list of rows,
     * because such a header grows with the selection and a proxy refuses it past its buffer.
     *
     * @param list<string> $rowKeys The keys that list rows, which only the body may hold.
     * @return array<string, mixed>
     */
    private static function triggerDetail(Response $response, string $event, array $rowKeys, string $header = 'HX-Trigger-After-Swap'): array
    {
        $headers = $response->getHeaders();
        $trigger = json_decode($headers[$header] ?? '', true);
        Assert::assertIsArray($trigger, 'The answer fired no ' . $header . '.');
        $run = $trigger[$event] ?? null;
        Assert::assertIsArray($run, 'The header does not name ' . $event . '.');
        foreach ($rowKeys as $key) {
            Assert::assertArrayNotHasKey($key, $run, 'The header names the rows of ' . $key . ', so it grows with the selection.');
        }
        Assert::assertContains($event, explode(', ', $headers[JsonResponseHeader::BODY_HEADER] ?? ''), 'The answer does not say that its body holds the rows of ' . $event . '.');
        $body = json_decode($response->getBody(), true);
        Assert::assertIsArray($body, 'The body is no JSON.');
        $rows = $body[$event] ?? null;
        Assert::assertIsArray($rows);
        foreach ($rowKeys as $key) {
            Assert::assertArrayHasKey($key, $rows, 'The body does not hold ' . $key . '.');
        }

        /** @var array<string, mixed> */
        return [...$run, ...$rows];
    }
}
