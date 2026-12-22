<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CompanyController;
use App\Http\Controllers\Api\CompanyReceiverController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DeliveryController;
use App\Http\Controllers\Api\DeliveryDocumentController;
use App\Http\Controllers\Api\RecordController;
use App\Http\Controllers\Api\RecordFromImageController;
use App\Http\Controllers\Api\RecordImageController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\ReportExcelController;
use App\Http\Controllers\Api\RetryAiProcessingController;
use Illuminate\Support\Facades\Route;

Route::get('/health', static fn () => response()->json([
    'status' => 'ok',
    'service' => 'backend',
]));

Route::prefix('auth')->group(function (): void {
    Route::post('/login', [AuthController::class, 'login']);

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'me']);
    });
});

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('/dashboard', [DashboardController::class, 'show']);

    Route::get('/companies', [CompanyController::class, 'index']);
    Route::get('/companies/{company}', [CompanyController::class, 'show']);
    Route::post('/companies', [CompanyController::class, 'store']);
    Route::put('/companies/{company}', [CompanyController::class, 'update']);
    Route::delete('/companies/{company}', [CompanyController::class, 'destroy']);
    Route::get('/companies/{company}/deletion-impact', [CompanyController::class, 'deletionImpact']);
    Route::get('/companies/{company}/receivers', [CompanyReceiverController::class, 'index']);
    Route::post('/companies/{company}/receivers', [CompanyReceiverController::class, 'store']);
    Route::put('/companies/{company}/receivers/{receiver}', [CompanyReceiverController::class, 'update'])->scopeBindings();
    Route::delete('/companies/{company}/receivers/{receiver}', [CompanyReceiverController::class, 'destroy'])->scopeBindings();

    Route::get('/records', [RecordController::class, 'index']);
    Route::post('/records', [RecordController::class, 'store']);
    Route::post('/records/from-image', [RecordFromImageController::class, 'store'])->middleware('editor');
    Route::post('/records/{record}/ai-processing/retry', [RetryAiProcessingController::class, 'store'])->middleware('editor');
    Route::get('/records/{record}/history', [RecordController::class, 'history']);
    Route::get('/records/{record}/delivery', [DeliveryController::class, 'show']);
    Route::put('/records/{record}/delivery', [DeliveryController::class, 'upsert']);
    Route::post('/deliveries/{delivery}/document', [DeliveryDocumentController::class, 'store']);
    Route::get('/reports', [ReportController::class, 'index']);
    Route::get('/documents/excel', [ReportExcelController::class, 'show']);
    Route::get('/records/{record}', [RecordController::class, 'show']);
    Route::put('/records/{record}', [RecordController::class, 'update']);
    Route::post('/records/{record}/confirm', [RecordController::class, 'confirm']);
    Route::delete('/records/{record}', [RecordController::class, 'destroy']);
    Route::post('/records/{record}/image', [RecordImageController::class, 'store']);
    Route::get('/records/{record}/image', [RecordImageController::class, 'show']);
});
