<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

/** The order a person asked for a series, as a task option carries it: a kind, and the id of an order named outright. */
final readonly class OrderWish
{
    public function __construct(public OrderWishKind $kind, public string $orderId = '') {}

    /** Reads `order:<id>`, `library`, `best`, `pin`, `undo`, or `now`. Null for any other text. */
    public static function of(string $text): ?self
    {
        [$name, $id] = [...explode(':', $text, 2), ''];
        $kind = OrderWishKind::tryFrom($name);
        $named = $kind === OrderWishKind::Order;

        return $kind === null || $named !== ($id !== '') ? null : new self($kind, $id);
    }

    /** An order by its id, '' for the library's. */
    public static function forOrder(string $orderId): self
    {
        return $orderId === '' ? new self(OrderWishKind::Library) : new self(OrderWishKind::Order, $orderId);
    }

    public function toString(): string
    {
        return $this->kind->value . ($this->orderId !== '' ? ':' . $this->orderId : '');
    }
}
