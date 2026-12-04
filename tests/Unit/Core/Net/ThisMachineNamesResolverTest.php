<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Net;

use App\Core\Net\ThisMachineNames;
use PHPUnit\Framework\TestCase;

/**
 * No request waits for the system's resolver to learn this computer's names. On lab guest 810, whose
 * host name was missing from `/etc/hosts`, the two lookups held a web worker, and every page it would
 * serve, once every five minutes, for as long as a slow resolver took.
 */
final class ThisMachineNamesResolverTest extends TestCase
{
    private const string ASKS_THE_RESOLVER = '/\b(gethostbyname|gethostbynamel|gethostbyaddr|dns_get_record|checkdnsrr|getmxrr)\s*\(/';

    /**
     * The reader the container gives {@see ThisMachineNames}, which every request reaches, calls no
     * method of the class that asks the resolver. Only the background runner's duty calls one.
     */
    public function testTheReaderEveryRequestUsesAsksNoResolver(): void
    {
        $asking = $this->methodsThatAskTheResolver();
        self::assertNotSame([], $asking, 'Some method still asks the resolver, for the runner.');

        $definitions = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Kernel/Definitions/WebDefinitions.php');
        $start = preg_match('/' . preg_quote('\App\Core\Net\ThisMachineNames::class', '/') . '\s*=>/', $definitions, $found, PREG_OFFSET_CAPTURE) === 1 ? $found[0][1] : null;
        self::assertNotNull($start, 'The container defines ThisMachineNames.');
        $factory = substr($definitions, $start, (int) strpos($definitions, '}),', $start) - $start);
        foreach ($asking as $method) {
            self::assertStringNotContainsString('ThisMachineNames::' . $method . '(', $factory, 'The reader of every request calls ' . $method . '(), which asks the resolver.');
        }
        self::assertStringContainsString('ThisMachineNamesDuty(', $definitions);
    }

    /** @return list<string> */
    private function methodsThatAskTheResolver(): array
    {
        $code = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Core/Net/ThisMachineNames.php');
        $parts = preg_split('/\bfunction\s+(\w+)\s*\(/', $code, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $asking = [];
        for ($i = 1; $i + 1 < count($parts); $i += 2) {
            if (preg_match(self::ASKS_THE_RESOLVER, $parts[$i + 1]) === 1) {
                $asking[] = $parts[$i];
            }
        }

        return $asking;
    }
}
