<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe\V2;

/**
 * Order for one track type: a list of sort rules, top rule first.
 */
final readonly class OrderSetting
{
    /**
     * @param list<SortRule> $rules
     */
    public function __construct(
        public OrderMode $mode = OrderMode::Leave,
        public array $rules = [],
    ) {}

    public function isLeave(): bool
    {
        return $this->mode === OrderMode::Leave;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        if ($this->isLeave()) {
            return ['mode' => $this->mode->value];
        }

        return [
            'mode' => $this->mode->value,
            'rules' => array_map(static fn(SortRule $rule): array => $rule->toArray(), $this->rules),
        ];
    }
}
