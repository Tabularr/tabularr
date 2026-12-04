<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Http;

use App\Web\Http\Request;

/**
 * The related resources a v1 request asked to embed, such as `include=tags,volumes`.
 *
 * Each resource names what it can embed, and a name outside the list is refused. See
 * docs/API.md "Paging, sorting and including".
 */
final readonly class IncludeSpec
{
    /** @param list<string> $names */
    public function __construct(public array $names) {}

    /** @param list<string> $allowed */
    public static function fromRequest(Request $request, array $allowed): self|Problem
    {
        $raw = trim($request->getStringQuery('include'));
        if ($raw === '') {
            return new self([]);
        }
        $names = [];
        foreach (explode(',', $raw) as $name) {
            $name = trim($name);
            if (!in_array($name, $allowed, true)) {
                $accepted = $allowed === [] ? 'nothing' : implode(', ', $allowed);
                return Problem::invalidField('include', 'unknown_include', sprintf('include takes %s.', $accepted));
            }
            if (!in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return new self($names);
    }

    public function has(string $name): bool
    {
        return in_array($name, $this->names, true);
    }
}
