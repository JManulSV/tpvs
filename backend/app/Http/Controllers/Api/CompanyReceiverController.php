<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CompanyReceiverResource;
use App\Models\Company;
use Illuminate\Support\Facades\Gate;

class CompanyReceiverController extends Controller
{
    public function index(Company $company)
    {
        Gate::authorize('view', $company);

        return CompanyReceiverResource::collection($company->receivers);
    }
}
