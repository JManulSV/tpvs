<?php

namespace App\Enums;

enum HistoryAction: string
{
    case RECORD_CREATED = 'record_created';
    case RECORD_REVIEWED = 'record_reviewed';
    case RECORD_CORRECTED = 'record_corrected';
    case RECORD_REOPENED = 'record_reopened';
    case RECORD_CONFIRMED = 'record_confirmed';
    case RECORD_CANCELED = 'record_canceled';
    case DELIVERY_CREATED = 'delivery_created';
    case DELIVERY_UPDATED = 'delivery_updated';
    case DOCUMENT_GENERATED = 'document_generated';
}
