<?php

namespace App\Domain\Companies\Actions;

use App\Models\Company;
use App\Models\CompanyReceiver;
use Illuminate\Support\Facades\DB;

/**
 * SPEC 41: marks a receiver as the company default. The company row is locked for the
 * transaction so two concurrent requests cannot leave two defaults; the partial unique
 * index is the last line of defense.
 */
class SetDefaultCompanyReceiver
{
    public function handle(CompanyReceiver $receiver): CompanyReceiver
    {
        DB::transaction(function () use ($receiver): void {
            Company::query()->whereKey($receiver->company_id)->lockForUpdate()->firstOrFail();

            CompanyReceiver::query()
                ->where('company_id', $receiver->company_id)
                ->whereKeyNot($receiver->getKey())
                ->where('is_default', true)
                ->update(['is_default' => false, 'updated_at' => now()]);

            $receiver->update(['is_default' => true]);
        });

        return $receiver->refresh();
    }
}
