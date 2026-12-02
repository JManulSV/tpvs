<?php

namespace App\Http\Requests\Reports;

use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Report filters plus the Excel layout to export. Only the Excel route uses
 * it, so GET /api/reports does not accept `format`.
 */
class ExportReportRequest extends IndexReportRequest
{
    public const FORMAT_SUMMARY = 'resumen';

    public const FORMAT_DETAILED = 'detallado';

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'format' => ['sometimes', 'string', 'in:'.self::FORMAT_SUMMARY.','.self::FORMAT_DETAILED],
        ];
    }

    public function workbookFormat(): string
    {
        return $this->validated('format', self::FORMAT_SUMMARY);
    }
}
