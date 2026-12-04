<?php

namespace App\Services\Insights;

use App\Models\InsightReport;
use App\Models\User;
use App\Services\Statistics\StatsScope;
use App\Support\Money;

/**
 * The written summary of a period: the analyst is handed the figures the
 * database already computed, plus a sample of the tips and lost-sale notes it
 * wrote conversation by conversation, and turns them into a few paragraphs a
 * manager reads in a minute.
 *
 * It is told the numbers and asked not to compute new ones — a summary that
 * invents a total is worse than no summary. The figures shown on the page are
 * always the SQL ones; the summary only talks about them.
 */
class InsightSummaryWriter
{
    private const SAMPLE_TIPS = 12;

    private const SAMPLE_LOST = 10;

    public function __construct(
        private readonly InsightAnalyst $analyst,
    ) {}

    public function write(User $user, StatsScope $scope, InsightReports $reports, string $locale): InsightReport
    {
        $tenant = $user->tenant;
        $setting = $this->analyst->assertReady($tenant);
        $overview = $reports->overview();
        $currency = $overview['currency'];

        $run = $this->analyst->run(
            $setting,
            $this->prompt($overview, $reports, $currency, $locale),
            'report_summary',
            120,
            [
                'response_format' => InsightSchemas::summary(),
                'effort' => config('insights.hub.summary_effort') ?: null,
                'max_tokens' => (int) config('insights.hub.summary_max_tokens', 6000),
            ],
        );

        $answer = InsightAnswers::decode($run['text']) ?? [];
        $agentIds = array_column($overview['agents'], 'user_id');

        $content = [
            'headline' => self::text($answer['headline'] ?? null, 200),
            'overview' => self::text($answer['overview'] ?? null, 1500),
            'sales' => self::list($answer['sales'] ?? [], 5, 400),
            'agents' => collect(is_array($answer['agents'] ?? null) ? $answer['agents'] : [])
                ->filter(fn ($row) => is_array($row) && in_array((int) ($row['user_id'] ?? 0), $agentIds, true))
                ->unique(fn ($row) => (int) $row['user_id'])
                ->map(fn ($row) => [
                    'user_id' => (int) $row['user_id'],
                    'summary' => self::text($row['summary'] ?? null, 600),
                    'tips' => self::list($row['tips'] ?? [], 4, 300),
                ])
                ->values()
                ->all(),
            'next_steps' => self::list($answer['next_steps'] ?? [], 5, 300),
        ];

        // A run that came back as prose rather than the shape asked for still
        // said something; keep it rather than an empty card.
        if ($content['overview'] === null && $answer === []) {
            $content['overview'] = self::text($run['text'], 1500);
        }

        return InsightReport::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'period_from' => $scope->from->copy()->setTimezone($scope->timezone)->toDateString(),
            'period_to' => $scope->to->copy()->setTimezone($scope->timezone)->toDateString(),
            'filters' => array_filter([
                'connection_ids' => $scope->connectionIds,
                'agent_ids' => $scope->agentIds,
                'timezone' => $scope->timezone,
            ]),
            'locale' => $locale,
            'content' => $content,
            'hub_run_id' => $run['hub_run_id'],
            'cost_usd' => $run['cost_usd'],
        ]);
    }

    /** @param  array<string, mixed>  $overview */
    private function prompt(array $overview, InsightReports $reports, string $currency, string $locale): string
    {
        $money = fn (int $cents) => Money::format($cents, $currency);
        $t = $overview['totals'];

        $figures = [
            "Conversations analysed: {$t['analyzed']}",
            "Sales opportunities: {$t['opportunities']} (won {$t['won']}, lost {$t['lost']}, still open {$t['open']})",
            'Conversion rate: '.($t['conversion_rate'] !== null ? $t['conversion_rate'].'%' : 'n/a'),
            'Payments confirmed by the platform: '.$money($t['recorded_sales_cents']),
            'Estimated value of lost sales: '.$money($t['lost_value_cents']),
            'Estimated value of sales still open: '.$money($t['open_value_cents']),
        ];

        foreach ($overview['lost_reasons'] as $reason) {
            $figures[] = "Lost because of {$reason['reason']}: {$reason['count']} (".$money($reason['value_cents']).')';
        }

        $agents = [];

        foreach ($overview['agents'] as $agent) {
            $improve = implode(', ', array_map(fn ($a) => "{$a['area']} ×{$a['count']}", $agent['improvements']));
            $strong = implode(', ', array_map(fn ($a) => "{$a['area']} ×{$a['count']}", $agent['strengths']));

            $agents[] = "- {$agent['name']} (id {$agent['user_id']}): {$agent['conversations']} conversations, "
                .'average score '.($agent['avg_score'] ?? 'n/a').'/5, '
                ."{$agent['won']} won / {$agent['lost']} lost of {$agent['opportunities']} opportunities. "
                ."Strong at: {$strong}. Needs work on: {$improve}.";

            foreach (array_slice($reports->agent($agent['user_id'])['reviews'], 0, 3) as $review) {
                foreach ($review['improvements'] as $tip) {
                    $agents[] = "    tip given ({$tip['area']}): {$tip['tip']}";
                }
            }

            if (count($agents) > self::SAMPLE_TIPS * 3) {
                break;
            }
        }

        $lost = array_map(
            fn ($row) => '- '.($row['lost_reason'] ?? 'other').': '.($row['lost_reason_detail'] ?? $row['summary'] ?? ''),
            array_slice($reports->opportunities('lost', 1, self::SAMPLE_LOST)['data'], 0, self::SAMPLE_LOST),
        );

        $language = ConversationAnalyzer::languageFor($locale);
        $figures = implode("\n", $figures);
        $agents = $agents === [] ? 'No attendant reviews in this period.' : implode("\n", $agents);
        $lost = $lost === [] ? 'None.' : implode("\n", $lost);

        return <<<PROMPT
        [Automated report request. This is not a message from a customer and needs no conversational reply.]

        Write the summary of a period of customer conversations for the business manager.

        Figures (computed by the system — quote them, never compute or invent other numbers):
        {$figures}

        Attendants:
        {$agents}

        Examples of lost sales:
        {$lost}

        Reply with ONE JSON object and nothing else:

        {"headline": "", "overview": "", "sales": [""], "agents": [{"user_id": 5, "summary": "", "tips": [""]}], "next_steps": [""]}

        - "headline": one sentence on the most important thing in this period.
        - "overview": one short paragraph.
        - "sales": up to 4 observations on where sales were won and lost, and why.
        - "agents": one entry per attendant listed above (use their id), with a fair two-sentence summary and up to 3
          practical tips. Coaching, not ranking: name what they do well too.
        - "next_steps": up to 4 concrete actions for the manager.
        - Write every sentence in {$language}.
        PROMPT;
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    /** @return list<string> */
    private static function list(mixed $value, int $max, int $chars): array
    {
        $out = [];

        foreach (is_array($value) ? $value : [] as $item) {
            $item = self::text($item, $chars);

            if ($item !== null) {
                $out[] = $item;
            }
        }

        return array_slice($out, 0, $max);
    }
}
