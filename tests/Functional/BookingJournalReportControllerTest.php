<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\AccountingAccount;
use App\Entity\BookingBatch;
use App\Entity\BookingEntry;
use App\Entity\Role;
use App\Entity\TaxRate;
use App\Entity\Template;
use App\Entity\TemplateType;
use App\Entity\User;
use App\Service\TemplatePreview\JournalReportTemplatePreviewProvider;
use App\Service\TemplatesService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class BookingJournalReportControllerTest extends WebTestCase
{
    // A year of its own, far from the sample data and the other journal tests
    private const YEAR = 2095;

    public function testReportsAreForbiddenWithoutTheJournalRole(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUserWithRoles([]));

        $client->request('GET', '/journal/reports');

        self::assertResponseStatusCodeSame(403);
    }

    public function testPageOffersTheReportTemplatesYearsAndPeriods(): void
    {
        $client = $this->clientWithYear();
        $template = $this->reportTemplate('RPT-Report', '<p>x</p>');

        $crawler = $client->request('GET', '/journal/reports/documents', ['year' => self::YEAR, 'period' => 'q1', 'templateId' => $template->getId()]);

        self::assertResponseIsSuccessful();
        self::assertSame((string) $template->getId(), $crawler->filter('[data-journal-reports-template] option[selected]')->attr('value'));
        self::assertSame((string) self::YEAR, $crawler->filter('[data-journal-reports-year] option[selected]')->attr('value'));
        self::assertSame('q1', $crawler->filter('[data-journal-reports-period] option[selected]')->attr('value'));
        self::assertCount(0, $crawler->filter('[data-journal-reports-no-templates]'));
    }

    public function testPreviewEmbedsThePdfOfTheSelection(): void
    {
        $client = $this->clientWithYear();
        $template = $this->reportTemplate('RPT-Report', '<p>x</p>');

        $crawler = $client->request('GET', '/journal/reports/preview', ['year' => self::YEAR, 'period' => 'm1', 'templateId' => $template->getId()]);

        self::assertResponseIsSuccessful();
        $src = (string) $crawler->filter('iframe')->attr('src');
        self::assertStringContainsString('/journal/reports/pdf', $src);
        self::assertStringContainsString('period=m1', $src);
        self::assertStringContainsString('templateId='.$template->getId(), $src);
    }

    public function testPdfIsRenderedFromTheTemplate(): void
    {
        $client = $this->clientWithYear();
        $template = $this->reportTemplate('RPT-Report', '<p>[[ report.result.totals.result.period ]]</p>');

        $client->request('GET', '/journal/reports/pdf', ['year' => self::YEAR, 'period' => 'y', 'templateId' => $template->getId()]);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertStringStartsWith('%PDF-', (string) $client->getResponse()->getContent());
        self::assertStringContainsString('attachment', (string) $client->getResponse()->headers->get('Content-Disposition'));
    }

    public function testTemplateGetsNetResultVatAndIncomeOfThePeriod(): void
    {
        $this->clientWithYear();
        $template = $this->reportTemplate('RPT-Report', '<p id="rev">[[ report.result.totals.revenue.period ]]</p>'
            .'<p id="exp">[[ report.result.totals.expense.period ]]</p>'
            .'<p id="vat">[[ report.vat.balance ]]</p>'
            .'<p id="income">[[ report.income.surplus ]]</p>'
            .'<p id="open">[[ report.meta.openMonths|length ]]</p>');

        $html = static::getContainer()->get(TemplatesService::class)->renderTemplate((int) $template->getId(), [
            'year' => self::YEAR,
            'period' => 'q1',
            'locale' => 'en',
        ]);

        // 1,070 at 7 % and 119 at 19 %: net 1,000 and 100, tax 70 and 19
        self::assertStringContainsString('<p id="rev">1000</p>', $html);
        self::assertStringContainsString('<p id="exp">100</p>', $html);
        self::assertStringContainsString('<p id="vat">51</p>', $html);
        self::assertStringContainsString('<p id="income">951</p>', $html);
        self::assertStringContainsString('<p id="open">1</p>', $html);
    }

    public function testPrivateAccountsAreListedApartAndLeaveTheResult(): void
    {
        $this->clientWithYear();
        $em = $this->em();
        $batch = $em->getRepository(BookingBatch::class)->findOneBy(['year' => self::YEAR, 'month' => 1]);
        self::assertNotNull($batch);
        // Typed as an expense, but marked private: must not reduce the result
        $privateTaxes = $this->account('RPT-Private-Taxes', AccountingAccount::TYPE_EXPENSE);
        $privateTaxes->setIsPrivateAccount(true);
        $bank = $em->getRepository(AccountingAccount::class)->findOneBy(['name' => 'RPT-Bank'], ['id' => 'DESC']);
        self::assertNotNull($bank);
        $entry = new BookingEntry();
        $entry->setBookingBatch($batch);
        $entry->setDate(new \DateTime(self::YEAR.'-01-20'));
        $entry->setDocumentNumber(3);
        $entry->setAmount('300.00');
        $entry->setDebitAccount($privateTaxes);
        $entry->setCreditAccount($bank);
        $em->persist($entry);
        $em->flush();
        $template = $this->reportTemplate('RPT-Report', '<p id="income">[[ report.income.surplus ]]</p>'
            .'<ul>{% for row in report.income.private %}<li>[[ row.name ]]: [[ row.period ]]</li>{% endfor %}</ul>');

        $html = static::getContainer()->get(TemplatesService::class)->renderTemplate((int) $template->getId(), [
            'year' => self::YEAR,
            'period' => 'y',
        ]);

        self::assertStringContainsString('<p id="income">951</p>', $html);
        self::assertStringContainsString('<li>RPT-Private-Taxes: 300</li>', $html);
    }

    public function testWithoutTemplatesThePageSaysWhereToAddOne(): void
    {
        $client = $this->clientWithYear();
        $this->em()->createQuery('DELETE FROM App\Entity\Template t WHERE t.templateType = :type')
            ->setParameter('type', $this->reportType())->execute();

        $crawler = $client->request('GET', '/journal/reports/documents');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-journal-reports-no-templates]'));
        $client->request('GET', '/journal/reports/pdf');
        self::assertResponseRedirects('/journal/reports/documents');
    }

    public function testOverviewShowsKeyFiguresBalancesAndLargestCosts(): void
    {
        $client = $this->clientWithYear();

        $crawler = $client->request('GET', '/journal/reports', ['year' => self::YEAR, 'period' => 'q1']);

        self::assertResponseIsSuccessful();
        self::assertSame('q1', $crawler->filter('[data-journal-reports-period] option[selected]')->attr('value'));
        // Net: revenue 1,000, expenses 100; VAT 70 less 19
        self::assertStringContainsString('900,00', $crawler->filter('[data-journal-kpi="result"]')->text());
        self::assertStringContainsString('1.000,00', $crawler->filter('[data-journal-kpi="revenue"]')->text());
        self::assertStringContainsString('100,00', $crawler->filter('[data-journal-kpi="expense"]')->text());
        self::assertStringContainsString('51,00', $crawler->filter('[data-journal-kpi="vat"]')->text());
        // Bank: 1,070 in, 119 out
        self::assertStringContainsString('951,00', $crawler->filter('[data-journal-dashboard-balances]')->text());
        self::assertCount(1, $crawler->filter('[data-journal-dashboard-costs] [data-journal-dashboard-cost]'));
        self::assertCount(1, $crawler->filter('[data-journal-dashboard-hints]'));
        // Result, revenue and VAT open their breakdown; expenses has the costs list instead
        self::assertCount(1, $crawler->filter('[data-journal-kpi="result"] [data-journal-kpi-detail]'));
        self::assertCount(1, $crawler->filter('[data-journal-kpi="revenue"] [data-journal-kpi-detail]'));
        self::assertCount(1, $crawler->filter('[data-journal-kpi="vat"] [data-journal-kpi-detail]'));
        self::assertCount(0, $crawler->filter('[data-journal-kpi="expense"] [data-journal-kpi-detail]'));
        self::assertSame('page', $crawler->filter('[data-journal-reports-view="dashboard"]')->attr('aria-current'));
    }

    public function testCostAccountOpensItsEntriesOfThePeriod(): void
    {
        $client = $this->clientWithYear();
        $office = $this->em()->getRepository(AccountingAccount::class)->findOneBy(['name' => 'RPT-Office'], ['id' => 'DESC']);
        self::assertNotNull($office);

        $crawler = $client->request('GET', '/journal/reports/account/'.$office->getId(), ['year' => self::YEAR, 'period' => 'm1']);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-journal-report-entries] tbody tr'));
        self::assertStringContainsString('119,00', $crawler->filter('[data-journal-report-entries]')->text());

        $crawler = $client->request('GET', '/journal/reports/account/'.$office->getId(), ['year' => self::YEAR, 'period' => 'm2']);
        self::assertCount(0, $crawler->filter('[data-journal-report-entries]'));
    }

    public function testResultTileOpensIncomeLessExpensesOfThePeriod(): void
    {
        $client = $this->clientWithYear();

        $crawler = $client->request('GET', '/journal/reports/result', ['year' => self::YEAR, 'period' => 'q1']);

        self::assertResponseIsSuccessful();
        // The accounts behind it: revenue RPT-Rooms 1,000, expense RPT-Office 100, result 900
        $text = $crawler->filter('body')->text();
        self::assertStringContainsString('RPT-Rooms', $text);
        self::assertStringContainsString('RPT-Office', $text);
        self::assertStringContainsString('1.000,00', $text);
        self::assertStringContainsString('100,00', $text);
        self::assertStringContainsString('900,00', $text);
    }

    public function testRevenueTileOpensTheRevenueAccountsOfThePeriod(): void
    {
        $client = $this->clientWithYear();

        $crawler = $client->request('GET', '/journal/reports/revenue', ['year' => self::YEAR, 'period' => 'q1']);

        self::assertResponseIsSuccessful();
        // The one revenue account with its net amount
        $text = $crawler->filter('body')->text();
        self::assertStringContainsString('RPT-Rooms', $text);
        self::assertStringContainsString('1.000,00', $text);
    }

    public function testVatTileOpensTheBreakdownOfThePeriod(): void
    {
        $client = $this->clientWithYear();

        $crawler = $client->request('GET', '/journal/reports/vat', ['year' => self::YEAR, 'period' => 'q1']);

        self::assertResponseIsSuccessful();
        // Output VAT 70 on net 1,000 at 7 %, input VAT 19 on net 100 at 19 %, 51 payable
        $text = $crawler->filter('body')->text();
        self::assertStringContainsString('1.000,00', $text);
        self::assertStringContainsString('70,00', $text);
        self::assertStringContainsString('19,00', $text);
        self::assertStringContainsString('51,00', $text);
    }

    public function testAccountFormSavesThePrivateMark(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUserWithRoles(['ROLE_CASHJOURNAL']));
        $number = '8'.random_int(100000, 999999);

        $crawler = $client->request('GET', '/journal/settings/accounts/new');
        $form = $crawler->filter('form')->form();
        $form['accounting_account[accountNumber]'] = $number;
        $form['accounting_account[name]'] = 'RPT-Private-Form';
        $form['accounting_account[type]'] = AccountingAccount::TYPE_LIABILITY;
        $form['accounting_account[isPrivateAccount]'] = '1';
        $client->submit($form);

        self::assertResponseRedirects();
        $account = $this->em()->getRepository(AccountingAccount::class)->findOneBy(['accountNumber' => $number]);
        self::assertNotNull($account);
        self::assertTrue($account->isPrivateAccount());
    }

    public function testJournalHeaderLinksToTheReports(): void
    {
        $client = $this->clientWithYear();

        $crawler = $client->request('GET', '/journal/year/'.self::YEAR);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            '/journal/reports?year='.self::YEAR,
            (string) $crawler->filter('[data-journal-reports-link]')->attr('href'),
        );
    }

    /**
     * Signs in a journal user and books, in January of the test year: 1,070.00 room revenue at
     * 7 % and 119.00 office expenses at 19 %, both through the bank. January stays open.
     */
    private function clientWithYear(): KernelBrowser
    {
        $client = static::createClient();
        $client->loginUser($this->createUserWithRoles(['ROLE_CASHJOURNAL']));
        $em = $this->em();

        $em->createQuery('DELETE FROM App\Entity\BookingEntry e WHERE e.bookingBatch IN (SELECT b.id FROM App\Entity\BookingBatch b WHERE b.year = :year)')
            ->setParameter('year', self::YEAR)->execute();
        $em->createQuery('DELETE FROM App\Entity\BookingBatch b WHERE b.year = :year')
            ->setParameter('year', self::YEAR)->execute();

        $bank = $this->account('RPT-Bank', AccountingAccount::TYPE_ASSET);
        $bank->setIsBankAccount(true);
        $rooms = $this->account('RPT-Rooms', AccountingAccount::TYPE_REVENUE);
        $office = $this->account('RPT-Office', AccountingAccount::TYPE_EXPENSE);
        $vat7 = $this->taxRate('7.00');
        $vat19 = $this->taxRate('19.00');

        $batch = new BookingBatch();
        $batch->setYear(self::YEAR);
        $batch->setMonth(1);
        $em->persist($batch);

        $this->entry($batch, 1, '1070.00', $bank, $rooms, $vat7);
        $this->entry($batch, 2, '119.00', $office, $bank, $vat19);
        $em->flush();

        return $client;
    }

    private function reportType(): TemplateType
    {
        $type = $this->em()->getRepository(TemplateType::class)->findOneBy(['name' => JournalReportTemplatePreviewProvider::TYPE]);
        self::assertInstanceOf(TemplateType::class, $type);

        return $type;
    }

    private function reportTemplate(string $name, string $text): Template
    {
        $template = new Template();
        $template->setName($name.' '.bin2hex(random_bytes(3)));
        $template->setTemplateType($this->reportType());
        $template->setText($text);
        $template->setParams('{"format":"A4","orientation":"P","marginLeft":20,"marginRight":15,"marginTop":20,"marginBottom":20,"marginHeader":9,"marginFooter":9}');
        $template->setIsDefault(false);
        $this->em()->persist($template);
        $this->em()->flush();

        return $template;
    }

    private function account(string $name, string $type): AccountingAccount
    {
        $account = new AccountingAccount();
        $account->setAccountNumber('9'.random_int(100000, 999999));
        $account->setName($name);
        $account->setType($type);
        $this->em()->persist($account);

        return $account;
    }

    private function taxRate(string $rate): TaxRate
    {
        $taxRate = new TaxRate();
        $taxRate->setName('RPT '.$rate);
        $taxRate->setRate($rate);
        $this->em()->persist($taxRate);

        return $taxRate;
    }

    private function entry(BookingBatch $batch, int $number, string $amount, AccountingAccount $debit, AccountingAccount $credit, TaxRate $taxRate): void
    {
        $entry = new BookingEntry();
        $entry->setBookingBatch($batch);
        $entry->setDate(new \DateTime(self::YEAR.'-01-15'));
        $entry->setDocumentNumber($number);
        $entry->setAmount($amount);
        $entry->setDebitAccount($debit);
        $entry->setCreditAccount($credit);
        $entry->setTaxRate($taxRate);
        $this->em()->persist($entry);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /** @param list<string> $roleCodes */
    private function createUserWithRoles(array $roleCodes): User
    {
        $container = static::getContainer();
        $em = $this->em();
        $passwordHasher = $container->get(UserPasswordHasherInterface::class);

        $user = new User();
        $user->setUsername('test_'.bin2hex(random_bytes(6)));
        $user->setFirstname('Test');
        $user->setLastname('User');
        $user->setEmail(sprintf('test+%s@example.com', bin2hex(random_bytes(4))));
        $user->setActive(true);
        $user->setPassword($passwordHasher->hashPassword($user, 'ChangeMe123!'));
        $user->setRoleEntities(array_values(array_filter(array_map(
            static fn (string $code): ?Role => $em->getRepository(Role::class)->findOneBy(['role' => $code]),
            $roleCodes,
        ))));

        $em->persist($user);
        $em->flush();

        return $user;
    }
}
