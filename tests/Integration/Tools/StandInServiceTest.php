<?php

declare(strict_types=1);

namespace Tests\Integration\Tools;

use PHPUnit\Framework\TestCase;
use Tests\Support\Http\RunsBuiltInServer;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The stand-in service answers the connection test of TMDB and TheTVDB as the real services do,
 * so a save on the Connections page passes its test against the stand-in, and the stand-in's other
 * answers keep their shape.
 */
final class StandInServiceTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use RunsBuiltInServer;

    /** @var resource|null */
    private $server = null;

    private int $port = 0;

    protected function setUp(): void
    {
        $root = $this->createTemporaryDirectory('stand-in-service');
        [$this->server, $this->port] = $this->startBuiltInServer($root, dirname(__DIR__, 3) . '/tools/stand-in-service.php');
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            $this->stopBuiltInServer($this->server);
        }
        $this->removeTemporaryDirectories();
    }

    /** TMDB's key check, GET /authentication, answers 200 with `success` true, which TmdbConnectionTester reads. */
    public function testTheTmdbKeyCheckIsAnsweredAsTmdbAnswersIt(): void
    {
        [$status, $body] = $this->get('/3/authentication');

        self::assertSame(200, $status);
        self::assertSame(['success' => true, 'status_code' => 1, 'status_message' => 'Success.'], $body);
    }

    /** TheTVDB's smallest answer under a token, GET /genders, which TvdbConnectionTester probes with. */
    public function testTheTvdbProbeIsAnsweredAsTheTvdbAnswersIt(): void
    {
        [$status, $body] = $this->get('/v4/genders');

        self::assertSame(200, $status);
        self::assertSame('success', $body['status'] ?? null);
        self::assertSame(['Male', 'Female', 'Other'], array_column(is_array($body['data'] ?? null) ? $body['data'] : [], 'name'));
    }

    /** A path neither service holds stays a 404 of the service's own shape. */
    public function testAPathTheServiceDoesNotHoldIsStillNotFound(): void
    {
        self::assertSame(404, $this->get('/3/unknown')[0]);
        self::assertSame(404, $this->get('/v4/unknown')[0]);
    }

    /** @return array{0: int, 1: array<array-key, mixed>} the status and the decoded body */
    private function get(string $path): array
    {
        $answer = $this->exchange($this->port, 'GET ' . $path . " HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
        [$head, $body] = explode("\r\n\r\n", $answer, 2) + ['', ''];
        preg_match('~^HTTP/\d\.\d (\d{3})~', $head, $status);
        $decoded = json_decode($body, true);

        return [(int) ($status[1] ?? 0), is_array($decoded) ? $decoded : []];
    }
}
