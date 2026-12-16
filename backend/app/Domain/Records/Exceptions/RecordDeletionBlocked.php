<?php

namespace App\Domain\Records\Exceptions;

use App\Domain\Shared\Exceptions\DomainRuleException;

final class RecordDeletionBlocked extends DomainRuleException
{
    public static function invalidState(): self
    {
        return new self('The record cannot be deleted in its current state.', 'RECORD_DELETION_BLOCKED', 'INVALID_STATE', 409);
    }
}
