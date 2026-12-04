<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\MetadataProvider\Models\ExternalIdScheme;

/**
 * The choices of Movie Matching and Series Matching, which Settings → Metadata and Setup's
 * Connections step both offer: each metadata provider by the id scheme it stands on, then Both.
 */
final readonly class RequiredProviderChoices
{
    public function __construct(private MetadataProviderTitlesRegistry $titlesRegistry) {}

    /** @return array<string, string> each choice's stored value and name, in id scheme order */
    public function options(): array
    {
        $labels = [];
        foreach (ConnectionRole::MetadataProvider->types() as $type) {
            $titles = $this->titlesRegistry->forType($type);
            if ($titles !== null) {
                $labels[$titles->idScheme()->value] = ConnectionTypes::find($type)->label ?? $type;
            }
        }
        $options = [];
        foreach (ExternalIdScheme::cases() as $scheme) {
            if (isset($labels[$scheme->value])) {
                $options[$scheme->value] = $labels[$scheme->value];
            }
        }
        $options[RequiredProviders::BOTH] = 'Both';

        return $options;
    }
}
