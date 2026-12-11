<?php

declare(strict_types=1);

namespace App\Service\BookingJournal;

use App\Dto\BookingJournal\JournalYearFigures;
use App\Dto\BookingJournal\ReportPeriod;

/**
 * The overview at the top of the journal reports: a few figures an operator can read at a
 * glance (result, revenue, expenses, VAT to put aside, cash and bank), the months as a chart,
 * the largest costs and what is still open. The detailed reports (result, VAT, income and
 * expenses, BWA, trial balance) stay with the PDF templates.
 *
 * A year still running is compared with the same months of the year before: up to the last
 * month that has a batch, not with the whole previous year.
 *
 * Amounts are in the currency unit (euros, not cents).
 */
final class JournalDashboardService
{
    /** Cost accounts listed by name; the rest is summed up as "other costs". */
    private const TOP_COSTS = 5;

    public function __construct(
        private readonly JournalReportService $reportService,
    ) {
    }

    /**
     * @return array{
     *     hasEntries: bool,
     *     periodLabel: string,
     *     compareYear: int|null,
     *     compareUntil: string|null,
     *     kpis: array<string, array{value: float, previous: float|null, change: float|null}>,
     *     isRefund: bool,
     *     balances: list<array{id: int, label: string, balance: float, hasOpening: bool}>,
     *     chart: array{labels: list<string>, revenue: list<float|null>, expense: list<float|null>, previousRevenue: list<float|null>|null, previousExpense: list<float|null>|null},
     *     costs: list<array{id: int|null, label: string, amount: float, share: float}>,
     *     openMonths: list<string>,
     *     unassignedTaxCount: int
     * }
     */
    public function build(int $year, ReportPeriod $period, string $locale): array
    {
        $figures = $this->reportService->buildYear($year);
        $previous = $this->reportService->buildYear($year - 1);
        $wholeYear = ReportPeriod::fromKey(ReportPeriod::YEAR);
        if (0 === $previous->revenueTotal($wholeYear) && 0 === $previous->expenseTotal($wholeYear)) {
            $previous = null;
        }

        // Compare only the months this year already has
        $lastBooked = [] !== $figures->bookedMonths ? max($figures->bookedMonths) : 0;
        $comparePeriod = null !== $previous ? $period->upTo($lastBooked) : null;
        $compareFigures = null !== $comparePeriod ? $previous : null;

        $kpis = [];
        foreach ($this->kpiValues($figures, $period) as $key => $value) {
            $before = null !== $compareFigures && null !== $comparePeriod ? $this->kpiValues($compareFigures, $comparePeriod)[$key] : null;
            $kpis[$key] = [
                'value' => $this->euros($value),
                'previous' => null !== $before ? $this->euros($before) : null,
                'change' => null !== $before && 0 !== $before ? round(($value - $before) / abs($before) * 100, 1) : null,
            ];
        }

        return [
            'hasEntries' => $figures->hasEntries(),
            'periodLabel' => $this->reportService->periodLabel($period, $year, $locale),
            'compareYear' => null !== $compareFigures ? $year - 1 : null,
            'compareUntil' => null !== $comparePeriod && $comparePeriod !== $period
                ? $this->reportService->monthName($comparePeriod->lastMonth, $locale)
                : null,
            'kpis' => $kpis,
            'isRefund' => $kpis['vat']['value'] < 0,
            'balances' => $this->balances($figures, $period),
            'chart' => $this->chart($figures, $previous, $locale),
            'costs' => $this->costs($figures, $period),
            'openMonths' => array_map(fn (int $month): string => $this->reportService->monthName($month, $locale), $figures->openMonthsIn($period)),
            'unassignedTaxCount' => $figures->unassignedTaxCount($period),
        ];
    }

    /** @return array{result: int, revenue: int, expense: int, vat: int} cents */
    private function kpiValues(JournalYearFigures $figures, ReportPeriod $period): array
    {
        $revenue = $figures->revenueTotal($period);
        $expense = $figures->expenseTotal($period);

        return [
            'result' => $revenue - $expense,
            'revenue' => $revenue,
            'expense' => $expense,
            'vat' => $figures->outputTaxTotal($period) - $figures->inputTaxTotal($period),
        ];
    }

    /**
     * Cash and bank accounts at the end of the period: the opening balance of the year plus
     * every movement up to then. Without an opening balance the figure is only the change
     * within the year, which the page says.
     *
     * @return list<array{id: int, label: string, balance: float, hasOpening: bool}>
     */
    private function balances(JournalYearFigures $figures, ReportPeriod $period): array
    {
        $ledger = $figures->ledgerIn($period->yearToDate());
        $balances = [];
        foreach ($figures->accounts as $id => $account) {
            if (!$account->isCashAccount() && !$account->isBankAccount()) {
                continue;
            }
            $line = $ledger[$id] ?? ['debit' => 0, 'credit' => 0, 'opening' => 0];
            $balances[] = [
                'id' => $id,
                'label' => $account->getName(),
                'balance' => $this->euros($line['opening'] + $line['debit'] - $line['credit']),
                'hasOpening' => 0 !== $line['opening'],
            ];
        }
        usort($balances, static fn (array $a, array $b): int => strnatcmp($a['label'], $b['label']));

        return $balances;
    }

    /**
     * Revenue and expenses per month of the year; a month without a batch has no value, so the
     * chart leaves it empty instead of drawing a zero.
     *
     * @return array{labels: list<string>, revenue: list<float|null>, expense: list<float|null>, previousRevenue: list<float|null>|null, previousExpense: list<float|null>|null}
     */
    private function chart(JournalYearFigures $figures, ?JournalYearFigures $previous, string $locale): array
    {
        $formatter = new \IntlDateFormatter($locale, \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, null, null, 'MMM');
        $chart = ['labels' => [], 'revenue' => [], 'expense' => [], 'previousRevenue' => null, 'previousExpense' => null];
        foreach (range(1, 12) as $month) {
            $period = ReportPeriod::fromKey('m'.$month);
            $chart['labels'][] = (string) $formatter->format(mktime(0, 0, 0, $month, 1, 2000));
            $booked = in_array($month, $figures->bookedMonths, true);
            $chart['revenue'][] = $booked ? $this->euros($figures->revenueTotal($period)) : null;
            $chart['expense'][] = $booked ? $this->euros($figures->expenseTotal($period)) : null;
            if (null !== $previous) {
                $bookedBefore = in_array($month, $previous->bookedMonths, true);
                $chart['previousRevenue'][] = $bookedBefore ? $this->euros($previous->revenueTotal($period)) : null;
                $chart['previousExpense'][] = $bookedBefore ? $this->euros($previous->expenseTotal($period)) : null;
            }
        }

        return $chart;
    }

    /**
     * The largest cost accounts of the period with their share of all costs; the others in
     * one line without an id.
     *
     * @return list<array{id: int|null, label: string, amount: float, share: float}>
     */
    private function costs(JournalYearFigures $figures, ReportPeriod $period): array
    {
        $byAccount = $figures->expenseByAccount($period);
        $total = array_sum($byAccount);
        if ($total <= 0) {
            return [];
        }
        arsort($byAccount);

        $costs = [];
        $rest = 0;
        foreach ($byAccount as $id => $cents) {
            if (count($costs) < self::TOP_COSTS && $cents > 0) {
                $costs[] = [
                    'id' => $id,
                    'label' => $figures->accounts[$id]->getName(),
                    'amount' => $this->euros($cents),
                    'share' => round($cents / $total * 100, 1),
                ];
            } else {
                $rest += $cents;
            }
        }
        if (0 !== $rest) {
            $costs[] = ['id' => null, 'label' => '', 'amount' => $this->euros($rest), 'share' => round($rest / $total * 100, 1)];
        }

        return $costs;
    }

    private function euros(int $cents): float
    {
        return $cents / 100;
    }
}
