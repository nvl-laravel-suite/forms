<?php

declare(strict_types=1);

namespace Nvl\Forms\Services;

use Nvl\Forms\Exceptions\FormException;
use Nvl\Forms\Exceptions\FormSubmissionRejectionException;
use Nvl\Forms\Models\Form;

/**
 * Derives a keyed, non-reversible identity used to enforce one registration per client.
 *
 * Stored fingerprints are an HMAC keyed from the application key, so a stored value
 * cannot be matched against candidate emails without that key. Lookups also accept
 * fingerprints written under `app.previous_keys` and the unkeyed SHA-256 form
 * written before keyed fingerprints, so existing registrations stay unique.
 *
 * @internal
 */
final class FormRegistrationFingerprint
{
    /**
     * Resolve the fingerprint stored for a new registration, or null when the form allows repeats.
     *
     * @throws FormSubmissionRejectionException When the form requires an identity and none was supplied
     */
    public function resolve(Form $form, ?string $email, ?string $sessionId): ?string
    {
        if ($form->allowsMultipleRegistrations()) {
            return null;
        }

        $candidates = $this->candidates($email, $sessionId);
        if ($candidates === []) {
            throw new FormSubmissionRejectionException(
                message: (string) trans('nvl-forms::forms/messages.error.registration_identity_required'),
                statusCode: 422,
            );
        }

        return $candidates[0];
    }

    /**
     * Return every stored form of one registration identity, the current keyed fingerprint first.
     *
     * @return list<string> Empty when neither an email nor a session identifies the registrant
     */
    public function candidates(?string $email, ?string $sessionId): array
    {
        $identity = $this->identity($email, $sessionId);
        if ($identity === null) {
            return [];
        }

        $fingerprints = [];
        foreach ($this->keys() as $key) {
            $fingerprints[] = hash_hmac('sha256', $identity, $key);
        }
        $fingerprints[] = hash('sha256', $identity);

        return array_values(array_unique($fingerprints));
    }

    private function identity(?string $email, ?string $sessionId): ?string
    {
        $normalizedEmail = is_string($email) ? mb_strtolower(trim($email)) : '';
        if ($normalizedEmail !== '') {
            return 'email:'.$normalizedEmail;
        }

        $normalizedSessionId = is_string($sessionId) ? trim($sessionId) : '';

        return $normalizedSessionId !== '' ? 'session:'.$normalizedSessionId : null;
    }

    /**
     * Derive purpose-bound fingerprint keys from the current and previous application keys.
     *
     * @return list<string> The current key first
     *
     * @throws FormException When no usable application key is configured
     */
    private function keys(): array
    {
        $previous = config('app.previous_keys', []);
        $configured = [config('app.key'), ...(is_array($previous) ? $previous : [])];
        $keys = [];
        foreach ($configured as $index => $value) {
            $key = $this->keyBytes($value);
            if ($key === null) {
                if ($index === 0) {
                    throw new FormException('A valid APP_KEY is required to derive registration fingerprints.');
                }

                continue;
            }
            $keys[] = hash_hmac('sha256', 'nvl-forms:registration-fingerprint', $key, true);
        }

        return $keys;
    }

    private function keyBytes(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        if (! str_starts_with($value, 'base64:')) {
            return $value;
        }
        $decoded = base64_decode(substr($value, 7), true);

        return is_string($decoded) && $decoded !== '' ? $decoded : null;
    }
}
