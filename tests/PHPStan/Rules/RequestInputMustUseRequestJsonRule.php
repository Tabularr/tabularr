<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use Tests\PHPStan\Collectors\RequestInputFlowCollector;

/**
 * Refuses a JSON decode of a value read from a request anywhere but `App\Core\Http\RequestJson`.
 *
 * A request body is decoded under two limits, the memory this process has left and the members
 * one object may hold, but a form field or a query parameter can carry JSON of its own, which a
 * route decodes a second time. `RequestJson` holds that second decode to the same limits, so this
 * rule keeps every decode of request input there. docs/SECURITY.md "Request bodies" holds the rule.
 *
 * The value is followed through the whole program, because a route often hands a field to a
 * helper or a service that decodes it, so it is a collector rule.
 * {@see RequestInputFlowCollector} gathers, for each function, the variables that take a value
 * read from a request or another variable, its JSON decodes, and the arguments of its calls. A
 * parameter is a decoding one when its value reaches a decode in its function, or an argument
 * that is a decoding parameter of the function called, which is followed until nothing changes.
 * A decode is reported where it reads a request's value in its own function, and a call where it
 * hands such a value to a decoding parameter.
 *
 * A value kept in a property is followed to every method that reads the property, and a value a
 * method returns to every caller, whether the method read it itself or was handed it as an
 * argument it returns. The result of a function that is not a text function, such as `count()`,
 * is new data, and so is what a method returns of a parameter typed as a number, such as a row
 * looked up by an id from the request.
 *
 * The rule does not follow a value handed to a view template into the template, a value used as
 * an array key, or a decoder called through a first-class callable such as
 * `Json::decodeValue(...)`, which docs/SECURITY.md "Request bodies" names too.
 *
 * @phpstan-import-type Fact from RequestInputFlowCollector
 * @implements Rule<CollectedDataNode>
 */
final class RequestInputMustUseRequestJsonRule implements Rule
{
    private const string IDENTIFIER = 'requestInput.decodeOutsideRequestJson';

    public function getNodeType(): string
    {
        return CollectedDataNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof CollectedDataNode);
        /** @var list<Fact> $facts */
        $facts = [];
        foreach ($node->get(RequestInputFlowCollector::class) as $file => $kept) {
            foreach ($kept as $text) {
                foreach (RequestInputFlowCollector::facts($text, (string) $file) as $fact) {
                    $facts[] = $fact;
                }
            }
        }

        $params = [];
        $aliases = [];
        $numbers = [];
        $flows = [];
        $sinks = [];
        $calls = [];
        $propsets = [];
        $returns = [];
        $retargs = [];
        foreach ($facts as $fact) {
            match ($fact['kind']) {
                'params' => self::addParams($fact, $params, $aliases, $numbers),
                'flow' => $flows[$fact['fn']][] = $fact,
                'sink' => $sinks[] = $fact,
                'call' => $calls[] = $fact,
                'propset' => $propsets[] = $fact,
                'return' => $returns[$fact['fn']][] = $fact,
                'retarg' => $retargs[] = $fact,
                default => null,
            };
        }
        $implementations = [];
        foreach ($aliases as $fn => $ancestors) {
            foreach ($ancestors as $ancestor) {
                $implementations[$ancestor][] = $fn;
            }
        }

        [$edges, $reaches, $wholeEdges, $wholeReaches] = self::followReturnedArguments($flows, $retargs, $returns, $params, $aliases, $numbers);
        $tainted = self::taint($edges, $wholeEdges, $calls, $propsets, $returns, $wholeReaches, $params, $aliases, $implementations);

        $decoding = self::decodingParameters($sinks, $calls, $reaches, $params, $aliases);

        $errors = [];
        foreach ($sinks as $sink) {
            if ($sink['direct'] || array_intersect($sink['vars'], $tainted($sink['fn'])) !== []) {
                $errors[] = RuleErrorBuilder::message(
                    'A value read from a request is decoded as JSON outside App\\Core\\Http\\RequestJson, so neither the memory limit nor '
                    . 'the limit of members in one object holds for it. Decode it with RequestJson. See docs/SECURITY.md "Request bodies".',
                )->identifier(self::IDENTIFIER)->file($sink['file'])->line($sink['line'])->build();
            }
        }
        foreach ($calls as $call) {
            if (!isset($decoding[$call['callee']][$call['arg']])) {
                continue;
            }
            if ($call['direct'] || array_intersect($call['vars'], $tainted($call['fn'])) !== []) {
                $errors[] = RuleErrorBuilder::message(sprintf(
                    'A value read from a request is passed to %s(), which decodes it as JSON outside App\\Core\\Http\\RequestJson, so '
                    . 'neither the memory limit nor the limit of members in one object holds for it. Decode it there with RequestJson. '
                    . 'See docs/SECURITY.md "Request bodies".',
                    $call['callee'],
                ))->identifier(self::IDENTIFIER)->file($call['file'])->line($call['line'])->build();
            }
        }

        return $errors;
    }

    /**
     * @param Fact $fact
     * @param array<string, array<string, int>> $params
     * @param array<string, list<string>> $aliases
     * @param array<string, list<string>> $numbers
     */
    private static function addParams(array $fact, array &$params, array &$aliases, array &$numbers): void
    {
        $params[$fact['fn']] = $fact['params'];
        $aliases[$fact['fn']] = $fact['as'];
        $numbers[$fact['fn']] = $fact['vars'];
    }

    /**
     * The edges of each function, with the variable made for a call joined to the arguments the
     * method it calls may return, and for each variable the parameters whose value it may hold.
     * Which arguments a method returns depends on the calls it makes in turn, so this is followed
     * until nothing changes. A method returns an argument only as a whole value, so the edges and
     * the reach of whole values alone are kept apart for the paths that follow only those.
     *
     * @param array<string, list<Fact>> $flows
     * @param list<Fact> $retargs
     * @param array<string, list<Fact>> $returns
     * @param array<string, array<string, int>> $params
     * @param array<string, list<string>> $aliases
     * @param array<string, list<string>> $numbers
     * @return array{array<string, list<Fact>>, array<string, array<string, array<int, true>>>, array<string, list<Fact>>, array<string, array<string, array<int, true>>>}
     */
    private static function followReturnedArguments(array $flows, array $retargs, array $returns, array $params, array $aliases, array $numbers): array
    {
        $returned = [];
        do {
            $edges = $flows;
            foreach ($retargs as $retarg) {
                if (isset($returned[$retarg['callee']][$retarg['arg']])) {
                    $edges[$retarg['fn']][] = $retarg;
                }
            }
            $wholeEdges = array_map(static fn(array $fnEdges): array => array_values(array_filter($fnEdges, static fn(array $edge): bool => $edge['whole'])), $edges);
            $reaches = [];
            $wholeReaches = [];
            foreach (array_keys($edges + $params) as $fn) {
                $reaches[$fn] = self::parameterReach($edges[$fn] ?? [], $params[$fn] ?? []);
                $wholeReaches[$fn] = self::parameterReach($wholeEdges[$fn] ?? [], $params[$fn] ?? []);
            }
            $before = $returned;
            foreach ($returns as $fn => $facts) {
                $skipped = array_flip(array_map(static fn(string $name): int => $params[$fn][$name] ?? -1, $numbers[$fn] ?? []));
                foreach ($facts as $fact) {
                    if (!$fact['whole']) {
                        continue;
                    }
                    foreach (self::reachOf($fn, $fact['vars'], $wholeReaches, $params) as $index) {
                        if (isset($skipped[$index])) {
                            continue;
                        }
                        foreach ([$fn, ...$aliases[$fn] ?? []] as $key) {
                            $returned[$key][$index] = true;
                        }
                    }
                }
            }
        } while ($returned !== $before);

        return [$edges, $reaches, $wholeEdges, $wholeReaches];
    }

    /**
     * Which variables of each function hold a value read from a request, as a function of its key.
     *
     * A property holds such a value in every function once one method sets it from one, and a
     * method's `@ret:` variable once the method returns one it read itself. A parameter that a call
     * hands such a value counts too, but only for what it sets a property to, because a decode of a
     * parameter is reported at the call that hands it the value. These three paths follow only a
     * whole value, through the whole edges, and the answer is the full set of each function.
     *
     * @param array<string, list<Fact>> $edges
     * @param array<string, list<Fact>> $wholeEdges
     * @param list<Fact> $calls
     * @param list<Fact> $propsets
     * @param array<string, list<Fact>> $returns
     * @param array<string, array<string, array<int, true>>> $reaches The reach of whole values.
     * @param array<string, array<string, int>> $params
     * @param array<string, list<string>> $aliases
     * @param array<string, list<string>> $implementations
     * @return \Closure(string): list<string>
     */
    private static function taint(array $edges, array $wholeEdges, array $calls, array $propsets, array $returns, array $reaches, array $params, array $aliases, array $implementations): \Closure
    {
        $seeds = [];
        $handed = [];
        do {
            $seedList = array_map('strval', array_keys($seeds));
            $tainted = [];
            foreach ($edges as $fn => $fnEdges) {
                $tainted[$fn] = self::tainted($fnEdges, $seedList);
            }
            $whole = [];
            foreach ($wholeEdges as $fn => $fnEdges) {
                $whole[$fn] = self::tainted($fnEdges, $seedList);
            }
            $grew = false;
            foreach ($calls as $call) {
                if (!$call['whole'] || (!self::holds($whole, $seedList, $call['fn'], $call['vars'], $call['direct']) && !self::handedTo($handed, $reaches, $params, $call['fn'], $call['vars']))) {
                    continue;
                }
                foreach ([$call['callee'], ...$implementations[$call['callee']] ?? []] as $callee) {
                    if (!isset($handed[$callee][$call['arg']])) {
                        $handed[$callee][$call['arg']] = true;
                        $grew = true;
                    }
                }
            }
            foreach ($propsets as $set) {
                if (!isset($seeds[$set['to']]) && $set['whole'] && (self::holds($whole, $seedList, $set['fn'], $set['vars'], $set['direct']) || self::handedTo($handed, $reaches, $params, $set['fn'], $set['vars']))) {
                    $seeds[$set['to']] = true;
                    $grew = true;
                }
            }
            foreach ($returns as $fn => $facts) {
                foreach ($facts as $fact) {
                    if (!$fact['whole'] || !self::holds($whole, $seedList, $fn, $fact['vars'], $fact['direct'])) {
                        continue;
                    }
                    foreach ([$fn, ...$aliases[$fn] ?? []] as $key) {
                        if (!isset($seeds['@ret:' . $key])) {
                            $seeds['@ret:' . $key] = true;
                            $grew = true;
                        }
                    }
                }
            }
        } while ($grew);

        return static fn(string $fn): array => $tainted[$fn] ?? $seedList;
    }

    /**
     * Whether the variables, or the expression itself, hold a value read from a request in the function.
     *
     * @param array<string, list<string>> $tainted
     * @param list<string> $seeds
     * @param list<string> $vars
     */
    private static function holds(array $tainted, array $seeds, string $fn, array $vars, bool $direct): bool
    {
        return $direct || array_intersect($vars, $tainted[$fn] ?? $seeds) !== [];
    }

    /**
     * Whether the variables hold a parameter that a call hands a value read from a request.
     *
     * @param array<string, array<int, true>> $handed
     * @param array<string, array<string, array<int, true>>> $reaches
     * @param array<string, array<string, int>> $params
     * @param list<string> $vars
     */
    private static function handedTo(array $handed, array $reaches, array $params, string $fn, array $vars): bool
    {
        foreach (self::reachOf($fn, $vars, $reaches, $params) as $index) {
            if (isset($handed[$fn][$index])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The variables of one function that hold a value read from a request, given the properties and
     * returns that hold one everywhere.
     *
     * @param list<Fact> $edges
     * @param list<string> $seeds
     * @return list<string>
     */
    private static function tainted(array $edges, array $seeds): array
    {
        $tainted = array_fill_keys($seeds, true);
        do {
            $grew = false;
            foreach ($edges as $edge) {
                $to = $edge['to'];
                if (!isset($tainted[$to]) && ($edge['direct'] || array_intersect($edge['vars'], array_keys($tainted)) !== [])) {
                    $tainted[$to] = true;
                    $grew = true;
                }
            }
        } while ($grew);

        return array_map('strval', array_keys($tainted));
    }

    /**
     * For each variable of one function, the parameters whose value it may hold.
     *
     * @param list<Fact> $edges
     * @param array<string, int> $params
     * @return array<string, array<int, true>>
     */
    private static function parameterReach(array $edges, array $params): array
    {
        $reach = [];
        foreach ($params as $name => $index) {
            $reach[$name][$index] = true;
        }
        do {
            $grew = false;
            foreach ($edges as $edge) {
                $to = $edge['to'];
                foreach ($edge['vars'] as $from) {
                    foreach (array_keys($reach[$from] ?? []) as $index) {
                        if (!isset($reach[$to][$index])) {
                            $reach[$to][$index] = true;
                            $grew = true;
                        }
                    }
                }
            }
        } while ($grew);

        return $reach;
    }

    /**
     * The parameters, by function and place, whose value reaches a decode, directly or through the calls they are passed to.
     *
     * @param list<Fact> $sinks
     * @param list<Fact> $calls
     * @param array<string, array<string, array<int, true>>> $reaches
     * @param array<string, array<string, int>> $params
     * @param array<string, list<string>> $aliases
     * @return array<string, array<int, true>>
     */
    private static function decodingParameters(array $sinks, array $calls, array $reaches, array $params, array $aliases): array
    {
        $decoding = [];
        $mark = static function (string $fn, int $index) use (&$decoding, $aliases): bool {
            if (isset($decoding[$fn][$index])) {
                return false;
            }
            $decoding[$fn][$index] = true;
            foreach ($aliases[$fn] ?? [] as $alias) {
                $decoding[$alias][$index] = true;
            }

            return true;
        };
        foreach ($sinks as $sink) {
            foreach (self::reachOf($sink['fn'], $sink['vars'], $reaches, $params) as $index) {
                $mark($sink['fn'], $index);
            }
        }
        do {
            $grew = false;
            foreach ($calls as $call) {
                if (!isset($decoding[$call['callee']][$call['arg']])) {
                    continue;
                }
                foreach (self::reachOf($call['fn'], $call['vars'], $reaches, $params) as $index) {
                    $grew = $mark($call['fn'], $index) || $grew;
                }
            }
        } while ($grew);

        return $decoding;
    }

    /**
     * The places of the parameters of one function whose value these variables may hold.
     *
     * @param list<string> $vars
     * @param array<string, array<string, array<int, true>>> $reaches
     * @param array<string, array<string, int>> $params
     * @return list<int>
     */
    private static function reachOf(string $fn, array $vars, array $reaches, array $params): array
    {
        $indexes = [];
        foreach ($vars as $var) {
            if (isset($reaches[$fn][$var])) {
                $indexes += $reaches[$fn][$var];
            } elseif (isset($params[$fn][$var])) {
                $indexes[$params[$fn][$var]] = true;
            }
        }

        return array_keys($indexes);
    }
}
