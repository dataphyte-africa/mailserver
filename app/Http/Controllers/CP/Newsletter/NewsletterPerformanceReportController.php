<?php

namespace App\Http\Controllers\CP\Newsletter;

use App\Contracts\Analytics\AnalyticsReaderInterface;
use App\Models\Organisation;
use App\Models\Product;
use App\Services\Platform\CpOperatorScope;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class NewsletterPerformanceReportController
{
    private const CAMPAIGN_LABELS = [
        'campaigns' => 'Campaigns',
        'recipient_rows' => 'Recipient rows',
        'queued' => 'Queued',
        'skipped' => 'Skipped',
        'sent_status' => 'Sent status',
        'delivered' => 'Delivered',
        'opened' => 'Opened',
        'clicked' => 'Clicked',
        'bounced' => 'Bounced',
        'failed' => 'Failed',
        'complained' => 'Complained',
        'delivery_rate' => 'Delivery rate (%)',
        'open_rate' => 'Open rate (%)',
        'click_to_open_rate' => 'Click-to-open rate (%)',
    ];

    public function __invoke(Request $request, CpOperatorScope $scope, AnalyticsReaderInterface $reader): View|StreamedResponse
    {
        $filters = $request->validate([
            'scope' => ['sometimes', 'required', 'string', 'regex:/^(organisation|product):[1-9][0-9]*$/D'],
            'from' => ['required_with:to', 'date_format:Y-m-d'],
            'to' => ['required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
            'format' => ['sometimes', 'in:csv'],
        ]);
        $operator = $request->user();
        $organisations = Organisation::whereKey($scope->organisationIds($operator))->where('status', 'active')
            ->orderBy('name')->get(['id', 'name'])->keyBy('id');
        $products = Product::whereKey($scope->productIds($operator))->whereIn('organisation_id', $organisations->keys())
            ->orderBy('name')->get(['id', 'organisation_id', 'name'])->keyBy('id');
        if ($organisations->isEmpty() && $filters === []) {
            return view('newsletter.cp.analytics.performance', compact('organisations'));
        }

        $selection = $filters['scope'] ?? 'organisation:'.$organisations->keys()->first();
        [$type, $id] = explode(':', $selection);
        $product = $type === 'product' ? $products->get($id) : null;
        $organisation = $organisations->get($type === 'product' ? $product?->organisation_id : $id);
        abort_unless($organisation, 403);

        $timezone = config('app.timezone');
        $today = CarbonImmutable::today($timezone);
        $from = isset($filters['from']) ? CarbonImmutable::parse($filters['from'], $timezone) : $today->subDays(29);
        $to = isset($filters['to']) ? CarbonImmutable::parse($filters['to'], $timezone) : $today;
        $campaign = $reader->campaignPerformance($operator, $organisation->id, $product?->id, $from, $to->addDay());
        $growth = $reader->audienceGrowth($operator, $organisation->id, $product?->id);
        $from = $from->toDateString();
        $to = $to->toDateString();
        $asOf = $today->toDateString();

        if (isset($filters['format'])) {
            return response()->streamDownload(function () use ($organisation, $product, $from, $to, $timezone, $campaign, $growth, $asOf) {
                $file = fopen('php://output', 'w');
                fputcsv($file, ['organisation_id', 'product_id', 'timezone', 'section', 'metric', 'period', 'value'], ',', '"', '');
                $write = static fn ($section, $metric, $period, $value) => fputcsv($file, [
                    $organisation->id, $product?->id, $timezone, $section, $metric, $period, $value,
                ], ',', '"', '');
                foreach (self::CAMPAIGN_LABELS as $key => $label) {
                    $write('Campaign', $label, "$from through $to", $campaign[$key]);
                }
                $write('Audience', 'Ever joined', $asOf, $growth['joined']);
                $write('Audience', 'Currently eligible', $asOf, $growth['current']);
                foreach ($growth['months'] as $month) {
                    $write('Audience', 'New joiners', $month['label'], $month['new']);
                    $write('Audience', 'Cumulative joined', $month['label'], $month['total_joined']);
                }
                fclose($file);
            }, "newsletter-$type-$id-$from-$to.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        $products = $products->groupBy('organisation_id');

        return view('newsletter.cp.analytics.performance', compact(
            'organisations', 'products', 'organisation', 'product', 'selection', 'from', 'to', 'timezone', 'asOf', 'campaign', 'growth',
        ) + ['labels' => self::CAMPAIGN_LABELS]);
    }
}
