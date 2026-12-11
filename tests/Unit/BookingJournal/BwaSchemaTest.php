<?php

declare(strict_types=1);

namespace App\Tests\Unit\BookingJournal;

use App\Entity\AccountingAccount;
use App\Entity\AccountingSettings;
use App\Service\BookingJournal\BwaSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BwaSchemaTest extends TestCase
{
    /** @return iterable<string, array{0: string|null, 1: string, 2: string, 3: string}> */
    public static function accounts(): iterable
    {
        yield 'SKR03 rooms' => [AccountingSettings::PRESET_SKR03, '8300', AccountingAccount::TYPE_REVENUE, 'sales'];
        yield 'SKR03 heating' => [AccountingSettings::PRESET_SKR03, '4230', AccountingAccount::TYPE_EXPENSE, 'premises'];
        yield 'SKR03 trade tax' => [AccountingSettings::PRESET_SKR03, '4320', AccountingAccount::TYPE_EXPENSE, 'income_taxes'];
        yield 'SKR03 interest' => [AccountingSettings::PRESET_SKR03, '2126', AccountingAccount::TYPE_EXPENSE, 'interest_expense'];
        yield 'SKR03 repairs' => [AccountingSettings::PRESET_SKR03, '4805', AccountingAccount::TYPE_EXPENSE, 'repairs'];
        yield 'SKR03 depreciation' => [AccountingSettings::PRESET_SKR03, '4831', AccountingAccount::TYPE_EXPENSE, 'depreciation'];
        yield 'SKR03 reverse charge' => [AccountingSettings::PRESET_SKR03, '3123', AccountingAccount::TYPE_EXPENSE, 'materials'];
        yield 'SKR03 balance account typed as expense' => [AccountingSettings::PRESET_SKR03, '1790', AccountingAccount::TYPE_EXPENSE, 'unassigned'];
        yield 'SKR04 rooms' => [AccountingSettings::PRESET_SKR04, '4300', AccountingAccount::TYPE_REVENUE, 'sales'];
        yield 'SKR04 interest' => [AccountingSettings::PRESET_SKR04, '7310', AccountingAccount::TYPE_EXPENSE, 'interest_expense'];
        yield 'other chart revenue' => [AccountingSettings::PRESET_KMU_CH, '3400', AccountingAccount::TYPE_REVENUE, 'sales'];
        yield 'other chart expense' => [AccountingSettings::PRESET_KMU_CH, '6500', AccountingAccount::TYPE_EXPENSE, 'other_costs'];
        yield 'no chart' => [null, '4230', AccountingAccount::TYPE_EXPENSE, 'other_costs'];
    }

    #[DataProvider('accounts')]
    public function testAccountsLandInTheLineOfTheirRange(?string $preset, string $number, string $type, string $line): void
    {
        $account = new AccountingAccount();
        $account->setAccountNumber($number);
        $account->setType($type);

        self::assertSame($line, new BwaSchema()->lineFor($preset, $account));
    }

    public function testSumsAndResultsFollowTheForm(): void
    {
        // Contributions: revenue positive, expenses negative (cents)
        $amounts = new BwaSchema()->amounts([
            'sales' => 100000,
            'materials' => -10000,
            'premises' => -20000,
            'other_costs' => -5000,
            'interest_expense' => -3000,
            'interest_income' => 500,
            'unassigned' => -1000,
            'income_taxes' => -1500,
        ]);

        self::assertSame('sales', array_key_first($amounts));
        self::assertSame(100000, $amounts['total_output']);
        self::assertSame(90000, $amounts['gross_profit']);
        self::assertSame(25000, $amounts['total_costs']);
        self::assertSame(65000, $amounts['operating_result']);
        self::assertSame(3000, $amounts['neutral_expense']);
        self::assertSame(500, $amounts['neutral_income']);
        self::assertSame(61500, $amounts['result_before_taxes']);
        // Equals the sum of all contributions
        self::assertSame(60000, $amounts['provisional_result']);
    }
}
