<?php

declare(strict_types=1);

namespace App\Web\About;

/**
 * One open source project Tabularr thanks: its name, its home page, its license and what it
 * does in the app.
 *
 * `homepage` marks the projects the website's "Built with" strip names.
 */
final readonly class ProjectCredit
{
    public function __construct(
        public string $name,
        public string $url,
        public string $license,
        public string $role,
        public bool $homepage = false,
    ) {}

    /**
     * The credit as the website's data file stores it.
     *
     * @return array{name: string, url: string, license: string, role: string, homepage: bool}
     */
    public function toArray(): array
    {
        return [
            'name'     => $this->name,
            'url'      => $this->url,
            'license'  => $this->license,
            'role'     => $this->role,
            'homepage' => $this->homepage,
        ];
    }
}
