<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\RequestState;

use App\Config\Cli\RunOptions;
use App\Web\Http\Request;
use Closure;

/**
 * Flagged: a container-lifetime service memoizes the request onto itself, and answers
 * later requests from the first one it ever saw. Under FrankenPHP worker mode the object
 * outlives the request by thousands of requests, so this is not a cache. It is a
 * permanent wrong answer, different per worker.
 */
final class ServiceLatchingTheRequest
{
    private ?Request $request = null;
    private ?string $theme = null;
    private string $host = '';

    public function beginRequest(Request $request): void
    {
        $this->request = $request;
        $this->theme = $request->getStringQuery('theme');
        $this->host .= $request->getStringQuery('host');
    }
}

/**
 * Flagged: the same latch, straight off the superglobals. Including the three added
 * after the first pass of this rule shipped (`$_SERVER`, `$_FILES`, `$_SESSION`).
 */
final class ServiceLatchingASuperglobal
{
    /** @var array<string, mixed> */
    private array $query = [];

    private string $page = '';
    private string $hostHeader = '';

    /** @var array<string, mixed> */
    private array $uploads = [];

    private string $userId = '';

    public function capture(): void
    {
        $this->query = $_GET;
        $this->page = (string)($_POST['page'] ?? '');
        $this->hostHeader = (string)($_SERVER['HTTP_HOST'] ?? '');
        $this->uploads = $_FILES;
        $this->userId = (string)($_SESSION['user_id'] ?? '');
    }
}

/**
 * Flagged: the spellings a value actually arrives in. None of these is a bare
 * `$this->x = $request->get()`, and a rule that only inspected the top-level node would
 * see `string`, `array` or `bool` here and say nothing.
 */
final class ServiceLatchingWrappedValues
{
    private string $trimmed = '';
    private string $concatenated = '';

    /** @var array<string, string> */
    private array $bag = [];

    private string $ternary = '';
    private ?string $nullsafe = null;

    /** @var array<string, string> */
    private array $subscripted = [];

    /** @var list<string> */
    private array $appended = [];

    public function capture(Request $request, ?Request $maybe): void
    {
        // 1. Wrapped in a call.
        $this->trimmed = trim($request->getStringQuery('theme'));
        // 2. Buried in a concatenation.
        $this->concatenated = 'theme-' . $request->getStringQuery('theme');
        // 3. Inside an array literal.
        $this->bag = ['theme' => $request->getStringQuery('theme')];
        // 4. In a ternary arm.
        $this->ternary = $request->getBoolQuery('dark') ? 'dark' : 'light';
        // 5. Through a nullsafe call.
        $this->nullsafe = $maybe?->getStringQuery('theme');
        // 6. Written into a subscripted property, not a bare one.
        $this->subscripted['theme'] = $request->getStringQuery('theme');
        // …and appended to a list property.
        $this->appended[] = $request->getStringQuery('theme');
    }
}

/**
 * Flagged: promotion declares the property and assigns it in one breath, producing no
 * assignment node at all. The shortest way to write the bug, and invisible to an
 * expression walk.
 */
final class ServicePromotingTheRequest
{
    public function __construct(
        private readonly Request $request,
    ) {
    }
}

/**
 * NOT flagged: the request is read where it is used. A local variable, a return value and
 * a method argument all die with the request, which is the whole point.
 */
final class ServiceReadingTheRequestLive
{
    private string $lastRenderedTemplate = '';

    public function render(Request $request): string
    {
        $theme = $request->getStringQuery('theme');
        $this->lastRenderedTemplate = 'page-' . strlen($theme);

        return $theme;
    }
}

/**
 * NOT flagged: ordinary constructor injection of a collaborator. The rule is type-driven,
 * so it has nothing to say about services being wired together. Only about per-request
 * VALUES being written onto one.
 */
final class ServiceWithCollaborators
{
    private ServiceReadingTheRequestLive $renderer;

    public function __construct(ServiceReadingTheRequestLive $renderer)
    {
        $this->renderer = $renderer;
    }
}

/**
 * NOT flagged: a closure is deferred code, not a value frozen at this line. It captures
 * the variable and runs later. A different question from "what did this assignment
 * bake in", and flagging it would report on every callback that mentions a request.
 */
final class ServiceStoringADeferredCallback
{
    private ?Closure $renderer = null;

    public function register(Request $request): void
    {
        $this->renderer = static fn(): string => $request->getStringQuery('theme');
    }
}

/**
 * The per-run singletons are the other half of the rule, and they cut the opposite way:
 * holding the OBJECT is mandatory ("Tasks get `RunOptions` as `$this->runOptions`"), while
 * freezing a value out of it is what pins run N's answer onto run N+1.
 */
final class TaskHoldingItsRunOptions
{
    private readonly RunOptions $runOptions;

    // Flagged: the answer is frozen at construction and every later run gets it.
    private bool $dryRun;

    public function __construct(RunOptions $runOptions)
    {
        // NOT flagged: this is the required shape.
        $this->runOptions = $runOptions;
        $this->dryRun = $runOptions->isDryRun();
    }

    public function isDryRun(): bool
    {
        // The correct read: live, at use time.
        return $this->runOptions->isDryRun() && $this->dryRun;
    }
}

/**
 * NOT flagged: promoting a per-run singleton is the REQUIRED shape, so the promoted-param
 * check deliberately covers per-request types only.
 */
final class TaskPromotingItsRunOptions
{
    public function __construct(
        private readonly RunOptions $runOptions,
    ) {
    }

    public function isDryRun(): bool
    {
        return $this->runOptions->isDryRun();
    }
}
