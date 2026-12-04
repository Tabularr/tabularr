<?php

declare(strict_types=1);

namespace PresetSite\Reports;

use PresetSite\Http\WebRequest;

/**
 * What someone says is wrong with a preset. It names nobody but the address they choose to give.
 */
final readonly class Report
{
    public const string REASON = 'reason';
    public const string SAID = 'said';
    public const string EMAIL = 'email';

    /** How many characters the text takes. */
    public const int LENGTH = 1_000;

    /** How many bytes an email address takes. */
    public const int EMAIL_LENGTH = 254;

    public function __construct(
        public ?ReportReason $reason,
        public string $said = '',
        public string $email = '',
    ) {}

    public static function fromRequest(WebRequest $request): self
    {
        return new self(
            ReportReason::tryFrom($request->field(self::REASON)),
            trim(str_replace("\r\n", "\n", mb_scrub($request->field(self::SAID), 'UTF-8'))),
            trim(mb_scrub($request->field(self::EMAIL), 'UTF-8')),
        );
    }

    /** What is missing or wrong, or null. */
    public function problem(): ?string
    {
        return match (true) {
            $this->reason === null                                                                                                      => 'Choose what is wrong.',
            $this->reason === ReportReason::Other && $this->said === ''                                                                 => 'Say what is wrong in the text.',
            mb_strlen($this->said, 'UTF-8') > self::LENGTH                                                                              => 'The text takes at most ' . number_format(self::LENGTH) . ' characters.',
            $this->email !== '' && (strlen($this->email) > self::EMAIL_LENGTH || filter_var($this->email, FILTER_VALIDATE_EMAIL) === false) => 'That is no email address. It can be left out.',
            default                                                                                                                     => null,
        };
    }
}
