import { Controller } from '@hotwired/stimulus';
import Chart from 'chart.js/auto';

/* stimulusFetch: 'lazy' */

/**
 * Overview of the journal reports: a new year or period reloads the page, the chart shows
 * revenue and expenses per month as bars and the year before as dashed lines in the same hues.
 */
export default class extends Controller {
    static targets = ['form', 'chart'];

    static values = {
        chart: Object,
        labels: Object,
    };

    connect() {
        if (document.documentElement.hasAttribute('data-turbo-preview') || !this.hasChartTarget) {
            return;
        }
        this.draw();
    }

    disconnect() {
        Chart.getChart(this.chartTarget)?.destroy();
    }

    submit() {
        this.formTarget.requestSubmit();
    }

    draw() {
        const data = this.chartValue;
        // The hues of the statistics, so revenue looks alike everywhere
        const dark = document.documentElement.getAttribute('data-bs-theme') === 'dark';
        const revenueColor = dark ? '#3987e5' : '#2a78d6';
        const expenseColor = dark ? '#d95926' : '#eb6834';
        const labels = this.labelsValue;

        const datasets = [
            { type: 'bar', label: labels.revenue, data: data.revenue, backgroundColor: revenueColor, borderRadius: 3, order: 2 },
            { type: 'bar', label: labels.expense, data: data.expense, backgroundColor: expenseColor, borderRadius: 3, order: 2 },
        ];
        if (data.previousRevenue) {
            datasets.push(
                { type: 'line', label: labels.previousRevenue, data: data.previousRevenue, borderColor: revenueColor, borderDash: [5, 4], borderWidth: 2, pointRadius: 0, tension: 0.3, spanGaps: true, order: 1 },
                { type: 'line', label: labels.previousExpense, data: data.previousExpense, borderColor: expenseColor, borderDash: [5, 4], borderWidth: 2, pointRadius: 0, tension: 0.3, spanGaps: true, order: 1 },
            );
        }

        const money = new Intl.NumberFormat(document.documentElement.lang || undefined, { style: 'currency', currency: 'EUR' });
        Chart.getChart(this.chartTarget)?.destroy();
        new Chart(this.chartTarget, {
            data: { labels: data.labels, datasets },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: { position: 'bottom' },
                    tooltip: { callbacks: { label: (item) => `${item.dataset.label}: ${money.format(item.parsed.y ?? 0)}` } },
                },
                scales: { y: { beginAtZero: true, ticks: { callback: (value) => money.format(value) } } },
            },
        });
    }
}
