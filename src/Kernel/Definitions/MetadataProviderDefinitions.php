<?php

declare(strict_types=1);

namespace App\Kernel\Definitions;

use App\Config\AppDataRoot;
use App\MetadataProvider\MetadataProviderArtwork;
use App\MetadataProvider\MetadataProviderArtworkRegistry;
use App\MetadataProvider\MetadataProviderEpisodeIds;
use App\MetadataProvider\MetadataProviderEpisodeIdsRegistry;
use App\MetadataProvider\MetadataProviderEpisodes;
use App\MetadataProvider\MetadataProviderEpisodesRegistry;
use App\MetadataProvider\MetadataProviderRateLimiters;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use DI\Container;

use function DI\factory;

/**
 * The DI definitions for the {@see \App\MetadataProvider} domain.
 *
 * Its ports are collected from the connection modules, so a new metadata provider reaches
 * them through its module's `services()` alone.
 */
final class MetadataProviderDefinitions
{
    /** @return array<string, mixed> */
    public static function definitions(): array
    {
        return [
            // Every process of this Tabularr takes a provider's turns from one schedule, kept in the runtime folder.
            MetadataProviderRateLimiters::class => factory(
                static fn(): MetadataProviderRateLimiters => new MetadataProviderRateLimiters(null, null, AppDataRoot::runtimeDir() . '/' . MetadataProviderRateLimiters::TURN_FOLDER),
            ),
            MetadataProviderArtworkRegistry::class => factory(
                static fn(Container $container): MetadataProviderArtworkRegistry => new MetadataProviderArtworkRegistry(
                    ConnectionsDefinitions::keyedByType(
                        ConnectionsDefinitions::servicesImplementing($container, MetadataProviderArtwork::class),
                        static fn(MetadataProviderArtwork $artwork): array => $artwork->types(),
                    ),
                ),
            ),
            MetadataProviderTitlesRegistry::class => factory(
                static fn(Container $container): MetadataProviderTitlesRegistry => new MetadataProviderTitlesRegistry(
                    ConnectionsDefinitions::keyedByType(
                        ConnectionsDefinitions::servicesImplementing($container, MetadataProviderTitles::class),
                        static fn(MetadataProviderTitles $titles): array => $titles->types(),
                    ),
                ),
            ),
            MetadataProviderEpisodeIdsRegistry::class => factory(
                static fn(Container $container): MetadataProviderEpisodeIdsRegistry => new MetadataProviderEpisodeIdsRegistry(
                    ConnectionsDefinitions::keyedByType(
                        ConnectionsDefinitions::servicesImplementing($container, MetadataProviderEpisodeIds::class),
                        static fn(MetadataProviderEpisodeIds $ids): array => $ids->types(),
                    ),
                ),
            ),
            MetadataProviderEpisodesRegistry::class => factory(
                static fn(Container $container): MetadataProviderEpisodesRegistry => new MetadataProviderEpisodesRegistry(
                    ConnectionsDefinitions::keyedByType(
                        ConnectionsDefinitions::servicesImplementing($container, MetadataProviderEpisodes::class),
                        static fn(MetadataProviderEpisodes $episodes): array => $episodes->types(),
                    ),
                ),
            ),
        ];
    }
}
