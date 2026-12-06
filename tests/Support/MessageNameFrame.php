<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * One open parenthesis, bracket, or brace of a message that {@see MessageNames} reads, which says
 * whether what stands in it reaches the text.
 *
 * `kind` is message, call, group, index, brace, or interpolation. A call keeps the expression
 * that names it, so a call whose value the expression goes on with, as in `->get($id)->name`,
 * becomes part of that expression.
 */
final class MessageNameFrame
{
    /** The place among the frame's arguments of what is read now. */
    public int $argument = 0;

    /**
     * @param int $wanted the place of the message among the arguments of a message frame
     * @param int $calleeStart the first token of the expression that names a call
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $callee = '',
        public readonly int $wanted = 0,
        public readonly int $calleeStart = 0,
        public readonly string $calleeText = '',
    ) {}
}
