<?php

namespace App\Domain\Companies\Actions;

use App\Domain\Companies\CompanyDeletionImpact;
use App\Domain\Images\RecordImageStorage;
use App\Models\Company;
use App\Models\HistoryEvent;
use App\Models\Image;
use App\Models\Record;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Irreversibly deletes a company with everything derived from it.
 *
 * Child rows that reference records (deliveries, images, record details, AI processings,
 * cash denominations, history changes) fall through their cascading foreign keys. The
 * history events and records are removed explicitly because their foreign keys are
 * restrictOnDelete by design, so nothing deletes them by accident.
 */
class DeleteCompany
{
    public function __construct(
        private readonly CompanyDeletionImpact $impact,
        private readonly RecordImageStorage $imageStorage,
    ) {}

    public function handle(Company $company, int $userId): void
    {
        /** @var array{company: Company, counts: array<string, mixed>, file_paths: list<string>} $result */
        $result = DB::transaction(function () use ($company): array {
            $locked = Company::query()->whereKey($company->getKey())->lockForUpdate()->firstOrFail();

            $recordIds = Record::query()
                ->where('company_id', $locked->getKey())
                ->pluck('id');

            $filePaths = Image::query()
                ->whereIn('record_id', $recordIds)
                ->pluck('file_path')
                ->all();

            $counts = $this->impact->forCompany($locked);

            HistoryEvent::query()->whereIn('record_id', $recordIds)->delete();
            Record::query()->whereIn('id', $recordIds)->delete();
            $locked->delete();

            return ['company' => $locked, 'counts' => $counts, 'file_paths' => $filePaths];
        });

        foreach ($result['file_paths'] as $path) {
            $this->imageStorage->deleteQuietly($path);
        }

        $this->logDeletion($userId, $result['company'], $result['counts']);
    }

    /**
     * @param  array<string, mixed>  $counts
     */
    private function logDeletion(int $userId, Company $company, array $counts): void
    {
        $name = str_replace('"', '\\"', $company->name);

        Log::info(sprintf(
            'company.deleted user_id=%d company_id=%d company_name="%s" records=%d deliveries=%d images=%d history_events=%d',
            $userId,
            $company->getKey(),
            $name,
            $counts['records_total'],
            $counts['deliveries_count'],
            $counts['images_count'],
            $counts['history_events_count'],
        ));
    }
}
