<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One field change inside a HistoryEvent (SPEC 31).
 */
class HistoryChange extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $fillable = [
        'history_event_id',
        'field_name',
        'previous_value',
        'new_value',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(HistoryEvent::class, 'history_event_id');
    }
}
