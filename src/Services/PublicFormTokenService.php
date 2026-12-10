<?php

declare(strict_types=1);

namespace Nvl\Forms\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use Nvl\Forms\Exceptions\FormException;
use Nvl\Forms\Exceptions\FormSubmissionRejectionException;
use Nvl\Forms\Models\Form;
use Nvl\Forms\Support\FormsConfiguration;
use Throwable;

/**
 * Issues and validates short-lived tokens for public embed endpoints (e.g. suggestions).
 *
 * Token format: base64url(json_payload) . '.' . base64url(hmac_sha256(payload, app_key))
 *
 * @api
 */
final class PublicFormTokenService
{
    public const string HEADER = 'X-Forms-Public-Token';

    /**
     * Issue a signed token for a publicly available form.
     *
     * The token lives `nvl-forms.public.token_ttl_minutes` (default 15). An earlier
     * explicit expiry is kept; a later one is capped to that lifetime.
     *
     * @param  Form  $form  Target form
     * @param  CarbonInterface|null  $expiresAt  Requested expiration, at most the configured lifetime
     * @return string Signed token
     *
     * @throws FormSubmissionRejectionException With status 403 when the form is not publicly available now
     */
    public function issue(Form $form, ?CarbonInterface $expiresAt = null, string $site = 'default'): string
    {
        $key = $this->keyBytes();
        if ($key === null) {
            throw new FormException('A valid APP_KEY is required to sign public form tokens.');
        }

        if (! $form->isPubliclyAvailableNow()) {
            throw new FormSubmissionRejectionException(message: (string) trans('nvl-forms::forms/messages.api.form_unavailable'), statusCode: 403);
        }
        $issuedAt = CarbonImmutable::now()->getTimestamp();
        $latestExpiry = $issuedAt + $this->lifetimeSeconds();
        $payload = [
            'v' => 2,
            'site' => $site,
            'form_id' => (string) $form->id,
            'iat' => $issuedAt,
            'exp' => min($expiresAt?->getTimestamp() ?? $latestExpiry, $latestExpiry),
            'nonce' => Str::random(16),
        ];

        $encodedPayload = $this->base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));
        $signature = $this->base64UrlEncode(hash_hmac('sha256', $encodedPayload, $key, true));

        return $encodedPayload.'.'.$signature;
    }

    /**
     * Validate a token for a specific form.
     *
     * @param  string|null  $token  Token from header
     * @param  Form  $form  Target form
     * @return bool Whether token is valid and not expired
     */
    public function validate(?string $token, Form $form, string $site = 'default'): bool
    {
        $payload = $this->validatedPayload($token);
        if ($payload === null) {
            return false;
        }

        $formId = $payload['form_id'] ?? '';

        return $formId !== ''
            && $formId === $form->id
            && ($payload['v'] ?? null) === 2
            && ($payload['site'] ?? null) === $site;
    }

    /**
     * Return the trusted server-issued load timestamp for spam timing.
     */
    public function issuedAt(?string $token, Form $form, string $site = 'default'): ?float
    {
        $payload = $this->validatedPayload($token);
        if ($payload === null || ($payload['form_id'] ?? '') !== $form->id || ($payload['v'] ?? null) !== 2 || ($payload['site'] ?? null) !== $site) {
            return null;
        }

        $issuedAt = $payload['iat'] ?? 0;

        return is_int($issuedAt) && $issuedAt > 0 ? (float) $issuedAt : null;
    }

    /**
     * Validate a token for a specific public form handle.
     *
     * @param  string|null  $token  Token from header
     * @param  string  $handle  Required form handle
     * @param  string|null  $site  Optional expected site binding
     * @return bool Whether token is valid, not expired, and belongs to an available form with the expected handle
     */
    public function validateForHandle(?string $token, string $handle, ?string $site = null): bool
    {
        $payload = $this->validatedPayload($token);
        if ($payload === null) {
            return false;
        }

        $formId = $payload['form_id'] ?? '';
        if ($formId === '' || ($payload['v'] ?? null) !== 2) {
            return false;
        }

        if ($site !== null && ($payload['site'] ?? null) !== $site) {
            return false;
        }

        $form = FormModelRegistry::query()
            ->whereKey($formId)
            ->where('handle', $handle)
            ->first();

        return $form instanceof Form && $form->isPubliclyAvailableNow();
    }

    /**
     * Resolve the maximum token lifetime from `nvl-forms.public.token_ttl_minutes`.
     */
    private function lifetimeSeconds(): int
    {
        return FormsConfiguration::positiveInteger('nvl-forms.public.token_ttl_minutes', 15) * 60;
    }

    /**
     * Determine whether public tokens have a usable application signing key.
     */
    public function hasSigningKey(): bool
    {
        return $this->keyBytes() !== null;
    }

    /**
     * Resolve the application key bytes for HMAC.
     */
    private function keyBytes(): ?string
    {
        $configuredKey = config('app.key', '');
        if (! is_string($configuredKey) || trim($configuredKey) === '') {
            return null;
        }

        $key = $configuredKey;
        if (Str::startsWith($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);

            return is_string($decoded) && $decoded !== '' ? $decoded : null;
        }

        return $key;
    }

    /**
     * @return array<string,mixed>|null
     */
    private function validatedPayload(?string $token): ?array
    {
        $key = $this->keyBytes();
        if ($key === null) {
            return null;
        }

        if (! is_string($token) || trim($token) === '') {
            return null;
        }

        $token = trim($token);
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2) {
            return null;
        }

        [$encodedPayload, $encodedSignature] = $parts;
        if ($encodedPayload === '' || $encodedSignature === '') {
            return null;
        }

        $expected = $this->base64UrlEncode(hash_hmac('sha256', $encodedPayload, $key, true));
        if (! hash_equals($expected, $encodedSignature)) {
            return null;
        }

        $raw = $this->base64UrlDecode($encodedPayload);
        if ($raw === null) {
            return null;
        }

        try {
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        if (! is_array($decoded)) {
            return null;
        }

        $formId = $decoded['form_id'] ?? null;
        $issuedAt = $decoded['iat'] ?? null;
        $expiresAt = $decoded['exp'] ?? null;
        $nonce = $decoded['nonce'] ?? null;
        $version = $decoded['v'] ?? null;
        $site = $decoded['site'] ?? null;

        if (! is_string($formId)
            || ! is_int($issuedAt)
            || ! is_int($expiresAt)
            || ! is_string($nonce)
            || $expiresAt - $issuedAt > $this->lifetimeSeconds()) {
            return null;
        }

        if ($version !== 2 || ! is_string($site) || $site === '' || $issuedAt > CarbonImmutable::now()->getTimestamp()) {
            return null;
        }

        $payload = [
            'v' => 2,
            'site' => $site,
            'form_id' => $formId,
            'iat' => $issuedAt,
            'exp' => $expiresAt,
            'nonce' => $nonce,
        ];
        $exp = $payload['exp'];
        if ($exp <= 0 || CarbonImmutable::now()->getTimestamp() > $exp) {
            return null;
        }

        return $payload;
    }

    private function base64UrlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $encoded): ?string
    {
        $padded = strtr($encoded, '-_', '+/');
        $padLen = 4 - (strlen($padded) % 4);
        if ($padLen !== 4) {
            $padded .= str_repeat('=', $padLen);
        }

        $decoded = base64_decode($padded, true);

        return is_string($decoded) ? $decoded : null;
    }
}
