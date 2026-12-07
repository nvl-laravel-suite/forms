<?php

declare(strict_types=1);

namespace Nvl\Forms\Services;

use Nvl\Forms\Enums\FormAnalyticEventType;
use Nvl\Forms\Models\Form;

/**
 * Records Forms-owned bookkeeping for spam-classified or blocked submissions.
 *
 * @internal
 */
final readonly class FormSpamRejectionRecorder
{
    public function __construct(
        private readonly FormCounterWriter $counters,
        private FormAnalytics $recordFormAnalytic,
    ) {}

    /**
     * Increment spam counters and record the corresponding analytic event.
     *
     * @param  Form  $form  Submitted form
     * @param  string  $reason  Machine-readable rejection reason
     * @param  float|int  $score  Spam score at rejection time
     * @param  array<string, mixed>  $flags  Detected spam flags
     * @param  string  $channel  Submission channel, for example entries or custom_resolvement
     * @param  string|null  $origin  Submitted origin
     * @param  string  $ipAddress  Submitter IP address
     * @param  string|null  $userAgent  Submitter user agent
     * @param  string|null  $sessionId  Session identifier
     * @param  string|null  $entryId  Spam-classified entry kept for review, linked so entry privacy operations can scrub this event
     * @return Form Refreshed form after counter update
     */
    public function record(
        Form $form,
        string $reason,
        float|int $score,
        array $flags,
        string $channel,
        ?string $origin,
        string $ipAddress,
        ?string $userAgent,
        ?string $sessionId,
        ?string $entryId = null,
    ): Form {
        $this->counters->increment($form, 'spam_count');

        $this->recordFormAnalytic->record(
            form: $form,
            eventType: FormAnalyticEventType::SPAM_BLOCKED,
            origin: $origin,
            ipAddress: $ipAddress,
            userAgent: $userAgent,
            sessionId: $sessionId,
            metadata: [
                'reason' => $reason,
                'score' => $score,
                'flags' => $flags,
                'channel' => $channel,
                ...($entryId === null ? [] : ['entry_id' => $entryId]),
            ],
        );

        return $form->refresh();
    }
}
