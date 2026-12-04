<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Web\Routing\Router;
use App\Web\Security\CsrfExemptRouteRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The CSRF allowlist's matching rules.
 *
 * {@see \Tests\Unit\Web\Security\RouteCsrfCoverageTest} asks whether each entry still names
 * a live route and carries a reason. This file asks whether an entry matches what the
 * browser actually asks for, which is a different question: the guard runs before the
 * router, so it never sees `{id}` and has only the concrete path to go on. An entry that
 * compiles wrong fails closed, and a read that quietly started returning 403 is the kind of
 * break that reaches a user before it reaches a test.
 */
final class CsrfExemptRouteRegistryTest extends TestCase
{
    #[DataProvider('unsafeMethods')]
    public function testAnUnknownRouteIsNotExempt(string $method): void
    {
        self::assertFalse($this->registry()->isExempt($method, '/settings/general/save'));
    }

    /** @return iterable<string, array{0: string}> */
    public static function unsafeMethods(): iterable
    {
        yield 'POST' => ['POST'];
        yield 'PUT' => ['PUT'];
        yield 'DELETE' => ['DELETE'];
        yield 'PATCH' => ['PATCH'];
    }

    public function testASafeMethodIsExemptWhateverThePath(): void
    {
        $registry = $this->registry();

        self::assertTrue($registry->isExempt('GET', '/settings/general/save'));
        self::assertTrue($registry->isExempt('HEAD', '/settings/general/save'));
        self::assertTrue($registry->isExempt('OPTIONS', '/settings/general/save'));
    }

    /** A method arrives in whatever case the client sent, and Request upper-cases it. */
    public function testTheMethodIsComparedWithoutCase(): void
    {
        $registry = $this->registry();

        self::assertTrue($registry->isExempt('get', '/settings/general/save'));
        self::assertTrue($registry->isExempt('post', '/settings/validate-directory'));
    }

    public function testAListedRouteIsExempt(): void
    {
        self::assertTrue($this->registry()->isExempt('POST', '/settings/validate-directory'));
    }

    /**
     * A route is listed for one method, not for the path. Matching on the path alone is how
     * an exemption written for a read comes to cover a write registered at the same path
     * later.
     */
    public function testAListedRouteIsNotExemptForAnotherMethod(): void
    {
        self::assertFalse($this->registry()->isExempt('DELETE', '/settings/validate-directory'));
    }

    /**
     * The prefix stops at its own boundary. A path that merely starts with the same letters
     * is a different surface, and a session-authed one.
     */
    #[DataProvider('pathsOutsideTheApiPrefix')]
    public function testAPathThatOnlyResemblesThePrefixIsNotExempt(string $path): void
    {
        self::assertFalse($this->registry()->isExempt('POST', $path));
    }

    /** @return iterable<string, array{0: string}> */
    public static function pathsOutsideTheApiPrefix(): iterable
    {
        yield 'the session-authed twin' => ['/ui/system/memory/release'];
        yield 'a sibling sharing the prefix text' => ['/api/v1x/tasks'];
        yield 'the prefix as a whole segment with nothing under it' => ['/api/v1'];
    }

    /**
     * An exempt path is not a prefix of its own. `/settings/validate-directory/save` is a
     * route nobody has written, and if one is written it starts out guarded.
     */
    public function testAnExemptRouteDoesNotCoverWhatSitsUnderIt(): void
    {
        self::assertFalse($this->registry()->isExempt('POST', '/settings/validate-directory/save'));
        self::assertFalse($this->registry()->isExempt('POST', '/settings/validate-directory-and-more'));
    }

    /**
     * A placeholder matches one segment and not a path.
     *
     * No entry uses one today, and that is exactly why this is pinned: the first one written
     * will be read against a registration that spells it `{id}`, and a `.*` here would hand
     * the whole subtree an exemption meant for one route.
     */
    public function testAPlaceholderMatchesOneSegment(): void
    {
        $regex = CsrfExemptRouteRegistry::compile('/ui/settings/api-tokens/{id}/revoke');

        self::assertSame(1, preg_match($regex, '/ui/settings/api-tokens/7/revoke'));
        self::assertSame(1, preg_match($regex, '/ui/settings/api-tokens/a-slug/revoke'));
        self::assertSame(0, preg_match($regex, '/ui/settings/api-tokens/7/8/revoke'));
        self::assertSame(0, preg_match($regex, '/ui/settings/api-tokens//revoke'));
        self::assertSame(0, preg_match($regex, '/ui/settings/api-tokens/7/revoke/now'));
    }

    /** A pattern's punctuation is literal, so a dot in a path is not any character. */
    public function testPatternPunctuationIsLiteral(): void
    {
        $regex = CsrfExemptRouteRegistry::compile('/ui/media/style-presets/export');

        self::assertSame(1, preg_match($regex, '/ui/media/style-presets/export'));
        self::assertSame(0, preg_match($regex, '/ui/media/style-presetsXexport'));
    }

    /**
     * The placeholder spelling is the router's, not this file's. If {@see Router} ever
     * compiles `{name}` differently, an entry here would stop meaning what its registration
     * means, and the two would drift without anything saying so.
     */
    public function testThePlaceholderSpellingIsTheRoutersOwn(): void
    {
        $source = (string) file_get_contents(
            (string) (new ReflectionMethod(Router::class, 'addRoute'))->getFileName(),
        );

        self::assertStringContainsString('{', $source);
        self::assertMatchesRegularExpression(
            '#\\\\\{.*\[\^/\]\+#s',
            $source,
            'Router no longer compiles {name} to one path segment, so CsrfExemptRouteRegistry::compile() '
            . 'has drifted from the registrations its entries are read against.',
        );
    }

    private function registry(): CsrfExemptRouteRegistry
    {
        return new CsrfExemptRouteRegistry();
    }
}
