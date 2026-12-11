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
use App\Service\BookingJournal\JournalDashboardService;
use App\Service\BookingJournal\JournalReportService;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class JournalDashboardServiceTest extends TestCase
{
    private const BANK = 1;
    private const ROOMS = 2;
    private const OPENING = 3;
    /** Cost accounts 11 … 17 */
    private const COSTS = [11, 12, 13, 14, 15, 16, 17];

    public function testRunningYearIsComparedWithTheSameMonthsOfTheYearBefore(): void
    {
        $dashboard = $this->dashboard([
            2026 => [
                $this->row(1, self::BANK, self::ROOMS, '100.00'),
                $this->row(2, self::BANK, self::ROOMS, '200.00'),
            ],
            2025 => [
                $this->row(1, self::BANK, self::ROOMS, '100.00'),
                $this->row(2, self::BANK, self::ROOMS, '100.00'),
                $this->row(9, self::BANK, self::ROOMS, '5000.00'),
            ],
        ], [2026 => [1, 2], 2025 => [1, 2, 9]])->build(2026, ReportPeriod::fromKey('y'), 'de');

        self::assertSame(2025, $dashboard['compareYear']);
        self::assertSame('Februar', $dashboard['compareUntil']);
        self::assertSame(300.0, $dashboard['kpis']['revenue']['value']);
        // Only January and February of 2025, not the September
        self::assertSame(200.0, $dashboard['kpis']['revenue']['previous']);
        self::assertSame(50.0, $dashboard['kpis']['revenue']['change']);
    }

    public function testWithoutAYearBeforeThereIsNothingToCompare(): void
    {
        $dashboard = $this->dashboard([2026 => [$this->row(1, self::BANK, self::ROOMS, '100.00')]], [2026 => [1]])
            ->build(2026, ReportPeriod::fromKey('y'), 'de');

        self::assertNull($dashboard['compareYear']);
        self::assertNull($dashboard['kpis']['result']['previous']);
        self::assertNull($dashboard['kpis']['result']['change']);
        self::assertNull($dashboard['chart']['previousRevenue']);
    }

    public function testLargestCostsComeFirstAndTheRestIsSummedUp(): void
    {
        $rows = [];
        foreach (self::COSTS as $i => $id) {
            $rows[] = $this->row(1, $id, self::BANK, ($i + 1).'0.00');
        }
        $dashboard = $this->dashboard([2026 => $rows], [2026 => [1]])->build(2026, ReportPeriod::fromKey('y'), 'de');

        $costs = $dashboard['costs'];
        self::assertCount(6, $costs);
        self::assertSame([17, 16, 15, 14, 13], array_column(array_slice($costs, 0, 5), 'id'));
        self::assertNull($costs[5]['id']);
        // 10 + 20 of 280
        self::assertSame(30.0, $costs[5]['amount']);
        self::assertSame(25.0, $costs[0]['share']);
    }

    public function testBankBalanceStartsFromTheOpeningBalanceAndEndsWithThePeriod(): void
    {
        $dashboard = $this->dashboard([2026 => [
            $this->row(1, self::BANK, self::OPENING, '500.00'),
            $this->row(1, self::BANK, self::ROOMS, '100.00'),
            $this->row(3, self::COSTS[0], self::BANK, '40.00'),
        ]], [2026 => [1, 3]]);

        $january = $dashboard->build(2026, ReportPeriod::fromKey('m1'), 'de')['balances'];
        $march = $dashboard->build(2026, ReportPeriod::fromKey('q1'), 'de')['balances'];

        self::assertSame([['id' => self::BANK, 'label' => 'Bank', 'balance' => 600.0, 'hasOpening' => true]], $january);
        self::assertSame(560.0, $march[0]['balance']);
    }

    public function testChartLeavesMonthsWithoutABatchEmpty(): void
    {
        $dashboard = $this->dashboard([2026 => [$this->row(2, self::BANK, self::ROOMS, '100.00')]], [2026 => [2]])
            ->build(2026, ReportPeriod::fromKey('y'), 'de');

        self::assertCount(12, $dashboard['chart']['labels']);
        self::assertNull($dashboard['chart']['revenue'][0]);
        self::assertSame(100.0, $dashboard['chart']['revenue'][1]);
    }

    /**
     * @param array<int, list<array<string, mixed>>> $rowsByYear
     * @param array<int, list<int>>                  $monthsByYear booked months per year
     */
    private function dashboard(array $rowsByYear, array $monthsByYear): JournalDashboardService
    {
        $entryRepo = $this->createStub(BookingEntryRepository::class);
        $entryRepo->method('sumsForReports')->willReturnCallback(static fn (int $year): array => $rowsByYear[$year] ?? []);

        $batchRepo = $this->createStub(BookingBatchRepository::class);
        $batchRepo->method('findByYear')->willReturnCallback(static fn (int $year): array => array_map(static function (int $month) use ($year): BookingBatch {
            $batch = new BookingBatch();
            $batch->setYear($year);
            $batch->setMonth($month);
            $batch->setIsClosed(true);

            return $batch;
        }, $monthsByYear[$year] ?? []));

        $bank = $this->account(self::BANK, '1200', 'Bank', AccountingAccount::TYPE_ASSET);
        $bank->setIsBankAccount(true);
        $opening = $this->account(self::OPENING, '9000', 'Opening', AccountingAccount::TYPE_LIABILITY);
        $opening->setIsOpeningBalanceAccount(true);
        $accounts = [$bank, $opening, $this->account(self::ROOMS, '8300', 'Rooms', AccountingAccount::TYPE_REVENUE)];
        foreach (self::COSTS as $id) {
            $accounts[] = $this->account($id, '49'.$id, 'Cost '.$id, AccountingAccount::TYPE_EXPENSE);
        }
        $accountRepo = $this->createStub(AccountingAccountRepository::class);
        $accountRepo->method('findBy')->willReturn($accounts);

        $taxRateRepo = $this->createStub(TaxRateRepository::class);
        $taxRateRepo->method('findBy')->willReturn([]);

        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        return new JournalDashboardService(new JournalReportService($entryRepo, $batchRepo, $accountRepo, $taxRateRepo, $translator));
    }

    /** @return array{month: int, debitId: int|null, creditId: int|null, taxRateId: int|null, amount: string, entries: int} */
    private function row(int $month, int $debit, int $credit, string $amount): array
    {
        return ['month' => $month, 'debitId' => $debit, 'creditId' => $credit, 'taxRateId' => null, 'amount' => $amount, 'entries' => 1];
    }

    private function account(int $id, string $number, string $name, string $type): AccountingAccount
    {
        $account = new AccountingAccount();
        $account->setAccountNumber($number);
        $account->setName($name);
        $account->setType($type);
        new \ReflectionProperty($account, 'id')->setValue($account, $id);

        return $account;
    }
}
