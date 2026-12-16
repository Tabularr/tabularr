<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Keeps a library scan over selected paths inside them, as docs/LIBRARY_SCAN_CONTRACT.md "A scan
 * over selected paths stays inside them" states, by making the scan's `ScanFence` the only way
 * scan code hands work to a media server, a media manager, a metadata provider, or the change
 * feed.
 *
 * Scan code is every class under `App\Library\Scanner`. When it calls a method or a constructor
 * of a class under one of the guarded namespaces, each argument it gives a parameter whose name
 * says it holds paths, such as `$titlePaths`, `$directories`, `$folders`, `$walkRoots`, or
 * `$scope`, must be the scan's `ScanFence` or the `ScanPaths` the fence selected, because a plain
 * list of paths, a single path, or a null that stands for every library could reach a title
 * outside the scan's paths. A parameter that takes a fence must be given one, so a default of
 * every library is never taken by accident. A few calls hand a path to code that sends no
 * request and reads nothing outside the scan, and each is listed in `ALLOWED` with the reason.
 *
 * It also lets only scan code build a fence over selected paths, through `ScanFence::selected()`
 * or `ScanFence::fromSaved()`, so a fence always holds what a scan was given. A test under
 * `Tests` builds one freely, because it stands in for the scan it checks.
 *
 * @implements Rule<CallLike>
 */
final class ScanWorkStaysInsideItsPathsRule implements Rule
{
    /** The parameter names that say a parameter holds paths. */
    private const string PATH_NAME = '/(path|dir|folder|root|scope|prefix)/i';

    /**
     * The calls of scan code that hand a guarded class a path although the class sends no
     * request with it, keyed by `Class::method` or `Class::method::parameter`, each with why.
     */
    public const array ALLOWED = [
        'App\MediaServer\MediaServerScanCoverage::typesLeftOut' => 'It reads which library paths name each media server, in the database, and asks no server.',
        'App\MediaServer\MediaServerScanCoverage::serves' => 'It reads which library paths name the connection, in the database, and asks no server.',
        'App\MediaManager\MediaManagerScanCoverage::typesLeftOut' => 'It reads which library paths are assigned to each media manager, in the database, and asks no manager.',
        'App\MediaManager\MediaManagerScanCoverage::warnNothingAssigned' => 'It writes a log line that names the scanned folders.',
        'App\MediaManager\UnlistedTitles::elsewhere' => 'It reads what the passes of a run counted for a library folder, and asks no manager.',
        'App\MediaServer\Sync\MediaServerLibraryFills::openLibraryOf' => 'The walk records that it opened the library of a file it found inside the scan, and no server is asked.',
        'App\MediaServer\Sync\MediaServerOwedReads::openScan::walkedRoots' => 'The roots the walk finished decide which first fills wait, and the fence beside them decides what the scan reads.',
        'App\MediaServer\Sync\MediaServerFillEstimate::secondsByService::walkRoots' => 'The roots the walk reads decide which first fills wait, and the fence beside them decides what the estimate prices, and no server is asked.',
        'App\MediaServer\Sync\MediaServerFillEstimate::owedFilesByService::walkRoots' => 'The roots the walk reads decide which first fills wait, and the fence beside them decides which owed files the count holds, and no server is asked.',
        'App\MediaServer\Sync\MediaServerWalkCover::withFirstFills' => 'A walk cover names the folders a walk keeps whole, and a fenced pass never walks.',
        'App\MediaServer\Sync\MediaServerWalkCover::withUnasked' => 'A walk cover names the folders a walk keeps whole, and a fenced pass never walks.',
        'App\MediaManager\MediaManagerScanSync::syncQuick' => 'The quick sync reads only the titles under the one folder the scan was given, and downloads no catalog for them.',
        'App\MetadataProvider\MetadataProviderScanPhases::titleIdsAt' => 'It reads the ids of titles the scan found, in the database, and asks no provider.',
        'App\MetadataProvider\MetadataProviderScanPhases::oweFound' => 'It owes a fetch of titles the scan found, in the database, and asks no provider.',
        'App\MediaManager\MediaManagerOwedReads::owe' => 'The walk owes a read of the titles it found inside the scan, in the database, and asks no manager.',
        'App\MediaServer\Sync\MediaServerLibraryFills::closeReadUnder::failedFolders' => 'The folders of the pages a read failed keep those libraries open, and the fence beside them decides what closes.',
        'App\MediaServer\Sync\MediaServerScanFill::afterReads::failedFolders' => 'The folders of the pages a read failed keep those libraries open, and ask no server.',
        'App\MediaServer\Sync\MediaServerScanFill::afterReads::readFolders' => 'The folders of the server libraries a pass read decide which first fills close, and ask no server.',
        'App\MediaServer\Sync\MediaServerFeedTitles::__construct' => 'The change feed\'s titles come from a read that took the fence, and the media server pass keeps them inside the fence again.',
        'App\MediaServer\Sync\MediaServerWalkCover::__construct' => 'A walk cover names the folders a walk keeps whole, and a fenced pass never walks.',
        'App\MediaServer\Sync\MediaServerSync::syncForScanReading::pendingTitlePaths' => 'A wave 2 lane hands on the owed titles the scanning process kept inside the fence, and the pass keeps them inside the fence of its ScanPaths again.',
    ];

    /**
     * @param list<string> $scanNamespaces the namespaces whose code is scan code
     * @param list<string> $guardedNamespaces the namespaces that read a server, a manager, a provider, or a feed
     * @param list<string> $openNamespaces namespaces inside a guarded one that ask no service, such as the connection catalog
     * @param array<string, string> $allowed see {@see ALLOWED}
     */
    public function __construct(
        private readonly ReflectionProvider $reflectionProvider,
        private readonly array $scanNamespaces = ['App\Library\Scanner'],
        private readonly array $guardedNamespaces = ['App\MediaServer', 'App\MediaManager', 'App\MetadataProvider', 'App\Library\RecentChanges', 'App\Connections'],
        private readonly array $openNamespaces = ['App\Connections\Registry'],
        private readonly string $fenceClass = 'App\Library\Scanner\ScanFence',
        private readonly string $pathsClass = 'App\Library\Scanner\ScanPaths',
        private readonly array $allowed = self::ALLOWED,
    ) {}

    public function getNodeType(): string
    {
        return CallLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $caller = $scope->getClassReflection()?->getName() ?? $scope->getNamespace() ?? '';
        $fromScan = self::under($caller, $this->scanNamespaces);
        if ($node instanceof StaticCall && $node->class instanceof Name && $node->name instanceof Identifier) {
            $class = $scope->resolveName($node->class);
            $method = $node->name->toString();
            if (strcasecmp($class, $this->fenceClass) === 0 && \in_array(strtolower($method), ['selected', 'fromsaved'], true) && !$fromScan && !self::under($caller, ['Tests'])) {
                return [$this->buildError($node, \sprintf(
                    'Only scan code under %s builds a fence over selected paths, because a fence must hold what a scan was given. Use ScanFence::everyLibrary() outside a scan. See docs/LIBRARY_SCAN_CONTRACT.md "A scan over selected paths stays inside them".',
                    implode(' or ', $this->scanNamespaces),
                ), 'scanFence.builtOutsideTheScan')];
            }
        }
        if (!$fromScan) {
            return [];
        }

        $target = $this->target($node, $scope);
        if ($target === null) {
            return [];
        }
        [$className, $method] = $target;
        if (!self::under($className, $this->guardedNamespaces) || self::under($className, $this->openNamespaces)) {
            return [];
        }
        $declaring = $method->getDeclaringClass()->getName();
        if (isset($this->allowed[$declaring . '::' . $method->getName()]) || isset($this->allowed[$className . '::' . $method->getName()])) {
            return [];
        }

        $parameters = $method->getVariants()[0]->getParameters();
        $given = $this->argumentsByParameter($node->getArgs(), $parameters);
        $errors = [];
        foreach ($parameters as $index => $parameter) {
            $name = $parameter->getName();
            if (isset($this->allowed[$declaring . '::' . $method->getName() . '::' . $name])) {
                continue;
            }
            $arg = $given[$index] ?? null;
            $takesFence = $this->takesFence($parameter);
            if ($arg === null) {
                if ($takesFence) {
                    $errors[] = $this->buildError($node, \sprintf(
                        'Scan code calls %s::%s() without its $%s, so the pass would read every library. Hand it the scan\'s ScanFence. See docs/LIBRARY_SCAN_CONTRACT.md "A scan over selected paths stays inside them".',
                        $declaring,
                        $method->getName(),
                        $name,
                    ), 'scanFence.notGiven');
                }
                continue;
            }
            if (preg_match(self::PATH_NAME, $name) !== 1 && !$takesFence) {
                continue;
            }
            $type = $scope->getType($arg->value);
            if ($this->isFenced($type) || !$this->mayHoldPaths($type)) {
                continue;
            }
            $errors[] = $this->buildError($node, \sprintf(
                'Scan code hands %s::%s() plain paths in $%s. Hand it the scan\'s ScanFence or the ScanPaths the fence selected, so the pass reads nothing outside the scan\'s paths. See docs/LIBRARY_SCAN_CONTRACT.md "A scan over selected paths stays inside them".',
                $declaring,
                $method->getName(),
                $name,
            ), 'scanFence.plainPaths');
        }

        return $errors;
    }

    /**
     * The class and the method a call reaches, or null when they cannot be told.
     *
     * @return array{0: string, 1: ExtendedMethodReflection}|null
     */
    private function target(CallLike $node, Scope $scope): ?array
    {
        if ($node instanceof MethodCall && $node->name instanceof Identifier) {
            foreach ($scope->getType($node->var)->getObjectClassReflections() as $class) {
                if ($class->hasMethod($node->name->toString())) {
                    return [$class->getName(), $class->getMethod($node->name->toString(), $scope)];
                }
            }

            return null;
        }
        if ($node instanceof StaticCall && $node->class instanceof Name && $node->name instanceof Identifier) {
            $name = $scope->resolveName($node->class);
            if (!$this->reflectionProvider->hasClass($name)) {
                return null;
            }
            $class = $this->reflectionProvider->getClass($name);

            return $class->hasMethod($node->name->toString()) ? [$class->getName(), $class->getMethod($node->name->toString(), $scope)] : null;
        }
        if ($node instanceof New_ && $node->class instanceof Name) {
            $name = $scope->resolveName($node->class);
            if (!$this->reflectionProvider->hasClass($name)) {
                return null;
            }
            $class = $this->reflectionProvider->getClass($name);

            return $class->hasConstructor() ? [$class->getName(), $class->getConstructor()] : null;
        }

        return null;
    }

    /**
     * The argument given to each parameter, by the parameter's position.
     *
     * @param array<Arg> $args
     * @param list<ParameterReflection> $parameters
     * @return array<int, Arg>
     */
    private function argumentsByParameter(array $args, array $parameters): array
    {
        $byName = [];
        foreach ($parameters as $index => $parameter) {
            $byName[$parameter->getName()] = $index;
        }
        $given = [];
        $position = 0;
        foreach ($args as $arg) {
            if ($arg->unpack) {
                return $given;
            }
            if ($arg->name !== null) {
                $index = $byName[$arg->name->toString()] ?? null;
                if ($index !== null) {
                    $given[$index] = $arg;
                }
                continue;
            }
            $given[$position] = $arg;
            $position++;
        }

        return $given;
    }

    /** Whether the parameter names the fence or the paths it selects as its type, null aside. */
    private function takesFence(ParameterReflection $parameter): bool
    {
        $classes = array_map(strtolower(...), \PHPStan\Type\TypeCombinator::removeNull($parameter->getType())->getObjectClassNames());

        return \in_array(strtolower($this->fenceClass), $classes, true) || \in_array(strtolower($this->pathsClass), $classes, true);
    }

    private function isFenced(\PHPStan\Type\Type $type): bool
    {
        foreach ([$this->fenceClass, $this->pathsClass] as $class) {
            if ((new ObjectType($class))->isSuperTypeOf($type)->yes()) {
                return true;
            }
        }

        return false;
    }

    /** Whether a value of the type can be a path, a list of paths, or the null that stands for every library. */
    private function mayHoldPaths(\PHPStan\Type\Type $type): bool
    {
        return !$type->isString()->no() || !$type->isArray()->no() || !$type->isNull()->no();
    }

    /** @param list<string> $namespaces */
    private static function under(string $name, array $namespaces): bool
    {
        foreach ($namespaces as $namespace) {
            if (strcasecmp($name, $namespace) === 0 || str_starts_with(strtolower($name), strtolower($namespace) . '\\')) {
                return true;
            }
        }

        return false;
    }

    private function buildError(Node $node, string $message, string $identifier): IdentifierRuleError
    {
        return RuleErrorBuilder::message($message)
            ->identifier($identifier)
            ->line($node->getStartLine())
            ->build();
    }
}
