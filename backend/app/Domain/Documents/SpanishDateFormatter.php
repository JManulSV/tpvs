<?php

namespace App\Domain\Documents;

use Carbon\CarbonInterface;

class SpanishDateFormatter
{
    private const WEEKDAYS = [
        0 => 'Domingo', 1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado',
    ];

    private const MONTHS = [
        1 => 'enero', 2 => 'febrero', 3 => 'marzo', 4 => 'abril', 5 => 'mayo', 6 => 'junio',
        7 => 'julio', 8 => 'agosto', 9 => 'septiembre', 10 => 'octubre', 11 => 'noviembre', 12 => 'diciembre',
    ];

    /** Example: "Martes 01 de diciembre de 2026". */
    public function longDate(CarbonInterface $date): string
    {
        return self::WEEKDAYS[$date->dayOfWeek].' '.$date->format('d').' de '.self::MONTHS[$date->month].' de '.$date->year;
    }

    /**
     * Example: "07 DE SEPTIEMBRE AL 13 DE SEPTIEMBRE DE 2026". The start year
     * is included only when it differs from the end year.
     */
    public function weekRange(CarbonInterface $start, CarbonInterface $end): string
    {
        $startText = $start->year === $end->year
            ? $this->dayAndMonth($start)
            : $this->dayMonthYear($start);

        return $startText.' AL '.$this->dayMonthYear($end);
    }

    /**
     * Week label for the summary Excel. Examples: "02 AL 08 DE NOVIEMBRE",
     * "26 DE OCTUBRE AL 01 DE NOVIEMBRE" and
     * "28 DE DICIEMBRE DE 2026 AL 03 DE ENERO DE 2027". The year appears
     * only when the week crosses into another year.
     */
    public function shortWeekRange(CarbonInterface $start, CarbonInterface $end): string
    {
        if ($start->year !== $end->year) {
            return $this->dayMonthYear($start).' AL '.$this->dayMonthYear($end);
        }

        $startText = $start->month === $end->month
            ? $start->format('d')
            : $this->dayAndMonth($start);

        return $startText.' AL '.$this->dayAndMonth($end);
    }

    private function dayMonthYear(CarbonInterface $date): string
    {
        return $this->dayAndMonth($date).' DE '.$date->year;
    }

    private function dayAndMonth(CarbonInterface $date): string
    {
        return $date->format('d').' DE '.mb_strtoupper(self::MONTHS[$date->month]);
    }
}
