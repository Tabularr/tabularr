<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

require_once dirname(__DIR__, 3) . '/tools/gate/load.php';

/**
 * The line landings wait in, with real processes: each waiter blocks in the kernel on the ticket
 * ahead of it, and a waiter that dies gives its place up.
 */
final class GateTicketsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $folder = '';

    /** @var array<string,resource> */
    private array $children = [];

    protected function setUp(): void
    {
        $this->folder = str_replace('\\', '/', $this->createTemporaryDirectory('gate-tickets'));
    }

    protected function tearDown(): void
    {
        foreach ($this->children as $child) {
            if (is_resource($child)) {
                proc_terminate($child, 9);
                proc_close($child);
            }
        }
    }

    public function testWaitersAreServedInTheOrderTheyArrived(): void
    {
        $first = \GateQueue::join($this->folder . '/q', ['branch' => 'first']);
        $first->wait();
        foreach (['second', 'third', 'fourth'] as $index => $name) {
            $this->start($name);
            $this->waitFor(fn(): bool => count(\GateQueue::live($this->folder . '/q')) === $index + 2);
        }

        self::assertSame(['first', 'second', 'third', 'fourth'], $this->line());
        self::assertFileDoesNotExist($this->folder . '/served');
        $first->leave();
        $this->waitFor(fn(): bool => $this->served() === ['second', 'third', 'fourth']);
        $this->waitFor(fn(): bool => \GateQueue::live($this->folder . '/q') === []);
    }

    public function testASubmissionAgainRenewsTheWaitingPlaceOfTheBranchAndNoPlaceWhoseTurnCame(): void
    {
        $folder = $this->folder . '/q';
        $first = \GateQueue::join($folder, ['branch' => 'first', 'into' => 'develop']);
        $first->wait();
        // From a gate without `--into`, so it lands on develop.
        $older = \GateQueue::join($folder, ['branch' => 'a', 'tip' => 'one', 'request' => ['tip' => 'one']]);
        $master = \GateQueue::join($folder, ['branch' => 'b', 'tip' => 'one', 'into' => 'master']);

        self::assertSame($older->id, \GateQueue::renew($folder, ['branch' => 'a', 'tip' => 'two', 'request' => ['tip' => 'two'], 'into' => 'develop']));
        self::assertNull(\GateQueue::renew($folder, ['branch' => 'b', 'tip' => 'two', 'into' => 'develop']));
        self::assertNull(\GateQueue::renew($folder, ['branch' => 'a', 'tip' => 'two', 'into' => 'develop'], \GateQueue::FRONT));
        $line = \GateQueue::live($folder);
        self::assertSame(['first', 'a', 'b'], array_column($line, 'branch'));
        $request = $line[1]['request'] ?? null;
        self::assertIsArray($request);
        self::assertSame([$older->id, 'two', 'two'], [$line[1]['id'], $line[1]['tip'], $request['tip'] ?? null]);
        // The landing at work holds the turn, as one from a gate that marks nothing taken does.
        self::assertNull(\GateQueue::renew($folder, ['branch' => 'first', 'tip' => 'two', 'into' => 'develop']));

        $first->leave();
        $older->wait();
        self::assertSame('two', $older->take()['tip']);
        $older->giveTurn();
        self::assertNull(\GateQueue::renew($folder, ['branch' => 'a', 'tip' => 'three', 'request' => ['tip' => 'three'], 'into' => 'develop']));
        self::assertSame('two', \GateQueue::live($folder)[0]['tip']);
        $older->leave();
        $master->leave();
    }

    public function testAKilledWaiterGivesItsPlaceUp(): void
    {
        $first = \GateQueue::join($this->folder . '/q', ['branch' => 'first']);
        $first->wait();
        $killed = $this->start('killed');
        $this->waitFor(fn(): bool => count(\GateQueue::live($this->folder . '/q')) === 2);
        $this->start('next');
        $this->waitFor(fn(): bool => count(\GateQueue::live($this->folder . '/q')) === 3);

        proc_terminate($killed, 9);
        proc_close($killed);
        $this->waitFor(fn(): bool => $this->line() === ['first', 'next']);
        $first->leave();
        $this->waitFor(fn(): bool => $this->served() === ['next']);
    }

    public function testATurnWhoseHolderIsKilledGoesToTheNext(): void
    {
        $holder = $this->start('holder', hold: true);
        $this->waitFor(fn(): bool => $this->served() === ['holder']);
        $this->start('next');
        $this->waitFor(fn(): bool => count(\GateQueue::live($this->folder . '/q')) === 2);

        proc_terminate($holder, 9);
        proc_close($holder);
        $this->waitFor(fn(): bool => $this->served() === ['holder', 'next']);
    }

    public function testAFrontLaneTicketGoesAheadOfThoseWaiting(): void
    {
        $first = \GateQueue::join($this->folder . '/q', ['branch' => 'first']);
        $first->wait();
        $this->start('ordinary');
        $this->waitFor(fn(): bool => count(\GateQueue::live($this->folder . '/q')) === 2);
        $this->start('front', lane: \GateQueue::FRONT);
        $this->waitFor(fn(): bool => count(\GateQueue::live($this->folder . '/q')) === 3);

        $first->leave();
        $this->waitFor(fn(): bool => $this->served() === ['front', 'ordinary']);
    }

    public function testATicketWaitsUntilFewerThanSoManyAreBeforeIt(): void
    {
        $first = \GateQueue::join($this->folder . '/q', ['branch' => 'first']);
        $this->start('second', hold: true, behind: 2);
        $this->waitFor(fn(): bool => $this->served() === ['second']);
        $this->start('third', behind: 2);
        $this->waitFor(fn(): bool => str_contains((string) @file_get_contents($this->folder . '/third.out'), '2 before it'));
        self::assertSame(['second'], $this->served());
        self::assertSame(['first', 'second', 'third'], $this->line());

        $this->end('second');
        $this->waitFor(fn(): bool => $this->served() === ['second', 'third']);
        $first->leave();
    }

    public function testATurnGivenToAnotherProcessIsItsOwn(): void
    {
        $first = \GateQueue::join($this->folder . '/q', ['branch' => 'first']);
        $first->wait();
        $this->start('next');
        $this->waitFor(fn(): bool => count(\GateQueue::live($this->folder . '/q')) === 2);

        $first->giveTurn();
        $taker = $this->startTaker($first->id);
        $this->waitFor(fn(): bool => $this->served() === ['taker']);
        // The place ends before the work, as when the process that waited is killed.
        $first->leave();
        usleep(300_000);
        self::assertFileDoesNotExist($this->folder . '/next.served');

        proc_terminate($taker, 9);
        proc_close($taker);
        $this->waitFor(fn(): bool => is_file($this->folder . '/next.served'));
    }

    public function testATurnIsNotTakenInAPlaceNobodyHolds(): void
    {
        $first = \GateQueue::join($this->folder . '/q', ['branch' => 'first']);
        $id = $first->id;
        $first->leave();

        $this->expectException(\GateRefusal::class);
        $this->expectExceptionMessage('has ended');
        \GateQueue::inPlaceOf($this->folder . '/q', $id);
    }

    /** @return list<string> */
    private function line(): array
    {
        return array_map(
            static fn(array $ticket): string => is_string($ticket['branch'] ?? null) ? $ticket['branch'] : '',
            \GateQueue::live($this->folder . '/q'),
        );
    }

    /** @return list<string> */
    private function served(): array
    {
        $lines = is_file($this->folder . '/served') ? file($this->folder . '/served', FILE_IGNORE_NEW_LINES) : [];

        return is_array($lines) ? $lines : [];
    }

    /**
     * Starts a process that joins the line, waits, notes that it was served, and leaves.
     *
     * @return resource
     */
    private function start(string $name, string $lane = \GateQueue::ORDINARY, bool $hold = false, ?int $behind = null)
    {
        $code = '$t = GateQueue::join(' . var_export($this->folder . '/q', true) . ', ["branch" => ' . var_export($name, true) . '], ' . var_export($lane, true) . ');'
            . ($behind === null ? '$t->wait();' : '$t->waitBehind(' . $behind . ', function (int $n) { echo $n, " before it\n"; });') . $this->noteServed($name)
            . ($hold ? 'sleep(60);' : '') . '$t->leave();';

        return $this->startProcess($name, $code);
    }

    /**
     * Starts a process that takes the turn in the place of this one.
     *
     * @return resource
     */
    private function startTaker(string $id)
    {
        return $this->startProcess('taker', '$t = GateQueue::inPlaceOf(' . var_export($this->folder . '/q', true) . ', ' . var_export($id, true) . ');' . $this->noteServed('taker') . 'sleep(60);');
    }

    private function noteServed(string $name): string
    {
        return 'file_put_contents(' . var_export($this->folder . '/served', true) . ', ' . var_export($name . "\n", true) . ', FILE_APPEND);'
            . 'touch(' . var_export($this->folder . '/' . $name . '.served', true) . ');';
    }

    private function end(string $name): void
    {
        proc_terminate($this->children[$name], 9);
        proc_close($this->children[$name]);
    }

    /** @return resource */
    private function startProcess(string $name, string $code)
    {
        $code = 'require ' . var_export(dirname(__DIR__, 3) . '/tools/gate/load.php', true) . ';' . $code;
        $file = $this->folder . '/' . $name . '.php';
        file_put_contents($file, '<?php ' . $code);
        $child = proc_open([PHP_BINARY, '-n', $file], [1 => ['file', $this->folder . '/' . $name . '.out', 'w'], 2 => ['file', $this->folder . '/' . $name . '.out', 'a']], $pipes);
        self::assertIsResource($child);
        $this->children[$name] = $child;

        return $child;
    }

    /** @param \Closure(): bool $holds */
    private function waitFor(\Closure $holds): void
    {
        $until = microtime(true) + 300;
        while (!$holds()) {
            if (microtime(true) > $until) {
                $printed = '';
                foreach (glob($this->folder . '/*.out') ?: [] as $file) {
                    $printed .= basename($file) . ': ' . file_get_contents($file) . "\n";
                }
                self::fail('It did not happen. Served: ' . implode(', ', $this->served()) . '. Line: ' . implode(', ', $this->line()) . "\n" . $printed);
            }
            usleep(20_000);
        }
        $this->addToAssertionCount(1);
    }
}
