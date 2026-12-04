<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Net\ThisMachineNames;
use App\Core\Utils\ResultHandler;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Web\Controllers\TrayActivityController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\LoopbackRelay;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;

/**
 * `GET /ui/system/tray-activity` is public so the Windows tray can reach it, and only this
 * machine may read it. The real factory reads a real REMOTE_ADDR, because whether loopback
 * counts as this machine is the production rule the route is gated on.
 */
final class TrayActivityControllerTest extends TestCase
{
    /** The request headers each case sets, cleared again after it. */
    private const array SET = ['REMOTE_ADDR', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_FORWARDED'];

    /** @var array<array-key, mixed> */
    private array $saved = [];

    protected function setUp(): void
    {
        $this->saved = array_intersect_key($_SERVER, array_flip(self::SET));
    }

    protected function tearDown(): void
    {
        foreach (self::SET as $key) {
            unset($_SERVER[$key]);
        }
        $_SERVER += $this->saved;
    }

    /** @return iterable<string, array{int, bool}> */
    public static function runningCounts(): iterable
    {
        yield 'nothing running' => [0, false];
        yield 'one task'        => [1, true];
        yield 'several tasks'   => [3, true];
    }

    #[DataProvider('runningCounts')]
    public function testThisMachineLearnsWhetherATaskIsRunning(int $count, bool $running): void
    {
        $response = $this->ask('127.0.0.1', Result::successWithInt($count));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['ok' => true, 'task_running' => $running], $this->payload($response));
        self::assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
    }

    public function testTheIpv6LoopbackIsThisMachineToo(): void
    {
        self::assertSame(200, $this->ask('::1', Result::successWithInt(0))->getStatusCode());
    }

    /** @return iterable<string, array{string}> */
    public static function otherMachines(): iterable
    {
        yield 'a LAN address'      => ['192.168.1.20'];
        yield 'a public address'   => ['203.0.113.9'];
    }

    #[DataProvider('otherMachines')]
    public function testAnotherMachineIsRefusedBeforeTheQueueIsRead(string $address): void
    {
        $response = $this->ask($address, null);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(['ok' => false], $this->payload($response));
    }

    /**
     * A reverse proxy on this host that nobody listed in Trusted Proxies connects from
     * loopback for every visitor, and the forwarded header it adds is what gives it away.
     */
    public function testALoopbackPeerRelayingForAnotherClientIsRefused(): void
    {
        self::assertSame(403, $this->ask('127.0.0.1', null, '203.0.113.9')->getStatusCode());
    }

    /** A relay on this computer that asks for another port reads as the visitor it relays, as the claim page judges. */
    public function testARelayOnThisComputerIsRefused(): void
    {
        self::assertSame(403, $this->ask('127.0.0.1', null, host: 'traybox:8090')->getStatusCode());
    }

    /** The tray asks for 127.0.0.1 on the served port, which is this computer. */
    public function testTheTraysOwnAddressIsThisComputer(): void
    {
        self::assertSame(200, $this->ask('127.0.0.1', Result::successWithInt(0), host: '127.0.0.1:7676')->getStatusCode());
    }

    public function testAQueueThatCannotBeReadIsNotReportedAsIdle(): void
    {
        $response = $this->ask('127.0.0.1', Result::databaseFailure('locked'));

        self::assertSame(503, $response->getStatusCode());
        self::assertSame(['ok' => false], $this->payload($response));
    }

    /** @param Result<int>|null $count Null when the queue must not be read at all. */
    private function ask(string $address, ?Result $count, string $forwardedFor = '', string $host = ''): Response
    {
        unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_X_REAL_IP'], $_SERVER['HTTP_FORWARDED']);
        $_SERVER['REMOTE_ADDR'] = $address;
        if ($forwardedFor !== '') {
            $_SERVER['HTTP_X_FORWARDED_FOR'] = $forwardedFor;
        }

        $queue = $this->createMock(TaskQueueRepository::class);
        if ($count === null) {
            $queue->expects(self::never())->method('countTotalRunningWorkers');
        } else {
            $queue->expects(self::once())->method('countTotalRunningWorkers')->willReturn($count);
        }

        $config = self::createStub(Config::class);
        $config->method('fileSettingInt')->willReturn(7676);
        $controller = new TrayActivityController(
            new AuthPolicyFactory($config),
            new LoopbackRelay(new ThisMachineNames(new SettableMonotonicClock(), static fn(): array => ['traybox']), $config, false),
            $queue,
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );

        return $controller->activity(new Request('GET', '/ui/system/tray-activity', [], $host === '' ? [] : ['host' => $host]));
    }

    /** @return array<array-key, mixed> */
    private function payload(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
