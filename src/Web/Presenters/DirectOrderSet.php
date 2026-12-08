<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;
use App\MediaServer\EpisodeOrders\OrderResult;

/**
 * Whether Set in Plex in Compare Episodes can set the order at once, from Plex's own read of the
 * series in that order. It can when Plex shows nothing Compare Episodes cannot: every file stays
 * or becomes the right episode and no watch mark can move. Otherwise the sentence says why Set
 * Episode Order in Plex opens on the order instead, with the files that change listed.
 */
final readonly class DirectOrderSet
{
    /** Set Order runs at once. */
    public const string SET = 'set';

    /** The Set Episode Order dialog opens on the order, with the reason. */
    public const string REVIEW = 'review';

    /** Nothing is set, and the sentence says why. */
    public const string NOTHING = 'nothing';

    /** The sentence, as a person reads it. */
    public string $sentence;

    private function __construct(public string $kind, public OrderNamedText $text)
    {
        $this->sentence = (string) $text;
    }

    public static function of(OrderPreview $preview, string $name): self
    {
        $order = OrderNamedText::name($name);
        $plan = $preview->plan;
        if ($preview->problem !== '') {
            return new self(self::NOTHING, OrderNamedText::of($preview->problem));
        }
        if ($plan === null) {
            return new self(self::NOTHING, OrderNamedText::of($preview->server . ' does not offer ', $order, ' for this series.'));
        }
        if ($plan->isSame()) {
            return new self(self::NOTHING, OrderNamedText::of($preview->server . ' shows this series in ', $order, ' already.'));
        }
        $notRight = $plan->notRight();
        $unknown = $plan->counts()[OrderResult::Unknown->value] ?? 0;
        $files = static fn(int $count): string => CountFormatter::withNoun($count, 'file', 'files');

        return match (true) {
            $notRight > 0 => new self(self::REVIEW, OrderNamedText::of($preview->server . ' would not show ' . $files($notRight) . ' as the right episode in ', $order, ', so Set Episode Order in ' . $preview->server . ' lists the files that change before you set it.')),
            $preview->preservesWatchHistory() => new self(self::REVIEW, OrderNamedText::of('Setting ', $order, ' can move watch marks, so Set Episode Order in ' . $preview->server . ' lists the files that change and saves the watch history before you set it.')),
            $unknown > 0 => new self(self::REVIEW, OrderNamedText::of('Tabularr cannot tell how ' . $preview->server . ' would show ' . $files($unknown) . ' in ', $order, ', so Set Episode Order in ' . $preview->server . ' lists the files that change before you set it.')),
            default => new self(self::SET, OrderNamedText::of()),
        };
    }
}
