<?php

declare(strict_types=1);

namespace App\Library\Extensions\OpeningRules;

use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;

/**
 * What a rule does, as one of the five choices Settings, Desktop offers.
 *
 * `$userAppName` is set only for {@see OpeningChoiceKind::UserApp}, and never validated here
 * against anything, because the server does not know which named apps exist on any machine.
 * `$browserFallback` is set only for a {@see OpeningChoiceKind::isDesktopOnly()} kind, and is
 * one of the two view kinds, or null, meaning the host's ordinary no-preview fallback.
 */
final readonly class OpeningChoice
{
    public function __construct(
        public OpeningChoiceKind  $kind,
        public string             $userAppName = '',
        public ?OpeningChoiceKind $browserFallback = null,
    ) {}

    /**
     * Validates already-typed parts into a choice, for the settings page's own input.
     *
     * @return Result<self>
     */
    public static function validated(
        OpeningChoiceKind  $kind,
        string             $userAppName = '',
        ?OpeningChoiceKind $browserFallback = null,
    ): Result {
        if ($browserFallback !== null && !$browserFallback->isView()) {
            return Result::invalidArgumentFailure(NameMark::fromStars('A browser fallback must be *Preview* or *Edit Subtitles*.'));
        }
        if ($kind->isView() && $browserFallback !== null) {
            return Result::invalidArgumentFailure('A view has no browser fallback of its own.');
        }
        if ($kind === OpeningChoiceKind::UserApp && trim($userAppName) === '') {
            return Result::invalidArgumentFailure(NameMark::fromStars('Choose an app for One of *Your Apps*.'));
        }

        return Result::successWithObject(
            new self($kind, $kind === OpeningChoiceKind::UserApp ? $userAppName : '', $browserFallback),
        );
    }

    /**
     * Decodes stored JSON, and never fails. A row that cannot be a real choice, an unknown
     * kind or a user-app choice with no name, reads as Default App and keeps a valid stored
     * browser fallback, the same way a corrupt desktop-settings.json file reads as its
     * defaults.
     *
     * @param array<mixed, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $kind = OpeningChoiceKind::tryFrom(Cast::toString($data['kind'] ?? '')) ?? OpeningChoiceKind::DefaultApp;

        $fallback = null;
        if (($data['browser_fallback'] ?? null) !== null) {
            $fallback = OpeningChoiceKind::tryFrom(Cast::toString($data['browser_fallback']));
            if ($fallback !== null && !$fallback->isView()) {
                $fallback = null;
            }
        }
        if ($kind->isView()) {
            $fallback = null;
        }

        $userAppName = $kind === OpeningChoiceKind::UserApp ? Cast::toString($data['user_app_name'] ?? '') : '';
        if ($kind === OpeningChoiceKind::UserApp && $userAppName === '') {
            $kind = OpeningChoiceKind::DefaultApp;
        }

        return new self($kind, $userAppName, $fallback);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = ['kind' => $this->kind->value];

        if ($this->kind === OpeningChoiceKind::UserApp) {
            $data['user_app_name'] = $this->userAppName;
        }
        if ($this->kind->isDesktopOnly()) {
            $data['browser_fallback'] = $this->browserFallback?->value;
        }

        return $data;
    }
}
