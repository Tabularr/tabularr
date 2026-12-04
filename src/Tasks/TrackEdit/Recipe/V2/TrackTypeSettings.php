<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\StreamKind;

/**
 * The settings of one track type. A setting the type does not offer stays on Leave as Is.
 *
 * Built through {@see TrackRecipeV2Factory}.
 */
final readonly class TrackTypeSettings
{
    public function __construct(
        public StreamKind $kind,
        public KeepSetting $keep,
        public OrderSetting $order,
        public DefaultSetting $default,
        public MissingLanguageSetting $missingLanguage,
        public NamesSetting $names,
        public FlagMode $forced,
        public FlagMode $sdh,
    ) {}

    /** The number of settings that are not on Leave as Is, which the builder's menu badge shows. */
    public function changedCount(): int
    {
        $changed = [
            !$this->keep->isLeave(),
            !$this->order->isLeave(),
            !$this->default->isLeave(),
            $this->forced !== FlagMode::Leave,
            $this->sdh !== FlagMode::Leave,
            !$this->missingLanguage->isLeave(),
            !$this->names->isLeave(),
        ];

        return count(array_filter($changed));
    }

    /**
     * The stored shape, with every setting the type offers, in the builder's order.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $out = [];
        if ($this->kind !== StreamKind::Video) {
            $out['keep'] = $this->keep->toArray($this->kind);
            $out['order'] = $this->order->toArray();
        }
        $out['default'] = $this->default->toArray();
        if ($this->kind === StreamKind::Text) {
            $out['forced'] = ['mode' => $this->forced->value];
            $out['sdh'] = ['mode' => $this->sdh->value];
        }
        $out['missing_language'] = $this->missingLanguage->toArray();
        $out['names'] = $this->names->toArray();

        return $out;
    }
}
