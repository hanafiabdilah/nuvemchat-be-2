<?php

namespace App\Services\Insights;

use App\Enums\Insights\Intent;
use App\Enums\Insights\LostReason;
use App\Enums\Insights\Outcome;
use App\Enums\Insights\ServiceArea;
use App\Services\Flow\PaymentNodes;

/**
 * Turns what the analyst wrote into values the reports may count.
 *
 * Nothing is taken on trust. Codes must be on the closed lists, reviews may
 * only name attendants who wrote in the thread, evidence must point at a
 * message the transcript contains, and every free sentence is clipped to what
 * a card can hold. An answer that fails a check loses that field, not the
 * whole reading.
 */
class InsightAnswers
{
    /** The outermost JSON object in what the model wrote, or null. */
    public static function decode(string $raw): ?array
    {
        $text = trim($raw);

        if (preg_match('/```(?:json)?\s*(.+?)```/s', $text, $matches)) {
            $text = trim($matches[1]);
        }

        $start = strpos($text, '{');
        $end = strrpos($text, '}');

        if ($start === false || $end === false || $end <= $start) {
            return null;
        }

        $decoded = json_decode(substr($text, $start, $end - $start + 1), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<string, mixed>  $answer
     * @return array{
     *     intent: Intent, outcome: Outcome, estimated_value_cents: ?int,
     *     lost_reason: ?LostReason, lost_reason_detail: ?string, summary: ?string,
     *     agents: list<array{user_id: int, score: ?int, strengths: list<string>, improvements: list<array{area: string, tip: string, message_id: ?int}>, evidence: list<array{message_id: int, quote: string}>}>,
     *     customer: array{tone: ?string, detail: ?string, interests: list<string>, objections: list<string>, notes: ?string}
     * }
     */
    public static function clean(array $answer, ConversationTranscript $transcript): array
    {
        $intent = Intent::tryFrom((string) ($answer['intent'] ?? '')) ?? Intent::Other;
        $outcome = Outcome::tryFrom((string) ($answer['outcome'] ?? '')) ?? Outcome::None;

        // An outcome only means something for a sale, and a sale needs an outcome.
        if ($intent !== Intent::Purchase) {
            $outcome = Outcome::None;
        } elseif ($outcome === Outcome::None) {
            $outcome = Outcome::Open;
        }

        $messageIds = array_flip($transcript->messageIds);
        $agents = [];

        foreach (is_array($answer['agents'] ?? null) ? $answer['agents'] : [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $userId = (int) ($row['user_id'] ?? 0);

            if (! isset($transcript->agents[$userId]) || isset($agents[$userId])) {
                continue;
            }

            $score = is_numeric($row['score'] ?? null) ? (int) round((float) $row['score']) : null;

            $agents[$userId] = [
                'user_id' => $userId,
                'score' => $score === null ? null : max(1, min(5, $score)),
                'strengths' => self::areas($row['strengths'] ?? []),
                'improvements' => self::improvements($row['improvements'] ?? [], $messageIds),
                'evidence' => self::evidence($row['evidence'] ?? [], $messageIds),
            ];
        }

        $customer = is_array($answer['customer'] ?? null) ? $answer['customer'] : [];

        return [
            'intent' => $intent,
            'outcome' => $outcome,
            'estimated_value_cents' => self::amount($answer['estimated_value'] ?? null),
            'lost_reason' => $outcome === Outcome::Lost
                ? (LostReason::tryFrom((string) ($answer['lost_reason'] ?? '')) ?? LostReason::Other)
                : null,
            'lost_reason_detail' => self::text($answer['lost_reason_detail'] ?? null, 500),
            'summary' => self::text($answer['summary'] ?? null, 800),
            'agents' => array_values($agents),
            'customer' => [
                'tone' => in_array($customer['tone'] ?? null, ['formal', 'informal', 'neutral'], true) ? $customer['tone'] : null,
                'detail' => in_array($customer['detail'] ?? null, ['brief', 'detailed'], true) ? $customer['detail'] : null,
                'interests' => self::list($customer['interests'] ?? [], 5, 80),
                'objections' => self::list($customer['objections'] ?? [], 5, 120),
                'notes' => self::text($customer['notes'] ?? null, 300),
            ],
        ];
    }

    /** @return list<string> */
    private static function areas(mixed $value): array
    {
        $out = [];

        foreach (is_array($value) ? $value : [] as $area) {
            $area = ServiceArea::tryFrom((string) $area)?->value;

            if ($area !== null && ! in_array($area, $out, true)) {
                $out[] = $area;
            }
        }

        return array_slice($out, 0, 3);
    }

    /**
     * @param  array<int, int>  $messageIds
     * @return list<array{area: string, tip: string, message_id: ?int}>
     */
    private static function improvements(mixed $value, array $messageIds): array
    {
        $out = [];

        foreach (is_array($value) ? $value : [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $area = ServiceArea::tryFrom((string) ($row['area'] ?? ''))?->value;
            $tip = self::text($row['tip'] ?? null, 300);

            if ($area === null || $tip === null) {
                continue;
            }

            $messageId = (int) ($row['message_id'] ?? 0);

            $out[] = [
                'area' => $area,
                'tip' => $tip,
                'message_id' => isset($messageIds[$messageId]) ? $messageId : null,
            ];
        }

        return array_slice($out, 0, 3);
    }

    /**
     * @param  array<int, int>  $messageIds
     * @return list<array{message_id: int, quote: string}>
     */
    private static function evidence(mixed $value, array $messageIds): array
    {
        $out = [];

        foreach (is_array($value) ? $value : [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $messageId = (int) ($row['message_id'] ?? 0);
            $quote = self::text($row['quote'] ?? null, 200);

            // A quote that points at no message in this thread is one the
            // model made up — the whole reason evidence carries an id.
            if (! isset($messageIds[$messageId]) || $quote === null) {
                continue;
            }

            $out[] = ['message_id' => $messageId, 'quote' => $quote];
        }

        return array_slice($out, 0, 3);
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

        return array_slice(array_values(array_unique($out)), 0, $max);
    }

    private static function amount(mixed $value): ?int
    {
        if (! is_scalar($value)) {
            return null;
        }

        $digits = trim((string) preg_replace('/[^\d.,]+/u', '', (string) $value), '.,');
        $cents = $digits === '' ? null : PaymentNodes::parseAmount($digits);

        return $cents !== null && $cents > 0 ? $cents : null;
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) preg_replace('/\s+/u', ' ', (string) $value));

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
