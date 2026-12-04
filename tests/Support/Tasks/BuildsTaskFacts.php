<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Library\Extensions\ExtensionGroupService;
use App\Library\Files\MediaFileRepository;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\Tasks\Facts\LibraryLookups;

/**
 * Builds the real {@see LibraryLookups} over a test's stubs, with a silent stub for each
 * collaborator the test leaves out.
 */
trait BuildsTaskFacts
{
    private static function libraryLookups(
        ?TitlePathResolver       $titlePathResolver = null,
        ?MediaTypeClassifier     $mediaTypeClassifier = null,
        ?MediaFileRepository     $mediaFileRepository = null,
        ?MediaIdentityRepository $mediaIdentityRepository = null,
        ?ExtensionGroupService   $extensionGroupService = null,
    ): LibraryLookups {
        return new LibraryLookups(
            $titlePathResolver ?? self::createStub(TitlePathResolver::class),
            $mediaTypeClassifier ?? self::createStub(MediaTypeClassifier::class),
            $mediaFileRepository ?? self::createStub(MediaFileRepository::class),
            $mediaIdentityRepository ?? self::createStub(MediaIdentityRepository::class),
            $extensionGroupService ?? self::createStub(ExtensionGroupService::class),
        );
    }
}
