<?php

namespace App\Domain\Images\Exceptions;

use App\Domain\Shared\Exceptions\DomainRuleException;

final class RecordImageBlocked extends DomainRuleException
{
    public static function replacementAfterAiProcessing(): self
    {
        return new self('The image cannot be replaced after AI processing has started.', 'IMAGE_REPLACEMENT_BLOCKED', 'AI_PROCESSING_EXISTS', 409);
    }
}
