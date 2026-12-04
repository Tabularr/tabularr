<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/**
 * Where a service shows the API key a connection needs, for the dialog's hint and its link.
 *
 * `$steps` is the navigation path inside the service, such as `Settings → General`. `$page` is
 * that page: a path starting with `/`, which the dialog appends to the address the user entered,
 * or an https address for a service on the internet. `ConnectionTypes::install()` refuses one
 * that is neither.
 *
 * `$earlierSteps` is the path of earlier versions that show the key elsewhere, which the hint
 * names after the current one, and `$earlierVersions` says which versions those are, such as
 * "before 1.6.1". Both are empty when every version shows the key at `$steps`.
 */
final readonly class ApiKeyLocation
{
    public function __construct(
        public string $steps,
        public string $page,
        public string $earlierSteps = '',
        public string $earlierVersions = '',
    ) {}

    /** Whether the steps are named and the page is a path or an https address. */
    public function isWellFormed(): bool
    {
        return $this->steps !== '' && ($this->onService() || preg_match('#\Ahttps://[^\s/?\#]+(/[^\s]*)?\z#', $this->page) === 1);
    }

    /** Whether the page sits on the service at the address the user entered. */
    public function onService(): bool
    {
        return str_starts_with($this->page, '/');
    }
}
