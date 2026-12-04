<?php

namespace App\Services\Insights;

use App\Exceptions\Insights\InsightReadingException;
use App\Models\InsightAudit;
use App\Models\InsightAuditConversation;
use App\Support\Money;

/**
 * Stage 3, the AI half: one call that turns the figures code computed and the
 * findings (each with its conversation and quote) into the written report.
 *
 * The call never sees a transcript. It is told to use only the numbers given
 * and to cite a conversation for every claim; code then drops any citation
 * that is not one of this run's conversations. The numbers on the screen are
 * always the ones code computed — the prose only talks about them.
 */
class AuditReportWriter
{
    public function __construct(
        private readonly InsightAnalyst $analyst,
    ) {}

    /**
     * @return array{report: array<string, mixed>, run: array<string, mixed>}
     */
    public function write(InsightAudit $audit): array
    {
        $tenant = $audit->tenant;
        $setting = $this->analyst->assertReady($tenant);
        $currency = $audit->totals['currency'] ?? $tenant->currency();

        $run = $this->analyst->run($setting, $this->message($audit, $currency), 'audit_report', (int) config('insights.hub.report_timeout', 540), [
            'response_format' => InsightSchemas::auditReport(),
            'effort' => config('insights.hub.report_effort') ?: null,
            'max_tokens' => (int) config('insights.hub.report_max_tokens', 16000),
        ]);
        $answer = InsightAnswers::decode($run['text']) ?? [];

        // A refusal or an answer cut at its limit is not a report. Not retried:
        // the report call is the long, expensive one, and the figures and
        // examples on the page are all code's — the run opens without prose.
        if (in_array($run['stop_reason'], ['refusal', 'max_tokens'], true) && $answer === []) {
            throw InsightReadingException::content($run['stop_reason'] === 'refusal' ? 'refused' : 'answer_cut', 'The report answer was '.$run['stop_reason'].'.');
        }

        $known = array_flip(InsightAuditConversation::where('insight_audit_id', $audit->id)
            ->pluck('conversation_id')->map(fn ($id) => (int) $id)->all());

        $ids = fn ($value) => array_values(array_unique(array_filter(
            array_map(fn ($id) => (int) (is_string($id) ? preg_replace('/\D/', '', $id) : $id), is_array($value) ? $value : []),
            fn ($id) => isset($known[$id]),
        )));

        $items = function ($value, int $max) use ($ids): array {
            $out = [];

            foreach (is_array($value) ? $value : [] as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $text = self::text($row['text'] ?? $row['action'] ?? $row['change'] ?? null, 600);

                if ($text === null) {
                    continue;
                }

                $out[] = [
                    'text' => $text,
                    'why' => self::text($row['why'] ?? null, 600),
                    'conversation_ids' => $ids($row['conversation_ids'] ?? []),
                ];
            }

            return array_slice($out, 0, $max);
        };

        $report = [
            'summary' => array_slice(array_values(array_filter(array_map(
                fn ($line) => self::text($line, 400),
                is_array($answer['summary'] ?? null) ? $answer['summary'] : [$answer['summary'] ?? null],
            ))), 0, 5),
            'lost_sales' => self::text($answer['lost_sales'] ?? null, 2000),
            'recover_now' => self::text($answer['recover_now'] ?? null, 1500),
            'response_time' => self::text($answer['response_time'] ?? null, 2000),
            'ai_agent' => self::text($answer['ai_agent']['text'] ?? $answer['ai_agent'] ?? null, 2000),
            'ai_agent_fixes' => $items($answer['ai_agent']['fixes'] ?? [], 8),
            'human_team' => self::text($answer['human_team'] ?? null, 2000),
            'product_operations' => self::text($answer['product_operations'] ?? null, 1500),
            'top_actions' => $items($answer['top_actions'] ?? [], 5),
        ];

        // A model that answered in prose rather than the shape asked for still
        // said something; keep it rather than an empty page.
        if ($answer === [] && trim($run['text']) !== '') {
            $report['summary'] = [self::text($run['text'], 2000)];
        }

        return ['report' => $report, 'run' => $run];
    }

    private function message(InsightAudit $audit, string $currency): string
    {
        $tz = $audit->timezone;
        $language = ConversationAnalyzer::languageFor($audit->tenant?->market?->default_locale);
        $from = $audit->period_from->copy()->setTimezone($tz)->format('Y-m-d H:i');
        $to = $audit->period_to->copy()->setTimezone($tz)->format('Y-m-d H:i');

        // Money as text the model can quote, never as numbers it might add up.
        $totals = $audit->totals ?? [];
        array_walk_recursive($totals, function (&$value, $key) use ($currency) {
            if (is_int($value) && is_string($key) && str_ends_with($key, '_cents')) {
                $value = Money::format($value, $currency);
            }
        });

        $data = self::fit([
            'response_times' => $audit->metrics,
            'findings' => $totals,
            'run' => [
                'conversations_selected' => $audit->to_read,
                'read_now' => $audit->done,
                'reused' => $audit->reused,
                'not_read' => $audit->failed,
            ],
        ]);

        return <<<MSG
        PERIOD REPORT
        Period: {$from} to {$to} ({$tz}). Response times are in seconds.

        Data (computed by the system):
        {$data}

        Reply with ONE JSON object and nothing else, no code fence:
        {"summary": ["three to five lines with the key numbers"],
         "lost_sales": "how many, estimated value, reasons ranked, the examples",
         "recover_now": "which open leads are still worth a message and why",
         "response_time": "first reply (median and 90th percentile, AI vs human), wait after handoff, unanswered chats, worst hours and weekdays",
         "ai_agent": {"text": "its mistakes ranked, with examples",
                      "fixes": [{"change": "the exact sentence to add to or change in the agent's instructions or knowledge", "why": "", "conversation_ids": [1]}]},
         "human_team": "slow replies, handoffs nobody picked up, missed follow-ups",
         "product_operations": "outages, payment or product problems customers raised — not service mistakes",
         "top_actions": [{"action": "", "why": "the finding that justifies it", "conversation_ids": [1]}]}
        Cite conversations as "conversation 1234" in the text. Use at most five top_actions, ordered by impact.
        Write every text field in {$language}.
        MSG;
    }

    /**
     * The data, small enough for the model to weigh at once: when it is not,
     * the longest lists lose their tail first — the counts always stay, only
     * the number of examples shrinks. (The hub's body limit is 2 MB since Dec
     * 2026; this is about the model's attention, not the request.)
     */
    private static function fit(array $data, int $limit = 200000): string
    {
        $encode = fn (array $value) => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        foreach ([2, 1] as $keep) {
            if (mb_strlen($encode($data)) <= $limit) {
                break;
            }

            foreach (['categories', 'ai_agent', 'human'] as $group) {
                foreach ($data['findings'][$group] ?? [] as $i => $row) {
                    $data['findings'][$group][$i]['examples'] = array_slice($row['examples'] ?? [], 0, $keep);
                }
            }

            foreach (['lost_examples', 'recover_now', 'operations'] as $list) {
                if (isset($data['findings'][$list])) {
                    $data['findings'][$list] = array_slice($data['findings'][$list], 0, $keep * 5);
                }
            }

            foreach (['not_read', 'cut'] as $list) {
                if (isset($data['findings'][$list])) {
                    $data['findings'][$list.'_count'] = count($data['findings'][$list]);
                    $data['findings'][$list] = array_slice($data['findings'][$list], 0, 10);
                }
            }
        }

        return $encode($data);
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
