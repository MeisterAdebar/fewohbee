<?php

declare(strict_types=1);

namespace App\Service\BookingJournal;

use App\Entity\AccountingAccount;
use App\Entity\AccountingSettings;

/**
 * Layout of the short-term income statement in the style of the DATEV standard BWA (form 01):
 * its lines in order and which line an account belongs to.
 *
 * For the German charts SKR03 and SKR04 the line follows the account number ranges of the
 * chart. This is an approximation of DATEV's own assignment, which is kept per account and may
 * differ in detail. Revenue and expense accounts outside every range land in "unassigned
 * account class", as in DATEV. Other charts have no ranges: their revenue counts as sales,
 * their expenses as other costs.
 */
final class BwaSchema
{
    /** A line summed up from accounts. */
    public const ACCOUNTS = 'accounts';
    /** A subtotal of the lines before it. */
    public const SUM = 'sum';
    /** A result line (operating result, result before taxes, provisional result). */
    public const RESULT = 'result';

    /** Lines whose amounts are income; all other account lines are costs. */
    public const INCOME_LINES = [
        'sales', 'inventory_change', 'own_work', 'other_operating_income', 'interest_income',
        'other_neutral_income', 'imputed_costs', 'unassigned',
    ];

    /** Cost lines that make up the total costs. */
    public const COST_LINES = [
        'personnel', 'premises', 'operating_taxes', 'insurance', 'special_costs', 'vehicles',
        'advertising_travel', 'goods_delivery', 'depreciation', 'repairs', 'other_costs',
    ];

    /**
     * Every line in the order of the form, with its kind.
     *
     * @var array<string, string>
     */
    public const LINES = [
        'sales' => self::ACCOUNTS,
        'inventory_change' => self::ACCOUNTS,
        'own_work' => self::ACCOUNTS,
        'total_output' => self::SUM,
        'materials' => self::ACCOUNTS,
        'gross_profit' => self::SUM,
        'other_operating_income' => self::ACCOUNTS,
        'operating_gross_profit' => self::SUM,
        'personnel' => self::ACCOUNTS,
        'premises' => self::ACCOUNTS,
        'operating_taxes' => self::ACCOUNTS,
        'insurance' => self::ACCOUNTS,
        'special_costs' => self::ACCOUNTS,
        'vehicles' => self::ACCOUNTS,
        'advertising_travel' => self::ACCOUNTS,
        'goods_delivery' => self::ACCOUNTS,
        'depreciation' => self::ACCOUNTS,
        'repairs' => self::ACCOUNTS,
        'other_costs' => self::ACCOUNTS,
        'total_costs' => self::SUM,
        'operating_result' => self::RESULT,
        'interest_expense' => self::ACCOUNTS,
        'other_neutral_expense' => self::ACCOUNTS,
        'neutral_expense' => self::SUM,
        'interest_income' => self::ACCOUNTS,
        'other_neutral_income' => self::ACCOUNTS,
        'imputed_costs' => self::ACCOUNTS,
        'neutral_income' => self::SUM,
        'unassigned' => self::ACCOUNTS,
        'result_before_taxes' => self::RESULT,
        'income_taxes' => self::ACCOUNTS,
        'provisional_result' => self::RESULT,
    ];

    /**
     * Number ranges per chart, first match wins: [from, to, line].
     *
     * @var array<string, list<array{0: int, 1: int, 2: string}>>
     */
    private const RANGES = [
        AccountingSettings::PRESET_SKR03 => [
            [2100, 2149, 'interest_expense'],
            [2200, 2289, 'income_taxes'],
            [2000, 2099, 'other_neutral_expense'],
            [2150, 2199, 'other_neutral_expense'],
            [2290, 2499, 'other_neutral_expense'],
            [2600, 2689, 'interest_income'],
            [2700, 2749, 'other_operating_income'],
            [2890, 2899, 'imputed_costs'],
            [2500, 2599, 'other_neutral_income'],
            [2690, 2699, 'other_neutral_income'],
            [2750, 2889, 'other_neutral_income'],
            [3000, 3999, 'materials'],
            [4100, 4199, 'personnel'],
            [4200, 4299, 'premises'],
            [4320, 4320, 'income_taxes'],
            [4300, 4359, 'operating_taxes'],
            [4360, 4399, 'insurance'],
            [4400, 4499, 'special_costs'],
            [4500, 4599, 'vehicles'],
            [4600, 4699, 'advertising_travel'],
            [4700, 4799, 'goods_delivery'],
            [4800, 4809, 'repairs'],
            [4810, 4899, 'depreciation'],
            [4900, 4999, 'other_costs'],
            [8000, 8799, 'sales'],
            [8800, 8899, 'other_operating_income'],
            [8900, 8959, 'sales'],
            [8960, 8989, 'inventory_change'],
            [8990, 8999, 'own_work'],
        ],
        AccountingSettings::PRESET_SKR04 => [
            [4000, 4799, 'sales'],
            [4800, 4819, 'inventory_change'],
            [4820, 4829, 'own_work'],
            [4830, 4999, 'other_operating_income'],
            [5000, 5999, 'materials'],
            [6000, 6199, 'personnel'],
            [6200, 6299, 'depreciation'],
            [6305, 6349, 'premises'],
            [6350, 6399, 'operating_taxes'],
            [6400, 6449, 'insurance'],
            [6450, 6499, 'repairs'],
            [6500, 6599, 'vehicles'],
            [6600, 6699, 'advertising_travel'],
            [6700, 6799, 'goods_delivery'],
            [6300, 6304, 'other_costs'],
            [6800, 6899, 'other_costs'],
            [6900, 6999, 'other_neutral_expense'],
            [7000, 7099, 'other_neutral_income'],
            [7100, 7199, 'interest_income'],
            [7200, 7299, 'other_neutral_expense'],
            [7300, 7399, 'interest_expense'],
            [7400, 7599, 'other_neutral_expense'],
            [7600, 7649, 'income_taxes'],
            [7650, 7699, 'operating_taxes'],
        ],
    ];

    /** The account line of an account of the given chart, by its number or else by its type. */
    public function lineFor(?string $preset, AccountingAccount $account): string
    {
        $ranges = self::RANGES[$preset] ?? null;
        if (null === $ranges) {
            return AccountingAccount::TYPE_REVENUE === $account->getType() ? 'sales' : 'other_costs';
        }

        $number = ctype_digit($account->getAccountNumber()) ? (int) substr($account->getAccountNumber(), 0, 4) : -1;
        foreach ($ranges as [$from, $to, $line]) {
            if ($number >= $from && $number <= $to) {
                return $line;
            }
        }

        return 'unassigned';
    }

    /**
     * Amounts of every line from the profit contribution of each account (revenue positive,
     * expenses negative). Income lines show the contribution, cost lines the costs; sums and
     * results follow the form.
     *
     * @param array<string, int> $contributionByLine account line => contribution in cents
     *
     * @return array<string, int> line => amount in cents
     */
    public function amounts(array $contributionByLine): array
    {
        $a = [];
        foreach (self::LINES as $line => $kind) {
            if (self::ACCOUNTS === $kind) {
                $contribution = $contributionByLine[$line] ?? 0;
                $a[$line] = in_array($line, self::INCOME_LINES, true) ? $contribution : -$contribution;
            }
        }

        $a['total_output'] = $a['sales'] + $a['inventory_change'] + $a['own_work'];
        $a['gross_profit'] = $a['total_output'] - $a['materials'];
        $a['operating_gross_profit'] = $a['gross_profit'] + $a['other_operating_income'];
        $a['total_costs'] = array_sum(array_map(static fn (string $line): int => $a[$line], self::COST_LINES));
        $a['operating_result'] = $a['operating_gross_profit'] - $a['total_costs'];
        $a['neutral_expense'] = $a['interest_expense'] + $a['other_neutral_expense'];
        $a['neutral_income'] = $a['interest_income'] + $a['other_neutral_income'] + $a['imputed_costs'];
        $a['result_before_taxes'] = $a['operating_result'] - $a['neutral_expense'] + $a['neutral_income'] + $a['unassigned'];
        $a['provisional_result'] = $a['result_before_taxes'] - $a['income_taxes'];

        $ordered = [];
        foreach (array_keys(self::LINES) as $line) {
            $ordered[$line] = $a[$line];
        }

        return $ordered;
    }
}
