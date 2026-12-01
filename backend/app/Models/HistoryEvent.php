<?php

namespace App\Models;

use App\Enums\HistoryAction;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One human action on a record or its delivery (SPEC 31). The user, reason,
 * date and action are stored once; the per-field changes live in HistoryChange.
 */
class HistoryEvent extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = [
        'record_id',
        'delivery_id',
        'user_id',
        'action',
        'reason',
    ];

    protected function casts(): array
    {
        return [
            'action' => HistoryAction::class,
        ];
    }

    public function record(): BelongsTo
    {
        return $this->belongsTo(Record::class);
    }

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function changes(): HasMany
    {
        return $this->hasMany(HistoryChange::class)->orderBy('id');
    }
}
