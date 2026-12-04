<?php

declare(strict_types=1);

namespace PresetSite\View;

/**
 * The site's own bar below the header: where a person can go, and whether they are signed in.
 */
final readonly class BarView
{
    /**
     * @param string $path  The page shown, whose link the bar marks.
     * @param string   $login    The login of the person signed in, or empty.
     * @param bool     $isReviewer Whether the person reviews presets.
     * @param int|null $waiting  How many presets wait for them, or null when nobody knows.
     */
    public function __construct(
        private string $path,
        public string $login = '',
        private bool $isReviewer = false,
        private ?int $waiting = null,
    ) {}

    /**
     * The bar's links, each with its label, a count, and whether it is the page shown.
     *
     * @return list<array{url: string, label: string, count: int, current: bool}>
     */
    public function links(): array
    {
        $links = [$this->link('/', 'Browse'), $this->link('/submit', 'Submit')];

        if ($this->login !== '') {
            $links[] = $this->link('/yours', 'Your presets');
        }
        if ($this->isReviewer) {
            $links[] = $this->link('/review', 'Review', $this->waiting ?? 0);
        }

        return $links;
    }

    /**
     * The link at the end of the bar.
     *
     * @return array{url: string, label: string, count: int, current: bool}
     */
    public function account(): array
    {
        return $this->login === '' ? $this->link('/sign-in', 'Sign in') : $this->link('/account', $this->login);
    }

    /**
     * @return array{url: string, label: string, count: int, current: bool}
     */
    private function link(string $url, string $label, int $count = 0): array
    {
        return ['url' => $url, 'label' => $label, 'count' => $count, 'current' => $this->path === $url || ($url === '/review' && str_starts_with($this->path, '/review/'))];
    }
}
