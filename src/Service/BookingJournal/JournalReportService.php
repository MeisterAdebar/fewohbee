<?php

declare(strict_types=1);

namespace App\Service\BookingJournal;

use App\Dto\BookingJournal\JournalYearFigures;
use App\Dto\BookingJournal\ReportPeriod;
use App\Entity\AccountingAccount;
use App\Entity\TaxRate;
use App\Repository\AccountingAccountRepository;
use App\Repository\BookingBatchRepository;
use App\Repository\BookingEntryRepository;
use App\Repository\TaxRateRepository;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Figures for the journal reports (result, VAT, income and expenses), derived from the entries
 * alone: the type of an account says whether it is revenue or expense, the tax rate of an entry
 * splits its gross amount into net and tax. Nothing here is tied to a country's forms.
 *
 * Which side carries the tax follows the DATEV export: an expense on the debit side is input
 * VAT, revenue on the credit side output VAT; the reverse sides are reductions (refunds, credit
 * notes). An entry that touches neither, but an automatic account, takes the direction of that
 * account (advance payments received on 1717/1718, for example).
 *
 * Private accounts are neither revenue nor expense, whatever their type: they collect the gross
 * amounts the owner takes out (debit) or puts in (credit), and an entry between a private and a
 * business account leaves the tax to the business side.
 *
 * @phpstan-type ResultRow array{account: AccountingAccount, period: int, yearToDate: int|null, previous: int|null}
 */
final class JournalReportService
{
    private const NO_RATE = 'none';

    /**
     * Standard VAT accounts per chart, direction and rate, for the trial balance.
     *
     * @var array<string, array<string, array<string, string>>>
     */
    private const TAX_ACCOUNTS = [
        'skr03' => ['output' => ['7.00' => '1771', '19.00' => '1776'], 'input' => ['7.00' => '1571', '19.00' => '1576']],
        'skr04' => ['output' => ['7.00' => '3801', '19.00' => '3806'], 'input' => ['7.00' => '1401', '19.00' => '1406']],
    ];

    public function __construct(
        private readonly BookingEntryRepository $entryRepo,
        private readonly BookingBatchRepository $batchRepo,
        private readonly AccountingAccountRepository $accountRepo,
        private readonly TaxRateRepository $taxRateRepo,
        private readonly TranslatorInterface $translator,
        private readonly BwaSchema $bwaSchema = new BwaSchema(),
    ) {
    }

    public function buildYear(int $year): JournalYearFigures
    {
        $rows = $this->entryRepo->sumsForReports($year);

        $accounts = $this->loadAccounts($rows);
        $taxRates = $this->loadTaxRates($rows);

        $revenue = [];
        $expense = [];
        $private = [];
        $outputVat = [];
        $inputVat = [];
        $rates = [];
        $unassigned = [];
        $ledger = [];

        foreach ($rows as $row) {
            $month = $row['month'];
            $debit = null !== $row['debitId'] ? ($accounts[$row['debitId']] ?? null) : null;
            $credit = null !== $row['creditId'] ? ($accounts[$row['creditId']] ?? null) : null;
            $taxRate = null !== $row['taxRateId'] ? ($taxRates[$row['taxRateId']] ?? null) : null;

            $gross = (int) round((float) $row['amount'] * 100);
            $rate = null !== $taxRate ? (float) $taxRate->getRate() : null;
            $rateKey = null !== $rate ? number_format($rate, 2, '.', '') : self::NO_RATE;

            [$direction, $sign, $taxSide] = $this->taxDirection($debit, $credit);

            $tax = 0;
            if (null !== $direction && null !== $rate && $rate > 0.0) {
                $tax = (int) round($gross * $rate / (100 + $rate));
            } elseif (null === $direction && null !== $rate && $rate > 0.0) {
                $unassigned[$month] = ($unassigned[$month] ?? 0) + $row['entries'];
            }
            $net = $gross - $tax;

            if (true === $debit?->isPrivateAccount()) {
                $private[$month][$row['debitId']] = ($private[$month][$row['debitId']] ?? 0) + $gross;
            }
            if (true === $credit?->isPrivateAccount()) {
                $private[$month][$row['creditId']] = ($private[$month][$row['creditId']] ?? 0) - $gross;
            }

            if ($this->isType($debit, AccountingAccount::TYPE_EXPENSE)) {
                $expense[$month][$row['debitId']] = ($expense[$month][$row['debitId']] ?? 0) + $net;
            }
            if ($this->isType($credit, AccountingAccount::TYPE_EXPENSE)) {
                $expense[$month][$row['creditId']] = ($expense[$month][$row['creditId']] ?? 0) - $net;
            }
            if ($this->isType($credit, AccountingAccount::TYPE_REVENUE)) {
                $revenue[$month][$row['creditId']] = ($revenue[$month][$row['creditId']] ?? 0) + $net;
            }
            if ($this->isType($debit, AccountingAccount::TYPE_REVENUE)) {
                $revenue[$month][$row['debitId']] = ($revenue[$month][$row['debitId']] ?? 0) - $net;
            }

            $this->post($ledger, $month, $row['debitId'], $row['creditId'], $debit, $credit, $gross, $tax, $direction, $taxSide, $rateKey);

            if (null !== $direction) {
                $rates[$rateKey] = $rate;
                if ('output' === $direction) {
                    $outputVat[$month][$rateKey] ??= ['base' => 0, 'tax' => 0];
                    $outputVat[$month][$rateKey]['base'] += $sign * $net;
                    $outputVat[$month][$rateKey]['tax'] += $sign * $tax;
                } else {
                    $inputVat[$month][$rateKey] ??= ['base' => 0, 'tax' => 0];
                    $inputVat[$month][$rateKey]['base'] += $sign * $net;
                    $inputVat[$month][$rateKey]['tax'] += $sign * $tax;
                }
            }
        }

        $bookedMonths = [];
        $openMonths = [];
        foreach ($this->batchRepo->findByYear($year) as $batch) {
            $bookedMonths[] = $batch->getMonth();
            if (!$batch->isClosed()) {
                $openMonths[] = $batch->getMonth();
            }
        }

        return new JournalYearFigures(
            $year,
            $accounts,
            $revenue,
            $expense,
            $private,
            $outputVat,
            $inputVat,
            $rates,
            $unassigned,
            $bookedMonths,
            $openMonths,
            $ledger,
        );
    }

    /**
     * Everything a journal report template can show, as plain arrays: the result of the period
     * (with the year to date and the same period of the year before), its VAT, the income and
     * expenses of the whole year, one line per booked month, the short-term income statement
     * (BWA, laid out by the chart preset) and the trial balance (SuSa). Amounts are in the
     * currency unit (euros, not cents); labels are already translated into the given locale.
     *
     * @return array<string, mixed>
     */
    public function buildTemplatePayload(int $year, ReportPeriod $period, string $locale, ?string $preset = null): array
    {
        $figures = $this->buildYear($year);
        $previous = $this->buildYear($year - 1);
        $wholeYear = ReportPeriod::fromKey(ReportPeriod::YEAR);
        // A year before without revenue and expenses (opening balances only) has nothing to compare
        if (0 === $previous->revenueTotal($wholeYear) && 0 === $previous->expenseTotal($wholeYear)) {
            $previous = null;
        }
        $withYearToDate = ReportPeriod::YEAR !== $period->key;

        $result = $this->resultRows($figures, $period, $previous);
        $resultTotals = [];
        foreach (['revenue', 'expense', 'private'] as $side) {
            $resultTotals[$side] = $this->columnTotals($result[$side], $withYearToDate, null !== $previous);
        }
        $resultTotals['result'] = [];
        foreach ($resultTotals['revenue'] as $column => $revenue) {
            $expense = $resultTotals['expense'][$column];
            $resultTotals['result'][$column] = null === $revenue && null === $expense ? null : round((float) $revenue - (float) $expense, 2);
        }

        $income = $this->resultRows($figures, $wholeYear);
        $outputTaxYear = $figures->outputTaxTotal($wholeYear);
        $inputTaxYear = $figures->inputTaxTotal($wholeYear);
        $incomeTotal = $figures->revenueTotal($wholeYear) + $outputTaxYear;
        $expenseTotal = $figures->expenseTotal($wholeYear) + $inputTaxYear;

        $outputTax = $figures->outputTaxTotal($period);
        $inputTax = $figures->inputTaxTotal($period);

        $months = [];
        foreach (ReportPeriod::all() as $month) {
            if ('month' !== $month->kind() || !in_array($month->number(), $figures->bookedMonths, true)) {
                continue;
            }
            $revenue = $figures->revenueTotal($month);
            $expense = $figures->expenseTotal($month);
            $monthOutput = $figures->outputTaxTotal($month);
            $monthInput = $figures->inputTaxTotal($month);
            $months[] = [
                'number' => $month->number(),
                'label' => $this->monthName($month->number(), $locale),
                'open' => in_array($month->number(), $figures->openMonths, true),
                'inPeriod' => $withYearToDate && $period->contains($month->number()),
                'revenue' => $this->euros($revenue),
                'expense' => $this->euros($expense),
                'result' => $this->euros($revenue - $expense),
                'outputTax' => $this->euros($monthOutput),
                'inputTax' => $this->euros($monthInput),
                'vatBalance' => $this->euros($monthOutput - $monthInput),
            ];
        }

        return [
            'meta' => [
                'year' => $year,
                'period' => $period->key,
                'periodKind' => $period->kind(),
                'periodLabel' => $this->periodLabel($period, $year, $locale),
                'periodName' => $this->periodLabel($period, null, $locale),
                'hasYearToDate' => $withYearToDate,
                'yearToDateLabel' => $withYearToDate
                    ? $this->translator->trans('accounting.reports.result.year_to_date', ['%month%' => $this->monthName($period->lastMonth, $locale)], null, $locale)
                    : null,
                // "January to <last month>" also for the whole year, for the cumulative columns
                'rangeLabel' => $this->translator->trans('accounting.reports.result.year_to_date', ['%month%' => $this->monthName($period->lastMonth, $locale)], null, $locale),
                'hasPrevious' => null !== $previous,
                'previousYear' => $year - 1,
                'previousLabel' => null !== $previous
                    ? $this->translator->trans('accounting.reports.result.previous_year', ['%year%' => $year - 1], null, $locale)
                    : null,
                'hasEntries' => $figures->hasEntries(),
                'openMonths' => array_map(fn (int $month): string => $this->monthName($month, $locale), $figures->openMonthsIn($period)),
                'openMonthsYear' => array_map(fn (int $month): string => $this->monthName($month, $locale), $figures->openMonthsIn($wholeYear)),
                'unassignedTaxCount' => $figures->unassignedTaxCount($period),
                'generatedAt' => (new \DateTimeImmutable())->format('d.m.Y H:i'),
            ],
            'result' => [
                'revenue' => $this->plainRows($result['revenue']),
                'expense' => $this->plainRows($result['expense']),
                'private' => $this->plainRows($result['private']),
                'totals' => $resultTotals,
            ],
            'vat' => [
                'output' => $this->vatLines($figures, $figures->outputVat($period), $locale),
                'input' => $this->vatLines($figures, $figures->inputVat($period), $locale),
                'outputBase' => $this->euros(array_sum(array_column($figures->outputVat($period), 'base'))),
                'outputTax' => $this->euros($outputTax),
                'inputBase' => $this->euros(array_sum(array_column($figures->inputVat($period), 'base'))),
                'inputTax' => $this->euros($inputTax),
                'balance' => $this->euros($outputTax - $inputTax),
                'isRefund' => $outputTax < $inputTax,
            ],
            'income' => [
                'revenue' => $this->plainRows($income['revenue']),
                'outputTax' => $this->euros($outputTaxYear),
                'incomeTotal' => $this->euros($incomeTotal),
                'expense' => $this->plainRows($income['expense']),
                'inputTax' => $this->euros($inputTaxYear),
                'expenseTotal' => $this->euros($expenseTotal),
                'surplus' => $this->euros($incomeTotal - $expenseTotal),
                'isDeficit' => $incomeTotal < $expenseTotal,
                'private' => $this->plainRows($income['private']),
                'privateTotal' => $this->euros(array_sum(array_column($income['private'], 'period'))),
            ],
            'months' => $months,
            'bwa' => $this->bwaPayload($figures, $period, $preset, $locale),
            'susa' => $this->susaPayload($figures, $period, $preset, $locale),
        ];
    }

    /**
     * The VAT behind the figure on the reports overview, for a quick look in a dialog: output VAT
     * on revenue and input VAT on expenses of the period, each per tax rate with its net base and
     * tax, their totals, the balance (output minus input) and whether it is a refund. The count of
     * entries with a rate but no revenue or expense account is reported so the dialog can note that
     * their tax is not included, like the overview does. Amounts are in euros; labels are already
     * translated into the given locale.
     *
     * @return array{
     *     output: list<array{label: string, rate: float|null, base: float, tax: float}>,
     *     input: list<array{label: string, rate: float|null, base: float, tax: float}>,
     *     outputBase: float, outputTax: float, inputBase: float, inputTax: float,
     *     balance: float, isRefund: bool, unassignedTaxCount: int
     * }
     */
    public function vatBreakdown(int $year, ReportPeriod $period, string $locale): array
    {
        $figures = $this->buildYear($year);
        $outputTax = $figures->outputTaxTotal($period);
        $inputTax = $figures->inputTaxTotal($period);

        return [
            'output' => $this->vatLines($figures, $figures->outputVat($period), $locale),
            'input' => $this->vatLines($figures, $figures->inputVat($period), $locale),
            'outputBase' => $this->euros(array_sum(array_column($figures->outputVat($period), 'base'))),
            'outputTax' => $this->euros($outputTax),
            'inputBase' => $this->euros(array_sum(array_column($figures->inputVat($period), 'base'))),
            'inputTax' => $this->euros($inputTax),
            'balance' => $this->euros($outputTax - $inputTax),
            'isRefund' => $outputTax < $inputTax,
            'unassignedTaxCount' => $figures->unassignedTaxCount($period),
        ];
    }

    /**
     * The revenue behind the figure on the reports overview, for a quick look in a dialog: every
     * revenue account with an amount in the period, ordered by account number, with its net
     * amount, and their total. Amounts are in euros.
     *
     * @return array{accounts: list<array{number: string, name: string, amount: float}>, total: float}
     */
    public function revenueBreakdown(int $year, ReportPeriod $period): array
    {
        $figures = $this->buildYear($year);

        return [
            'accounts' => $this->breakdownAccounts($this->resultRows($figures, $period)['revenue']),
            'total' => $this->euros($figures->revenueTotal($period)),
        ];
    }

    /**
     * The result behind the figure on the reports overview, for a quick look in a dialog: how it
     * comes about, as a short income statement. Every revenue and expense account with an amount
     * in the period (ordered by account number), the net totals of each side and their difference.
     * Private accounts are left out, as they are from the figure. Amounts are in euros.
     *
     * @return array{
     *     revenue: list<array{number: string, name: string, amount: float}>, revenueTotal: float,
     *     expense: list<array{number: string, name: string, amount: float}>, expenseTotal: float,
     *     result: float
     * }
     */
    public function resultBreakdown(int $year, ReportPeriod $period): array
    {
        $figures = $this->buildYear($year);
        $rows = $this->resultRows($figures, $period);
        $revenueTotal = $this->euros($figures->revenueTotal($period));
        $expenseTotal = $this->euros($figures->expenseTotal($period));

        return [
            'revenue' => $this->breakdownAccounts($rows['revenue']),
            'revenueTotal' => $revenueTotal,
            'expense' => $this->breakdownAccounts($rows['expense']),
            'expenseTotal' => $expenseTotal,
            'result' => round($revenueTotal - $expenseTotal, 2),
        ];
    }

    /**
     * Number, name and period amount (in euros) of each account of a result side, for the dialogs.
     *
     * @param list<ResultRow> $rows
     *
     * @return list<array{number: string, name: string, amount: float}>
     */
    private function breakdownAccounts(array $rows): array
    {
        return array_map(fn (array $row): array => [
            'number' => (string) $row['account']->getAccountNumber(),
            'name' => (string) $row['account']->getName(),
            'amount' => $this->euros($row['period']),
        ], $rows);
    }

    /**
     * The BWA lines with the amounts of the period and of the year to date, the share of each
     * in the total output and, for costs, in the total costs, and the accounts of each line.
     *
     * @return list<array<string, mixed>>
     */
    private function bwaPayload(JournalYearFigures $figures, ReportPeriod $period, ?string $preset, string $locale): array
    {
        $columns = ['period' => $period, 'yearToDate' => $period->yearToDate()];
        $amounts = [];
        $accounts = [];
        foreach ($columns as $column => $range) {
            $contribution = [];
            $byAccount = $figures->revenueByAccount($range);
            foreach ($figures->expenseByAccount($range) as $id => $cents) {
                $byAccount[$id] = ($byAccount[$id] ?? 0) - $cents;
            }
            foreach ($byAccount as $id => $cents) {
                $line = $this->bwaSchema->lineFor($preset, $figures->accounts[$id]);
                $contribution[$line] = ($contribution[$line] ?? 0) + $cents;
                $sign = in_array($line, BwaSchema::INCOME_LINES, true) ? 1 : -1;
                $accounts[$line][$id][$column] = $sign * $cents;
            }
            $amounts[$column] = $this->bwaSchema->amounts($contribution);
        }

        $share = static fn (int $cents, int $base): ?float => 0 === $base ? null : round($cents / $base * 100, 2);
        $lines = [];
        foreach (BwaSchema::LINES as $line => $kind) {
            $isCost = in_array($line, BwaSchema::COST_LINES, true) || 'total_costs' === $line;
            $lineAccounts = $accounts[$line] ?? [];
            uksort($lineAccounts, static fn (int $a, int $b): int => strnatcmp($figures->accounts[$a]->getAccountNumber(), $figures->accounts[$b]->getAccountNumber()));
            $lines[] = [
                'key' => $line,
                'label' => $this->translator->trans('accounting.reports.bwa.line.'.$line, [], null, $locale),
                'kind' => $kind,
                'period' => $this->euros($amounts['period'][$line]),
                'yearToDate' => $this->euros($amounts['yearToDate'][$line]),
                'periodShareOutput' => $share($amounts['period'][$line], $amounts['period']['total_output']),
                'yearToDateShareOutput' => $share($amounts['yearToDate'][$line], $amounts['yearToDate']['total_output']),
                'periodShareCosts' => $isCost ? $share($amounts['period'][$line], $amounts['period']['total_costs']) : null,
                'yearToDateShareCosts' => $isCost ? $share($amounts['yearToDate'][$line], $amounts['yearToDate']['total_costs']) : null,
                'accounts' => array_values(array_map(fn (int $id, array $values): array => [
                    'label' => $figures->accounts[$id]->getAccountNumber().' - '.$figures->accounts[$id]->getName(),
                    'period' => $this->euros($values['period'] ?? 0),
                    'yearToDate' => $this->euros($values['yearToDate'] ?? 0),
                ], array_keys($lineAccounts), $lineAccounts)),
            ];
        }

        return $lines;
    }

    /**
     * The trial balance: every account with its opening value, the debit and credit of the
     * period and of the year to date and its balance, grouped by account class (first digit).
     * Signed amounts are debit when positive. VAT appears on the tax accounts of the chart, as
     * DATEV books it.
     *
     * @return array{classes: list<array<string, mixed>>, totals: array<string, float>}
     */
    private function susaPayload(JournalYearFigures $figures, ReportPeriod $period, ?string $preset, string $locale): array
    {
        $inPeriod = $figures->ledgerIn($period);
        $toDate = $figures->ledgerIn($period->yearToDate());
        $openings = $figures->ledgerIn(ReportPeriod::fromKey(ReportPeriod::YEAR));

        $rows = [];
        foreach (array_unique([...array_keys($inPeriod), ...array_keys($toDate), ...array_keys($openings)]) as $key) {
            [$number, $name] = $this->ledgerAccount($figures, $key, $preset, $locale);
            $row = $rows[$number.'|'.$name] ?? ['number' => $number, 'name' => $name, 'opening' => 0, 'periodDebit' => 0, 'periodCredit' => 0, 'ytdDebit' => 0, 'ytdCredit' => 0];
            $row['opening'] += $openings[$key]['opening'] ?? 0;
            $row['periodDebit'] += $inPeriod[$key]['debit'] ?? 0;
            $row['periodCredit'] += $inPeriod[$key]['credit'] ?? 0;
            $row['ytdDebit'] += $toDate[$key]['debit'] ?? 0;
            $row['ytdCredit'] += $toDate[$key]['credit'] ?? 0;
            $rows[$number.'|'.$name] = $row;
        }
        uasort($rows, static fn (array $a, array $b): int => ('' === $a['number']) <=> ('' === $b['number']) ?: strnatcmp($a['number'], $b['number']));

        $columns = ['opening', 'periodDebit', 'periodCredit', 'ytdDebit', 'ytdCredit', 'balance'];
        $classes = [];
        $totals = array_fill_keys($columns, 0);
        foreach ($rows as $row) {
            $row['balance'] = $row['opening'] + $row['ytdDebit'] - $row['ytdCredit'];
            if (0 === $row['opening'] && 0 === $row['ytdDebit'] && 0 === $row['ytdCredit'] && 0 === $row['periodDebit'] && 0 === $row['periodCredit']) {
                continue;
            }
            $class = '' === $row['number'] ? '' : $row['number'][0];
            $classes[$class] ??= [
                'number' => $class,
                'label' => '' === $class
                    ? $this->translator->trans('accounting.reports.susa.class_none', [], null, $locale)
                    : $this->translator->trans('accounting.reports.susa.class', ['%class%' => $class], null, $locale),
                'rows' => [],
                'totals' => array_fill_keys($columns, 0),
            ];
            foreach ($columns as $column) {
                $classes[$class]['totals'][$column] += $row[$column];
                $totals[$column] += $row[$column];
            }
            $classes[$class]['rows'][] = $this->plainSusaRow($row);
        }

        return [
            'classes' => array_values(array_map(fn (array $class): array => ['totals' => $this->plainSusaRow($class['totals'])] + $class, $classes)),
            'totals' => $this->plainSusaRow($totals),
        ];
    }

    /**
     * Number and name of a ledger account; the VAT of a rate is named after the tax account
     * of the chart when the chart has one for the rate.
     *
     * @return array{0: string, 1: string}
     */
    private function ledgerAccount(JournalYearFigures $figures, int|string $key, ?string $preset, string $locale): array
    {
        if (is_int($key)) {
            return [(string) $figures->accounts[$key]->getAccountNumber(), (string) $figures->accounts[$key]->getName()];
        }

        [, $direction, $rateKey] = explode(':', $key, 3);
        $rate = $figures->rate($rateKey);
        $number = self::TAX_ACCOUNTS[$preset][$direction][$rateKey] ?? '';
        $account = '' !== $number ? $this->accountRepo->findOneBy(['accountNumber' => $number]) : null;
        if (null !== $account) {
            return [$number, (string) $account->getName()];
        }

        return [$number, $this->translator->trans('accounting.reports.susa.'.$direction.'_tax', [
            '%rate%' => null === $rate ? '' : number_format($rate, $rate === round($rate) ? 0 : 2, ',', '.').' %',
        ], null, $locale)];
    }

    /**
     * Amounts in euros and the side of the opening value and the balance (S debit, H credit).
     *
     * @param array{number?: string, name?: string, opening: int, periodDebit: int, periodCredit: int, ytdDebit: int, ytdCredit: int, balance: int} $row
     *
     * @return array<string, mixed>
     */
    private function plainSusaRow(array $row): array
    {
        return [
            'opening' => $this->euros($row['opening']),
            'periodDebit' => $this->euros($row['periodDebit']),
            'periodCredit' => $this->euros($row['periodCredit']),
            'ytdDebit' => $this->euros($row['ytdDebit']),
            'ytdCredit' => $this->euros($row['ytdCredit']),
            'balance' => $this->euros($row['balance']),
            'openingSide' => $row['opening'] < 0 ? 'H' : 'S',
            'balanceSide' => $row['balance'] < 0 ? 'H' : 'S',
        ] + array_intersect_key($row, ['number' => true, 'name' => true]);
    }

    /**
     * Name of a period for headings: "March 2026", "Quarter 1 2026" or "2026" with a year,
     * "March", "Quarter 1" or "Whole year" without.
     */
    public function periodLabel(ReportPeriod $period, ?int $year, string $locale): string
    {
        $name = match ($period->kind()) {
            'month' => $this->monthName($period->number(), $locale),
            'quarter' => $this->translator->trans('accounting.reports.period.quarter', ['%number%' => $period->number()], null, $locale),
            default => null === $year ? $this->translator->trans('accounting.reports.period.year', [], null, $locale) : '',
        };

        return trim($name.' '.($year ?? ''));
    }

    /**
     * The rows of the result: every revenue and expense account that has an amount in the
     * period, in its year to date (when the period is shorter than the year) or in the same
     * period of the year before, ordered by account number.
     *
     * @return array{revenue: list<ResultRow>, expense: list<ResultRow>, private: list<ResultRow>}
     */
    public function resultRows(JournalYearFigures $figures, ReportPeriod $period, ?JournalYearFigures $previous = null): array
    {
        $withYearToDate = ReportPeriod::YEAR !== $period->key;

        $rows = [];
        foreach (['revenue' => 'revenueByAccount', 'expense' => 'expenseByAccount', 'private' => 'privateByAccount'] as $side => $method) {
            $columns = [
                'period' => $figures->$method($period),
                'yearToDate' => $withYearToDate ? $figures->$method($period->yearToDate()) : [],
                'previous' => null !== $previous ? $previous->$method($period) : [],
            ];
            $accounts = $figures->accounts + ($previous->accounts ?? []);
            $ids = array_unique([...array_keys($columns['period']), ...array_keys($columns['yearToDate']), ...array_keys($columns['previous'])]);
            usort($ids, static fn (int $a, int $b): int => strnatcmp($accounts[$a]->getAccountNumber(), $accounts[$b]->getAccountNumber()));

            $rows[$side] = array_map(static fn (int $id): array => [
                'account' => $accounts[$id],
                'period' => $columns['period'][$id] ?? 0,
                'yearToDate' => $withYearToDate ? ($columns['yearToDate'][$id] ?? 0) : null,
                'previous' => null !== $previous ? ($columns['previous'][$id] ?? 0) : null,
            ], $ids);
        }

        return $rows;
    }

    /**
     * Whether the entry's tax is output or input VAT, whether it adds to or reduces it, and
     * which side of the entry carries it (the account that decided the direction).
     *
     * @return array{0: 'output'|'input'|null, 1: int, 2: 'debit'|'credit'|null}
     */
    private function taxDirection(?AccountingAccount $debit, ?AccountingAccount $credit): array
    {
        return match (true) {
            $this->isType($debit, AccountingAccount::TYPE_EXPENSE) => ['input', 1, 'debit'],
            $this->isType($credit, AccountingAccount::TYPE_REVENUE) => ['output', 1, 'credit'],
            $this->isType($credit, AccountingAccount::TYPE_EXPENSE) => ['input', -1, 'credit'],
            $this->isType($debit, AccountingAccount::TYPE_REVENUE) => ['output', -1, 'debit'],
            true === $credit?->isAutoAccount() && !$credit->isPrivateAccount() => ['output', 1, 'credit'],
            true === $debit?->isAutoAccount() && !$debit->isPrivateAccount() => ['input', 1, 'debit'],
            default => [null, 0, null],
        };
    }

    /**
     * Posts an entry to the ledger the way DATEV books it: the account that carries the tax
     * gets the net amount, the tax goes on the same side to the output or input VAT of the
     * rate, the other account gets the gross amount. Entries against the opening balance
     * account are opening values, not movements.
     *
     * @param array<int, array<int|string, array{debit: int, credit: int, opening: int}>> $ledger
     * @param 'debit'|'credit'|null                                                       $taxSide
     */
    private function post(array &$ledger, int $month, ?int $debitId, ?int $creditId, ?AccountingAccount $debit, ?AccountingAccount $credit, int $gross, int $tax, ?string $direction, ?string $taxSide, string $rateKey): void
    {
        $add = static function (int|string|null $key, string $column, int $cents) use (&$ledger, $month): void {
            if (null === $key || 0 === $cents) {
                return;
            }
            $ledger[$month][$key] ??= ['debit' => 0, 'credit' => 0, 'opening' => 0];
            $ledger[$month][$key][$column] += $cents;
        };

        if (true === $debit?->isOpeningBalanceAccount() || true === $credit?->isOpeningBalanceAccount()) {
            $add($debitId, 'opening', $gross);
            $add($creditId, 'opening', -$gross);

            return;
        }

        $amounts = ['debit' => $gross, 'credit' => $gross];
        if (null !== $direction && null !== $taxSide && 0 !== $tax) {
            $amounts[$taxSide] -= $tax;
            $add('tax:'.$direction.':'.$rateKey, $taxSide, $tax);
        }
        $add($debitId, 'debit', $amounts['debit']);
        $add($creditId, 'credit', $amounts['credit']);
    }

    /** A private account never counts as revenue or expense, whatever its type. */
    private function isType(?AccountingAccount $account, string $type): bool
    {
        return null !== $account && !$account->isPrivateAccount() && $type === $account->getType();
    }

    /**
     * @param list<array{debitId: int|null, creditId: int|null}> $rows
     *
     * @return array<int, AccountingAccount>
     */
    private function loadAccounts(array $rows): array
    {
        $ids = array_values(array_unique(array_filter(
            [...array_column($rows, 'debitId'), ...array_column($rows, 'creditId')],
            static fn (?int $id): bool => null !== $id,
        )));
        if ([] === $ids) {
            return [];
        }

        $accounts = [];
        foreach ($this->accountRepo->findBy(['id' => $ids]) as $account) {
            $accounts[(int) $account->getId()] = $account;
        }

        return $accounts;
    }

    /**
     * @param list<array{taxRateId: int|null}> $rows
     *
     * @return array<int, TaxRate>
     */
    private function loadTaxRates(array $rows): array
    {
        $ids = array_values(array_unique(array_filter(
            array_column($rows, 'taxRateId'),
            static fn (?int $id): bool => null !== $id,
        )));
        if ([] === $ids) {
            return [];
        }

        $taxRates = [];
        foreach ($this->taxRateRepo->findBy(['id' => $ids]) as $taxRate) {
            $taxRates[(int) $taxRate->getId()] = $taxRate;
        }

        return $taxRates;
    }

    /**
     * @param list<ResultRow> $rows
     *
     * @return list<array{number: string, name: string, label: string, period: float, yearToDate: float|null, previous: float|null}>
     */
    private function plainRows(array $rows): array
    {
        return array_map(fn (array $row): array => [
            'number' => (string) $row['account']->getAccountNumber(),
            'name' => (string) $row['account']->getName(),
            'label' => $row['account']->getAccountNumber().' - '.$row['account']->getName(),
            'period' => $this->euros($row['period']),
            'yearToDate' => null !== $row['yearToDate'] ? $this->euros($row['yearToDate']) : null,
            'previous' => null !== $row['previous'] ? $this->euros($row['previous']) : null,
        ], $rows);
    }

    /**
     * Sums of the three columns; a column the report does not show stays null.
     *
     * @param list<ResultRow> $rows
     *
     * @return array{period: float|null, yearToDate: float|null, previous: float|null}
     */
    private function columnTotals(array $rows, bool $withYearToDate, bool $withPrevious): array
    {
        $sum = fn (string $column): float => $this->euros(array_sum(array_column($rows, $column)));

        return [
            'period' => $sum('period'),
            'yearToDate' => $withYearToDate ? $sum('yearToDate') : null,
            'previous' => $withPrevious ? $sum('previous') : null,
        ];
    }

    /**
     * @param array<string, array{base: int, tax: int}> $lines
     *
     * @return list<array{label: string, rate: float|null, base: float, tax: float}>
     */
    private function vatLines(JournalYearFigures $figures, array $lines, string $locale): array
    {
        $plain = [];
        foreach ($lines as $key => $line) {
            $rate = $figures->rate($key);
            $plain[] = [
                'label' => match (true) {
                    null === $rate => $this->translator->trans('accounting.reports.vat.no_rate', [], null, $locale),
                    0.0 === $rate => $this->translator->trans('accounting.reports.vat.tax_free', [], null, $locale),
                    default => number_format($rate, $rate === round($rate) ? 0 : 2, ',', '.').' %',
                },
                'rate' => $rate,
                'base' => $this->euros($line['base']),
                'tax' => $this->euros($line['tax']),
            ];
        }

        return $plain;
    }

    private function euros(int $cents): float
    {
        return $cents / 100;
    }

    public function monthName(int $month, string $locale): string
    {
        $formatter = new \IntlDateFormatter($locale, \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, null, null, 'MMMM');

        return (string) $formatter->format(mktime(0, 0, 0, $month, 1, 2000));
    }
}
