<?php

namespace App\Http\Controllers\Api;

use App\Domain\Companies\Actions\SetDefaultCompanyReceiver;
use App\Http\Controllers\Controller;
use App\Http\Requests\Companies\StoreCompanyReceiverRequest;
use App\Http\Requests\Companies\UpdateCompanyReceiverRequest;
use App\Http\Resources\CompanyReceiverResource;
use App\Models\Company;
use App\Models\CompanyReceiver;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class CompanyReceiverController extends Controller
{
    public function index(Company $company)
    {
        Gate::authorize('view', $company);

        return CompanyReceiverResource::collection($company->receivers);
    }

    public function store(StoreCompanyReceiverRequest $request, Company $company, SetDefaultCompanyReceiver $setDefault): JsonResponse
    {
        $validated = $request->validated();

        try {
            $receiver = DB::transaction(function () use ($company, $validated, $setDefault): CompanyReceiver {
                $receiver = CompanyReceiver::query()->create([
                    'company_id' => $company->getKey(),
                    'name' => $validated['name'],
                    'is_default' => false,
                ]);

                return ! empty($validated['is_default'])
                    ? $setDefault->handle($receiver)
                    : $receiver;
            });
        } catch (QueryException $exception) {
            if (! $this->isReceiverNameUniqueViolation($exception)) {
                throw $exception;
            }

            return $this->duplicateNameResponse();
        }

        return (new CompanyReceiverResource($receiver))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateCompanyReceiverRequest $request, Company $company, CompanyReceiver $receiver, SetDefaultCompanyReceiver $setDefault): CompanyReceiverResource|JsonResponse
    {
        $validated = $request->validated();

        try {
            DB::transaction(function () use ($receiver, $validated, $setDefault): void {
                $receiver->update(['name' => $validated['name']]);

                if (array_key_exists('is_default', $validated)) {
                    if ($validated['is_default']) {
                        $setDefault->handle($receiver);
                    } else {
                        $receiver->update(['is_default' => false]);
                    }
                }
            });
        } catch (QueryException $exception) {
            if (! $this->isReceiverNameUniqueViolation($exception)) {
                throw $exception;
            }

            return $this->duplicateNameResponse();
        }

        return new CompanyReceiverResource($receiver->refresh());
    }

    public function destroy(Company $company, CompanyReceiver $receiver): Response
    {
        Gate::authorize('delete', $receiver);

        $receiver->delete();

        return response()->noContent();
    }

    private function duplicateNameResponse(): JsonResponse
    {
        return response()->json([
            'message' => 'The given data was invalid.',
            'errors' => [
                'name' => ['A receiver with this name already exists for this company.'],
            ],
        ], 422);
    }

    private function isReceiverNameUniqueViolation(QueryException $exception): bool
    {
        return ($exception->errorInfo[0] ?? null) === '23505'
            && str_contains($exception->getMessage(), 'company_receivers_company_normalized_name_unique');
    }
}
