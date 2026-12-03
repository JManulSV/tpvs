<?php

namespace App\Http\Controllers\Api;

use App\Domain\Documents\ReportSummaryWorkbookBuilder;
use App\Domain\Documents\ReportWorkbookBuilder;
use App\Domain\Reports\ReportFilters;
use App\Http\Controllers\Controller;
use App\Http\Requests\Reports\ExportReportRequest;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class ReportExcelController extends Controller
{
    private const XLSX_MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public function show(
        ExportReportRequest $request,
        ReportSummaryWorkbookBuilder $summary,
        ReportWorkbookBuilder $detailed,
    ): BinaryFileResponse|JsonResponse {
        // `page` and `per_page` are validated by the shared request but never applied: the export is always complete.
        $filters = ReportFilters::fromValidated($request->validated());

        // `resumen` (default, SPEC 33) is one sheet of company blocks; `detallado` is the four sheets of SPEC 13.
        $builder = $request->workbookFormat() === ExportReportRequest::FORMAT_DETAILED ? $detailed : $summary;

        try {
            $workbookPath = $builder->build($filters);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'The Excel report could not be generated.'], 500);
        }

        // Both formats share the SPEC 13 file name, which stays on ReportWorkbookBuilder.
        $response = response()
            ->download($workbookPath, $detailed->fileName($filters), ['Content-Type' => self::XLSX_MIME])
            ->deleteFileAfterSend(true);

        // BinaryFileResponse defaults to public caching; a generated report must never be cached.
        $response->setPrivate();
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
