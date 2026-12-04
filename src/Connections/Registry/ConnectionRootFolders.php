<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Models\Result;

/**
 * Reads the folders a service holds, as that service names them, for path mapping's Detect
 * and for the libraries the guided setup suggests.
 *
 * A reader describes its request and reads the answer, and {@see ConnectionHttp} sends it,
 * so several services can be asked at once. A type with no implementation reports no
 * folders, which is the answer for a service that organizes no library the app could pair
 * with a local path.
 */
interface ConnectionRootFolders extends ConnectionPort
{
    /**
     * The GET that lists the folders, or null when `$type` has none to ask for.
     *
     * @param string $type the connection's type, lowercase and trimmed
     * @param string $baseUrl the connection's base URL, never empty
     */
    public function request(string $type, string $baseUrl, #[\SensitiveParameter] string $apiKey): ?RootFolderRequest;

    /**
     * The folders in the decoded answer to {@see request()}, through {@see ConnectionHttp::rootFolders()}.
     *
     * @param array<array-key, mixed> $decoded
     * @return Result<list<string>> the distinct folders in the order the service reports them
     */
    public function read(array $decoded): Result;

    /**
     * The libraries in the same answer, each with its folders, through
     * {@see ConnectionHttp::librariesForEach()}. A library that holds no movies, series, or
     * music, such as a photo library, is left out.
     *
     * @param array<array-key, mixed> $decoded
     * @return Result<list<HeldLibrary>> in the order the service reports them
     */
    public function libraries(array $decoded): Result;
}
