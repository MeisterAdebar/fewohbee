<?php

declare(strict_types=1);

namespace App\Dto\BookingJournal;

use App\Entity\AccountingAccount;

/**
 * The figures of one journal year per month, from which the reports take any period. All
 * amounts are in cents. Revenue and expenses are net (without the VAT the entry carries);
 * negative values are reductions such as refunds or credit notes. Private accounts are gross:
 * positive is taken out by the owner, negative put in.
 *
 * @phpstan-type VatLine array{base: int, tax: int}
 * @phpstan-type LedgerLine array{debit: int, credit: int, opening: int}
 */
final readonly class JournalYearFigures
{
    /**
     * @param array<int, AccountingAccount>         $accounts        accounts that occur, by id
     * @param array<int, array<int, int>>           $revenue         month => [account id => net cents]
     * @param array<int, array<int, int>>           $expense         month => [account id => net cents]
     * @param array<int, array<int, int>>           $private         month => [account id => gross cents, withdrawals positive]
     * @param array<int, array<string, VatLine>>    $outputVat       month => [rate key => base and tax]
     * @param array<int, array<string, VatLine>>    $inputVat        month => [rate key => base and tax]
     * @param array<string, float|null>             $rates           rate key => rate in percent, null for entries without a tax rate
     * @param array<int, int>                       $unassignedTax   month => entries with a tax rate on neither a revenue nor an expense account
     * @param list<int>                             $bookedMonths    months that have a batch
     * @param list<int>                             $openMonths      months whose batch is not closed yet
     * @param array<int, array<int|string, LedgerLine>> $ledger      month => [account id, or "tax:output|input:<rate key>" for the VAT => gross debit, credit and opening cents]
     */
    public function __construct(
        public int $year,
        public array $accounts,
        public array $revenue,
        public array $expense,
        public array $private,
        public array $outputVat,
        public array $inputVat,
        public array $rates,
        public array $unassignedTax,
        public array $bookedMonths,
        public array $openMonths,
        public array $ledger = [],
    ) {
    }

    /**
     * Net revenue per account in the period, ordered by account number; accounts that net to
     * zero are left out.
     *
     * @return array<int, int> account id => cents
     */
    public function revenueByAccount(ReportPeriod $period): array
    {
        return $this->sumByAccount($this->revenue, $period);
    }

    /**
     * @return array<int, int> account id => cents
     */
    public function expenseByAccount(ReportPeriod $period): array
    {
        return $this->sumByAccount($this->expense, $period);
    }

    /**
     * Withdrawals (positive) and deposits (negative) per private account.
     *
     * @return array<int, int> account id => cents
     */
    public function privateByAccount(ReportPeriod $period): array
    {
        return $this->sumByAccount($this->private, $period);
    }

    public function revenueTotal(ReportPeriod $period): int
    {
        return array_sum($this->revenueByAccount($period));
    }

    public function expenseTotal(ReportPeriod $period): int
    {
        return array_sum($this->expenseByAccount($period));
    }

    /**
     * Output VAT (on revenue) per rate in the period, highest rate first, entries without a
     * tax rate last.
     *
     * @return array<string, VatLine>
     */
    public function outputVat(ReportPeriod $period): array
    {
        return $this->sumVat($this->outputVat, $period);
    }

    /**
     * Input VAT (on expenses) per rate in the period; only rates that carry tax.
     *
     * @return array<string, VatLine>
     */
    public function inputVat(ReportPeriod $period): array
    {
        return array_filter(
            $this->sumVat($this->inputVat, $period),
            fn (string $key): bool => ($this->rates[$key] ?? 0.0) > 0.0,
            ARRAY_FILTER_USE_KEY,
        );
    }

    public function outputTaxTotal(ReportPeriod $period): int
    {
        return array_sum(array_column($this->outputVat($period), 'tax'));
    }

    public function inputTaxTotal(ReportPeriod $period): int
    {
        return array_sum(array_column($this->inputVat($period), 'tax'));
    }

    public function rate(string $key): ?float
    {
        return $this->rates[$key] ?? null;
    }

    public function unassignedTaxCount(ReportPeriod $period): int
    {
        $count = 0;
        foreach ($this->unassignedTax as $month => $n) {
            if ($period->contains($month)) {
                $count += $n;
            }
        }

        return $count;
    }

    /** @return list<int> months of the period whose batch is still open */
    public function openMonthsIn(ReportPeriod $period): array
    {
        return array_values(array_filter($this->openMonths, $period->contains(...)));
    }

    /**
     * Debit, credit and opening values per ledger account in the period.
     *
     * @return array<int|string, LedgerLine>
     */
    public function ledgerIn(ReportPeriod $period): array
    {
        $sums = [];
        foreach ($this->ledger as $month => $lines) {
            if (!$period->contains($month)) {
                continue;
            }
            foreach ($lines as $key => $line) {
                $sums[$key] ??= ['debit' => 0, 'credit' => 0, 'opening' => 0];
                $sums[$key]['debit'] += $line['debit'];
                $sums[$key]['credit'] += $line['credit'];
                $sums[$key]['opening'] += $line['opening'];
            }
        }

        return $sums;
    }

    public function hasEntries(): bool
    {
        return [] !== $this->bookedMonths;
    }

    /**
     * @param array<int, array<int, int>> $byMonth
     *
     * @return array<int, int>
     */
    private function sumByAccount(array $byMonth, ReportPeriod $period): array
    {
        $sums = [];
        foreach ($byMonth as $month => $accounts) {
            if (!$period->contains($month)) {
                continue;
            }
            foreach ($accounts as $accountId => $cents) {
                $sums[$accountId] = ($sums[$accountId] ?? 0) + $cents;
            }
        }
        $sums = array_filter($sums, static fn (int $cents): bool => 0 !== $cents);
        uksort($sums, fn (int $a, int $b): int => strnatcmp(
            $this->accounts[$a]->getAccountNumber(),
            $this->accounts[$b]->getAccountNumber(),
        ));

        return $sums;
    }

    /**
     * @param array<int, array<string, VatLine>> $byMonth
     *
     * @return array<string, VatLine>
     */
    private function sumVat(array $byMonth, ReportPeriod $period): array
    {
        $sums = [];
        foreach ($byMonth as $month => $lines) {
            if (!$period->contains($month)) {
                continue;
            }
            foreach ($lines as $key => $line) {
                $sums[$key] ??= ['base' => 0, 'tax' => 0];
                $sums[$key]['base'] += $line['base'];
                $sums[$key]['tax'] += $line['tax'];
            }
        }
        $sums = array_filter($sums, static fn (array $line): bool => 0 !== $line['base'] || 0 !== $line['tax']);
        uksort($sums, fn (string $a, string $b): int => ($this->rates[$b] ?? -1.0) <=> ($this->rates[$a] ?? -1.0));

        return $sums;
    }
}
