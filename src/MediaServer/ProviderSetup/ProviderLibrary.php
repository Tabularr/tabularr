<?php

declare(strict_types=1);

namespace App\MediaServer\ProviderSetup;

/** A library of TV shows or of movies on a media server, the agent it uses, and whether the provider can be added to it. */
final readonly class ProviderLibrary
{
    public function __construct(
        public string $key,
        public string $title,
        /** How many shows or movies it holds, or null when the server did not say. */
        public ?int $series,
        public ProviderLibraryStand $stand,
        /** The name the server shows for the library's agent, such as Plex Series or Tabularr. */
        public string $agent,
        /**
         * Whether the app's provider stands ahead of the server's own source in an agent that keeps
         * that source as its primary provider, which changes only the titles and summaries.
         */
        public bool $providerAhead = false,
        /** Whether it is a library of movies, whose agent keeps Plex Movie as its primary provider. */
        public bool $movies = false,
    ) {}
}
