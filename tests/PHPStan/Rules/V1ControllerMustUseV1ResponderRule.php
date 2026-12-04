<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags a v1 controller that builds its response without `V1Responder`.
 *
 * `V1Responder` is what gives every `/api/v1` answer the `data`, `page` and problem details
 * shapes and the `X-Request-Id` header, so a controller calling `ApiResponder` or one of the
 * `Response` factories answers in a shape the OpenAPI description does not have. See
 * docs/API.md "Response shape".
 *
 * @implements Rule<StaticCall>
 */
final class V1ControllerMustUseV1ResponderRule implements Rule
{
    /**
     * @param string $controllerNamespace The namespace prefix the rule holds, with a trailing backslash.
     * @param list<string> $forbiddenClasses Classes whose static calls build a response outside V1Responder.
     */
    public function __construct(
        private readonly string $controllerNamespace = 'App\\Web\\Api\\V1\\Controllers\\',
        private readonly array $forbiddenClasses = ['App\\Web\\Http\\ApiResponder', 'App\\Web\\Http\\Response'],
    ) {}

    public function getNodeType(): string
    {
        return StaticCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof StaticCall);

        if (!str_starts_with($scope->getNamespace() . '\\', $this->controllerNamespace)) {
            return [];
        }
        if (!$node->class instanceof Name) {
            return [];
        }
        $class = $scope->resolveName($node->class);
        if (!\in_array($class, $this->forbiddenClasses, true)) {
            return [];
        }
        $method = $node->name instanceof Identifier ? $node->name->toString() : '…';
        $short = substr($class, (int) strrpos($class, '\\') + 1);

        return [
            RuleErrorBuilder::message(\sprintf(
                'A v1 controller answers through V1Responder, not %s::%s(), so the response has the v1 shapes and X-Request-Id.',
                $short,
                $method,
            ))->identifier('v1.responder')->build(),
        ];
    }
}
