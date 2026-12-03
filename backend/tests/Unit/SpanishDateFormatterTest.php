<?php

namespace Tests\Unit;

use App\Domain\Documents\SpanishDateFormatter;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SpanishDateFormatterTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function longDates(): array
    {
        return [
            'tuesday' => ['2026-12-01', 'Martes 01 de diciembre de 2026'],
            'wednesday' => ['2026-07-08', 'Miércoles 08 de julio de 2026'],
            'thursday' => ['2026-12-31', 'Jueves 31 de diciembre de 2026'],
            'friday' => ['2026-10-30', 'Viernes 30 de octubre de 2026'],
            'saturday' => ['2026-09-19', 'Sábado 19 de septiembre de 2026'],
            'sunday' => ['2026-09-13', 'Domingo 13 de septiembre de 2026'],
            'monday' => ['2026-01-05', 'Lunes 05 de enero de 2026'],
        ];
    }

    #[DataProvider('longDates')]
    public function test_long_date_uses_capitalized_weekday_two_digit_day_and_lowercase_month(string $date, string $expected): void
    {
        $this->assertSame($expected, (new SpanishDateFormatter)->longDate(CarbonImmutable::parse($date)));
    }

    public function test_long_date_covers_every_month_name(): void
    {
        $formatter = new SpanishDateFormatter;
        $months = [];

        foreach (range(1, 12) as $month) {
            $months[] = explode(' ', $formatter->longDate(CarbonImmutable::create(2026, $month, 10)))[3];
        }

        $this->assertSame([
            'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio',
            'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre',
        ], $months);
    }

    public function test_week_range_within_one_year_shows_the_year_once(): void
    {
        $range = (new SpanishDateFormatter)->weekRange(
            CarbonImmutable::parse('2026-09-07'),
            CarbonImmutable::parse('2026-09-13'),
        );

        $this->assertSame('07 DE SEPTIEMBRE AL 13 DE SEPTIEMBRE DE 2026', $range);
    }

    public function test_week_range_across_months_in_one_year(): void
    {
        $range = (new SpanishDateFormatter)->weekRange(
            CarbonImmutable::parse('2026-09-28'),
            CarbonImmutable::parse('2026-10-04'),
        );

        $this->assertSame('28 DE SEPTIEMBRE AL 04 DE OCTUBRE DE 2026', $range);
    }

    public function test_week_range_across_years_shows_both_years(): void
    {
        $range = (new SpanishDateFormatter)->weekRange(
            CarbonImmutable::parse('2025-12-29'),
            CarbonImmutable::parse('2026-01-04'),
        );

        $this->assertSame('29 DE DICIEMBRE DE 2025 AL 04 DE ENERO DE 2026', $range);
    }

    /** @return array<string, array{string, string, string}> */
    public static function shortWeekRanges(): array
    {
        return [
            'same month' => ['2026-11-02', '2026-11-08', '02 AL 08 DE NOVIEMBRE'],
            'across months' => ['2026-10-26', '2026-11-01', '26 DE OCTUBRE AL 01 DE NOVIEMBRE'],
            'across years' => ['2026-12-28', '2027-01-03', '28 DE DICIEMBRE DE 2026 AL 03 DE ENERO DE 2027'],
            'two digit days' => ['2026-06-01', '2026-06-07', '01 AL 07 DE JUNIO'],
        ];
    }

    #[DataProvider('shortWeekRanges')]
    public function test_short_week_range_omits_repeated_month_and_year(string $start, string $end, string $expected): void
    {
        $range = (new SpanishDateFormatter)->shortWeekRange(
            CarbonImmutable::parse($start),
            CarbonImmutable::parse($end),
        );

        $this->assertSame($expected, $range);
    }

    public function test_output_does_not_depend_on_the_carbon_locale(): void
    {
        CarbonImmutable::setLocale('en');

        $this->assertSame(
            'Miércoles 08 de julio de 2026',
            (new SpanishDateFormatter)->longDate(CarbonImmutable::parse('2026-07-08')),
        );
        $this->assertSame(
            '07 DE SEPTIEMBRE AL 13 DE SEPTIEMBRE DE 2026',
            (new SpanishDateFormatter)->weekRange(CarbonImmutable::parse('2026-09-07'), CarbonImmutable::parse('2026-09-13')),
        );
        $this->assertSame(
            '26 DE OCTUBRE AL 01 DE NOVIEMBRE',
            (new SpanishDateFormatter)->shortWeekRange(CarbonImmutable::parse('2026-10-26'), CarbonImmutable::parse('2026-11-01')),
        );
    }
}
