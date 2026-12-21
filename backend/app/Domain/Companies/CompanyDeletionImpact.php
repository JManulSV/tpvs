<?php

namespace App\Domain\Companies;

use App\Models\Company;
use App\Models\CompanyReceiver;
use App\Models\Delivery;
use App\Models\HistoryEvent;
use App\Models\Image;
use App\Models\Record;
use Illuminate\Database\Eloquent\Builder;

/**
 * Read-only counts of everything that deleting a company would remove.
 */
class CompanyDeletionImpact
{
    /**
     * @return array{records_total: int, records_by_status: array<string, int>, deliveries_count: int, images_count: int, history_events_count: int, receivers_count: int}
     */
    public function forCompany(Company $company): array
    {
        $recordIds = Record::query()
            ->select('id')
            ->where('company_id', $company->getKey());

        $recordsByStatus = Record::query()
            ->where('company_id', $company->getKey())
            ->selectRaw('status, COUNT(*) AS aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->map(static fn ($count): int => (int) $count)
            ->all();

        return [
            'records_total' => array_sum($recordsByStatus),
            'records_by_status' => $recordsByStatus,
            'deliveries_count' => $this->countWhereRecordIn(Delivery::query(), $recordIds),
            'images_count' => $this->countWhereRecordIn(Image::query(), $recordIds),
            'history_events_count' => $this->countWhereRecordIn(HistoryEvent::query(), $recordIds),
            'receivers_count' => CompanyReceiver::query()->where('company_id', $company->getKey())->count(),
        ];
    }

    /**
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     * @param  Builder<Record>  $recordIds
     */
    private function countWhereRecordIn(Builder $query, Builder $recordIds): int
    {
        return $query->whereIn('record_id', $recordIds)->count();
    }
}
