<?php

declare(strict_types=1);

namespace App\Tests\Unit\BookingJournal;

use App\Dto\BookingJournal\ReportPeriod;
use App\Entity\AccountingAccount;
use App\Entity\BookingBatch;
use App\Entity\TaxRate;
use App\Repository\AccountingAccountRepository;
use App\Repository\BookingBatchRepository;
use App\Repository\BookingEntryRepository;
use App\Repository\TaxRateRepository;
use App\Service\BookingJournal\JournalReportService;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class JournalReportServiceTest extends TestCase
{
    private const BANK = 1;
    private const ROOMS = 2;
    private const OFFICE = 3;
    private const ADVANCE = 4;
    private const PRIVATE = 5;
    private const PRIVATE_TAXES = 6;
    private const INTEREST = 7;

    private const VAT_7 = 10;
    private const VAT_19 = 11;
    private const VAT_0 = 12;

    public function testRevenueAndExpensesAreNetOfTheirTax(): void
    {
        $figures = $this->service([
            $this->row(1, self::BANK, self::ROOMS, self::VAT_7, '107.00'),
            $this->row(1, self::OFFICE, self::BANK, self::VAT_19, '119.00'),
        ])->buildYear(2026);

        $year = ReportPeriod::fromKey('y');
        self::assertSame([self::ROOMS => 10000], $figures->revenueByAccount($year));
        self::assertSame([self::OFFICE => 10000], $figures->expenseByAccount($year));
        self::assertSame(['7.00' => ['base' => 10000, 'tax' => 700]], $figures->outputVat($year));
        self::assertSame(['19.00' => ['base' => 10000, 'tax' => 1900]], $figures->inputVat($year));
    }

    public function testReverseSidesReduceRevenueExpensesAndTax(): void
    {
        $figures = $this->service([
            $this->row(2, self::BANK, self::ROOMS, self::VAT_7, '214.00'),
            // refund to a guest
            $this->row(2, self::ROOMS, self::BANK, self::VAT_7, '107.00'),
            $this->row(2, self::OFFICE, self::BANK, self::VAT_19, '238.00'),
            // credit note of a supplier
            $this->row(2, self::BANK, self::OFFICE, self::VAT_19, '119.00'),
        ])->buildYear(2026);

        $year = ReportPeriod::fromKey('y');
        self::assertSame(10000, $figures->revenueTotal($year));
        self::assertSame(10000, $figures->expenseTotal($year));
        self::assertSame(700, $figures->outputTaxTotal($year));
        self::assertSame(1900, $figures->inputTaxTotal($year));
    }

    public function testPeriodsOnlySumTheirMonths(): void
    {
        $figures = $this->service([
            $this->row(1, self::BANK, self::ROOMS, self::VAT_7, '107.00'),
            $this->row(4, self::BANK, self::ROOMS, self::VAT_7, '214.00'),
        ])->buildYear(2026);

        self::assertSame(10000, $figures->revenueTotal(ReportPeriod::fromKey('q1')));
        self::assertSame(20000, $figures->revenueTotal(ReportPeriod::fromKey('m4')));
        self::assertSame(0, $figures->revenueTotal(ReportPeriod::fromKey('m2')));
        self::assertSame(30000, $figures->revenueTotal(ReportPeriod::fromKey('m4')->yearToDate()));
    }

    public function testTaxFreeRevenueHasABaseButNoTaxAndNoInputLine(): void
    {
        $figures = $this->service([
            $this->row(3, self::BANK, self::ROOMS, self::VAT_0, '50.00'),
            $this->row(3, self::OFFICE, self::BANK, self::VAT_0, '20.00'),
        ])->buildYear(2026);

        $year = ReportPeriod::fromKey('y');
        self::assertSame(['0.00' => ['base' => 5000, 'tax' => 0]], $figures->outputVat($year));
        self::assertSame([], $figures->inputVat($year));
        self::assertSame(2000, $figures->expenseTotal($year));
    }

    public function testAutomaticAccountWithoutRevenueSideCountsAsOutputTax(): void
    {
        $figures = $this->service([
            $this->row(5, self::BANK, self::ADVANCE, self::VAT_19, '119.00'),
        ])->buildYear(2026);

        $year = ReportPeriod::fromKey('y');
        self::assertSame(1900, $figures->outputTaxTotal($year));
        self::assertSame(0, $figures->revenueTotal($year));
    }

    public function testTaxOnNeitherRevenueNorExpenseIsCountedAsUnassigned(): void
    {
        $figures = $this->service([
            $this->row(6, self::PRIVATE, self::BANK, self::VAT_7, '13.95', 2),
        ])->buildYear(2026);

        $year = ReportPeriod::fromKey('y');
        self::assertSame(2, $figures->unassignedTaxCount($year));
        self::assertSame(0, $figures->outputTaxTotal($year));
        self::assertSame(0, $figures->inputTaxTotal($year));
    }

    public function testPrivateAccountsAreNeitherRevenueNorExpense(): void
    {
        $service = $this->service([
            // private taxes paid from the business account
            $this->row(3, self::PRIVATE_TAXES, self::BANK, null, '500.00'),
            // a private deposit
            $this->row(3, self::BANK, self::PRIVATE_TAXES, null, '50.00'),
        ]);
        $figures = $service->buildYear(2026);

        $year = ReportPeriod::fromKey('y');
        self::assertSame(0, $figures->expenseTotal($year));
        self::assertSame([self::PRIVATE_TAXES => 45000], $figures->privateByAccount($year));
        self::assertSame(45000, $service->resultRows($figures, $year)['private'][0]['period']);
    }

    public function testPrivateShareOfAnExpenseReducesTheExpense(): void
    {
        $figures = $this->service([
            $this->row(12, self::INTEREST, self::BANK, self::VAT_0, '1000.00'),
            // 20 % private share moved out of the interest
            $this->row(12, self::PRIVATE_TAXES, self::INTEREST, self::VAT_0, '200.00'),
        ])->buildYear(2026);

        $year = ReportPeriod::fromKey('y');
        self::assertSame([self::INTEREST => 80000], $figures->expenseByAccount($year));
        self::assertSame([self::PRIVATE_TAXES => 20000], $figures->privateByAccount($year));
    }

    public function testOpenMonthsComeFromTheBatches(): void
    {
        $figures = $this->service([], [1 => true, 2 => false, 3 => false])->buildYear(2026);

        self::assertSame([2, 3], $figures->openMonthsIn(ReportPeriod::fromKey('q1')));
        self::assertSame([], $figures->openMonthsIn(ReportPeriod::fromKey('m1')));
        self::assertTrue($figures->hasEntries());
    }

    public function testResultRowsCompareWithYearToDateAndPreviousYear(): void
    {
        $service = $this->service([
            $this->row(1, self::BANK, self::ROOMS, self::VAT_7, '107.00'),
            $this->row(2, self::BANK, self::ROOMS, self::VAT_7, '214.00'),
        ]);
        $current = $service->buildYear(2026);
        $previous = $this->service([
            $this->row(2, self::BANK, self::ROOMS, self::VAT_7, '321.00'),
        ])->buildYear(2025);

        $rows = $service->resultRows($current, ReportPeriod::fromKey('m2'), $previous);

        self::assertCount(1, $rows['revenue']);
        self::assertSame(20000, $rows['revenue'][0]['period']);
        self::assertSame(30000, $rows['revenue'][0]['yearToDate']);
        self::assertSame(30000, $rows['revenue'][0]['previous']);
        self::assertSame([], $rows['expense']);
    }

    public function testTemplatePayloadHasEurosLabelsAndTotals(): void
    {
        $payload = $this->service([
            $this->row(1, self::BANK, self::ROOMS, self::VAT_7, '107.00'),
            $this->row(2, self::BANK, self::ROOMS, self::VAT_7, '214.00'),
            $this->row(2, self::OFFICE, self::BANK, self::VAT_19, '119.00'),
            $this->row(2, self::PRIVATE_TAXES, self::BANK, null, '50.00'),
        ], [1 => true, 2 => false])->buildTemplatePayload(2026, ReportPeriod::fromKey('m2'), 'de');

        self::assertSame('Februar 2026', $payload['meta']['periodLabel']);
        self::assertTrue($payload['meta']['hasYearToDate']);
        self::assertSame(['Februar'], $payload['meta']['openMonths']);

        self::assertSame('8300 - Account 8300', $payload['result']['revenue'][0]['label']);
        self::assertSame(200.0, $payload['result']['revenue'][0]['period']);
        self::assertSame(300.0, $payload['result']['revenue'][0]['yearToDate']);
        self::assertSame(100.0, $payload['result']['totals']['result']['period']);
        self::assertSame(200.0, $payload['result']['totals']['result']['yearToDate']);
        // The stubbed repository answers every year alike, so the year before has the same figures
        self::assertTrue($payload['meta']['hasPrevious']);
        self::assertSame(100.0, $payload['result']['totals']['result']['previous']);
        self::assertSame(50.0, $payload['result']['totals']['private']['period']);

        self::assertSame('7 %', $payload['vat']['output'][0]['label']);
        self::assertSame(14.0, $payload['vat']['outputTax']);
        self::assertSame(19.0, $payload['vat']['inputTax']);
        self::assertSame(-5.0, $payload['vat']['balance']);
        self::assertTrue($payload['vat']['isRefund']);

        // Income and expenses are always those of the whole year, gross
        self::assertSame(321.0, $payload['income']['incomeTotal']);
        self::assertSame(119.0, $payload['income']['expenseTotal']);
        self::assertSame(202.0, $payload['income']['surplus']);

        self::assertSame([1, 2], array_column($payload['months'], 'number'));
        self::assertSame([false, true], array_column($payload['months'], 'inPeriod'));
    }

    public function testTrialBalanceSplitsTheTaxAndBalances(): void
    {
        $payload = $this->service([
            $this->row(1, self::BANK, self::ROOMS, self::VAT_7, '107.00'),
            $this->row(1, self::OFFICE, self::BANK, self::VAT_19, '119.00'),
            // a refund to a guest: the tax goes back on the debit side
            $this->row(2, self::ROOMS, self::BANK, self::VAT_7, '10.70'),
        ])->buildTemplatePayload(2026, ReportPeriod::fromKey('m2'), 'de', 'skr03');

        $rows = [];
        foreach ($payload['susa']['classes'] as $class) {
            foreach ($class['rows'] as $row) {
                $rows[$row['number']] = $row;
            }
        }

        // Signed: credit balances are negative
        self::assertSame(-90.0, $rows['8300']['balance']);
        self::assertSame('H', $rows['8300']['balanceSide']);
        self::assertSame(10.0, $rows['8300']['periodDebit']);
        // 7 - 0.70
        self::assertSame(-6.3, $rows['1771']['balance']);
        self::assertSame('accounting.reports.susa.output_tax', $rows['1771']['name']);
        self::assertSame(19.0, $rows['1576']['balance']);
        self::assertSame(100.0, $rows['4930']['ytdDebit']);
        self::assertSame($payload['susa']['totals']['ytdDebit'], $payload['susa']['totals']['ytdCredit']);
        self::assertSame(0.0, $payload['susa']['totals']['balance']);
    }

    public function testBwaEndsWithTheResult(): void
    {
        $payload = $this->service([
            $this->row(1, self::BANK, self::ROOMS, self::VAT_7, '107.00'),
            $this->row(1, self::OFFICE, self::BANK, self::VAT_19, '119.00'),
            $this->row(1, self::INTEREST, self::BANK, self::VAT_0, '30.00'),
        ])->buildTemplatePayload(2026, ReportPeriod::fromKey('m1'), 'de', 'skr03');

        $lines = array_column($payload['bwa'], null, 'key');
        self::assertSame(100.0, $lines['total_output']['period']);
        self::assertSame(100.0, $lines['other_costs']['period']);
        self::assertSame(100.0, $lines['total_costs']['periodShareCosts']);
        self::assertSame(30.0, $lines['interest_expense']['period']);
        self::assertSame(-30.0, $lines['provisional_result']['period']);
        self::assertSame($payload['result']['totals']['result']['period'], $lines['provisional_result']['period']);
        self::assertSame('4930 - Account 4930', $lines['other_costs']['accounts'][0]['label']);
    }

    public function testPeriodLabelNamesTheWholeYearOnlyWithoutAYear(): void
    {
        $service = $this->service([]);

        self::assertSame('2026', $service->periodLabel(ReportPeriod::fromKey('y'), 2026, 'de'));
        self::assertSame('accounting.reports.period.year', $service->periodLabel(ReportPeriod::fromKey('y'), null, 'de'));
        self::assertSame('accounting.reports.period.quarter 2026', $service->periodLabel(ReportPeriod::fromKey('q3'), 2026, 'de'));
    }

    public function testUnknownPeriodKeyFallsBackToTheYear(): void
    {
        self::assertSame('y', ReportPeriod::fromKey('m13')->key);
        self::assertSame('y', ReportPeriod::fromKey('x')->key);
        self::assertSame('y', ReportPeriod::fromKey(null)->key);
        self::assertSame(10, ReportPeriod::fromKey('q4')->firstMonth);
    }

    /**
     * @param list<array{month: int, debitId: int|null, creditId: int|null, taxRateId: int|null, amount: string, entries: int}> $rows
     * @param array<int, bool>                                                                                                  $batches month => closed
     */
    private function service(array $rows, array $batches = [1 => true]): JournalReportService
    {
        $entryRepo = $this->createStub(BookingEntryRepository::class);
        $entryRepo->method('sumsForReports')->willReturn($rows);

        $batchRepo = $this->createStub(BookingBatchRepository::class);
        $batchRepo->method('findByYear')->willReturn(array_map(static function (int $month, bool $closed): BookingBatch {
            $batch = new BookingBatch();
            $batch->setYear(2026);
            $batch->setMonth($month);
            $batch->setIsClosed($closed);

            return $batch;
        }, array_keys($batches), $batches));

        $accountRepo = $this->createStub(AccountingAccountRepository::class);
        $accountRepo->method('findBy')->willReturn([
            $this->account(self::BANK, '1200', AccountingAccount::TYPE_ASSET),
            $this->account(self::ROOMS, '8300', AccountingAccount::TYPE_REVENUE),
            $this->account(self::OFFICE, '4930', AccountingAccount::TYPE_EXPENSE),
            $this->account(self::ADVANCE, '1718', AccountingAccount::TYPE_LIABILITY, true),
            $this->account(self::PRIVATE, '1800', AccountingAccount::TYPE_ASSET),
            // An expense type, as in installations migrated from an older chart: the mark wins
            $this->account(self::PRIVATE_TAXES, '1810', AccountingAccount::TYPE_EXPENSE, private: true),
            $this->account(self::INTEREST, '2126', AccountingAccount::TYPE_EXPENSE),
        ]);

        $taxRateRepo = $this->createStub(TaxRateRepository::class);
        $taxRateRepo->method('findBy')->willReturn([
            $this->taxRate(self::VAT_7, '7.00'),
            $this->taxRate(self::VAT_19, '19.00'),
            $this->taxRate(self::VAT_0, '0.00'),
        ]);

        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        return new JournalReportService($entryRepo, $batchRepo, $accountRepo, $taxRateRepo, $translator);
    }

    /** @return array{month: int, debitId: int|null, creditId: int|null, taxRateId: int|null, amount: string, entries: int} */
    private function row(int $month, ?int $debit, ?int $credit, ?int $taxRate, string $amount, int $entries = 1): array
    {
        return ['month' => $month, 'debitId' => $debit, 'creditId' => $credit, 'taxRateId' => $taxRate, 'amount' => $amount, 'entries' => $entries];
    }

    private function account(int $id, string $number, string $type, bool $auto = false, bool $private = false): AccountingAccount
    {
        $account = new AccountingAccount();
        $account->setIsPrivateAccount($private);
        $account->setAccountNumber($number);
        $account->setName('Account '.$number);
        $account->setType($type);
        $account->setIsAutoAccount($auto);
        $this->setId($account, $id);

        return $account;
    }

    private function taxRate(int $id, string $rate): TaxRate
    {
        $taxRate = new TaxRate();
        $taxRate->setName($rate.' %');
        $taxRate->setRate($rate);
        $this->setId($taxRate, $id);

        return $taxRate;
    }

    private function setId(object $entity, int $id): void
    {
        new \ReflectionProperty($entity, 'id')->setValue($entity, $id);
    }
}
