<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags an episode code built by hand in `src/` outside `EpisodeCode`, which writes the code of an
 * episode, a run of episodes, a season, a special, an absolute number, a column style, and each
 * format another program reads.
 *
 * Two forms are reported: a string literal that holds a code's `sprintf` pattern, such as
 * `S%02dE%02d`, `-E%02d`, or `%02d x %02d`, and a literal `S`, `E`, or `-E` joined to a padded
 * number by `str_pad()` or `sprintf()`.
 *
 * `EpisodeParser` reads codes out of names, and its debug lines name what it read in its own
 * words, so it is exempt with the authority.
 *
 * @implements Rule<Node\Expr>
 */
final class EpisodeCodeMustUseAuthorityRule implements Rule
{
    /** @var list<string> the authority and the reader of names */
    public const array EXEMPT = ['App\Core\Utils\EpisodeCode', 'App\Library\Scanner\EpisodeParser'];

    private const string PATTERN = '/(?<![%\w])[SE]%0?\d*d|%0?\d*d x %0?\d*d/';

    private const string MESSAGE = 'An episode code is built by hand. Use EpisodeCode, which writes each code and each format another program reads.';

    public function getNodeType(): string
    {
        return Node\Expr::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!self::isChecked($scope)) {
            return [];
        }
        if ($node instanceof String_) {
            return preg_match(self::PATTERN, $node->value) === 1 ? [self::error()] : [];
        }
        if ($node instanceof BinaryOp\Concat
            && $node->left instanceof String_
            && in_array($node->left->value, ['S', 'E', '-E'], true)
            && $node->right instanceof Node\Expr\FuncCall
            && $node->right->name instanceof Node\Name
            && in_array(strtolower($node->right->name->toString()), ['str_pad', 'sprintf'], true)) {
            return [self::error()];
        }

        return [];
    }

    private static function isChecked(Scope $scope): bool
    {
        if (!self::isAppSource(str_replace('\\', '/', $scope->getFile()))) {
            return false;
        }

        return !in_array($scope->getClassReflection()?->getName(), self::EXEMPT, true);
    }

    private static function error(): \PHPStan\Rules\IdentifierRuleError
    {
        return RuleErrorBuilder::message(self::MESSAGE)->identifier('episode.codeByHand')->build();
    }

    /** Whether the file is Tabularr's own source, which the websites under site/, presets/, and feedback/ are not. */
    private static function isAppSource(string $file): bool
    {
        return str_contains($file, '/src/') && preg_match('#/(?:site|presets|feedback)/src/#', $file) !== 1;
    }
}
