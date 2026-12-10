<?php

namespace App\Libraries\Calendar;

use DomainException;

final class CalendarConfirmation extends DomainException
{
    public function __construct(
        string $message,
        public readonly ?string $vacationToken = null,
        public readonly array $lessons = [],
        public readonly bool $canConfirm = true,
    ) {
        parent::__construct($message);
    }
}
