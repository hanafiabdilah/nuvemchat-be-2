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
use App\Services\Flow\PaymentNodes;

/**
 * Turns what the analyst wrote into values the reports may count.
 *
 * Nothing is taken on trust:
 *  - codes must be on the closed lists;
 *  - an issue is kept only when every message id it cites is in this
 *    conversation AND its quote really appears in one of those messages
 *    (case and spacing ignored) — no proof, no finding; the dropped ones are
 *    counted so the report can say how many there were;
 *  - attendant reviews may only name people who wrote in the thread;
 *  - every free sentence is clipped to what a card can hold.
 *
 * Who caused a human or AI mistake is worked out here, from the cited
 * messages: the model only says "a human" or "the AI agent".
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

    /** Is this an answer to a conversation review at all? */
    public static function isReview(array $answer): bool
    {
        return array_key_exists('outcome', $answer) && array_key_exists('issues', $answer);
    }

    /**
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>
     */
    public static function clean(array $answer, ConversationTranscript $transcript): array
    {
        $type = ConversationType::tryFrom(self::str($answer['conversation_type'] ?? null)) ?? ConversationType::Other;
        $outcome = Outcome::tryFrom(self::str($answer['outcome'] ?? null)) ?? Outcome::NotASale;

        // Only a conversation about buying can be won or lost.
        if (! in_array($type, [ConversationType::Sale, ConversationType::SaleAndSupport], true)) {
            $outcome = Outcome::NotASale;
        }

        $lostReason = $outcome === Outcome::Lost
            ? (LostReason::tryFrom(self::str($answer['lost_reason'] ?? null)) ?? LostReason::Unknown)
            : LostReason::None;

        // "Just browsing" is not a lost sale — the brief says so, and a model
        // that files it under lost anyway is corrected rather than believed.
        if ($lostReason === LostReason::JustBrowsing) {
            $outcome = Outcome::NotASale;
        }

        [$issues, $dropped] = self::issues($answer['issues'] ?? [], $transcript);

        $customer = is_array($answer['customer'] ?? null) ? $answer['customer'] : [];
        $valueSource = ValueSource::tryFrom(self::str($answer['value_source'] ?? null)) ?? ValueSource::None;

        return [
            'customer_intent' => self::text($answer['customer_intent'] ?? null, 500),
            'conversation_type' => $type,
            'outcome' => $outcome,
            'lost_reason' => $outcome === Outcome::Lost ? $lostReason : LostReason::None,
            'estimated_value_cents' => self::amount($answer['estimated_value'] ?? null),
            'value_source' => $valueSource,
            'resolved' => is_bool($answer['resolved'] ?? null) ? $answer['resolved'] : null,
            'customer_asked_for_human' => ($answer['customer_asked_for_human'] ?? false) === true,
            'handoff_done' => ($answer['handoff_done'] ?? false) === true,
            'issues' => $issues,
            'issues_dropped' => $dropped,
            'suggested_follow_up' => $outcome === Outcome::Open ? self::text($answer['suggested_follow_up'] ?? null, 1000) : null,
            'sentiment_at_end' => Sentiment::tryFrom(self::str($answer['sentiment_at_end'] ?? null)),
            'summary' => self::text($answer['summary'] ?? null, 800),
            'confidence' => Confidence::tryFrom(self::str($answer['confidence'] ?? null)) ?? Confidence::Low,
            'attendants' => self::attendants($answer['attendants'] ?? [], $transcript),
            'customer' => [
                'tone' => in_array($customer['tone'] ?? null, ['formal', 'informal', 'neutral'], true) ? $customer['tone'] : null,
                'detail' => in_array($customer['detail'] ?? null, ['brief', 'detailed'], true) ? $customer['detail'] : null,
                'interests' => self::list($customer['interests'] ?? [], 5, 80),
                'objections' => self::list($customer['objections'] ?? [], 5, 120),
                'notes' => self::text($customer['notes'] ?? null, 300),
            ],
        ];
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    private static function issues(mixed $value, ConversationTranscript $transcript): array
    {
        $kept = [];
        $dropped = 0;

        foreach (is_array($value) ? $value : [] as $row) {
            if (! is_array($row)) {
                $dropped++;

                continue;
            }

            $category = IssueCategory::tryFrom(self::str($row['category'] ?? null));
            $cause = IssueCause::tryFrom(self::str($row['caused_by'] ?? null));
            $quote = self::text($row['quote'] ?? null, 500);
            $ids = self::messageIds($row['message_ids'] ?? [], $transcript);

            if ($category === null || $cause === null || $quote === null || $ids === null
                || ! self::quoteIsIn($quote, $ids, $transcript)) {
                $dropped++;

                continue;
            }

            // A product problem is reported apart, whatever the model filed
            // it under — it is never a service mistake.
            if ($category === IssueCategory::OutageOrProductProblem) {
                $cause = IssueCause::Operations;
            }

            [$userId, $aiAgentId] = self::culprit($cause, $ids, $transcript);

            $kept[] = [
                'category' => $category,
                'caused_by' => $cause,
                'severity' => Severity::tryFrom(self::str($row['severity'] ?? null)) ?? Severity::Medium,
                'message_ids' => $ids,
                'quote' => $quote,
                'what_should_have_happened' => self::text($row['what_should_have_happened'] ?? null, 600),
                'user_id' => $userId,
                'ai_hub_agent_id' => $aiAgentId,
            ];
        }

        return [$kept, $dropped];
    }

    /**
     * The cited ids as integers — all of them in this conversation, or null.
     *
     * @return list<int>|null
     */
    private static function messageIds(mixed $value, ConversationTranscript $transcript): ?array
    {
        $ids = [];

        foreach (is_array($value) ? $value : [$value] as $raw) {
            $id = self::messageId($raw);

            if ($id === null || ! array_key_exists($id, $transcript->messageTexts)) {
                return null;
            }

            $ids[] = $id;
        }

        return $ids === [] ? null : array_values(array_unique($ids));
    }

    /** "m_8812", "8812" or 8812 → 8812. */
    public static function messageId(mixed $raw): ?int
    {
        if (is_int($raw)) {
            return $raw;
        }

        if (is_string($raw) && preg_match('/^\s*(?:m_)?(\d+)\s*$/i', $raw, $m)) {
            return (int) $m[1];
        }

        return null;
    }

    /** @param  list<int>  $ids */
    private static function quoteIsIn(string $quote, array $ids, ConversationTranscript $transcript): bool
    {
        $needle = self::normalize($quote);

        if ($needle === '') {
            return false;
        }

        foreach ($ids as $id) {
            if (str_contains(self::normalize($transcript->messageTexts[$id] ?? ''), $needle)) {
                return true;
            }
        }

        return false;
    }

    private static function normalize(string $text): string
    {
        $text = mb_strtolower($text);
        // Quotes the model "tidies" (curly quotes, an ellipsis at the end) are
        // still the same quote.
        $text = strtr($text, ['“' => '"', '”' => '"', '‘' => "'", '’' => "'", '…' => '']);
        $text = trim($text, " \t\n\r\0\x0B\"'.");

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Which person or AI agent wrote the cited messages.
     *
     * @param  list<int>  $ids
     * @return array{0: ?int, 1: ?int}
     */
    private static function culprit(IssueCause $cause, array $ids, ConversationTranscript $transcript): array
    {
        foreach ($ids as $id) {
            $author = $transcript->authors[$id] ?? null;

            if ($cause === IssueCause::Human && ($author['user_id'] ?? null)) {
                return [$author['user_id'], null];
            }

            if ($cause === IssueCause::AiAgent && ($author['ai_hub_agent_id'] ?? null)) {
                return [null, $author['ai_hub_agent_id']];
            }
        }

        // "No reply" mistakes cite the customer's unanswered message; the
        // only person to name then is the one who held the thread.
        if ($cause === IssueCause::Human && count($transcript->agents) === 1) {
            return [array_key_first($transcript->agents), null];
        }

        if ($cause === IssueCause::AiAgent && count($transcript->aiAgentIds) === 1) {
            return [null, $transcript->aiAgentIds[0]];
        }

        return [null, null];
    }

    /**
     * @return list<array{user_id: int, score: ?int, strengths: list<string>, improvements: list<array{area: string, tip: string, message_id: ?int}>, evidence: list<array{message_id: int, quote: string}>}>
     */
    private static function attendants(mixed $value, ConversationTranscript $transcript): array
    {
        $out = [];

        foreach (is_array($value) ? $value : [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $userId = (int) ($row['user_id'] ?? 0);

            if (! isset($transcript->agents[$userId]) || isset($out[$userId])) {
                continue;
            }

            $score = is_numeric($row['score'] ?? null) ? (int) round((float) $row['score']) : null;
            $improvements = [];
            $evidence = [];

            foreach (is_array($row['improvements'] ?? null) ? $row['improvements'] : [] as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $area = ServiceArea::tryFrom(self::str($item['area'] ?? null))?->value;
                $tip = self::text($item['tip'] ?? null, 300);

                if ($area === null || $tip === null) {
                    continue;
                }

                $messageId = self::messageId($item['message_id'] ?? null);
                $messageId = $messageId !== null && array_key_exists($messageId, $transcript->messageTexts) ? $messageId : null;

                $improvements[] = ['area' => $area, 'tip' => $tip, 'message_id' => $messageId];

                if ($messageId !== null && count($evidence) < 3) {
                    $evidence[] = ['message_id' => $messageId, 'quote' => mb_substr($transcript->messageTexts[$messageId], 0, 200)];
                }
            }

            $strengths = [];

            foreach (is_array($row['strengths'] ?? null) ? $row['strengths'] : [] as $area) {
                $area = ServiceArea::tryFrom((string) $area)?->value;

                if ($area !== null && ! in_array($area, $strengths, true)) {
                    $strengths[] = $area;
                }
            }

            $out[$userId] = [
                'user_id' => $userId,
                'score' => $score === null ? null : max(1, min(5, $score)),
                'strengths' => array_slice($strengths, 0, 3),
                'improvements' => array_slice($improvements, 0, 3),
                'evidence' => $evidence,
            ];
        }

        return array_values($out);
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
        if (is_int($value) || is_float($value)) {
            return $value > 0 ? (int) round($value * 100) : null;
        }

        if (! is_string($value)) {
            return null;
        }

        $digits = trim((string) preg_replace('/[^\d.,]+/u', '', $value), '.,');
        $cents = $digits === '' ? null : PaymentNodes::parseAmount($digits);

        return $cents !== null && $cents > 0 ? $cents : null;
    }

    /**
     * A field the model was told is a string, as one — or '' when it sent
     * something else (an array where a word was expected). Casting first is
     * what used to throw "Array to string conversion" after a paid run.
     */
    private static function str(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';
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
