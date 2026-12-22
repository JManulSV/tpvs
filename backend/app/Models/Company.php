<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Company extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
    ];

    public function records(): HasMany
    {
        return $this->hasMany(Record::class);
    }

    public function receivers(): HasMany
    {
        return $this->hasMany(CompanyReceiver::class)->orderBy('name');
    }
}
