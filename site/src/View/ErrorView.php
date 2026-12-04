<?php

declare(strict_types=1);

namespace Site\View;

/**
 * What the not found and unavailable pages offer instead: the documentation sections that hold a page.
 */
final readonly class ErrorView
{
    /**
     * @param list<string> $openSections The documentation sections that hold a page, from `Menu::openSections()`.
     */
    public function __construct(
        public array $openSections,
    ) {}

    public function opens(string $section): bool
    {
        return in_array($section, $this->openSections, true);
    }

    /**
     * The not found page's sentence, naming only the sections its buttons offer.
     */
    public function notFoundText(): string
    {
        return 'The page you followed is not on this site.' . $this->pointer(' start here.', ' starts here.');
    }

    /**
     * The unavailable page's sentence, naming only the sections its buttons offer.
     */
    public function unavailableText(): string
    {
        return 'This page cannot be shown right now.' . $this->pointer(' are still here.', ' is still here.');
    }

    private function pointer(string $plural, string $singular): string
    {
        return match (true) {
            $this->opens('guides') && $this->opens('manual') => ' The guides and the manual' . $plural,
            $this->opens('guides')                           => ' The guides' . $plural,
            $this->opens('manual')                           => ' The manual' . $singular,
            default                                          => '',
        };
    }
}
