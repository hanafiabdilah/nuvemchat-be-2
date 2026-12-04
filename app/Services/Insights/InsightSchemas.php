<?php

namespace App\Services\Insights;

use App\Enums\Insights\Confidence;
use App\Enums\Insights\ConversationType;
use App\Enums\Insights\IssueCategory;
use App\Enums\Insights\IssueCause;
use App\Enums\Insights\LostReason;
use App\Enums\Insights\Outcome;
use App\Enums\Insights\Sentiment;
use App\Enums\Insights\ServiceArea;
use App\Enums\Insights\Severity;
use App\Enums\Insights\ValueSource;

/**
 * The shapes the analyst answers in, sent to the hub as `responseFormat` so the
 * provider's native structured output enforces them (Anthropic
 * `output_config.format`, OpenAI `response_format` with `strict`).
 *
 * The enum values come from the same PHP enums InsightAnswers cleans against,
 * so the schema and the cleaning can never disagree on a word. The prompts
 * still describe the shape in prose: when a provider refuses the schema, the
 * run is retried without it and the prose is what keeps the answer usable.
 *
 * Strict mode rules, kept on purpose: every property is required (an optional
 * one is written as nullable), every object has additionalProperties false,
 * and no keywords beyond type / enum / items / properties / anyOf — the
 * subset both providers accept.
 */
class InsightSchemas
{
    /** @return array<string, mixed> */
    public static function review(): array
    {
        return self::format('conversation_review', self::object([
            'customer_intent' => ['type' => 'string'],
            'conversation_type' => self::enum(ConversationType::class),
            'outcome' => self::enum(Outcome::class),
            'lost_reason' => self::enum(LostReason::class),
            'estimated_value' => ['type' => 'number'],
            'value_source' => self::enum(ValueSource::class),
            'resolved' => ['type' => 'boolean'],
            'customer_asked_for_human' => ['type' => 'boolean'],
            'handoff_done' => ['type' => 'boolean'],
            'issues' => self::list(self::object([
                'category' => self::enum(IssueCategory::class),
                'caused_by' => self::enum(IssueCause::class),
                'severity' => self::enum(Severity::class),
                'message_ids' => self::list(['type' => 'string']),
                'quote' => ['type' => 'string'],
                'what_should_have_happened' => ['type' => 'string'],
            ])),
            'suggested_follow_up' => ['type' => 'string'],
            'sentiment_at_end' => self::enum(Sentiment::class),
            'summary' => ['type' => 'string'],
            'confidence' => self::enum(Confidence::class),
            'attendants' => self::list(self::object([
                'user_id' => ['type' => 'integer'],
                'score' => ['type' => 'integer'],
                'strengths' => self::list(self::enum(ServiceArea::class)),
                'improvements' => self::list(self::object([
                    'area' => self::enum(ServiceArea::class),
                    'tip' => ['type' => 'string'],
                    'message_id' => ['type' => 'string'],
                ])),
            ])),
            'customer' => self::object([
                'tone' => self::nullable(['type' => 'string', 'enum' => ['formal', 'informal', 'neutral']]),
                'detail' => self::nullable(['type' => 'string', 'enum' => ['brief', 'detailed']]),
                'interests' => self::list(['type' => 'string']),
                'objections' => self::list(['type' => 'string']),
                'notes' => ['type' => 'string'],
            ]),
        ]));
    }

    /** The period report of an "Analisar agora" run. @return array<string, mixed> */
    public static function auditReport(): array
    {
        $cited = fn (string $text) => self::list(self::object([
            $text => ['type' => 'string'],
            'why' => ['type' => 'string'],
            'conversation_ids' => self::list(['type' => 'integer']),
        ]));

        return self::format('period_report', self::object([
            'summary' => self::list(['type' => 'string']),
            'lost_sales' => ['type' => 'string'],
            'recover_now' => ['type' => 'string'],
            'response_time' => ['type' => 'string'],
            'ai_agent' => self::object([
                'text' => ['type' => 'string'],
                'fixes' => $cited('change'),
            ]),
            'human_team' => ['type' => 'string'],
            'product_operations' => ['type' => 'string'],
            'top_actions' => $cited('action'),
        ]));
    }

    /** The summary card of the Continuous tab. @return array<string, mixed> */
    public static function summary(): array
    {
        return self::format('insights_summary', self::object([
            'headline' => ['type' => 'string'],
            'overview' => ['type' => 'string'],
            'sales' => self::list(['type' => 'string']),
            'agents' => self::list(self::object([
                'user_id' => ['type' => 'integer'],
                'summary' => ['type' => 'string'],
                'tips' => self::list(['type' => 'string']),
            ])),
            'next_steps' => self::list(['type' => 'string']),
        ]));
    }

    /** @return array<string, mixed> */
    private static function format(string $name, array $schema): array
    {
        return ['type' => 'json_schema', 'name' => $name, 'strict' => true, 'schema' => $schema];
    }

    /** @param  array<string, array<string, mixed>>  $properties */
    private static function object(array $properties): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => array_keys($properties),
            'properties' => $properties,
        ];
    }

    private static function list(array $items): array
    {
        return ['type' => 'array', 'items' => $items];
    }

    /** @param  class-string<\BackedEnum>  $enum */
    private static function enum(string $enum): array
    {
        return ['type' => 'string', 'enum' => array_map(fn ($case) => $case->value, $enum::cases())];
    }

    private static function nullable(array $schema): array
    {
        return ['anyOf' => [$schema, ['type' => 'null']]];
    }
}
