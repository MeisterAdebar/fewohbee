<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\BookingJournal\ReportPeriod;
use App\Entity\Template;
use App\Entity\AccountingAccount;
use App\Repository\BookingBatchRepository;
use App\Repository\BookingEntryRepository;
use App\Repository\TemplateRepository;
use App\Service\BookingJournal\JournalDashboardService;
use App\Service\BookingJournal\JournalReportService;
use App\Service\TemplatePreview\JournalReportTemplatePreviewProvider;
use App\Service\TemplatesService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Reports of the booking journal. They open with an overview for everyone (key figures, the
 * months as a chart, the largest costs, each cost account opening its entries). Those who want
 * more pick a PDF report, built like the operations reports: a report template, a year and a
 * period, the PDF as a preview and for download. The templates (result, VAT, income and
 * expenses, BWA, trial balance) are editable in the template settings.
 */
#[Route('/journal/reports')]
#[IsGranted('ROLE_CASHJOURNAL')]
final class BookingJournalReportController extends AbstractController
{
    private const SESSION_TEMPLATE = 'journal-report-template-id';

    public function __construct(
        private readonly BookingBatchRepository $batchRepo,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('', name: 'journal.reports', methods: ['GET'])]
    public function index(Request $request, JournalReportService $reportService, JournalDashboardService $dashboardService): Response
    {
        $selection = $this->selection($request, []);

        return $this->render('BookingJournal/dashboard.html.twig', [
            'years' => $this->years(),
            'year' => $selection['year'],
            'periods' => $this->periods($reportService, $request->getLocale()),
            'period' => $selection['period']->key,
            'dashboard' => $dashboardService->build($selection['year'], $selection['period'], $request->getLocale()),
        ]);
    }

    #[Route('/documents', name: 'journal.reports.documents', methods: ['GET'])]
    public function documents(Request $request, JournalReportService $reportService): Response
    {
        $templates = $this->templates();
        $selection = $this->selection($request, $templates);

        return $this->render('BookingJournal/reports.html.twig', [
            'years' => $this->years(),
            'year' => $selection['year'],
            'periods' => $this->periods($reportService, $request->getLocale()),
            'period' => $selection['period']->key,
            'templates' => $templates,
            'templateId' => $selection['template']?->getId(),
        ]);
    }

    /** The entries behind an account of the overview, for the dialog. */
    #[Route('/account/{id}', name: 'journal.reports.account', requirements: ['id' => '\\d+'], methods: ['GET'])]
    public function account(AccountingAccount $account, Request $request, BookingEntryRepository $entryRepo, JournalReportService $reportService): Response
    {
        $selection = $this->selection($request, []);
        $period = $selection['period'];

        return $this->render('BookingJournal/_report_account_entries.html.twig', [
            'account' => $account,
            'periodLabel' => $reportService->periodLabel($period, $selection['year'], $request->getLocale()),
            'entries' => $entryRepo->findByAccountInMonths($selection['year'], (int) $account->getId(), $period->firstMonth, $period->lastMonth),
        ]);
    }

    /** The result behind the figure on the overview, income less expenses, for the dialog. */
    #[Route('/result', name: 'journal.reports.result', methods: ['GET'])]
    public function result(Request $request, JournalReportService $reportService): Response
    {
        $selection = $this->selection($request, []);

        return $this->render('BookingJournal/_report_result_breakdown.html.twig', [
            'periodLabel' => $reportService->periodLabel($selection['period'], $selection['year'], $request->getLocale()),
            'result' => $reportService->resultBreakdown($selection['year'], $selection['period']),
        ]);
    }

    /** The revenue behind the figure on the overview, broken down per account, for the dialog. */
    #[Route('/revenue', name: 'journal.reports.revenue', methods: ['GET'])]
    public function revenue(Request $request, JournalReportService $reportService): Response
    {
        $selection = $this->selection($request, []);

        return $this->render('BookingJournal/_report_revenue_breakdown.html.twig', [
            'periodLabel' => $reportService->periodLabel($selection['period'], $selection['year'], $request->getLocale()),
            'revenue' => $reportService->revenueBreakdown($selection['year'], $selection['period']),
        ]);
    }

    /** The VAT behind the figure on the overview, broken down per tax rate, for the dialog. */
    #[Route('/vat', name: 'journal.reports.vat', methods: ['GET'])]
    public function vat(Request $request, JournalReportService $reportService): Response
    {
        $selection = $this->selection($request, []);

        return $this->render('BookingJournal/_report_vat_breakdown.html.twig', [
            'periodLabel' => $reportService->periodLabel($selection['period'], $selection['year'], $request->getLocale()),
            'vat' => $reportService->vatBreakdown($selection['year'], $selection['period'], $request->getLocale()),
        ]);
    }

    #[Route('/preview', name: 'journal.reports.preview', methods: ['GET'])]
    public function preview(Request $request): Response
    {
        $templates = $this->templates();
        $selection = $this->selection($request, $templates);
        if (null === $selection['template']) {
            return $this->render('Operations/Reports/_preview.html.twig', [
                'previewUrl' => null,
                'message' => 'accounting.reports.template_missing',
            ]);
        }

        return $this->render('Operations/Reports/_preview.html.twig', [
            'previewUrl' => $this->generateUrl('journal.reports.pdf', $this->query($selection) + ['preview' => 1]),
            'message' => null,
        ]);
    }

    #[Route('/pdf', name: 'journal.reports.pdf', methods: ['GET'])]
    public function pdf(Request $request, TemplatesService $templatesService): Response
    {
        $templates = $this->templates();
        $selection = $this->selection($request, $templates);
        $template = $selection['template'];
        if (null === $template) {
            $this->addFlash('warning', 'accounting.reports.template_missing');

            return $this->redirectToRoute('journal.reports.documents');
        }
        $request->getSession()->set(self::SESSION_TEMPLATE, $template->getId());

        $html = $templatesService->renderTemplate((int) $template->getId(), [
            'year' => $selection['year'],
            'period' => $selection['period']->key,
            'locale' => $request->getLocale(),
        ]);
        $name = sprintf('%s-%d-%s', $this->fileName($template), $selection['year'], $selection['period']->key);
        $pdf = $templatesService->getPDFOutput($html, $name, $template);

        return new Response($pdf, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(
                $request->query->getBoolean('preview') ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT,
                $name.'.pdf',
            ),
        ]);
    }

    /**
     * Year, period and template of the request. An unknown year falls back to the newest year
     * with entries, an unknown template to the one used last, then to the default template.
     *
     * @param list<Template> $templates
     *
     * @return array{year: int, period: ReportPeriod, template: Template|null}
     */
    private function selection(Request $request, array $templates): array
    {
        $years = $this->years();
        $year = $request->query->getInt('year');
        if (!in_array($year, $years, true)) {
            $year = $years[0] ?? (int) date('Y');
        }

        $byId = [];
        foreach ($templates as $template) {
            $byId[(int) $template->getId()] = $template;
        }
        $templateId = $request->query->getInt('templateId', (int) $request->getSession()->get(self::SESSION_TEMPLATE, 0));
        $template = $byId[$templateId] ?? null;
        if (null === $template) {
            $defaults = array_filter($templates, static fn (Template $t): bool => (bool) $t->getIsDefault());
            $template = reset($defaults) ?: ($templates[0] ?? null);
        }

        return [
            'year' => $year,
            'period' => ReportPeriod::fromKey($request->query->getString('period', ReportPeriod::YEAR)),
            'template' => $template,
        ];
    }

    /**
     * @param array{year: int, period: ReportPeriod, template: Template|null} $selection
     *
     * @return array<string, int|string>
     */
    private function query(array $selection): array
    {
        return [
            'year' => $selection['year'],
            'period' => $selection['period']->key,
            'templateId' => (int) $selection['template']?->getId(),
        ];
    }

    /**
     * The periods of the select, grouped by kind.
     *
     * @return array<string, array<string, string>>
     */
    private function periods(JournalReportService $reportService, string $locale): array
    {
        $periods = [];
        foreach (ReportPeriod::all() as $period) {
            $periods[$period->kind()][$period->key] = $reportService->periodLabel($period, null, $locale);
        }

        return $periods;
    }

    /** @return list<Template> the report templates, without language variants */
    private function templates(): array
    {
        /** @var TemplateRepository $repository */
        $repository = $this->em->getRepository(Template::class);

        return array_values($repository->loadByTypeName([JournalReportTemplatePreviewProvider::TYPE], false));
    }

    /** @return list<int> years with entries, newest first */
    private function years(): array
    {
        return array_map(static fn (array $y): int => (int) $y['year'], $this->batchRepo->getAvailableYears());
    }

    /** The template name as a file name: letters, digits and dashes only. */
    private function fileName(Template $template): string
    {
        $slug = trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', (string) iconv('UTF-8', 'ASCII//TRANSLIT', (string) $template->getName())), '-');

        return '' !== $slug ? $slug : 'Report';
    }
}
