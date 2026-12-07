<?php

declare(strict_types=1);
use Illuminate\Validation\ValidationException;
use Nvl\Forms\Enums\FormAnalyticEventType;
use Nvl\Forms\Exceptions\FormException;
use Nvl\Forms\Exceptions\FormSubmissionRejectionException;
use Nvl\Forms\Models\Form;
use Nvl\Forms\Models\FormAnalytic;
use Nvl\Forms\Models\FormEntry;
use Nvl\Forms\Models\FormSubmissionReceipt;
use Nvl\Forms\Services\FormEntries;
use Nvl\Forms\Services\FormSubmissions;

test('entry redaction only clears explicitly allowlisted fields', function (): void {
    $entry = FormEntry::factory()->create(['email' => 'person@example.test', 'first_name' => 'Person', 'subject' => 'Keep this']);
    $redacted = app(FormEntries::class)->redact($entry, ['email', 'first_name'], actor: formActor());
    expect($redacted->email)->toBeNull()->and($redacted->first_name)->toBeNull()->and($redacted->subject)->toBe('Keep this')->and($redacted->redacted_at)->not->toBeNull();
});
test('entry anonymization removes identifying and arbitrary submission data', function (): void {
    $entry = FormEntry::factory()->create(['email' => 'person@example.test', 'submission_data' => ['account' => 'sensitive'], 'ip_address' => '127.0.0.1']);
    $anonymized = app(FormEntries::class)->anonymize($entry, actor: formActor());
    expect($anonymized->email)->toBeNull()->and($anonymized->submission_data)->toBeNull()->and($anonymized->ip_address)->toBeNull()->and($anonymized->anonymized_at)->not->toBeNull();
});

/**
 * Submit one registration through the complete public workflow.
 *
 * @return FormEntry Persisted entry
 */
function privacyRegistration(Form $form, string $email, string $ipAddress = '198.51.100.40', string $sessionId = 'privacy-session'): FormEntry
{
    $entry = app(FormSubmissions::class)->submit($form, ['email' => $email, 'body' => 'Please register me.'], ['origin' => 'https://example.com', 'ipAddress' => $ipAddress, 'userAgent' => 'Mozilla/5.0 (Privacy)', 'sessionId' => $sessionId]);
    expect($entry)->toBeInstanceOf(FormEntry::class);

    return FormEntry::query()->findOrFail($entry->id);
}

function privacyRegistrationForm(): Form
{
    return Form::factory()->create(['require_csrf' => false, 'enable_honeypot' => false, 'enable_rate_limiting' => false, 'restrict_public_access' => false, 'allow_multiple_registrations' => false]);
}

test('anonymization neutralizes fingerprints digests linked receipts and linked submission analytics', function (): void {
    $form = privacyRegistrationForm();
    $entry = privacyRegistration($form, 'person@example.test');
    $legacy = FormAnalytic::query()->create(['form_id' => $form->id, 'event_type' => FormAnalyticEventType::SUBMISSION, 'ip_address' => '198.51.100.40', 'user_agent' => 'Mozilla/5.0 (Privacy)', 'session_id' => 'privacy-session']);
    $unrelated = FormAnalytic::query()->create(['form_id' => $form->id, 'event_type' => FormAnalyticEventType::SUBMISSION, 'ip_address' => '198.51.100.41', 'user_agent' => 'Mozilla/5.0 (Other)', 'session_id' => 'other-session']);
    $receipt = FormSubmissionReceipt::factory()->create(['form_id' => $form->id, 'registration_fingerprint' => $entry->registration_fingerprint]);
    expect($entry->registration_fingerprint)->not->toBeNull()->and($entry->payload_digest)->not->toBeNull();

    $anonymized = app(FormEntries::class)->anonymize($entry, actor: formActor());

    $linked = FormAnalytic::query()->where('form_id', $form->id)->where('event_type', FormAnalyticEventType::SUBMISSION)->where('metadata->entry_id', $entry->id)->sole();
    expect($anonymized->registration_fingerprint)->toBeNull()
        ->and($anonymized->payload_digest)->toBeNull()
        ->and($receipt->refresh()->registration_fingerprint)->toBeNull()
        ->and([$linked->ip_address, $linked->user_agent, $linked->session_id])->toBe([null, null, null])
        ->and([$legacy->refresh()->ip_address, $legacy->user_agent, $legacy->session_id])->toBe([null, null, null])
        ->and($unrelated->refresh()->ip_address)->toBe('198.51.100.41');
});

test('redacting the user agent also removes its copies in security flags and spam analytics', function (): void {
    $form = Form::factory()->create();
    $entry = FormEntry::factory()->for($form)->create(['user_agent' => 'curl/8.4.0', 'ip_address' => '192.0.2.70', 'session_id' => 'flagged-session', 'is_spam' => true, 'security_flags' => ['suspicious_user_agent' => 'curl/8.4.0', 'rapid_submissions' => 6]]);
    $analytic = FormAnalytic::query()->create(['form_id' => $form->id, 'event_type' => FormAnalyticEventType::SPAM_BLOCKED, 'ip_address' => '192.0.2.70', 'user_agent' => 'curl/8.4.0', 'session_id' => 'flagged-session', 'metadata' => ['reason' => 'spam_score', 'flags' => ['suspicious_user_agent' => 'curl/8.4.0'], 'entry_id' => $entry->id]]);

    $redacted = app(FormEntries::class)->redact($entry, ['user_agent'], actor: formActor());

    $analytic->refresh();
    expect($redacted->user_agent)->toBeNull()
        ->and($redacted->security_flags)->toBe(['suspicious_user_agent' => true, 'rapid_submissions' => 6])
        ->and(json_encode($redacted->security_flags))->not->toContain('curl')
        ->and($analytic->user_agent)->toBeNull()
        ->and($analytic->metadata['flags'])->toBe(['suspicious_user_agent' => true])
        ->and($analytic->ip_address)->toBe('192.0.2.70')
        ->and($redacted->ip_address)->toBe('192.0.2.70');
});

test('anonymized entries refuse later content updates', function (): void {
    $entry = FormEntry::factory()->create(['email' => 'person@example.test']);
    app(FormEntries::class)->anonymize($entry, actor: formActor());

    expect(fn () => app(FormEntries::class)->update($entry, ['email' => 'new-person@example.test', 'body' => 'New personal data'], formActor()))->toThrow(FormException::class);
    expect(FormEntry::query()->findOrFail($entry->id))->email->toBeNull()->body->toBeNull();
});

test('changing a registration email recomputes its fingerprint and keeps registrations unique', function (): void {
    $form = privacyRegistrationForm();
    $entry = privacyRegistration($form, 'first@example.test', sessionId: 'first-session');
    $second = privacyRegistration($form, 'second@example.test', '198.51.100.42', 'second-session');

    app(FormEntries::class)->update($entry, ['email' => 'renamed@example.test'], formActor());

    expect(privacyRegistration($form, 'first@example.test', '198.51.100.43', 'third-session')->email)->toBe('first@example.test')
        ->and(fn () => privacyRegistration($form, 'Renamed@Example.test', '198.51.100.44', 'fourth-session'))->toThrow(fn (FormSubmissionRejectionException $exception) => expect($exception->statusCode())->toBe(409))
        ->and(fn () => app(FormEntries::class)->update($second, ['email' => 'renamed@example.test'], formActor()))->toThrow(ValidationException::class);
    expect($second->refresh()->email)->toBe('second@example.test');
});

test('registration fingerprints are keyed and still match unkeyed and previous key fingerprints', function (): void {
    $form = privacyRegistrationForm();
    $entry = privacyRegistration($form, 'keyed@example.test');
    expect($entry->registration_fingerprint)->not->toBe(hash('sha256', 'email:keyed@example.test'))->and(strlen((string) $entry->registration_fingerprint))->toBe(64);

    FormEntry::factory()->for($form)->create(['email' => null, 'registration_fingerprint' => hash('sha256', 'email:legacy@example.test')]);
    expect(fn () => privacyRegistration($form, 'legacy@example.test', '198.51.100.45', 'legacy-session'))->toThrow(fn (FormSubmissionRejectionException $exception) => expect($exception->statusCode())->toBe(409));

    config()->set('app.previous_keys', [config('app.key')]);
    config()->set('app.key', 'base64:'.base64_encode(str_repeat('r', 32)));
    expect(fn () => privacyRegistration($form, 'keyed@example.test', '198.51.100.46', 'rotated-session'))->toThrow(fn (FormSubmissionRejectionException $exception) => expect($exception->statusCode())->toBe(409));
});

test('redacting a registration email replaces a legacy unkeyed fingerprint and its payload digest', function (): void {
    $form = privacyRegistrationForm();
    $legacyFingerprint = hash('sha256', 'email:legacy@example.test');
    $entry = FormEntry::factory()->for($form)->create(['email' => 'Legacy@Example.test', 'session_id' => 'legacy-session', 'registration_fingerprint' => $legacyFingerprint, 'payload_digest' => hash('sha256', 'legacy-payload')]);

    $redacted = app(FormEntries::class)->redact($entry, ['email'], actor: formActor());

    expect($redacted->registration_fingerprint)->not->toBeNull()->not->toBe($legacyFingerprint)
        ->and($redacted->payload_digest)->toBeNull()
        ->and(fn () => privacyRegistration($form, 'legacy@example.test', '198.51.100.47', 'new-session'))->toThrow(fn (FormSubmissionRejectionException $exception) => expect($exception->statusCode())->toBe(409));
});
