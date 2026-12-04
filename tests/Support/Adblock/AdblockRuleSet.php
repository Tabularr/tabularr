<?php

declare(strict_types=1);

namespace Tests\Support\Adblock;

/**
 * The network filters of one or more ad-block lists that can block a first-party request
 * to the app, with each list's `$badfilter` lines already applied.
 *
 * `blockingRule()` answers as uBlock Origin does: a blocking rule wins unless an exception
 * rule also matches, and an `$important` blocking rule wins over every exception.
 */
final readonly class AdblockRuleSet
{
    /**
     * @param list<AdblockRule> $blocking
     * @param list<AdblockRule> $exceptions
     */
    private function __construct(private array $blocking, private array $exceptions) {}

    /** @param iterable<string> $lines */
    public static function fromLines(iterable $lines): self
    {
        $kept = [];
        $disabled = [];
        foreach ($lines as $line) {
            $line = trim($line);
            $withoutBadfilter = preg_replace('/(?:\$badfilter$|,badfilter\b|\bbadfilter,)/', '', $line);
            if (is_string($withoutBadfilter) && $withoutBadfilter !== $line) {
                $disabled[$withoutBadfilter] = true;
                continue;
            }
            $kept[] = $line;
        }

        $blocking = [];
        $exceptions = [];
        foreach ($kept as $line) {
            $rule = isset($disabled[$line]) ? null : AdblockRule::parse($line);
            if ($rule === null) {
                continue;
            }
            if ($rule->exception) {
                $exceptions[] = $rule;
            } else {
                $blocking[] = $rule;
            }
        }

        return new self($blocking, $exceptions);
    }

    /** Returns the rule that blocks the request, or null when the request goes through. */
    public function blockingRule(string $url, string $type): ?AdblockRule
    {
        $blocked = null;
        foreach ($this->blocking as $rule) {
            if ($rule->appliesTo($url, $type)) {
                if ($rule->important) {
                    return $rule;
                }
                $blocked ??= $rule;
            }
        }
        if ($blocked === null) {
            return null;
        }
        foreach ($this->exceptions as $rule) {
            if ($rule->appliesTo($url, $type)) {
                return null;
            }
        }

        return $blocked;
    }

    /**
     * Every rule in the set, blocking rules first.
     *
     * @return list<AdblockRule>
     */
    public function rules(): array
    {
        return [...$this->blocking, ...$this->exceptions];
    }
}
