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

use function DI\autowire;

use DI\Container;

use function DI\factory;
use function DI\get;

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
            // A scan's closing line names a provider its pass left out or that did not answer, and
            // PHP-DI skips the optional run watch the tests leave out, so it is named here.
            \App\MetadataProvider\MetadataProviderTitleSync::class => autowire()
                ->constructorParameter('runWatch', get(\App\Connections\Registry\ConnectionRunWatch::class)),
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
