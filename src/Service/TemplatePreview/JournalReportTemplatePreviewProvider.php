<?php

declare(strict_types=1);

/*
 * This file is part of the guesthouse administration package.
 *
 * (c) Alexander Elchlepp <info@fewohbee.de>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Service\TemplatePreview;

use App\Dto\BookingJournal\ReportPeriod;
use App\Entity\Template;
use App\Interfaces\ITemplatePreviewProvider;
use App\Repository\BookingBatchRepository;
use App\Service\BookingJournal\AccountingSettingsService;
use App\Service\BookingJournal\JournalReportService;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Report templates of the booking journal (result, VAT, income and expenses). A template gets
 * the figures of one year and period as the plain array "report"; see
 * JournalReportService::buildTemplatePayload() for its shape.
 */
final class JournalReportTemplatePreviewProvider implements ITemplatePreviewProvider
{
    public const TYPE = 'TEMPLATE_JOURNAL_REPORT_PDF';

    public function __construct(
        private readonly JournalReportService $reportService,
        private readonly BookingBatchRepository $batchRepo,
        private readonly RequestStack $requestStack,
        private readonly AccountingSettingsService $settingsService,
    ) {
    }

    public function supportsPreview(Template $template): bool
    {
        return self::TYPE === $template->getTemplateType()?->getName();
    }

    public function getPreviewContextDefinition(): array
    {
        return [
            [
                'name' => 'year',
                'type' => 'text',
                'label' => 'templates.preview.journal_report.year',
            ],
            [
                'name' => 'period',
                'type' => 'text',
                'label' => 'templates.preview.journal_report.period',
                'placeholder' => 'templates.preview.journal_report.period.placeholder',
                'help' => 'templates.preview.journal_report.period.help',
            ],
        ];
    }

    public function buildSampleContext(): array
    {
        $years = $this->batchRepo->getAvailableYears();

        return [
            'year' => (string) ($years[0]['year'] ?? date('Y')),
            'period' => ReportPeriod::YEAR,
        ];
    }

    public function buildPreviewRenderParams(Template $template, array $ctx): array
    {
        $ctx += $this->buildSampleContext();

        return $this->buildRenderParams($template, $ctx);
    }

    /**
     * @param mixed $input array with "year", "period" (a ReportPeriod key) and optionally "locale"
     */
    public function buildRenderParams(Template $template, mixed $input): array
    {
        if (!is_array($input)) {
            return [];
        }

        $year = is_numeric($input['year'] ?? null) ? (int) $input['year'] : (int) date('Y');
        $period = ReportPeriod::fromKey(is_string($input['period'] ?? null) ? trim($input['period']) : null);
        $locale = is_string($input['locale'] ?? null) && '' !== $input['locale']
            ? $input['locale']
            : ($this->requestStack->getCurrentRequest()?->getLocale() ?? \Locale::getDefault());

        return ['report' => $this->reportService->buildTemplatePayload($year, $period, $locale, $this->settingsService->getActivePreset())];
    }

    public function getRenderParamsSchema(): array
    {
        return [
            'report' => ['type' => 'array'],
        ];
    }

    public function getAvailableSnippets(): array
    {
        return [
            [
                'id' => 'journal_report.header_footer',
                'label' => 'templates.editor.journal_report.header_footer',
                'description' => 'templates.editor.journal_report.header_footer.desc',
                'group' => 'Journal',
                'complexity' => 'easy',
                'content' => '<div class="header"><div style="text-align: center; color: #666; font-size: 11px;">[[ report.meta.periodLabel ]] | [[ report.meta.generatedAt ]]</div></div><div class="footer"><div style="text-align: right; font-size: 11px; color: #666;">{PAGENO} / {nbpg}</div></div>',
            ],
            [
                'id' => 'journal_report.result',
                'label' => 'templates.editor.journal_report.result',
                'description' => 'templates.editor.journal_report.result.desc',
                'group' => 'Journal',
                'complexity' => 'easy',
                'content' => '<table style="width: 100%; border-collapse: collapse;"><tr><th style="text-align: left;">{{ \'accounting.reports.account\'|trans }}</th><th style="text-align: right;">[[ report.meta.periodName ]]</th></tr><tr data-repeat="report.result.revenue" data-repeat-as="row"><td>[[ row.label ]]</td><td style="text-align: right;">[[ row.period|number_format(2, \',\', \'.\') ]]</td></tr><tr data-repeat="report.result.expense" data-repeat-as="row"><td>[[ row.label ]]</td><td style="text-align: right;">-[[ row.period|number_format(2, \',\', \'.\') ]]</td></tr><tr><th style="text-align: left;">{{ \'accounting.reports.result.total\'|trans }}</th><th style="text-align: right;">[[ report.result.totals.result.period|number_format(2, \',\', \'.\') ]]</th></tr></table>',
            ],
            [
                'id' => 'journal_report.vat',
                'label' => 'templates.editor.journal_report.vat',
                'description' => 'templates.editor.journal_report.vat.desc',
                'group' => 'Journal',
                'complexity' => 'easy',
                'content' => '<table style="width: 100%; border-collapse: collapse;"><tr><th style="text-align: left;">{{ \'accounting.reports.vat.rate\'|trans }}</th><th style="text-align: right;">{{ \'accounting.reports.vat.base\'|trans }}</th><th style="text-align: right;">{{ \'accounting.reports.vat.tax\'|trans }}</th></tr><tr data-repeat="report.vat.output" data-repeat-as="line"><td>[[ line.label ]]</td><td style="text-align: right;">[[ line.base|number_format(2, \',\', \'.\') ]]</td><td style="text-align: right;">[[ line.tax|number_format(2, \',\', \'.\') ]]</td></tr></table><p>{{ \'accounting.reports.vat.balance\'|trans }}: [[ report.vat.balance|number_format(2, \',\', \'.\') ]]</p>',
            ],
            [
                'id' => 'journal_report.months',
                'label' => 'templates.editor.journal_report.months',
                'description' => 'templates.editor.journal_report.months.desc',
                'group' => 'Journal',
                'complexity' => 'easy',
                'content' => '<table style="width: 100%; border-collapse: collapse;"><tr><th style="text-align: left;">{{ \'accounting.reports.month\'|trans }}</th><th style="text-align: right;">{{ \'accounting.reports.revenue\'|trans }}</th><th style="text-align: right;">{{ \'accounting.reports.expense\'|trans }}</th><th style="text-align: right;">{{ \'accounting.reports.result.total\'|trans }}</th></tr><tr data-repeat="report.months" data-repeat-as="month"><td>[[ month.label ]]</td><td style="text-align: right;">[[ month.revenue|number_format(2, \',\', \'.\') ]]</td><td style="text-align: right;">[[ month.expense|number_format(2, \',\', \'.\') ]]</td><td style="text-align: right;">[[ month.result|number_format(2, \',\', \'.\') ]]</td></tr></table>',
            ],
            [
                'id' => 'pdf.header',
                'label' => 'templates.preview.snippet.pdf_header',
                'description' => 'templates.preview.snippet.pdf_header.desc',
                'group' => 'PDF',
                'complexity' => 'simple',
                'content' => '<div class="header"><p>Header</p></div>',
            ],
            [
                'id' => 'pdf.footer',
                'label' => 'templates.preview.snippet.pdf_footer',
                'description' => 'templates.editor.footer.desc',
                'group' => 'PDF',
                'complexity' => 'simple',
                'content' => '<div class="footer"><p>Footer</p></div>',
            ],
        ];
    }
}
