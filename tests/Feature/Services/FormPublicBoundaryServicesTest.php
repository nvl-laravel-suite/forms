<?php

declare(strict_types=1);
use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Nvl\Forms\Enums\FormStatus;
use Nvl\Forms\Enums\FormSubmissionReceiptState;
use Nvl\Forms\Exceptions\FormException;
use Nvl\Forms\Exceptions\FormSubmissionRejectionException;
use Nvl\Forms\Models\Form;
use Nvl\Forms\Models\FormEntry;
use Nvl\Forms\Models\FormSubmissionReceipt;
use Nvl\Forms\Services\CustomSubmissionReceiptService;
use Nvl\Forms\Services\EntryCallbackRegistry;
use Nvl\Forms\Services\FormReader;
use Nvl\Forms\Services\PublicFormTokenService;
use Nvl\Forms\Tests\Fixtures\Consumer\FormSubmissionContext;
use Nvl\Forms\Tests\Fixtures\Consumer\Services\RequestOriginResolver;
use Nvl\Forms\Tests\Stubs\FormsTestContractCallback;
use Nvl\Forms\Tests\Stubs\FormsTestExecuteCallback;

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-08-02 12:00:00');
    FormsTestContractCallback::$calls = 0;
    FormsTestExecuteCallback::$calls = 0;
});
afterEach(function (): void {
    CarbonImmutable::setTestNow();
});
test('public tokens validate form scope handle expiry and malformed inputs', function (): void {
    $key = 'nvl.forms.public-boundary-key';
    config()->set('app.key', 'base64:'.base64_encode($key));
    $form = Form::factory()->create(['handle' => 'public-token-form']);
    $other = Form::factory()->create(['handle' => 'other-form']);
    $service = app(PublicFormTokenService::class);
    $token = $service->issue($form, now()->addMinutes(5));
    expect($service->validate($token, $form))->toBeTrue()->and($service->validate($token, $other))->toBeFalse()->and($service->issuedAt($token, $form))->toBe((float) now()->timestamp)->and($service->issuedAt($token, $other))->toBeNull()->and($service->validateForHandle($token, 'public-token-form'))->toBeTrue()->and($service->validateForHandle($token, 'other-form'))->toBeFalse()->and($service->validate(null, $form))->toBeFalse()->and($service->validate(' ', $form))->toBeFalse()->and($service->validate('missing-separator', $form))->toBeFalse()->and($service->validate('.signature', $form))->toBeFalse()->and($service->validate($token.'tampered', $form))->toBeFalse();
    $sign = static function (string $raw, string $signingKey): string {
        $encoded = rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        $signature = rtrim(strtr(base64_encode(hash_hmac('sha256', $encoded, $signingKey, true)), '+/', '-_'), '=');

        return $encoded.'.'.$signature;
    };
    $future = now()->addMinute()->timestamp;
    expect($service->validate($sign('{invalid', $key), $form))->toBeFalse()->and($service->validate($sign(json_encode('scalar', JSON_THROW_ON_ERROR), $key), $form))->toBeFalse()->and($service->validate($sign(json_encode(['form_id' => 1], JSON_THROW_ON_ERROR), $key), $form))->toBeFalse()->and($service->validate($sign(json_encode(['form_id' => $form->id, 'iat' => now()->timestamp, 'exp' => now()->subSecond()->timestamp, 'nonce' => 'expired'], JSON_THROW_ON_ERROR), $key), $form))->toBeFalse()->and($service->validateForHandle($sign(json_encode(['form_id' => '', 'iat' => now()->timestamp, 'exp' => $future, 'nonce' => 'empty-form'], JSON_THROW_ON_ERROR), $key), 'public-token-form'))->toBeFalse()->and($service->issuedAt($sign(json_encode(['form_id' => $form->id, 'iat' => 0, 'exp' => $future, 'nonce' => 'zero-issued-at'], JSON_THROW_ON_ERROR), $key), $form))->toBeNull();
    config()->set('app.key', 'plain-application-key');
    $plainKeyToken = $service->issue($form, now()->addMinute());
    expect($service->validate($plainKeyToken, $form))->toBeTrue();
});
test('public token signing fails closed for unavailable or malformed application keys', function (mixed $key): void {
    config()->set('app.key', $key);
    $form = Form::factory()->create(['handle' => 'invalid-key-form']);
    $service = app(PublicFormTokenService::class);
    $payload = rtrim(strtr(base64_encode(json_encode(['form_id' => $form->id, 'iat' => now()->timestamp, 'exp' => now()->addMinute()->timestamp, 'nonce' => 'attacker-controlled'], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    $unsafeKey = is_string($key) ? $key : '';
    $signature = rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, $unsafeKey, true)), '+/', '-_'), '=');
    $forgedToken = $payload.'.'.$signature;
    expect($service->validate($forgedToken, $form))->toBeFalse()->and($service->validateForHandle($forgedToken, $form->handle))->toBeFalse()->and($service->issuedAt($forgedToken, $form))->toBeNull();
    expect(fn () => $service->issue($form, now()->addMinute()))->toThrow(FormException::class);
})->with(['missing' => [null], 'empty' => [''], 'whitespace' => ['   '], 'empty base64' => ['base64:'], 'malformed base64' => ['base64:not-valid-base64***']]);
test('submission context normalizes every supported transport source', function (): void {
    $session = new Store('forms-test', new ArraySessionHandler(120));
    $session->start();
    $session->regenerateToken();
    $request = Request::create('https://forms.test/submit', 'POST', server: ['REMOTE_ADDR' => '192.0.2.30', 'HTTP_USER_AGENT' => 'Consumer/2.0', 'HTTP_ORIGIN' => 'https://embed.example.test:8443', 'HTTP_X_CSRF_TOKEN' => ' csrf-header ', 'HTTP_X_FORMS_PUBLIC_TOKEN' => ' public-header ', 'HTTP_IDEMPOTENCY_KEY' => ' retry-1 ']);
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 1]));
    $context = FormSubmissionContext::fromRequest($request, app(RequestOriginResolver::class));
    expect($context->ipAddress)->toBe('192.0.2.30')->and($context->userAgent)->toBe('Consumer/2.0')->and($context->sessionId)->toBe($session->getId())->and($context->sessionToken)->toBe($session->token())->and($context->csrfToken)->toBe('csrf-header')->and($context->publicToken)->toBe('public-header')->and($context->idempotencyKey)->toBe('retry-1')->and($context->originHost)->toBe('embed.example.test:8443')->and($context->originHeader)->toBe('https://embed.example.test:8443')->and($context->requestHost)->toBe('forms.test')->and($context->actor)->toBeInstanceOf(GenericUser::class)->and($context->resolvedIpAddress())->toBe('192.0.2.30')->and($context->httpRequest())->toBe($request);
    $xsrf = Request::create('/', 'POST', ['public_token' => 'body-public', 'idempotency_key' => 'body-retry'], server: ['HTTP_X_XSRF_TOKEN' => 'encoded%20csrf']);
    $xsrfContext = FormSubmissionContext::fromRequest($xsrf, app(RequestOriginResolver::class));
    expect($xsrfContext->csrfToken)->toBe('encoded csrf')->and($xsrfContext->publicToken)->toBe('body-public')->and($xsrfContext->idempotencyKey)->toBe('body-retry');
    $body = Request::create('/', 'POST', ['_token' => ' body-csrf ', 'publicToken' => ' body-token ', 'idempotency_key' => str_repeat('x', 129)]);
    $bodyContext = FormSubmissionContext::fromRequest($body, app(RequestOriginResolver::class));
    expect($bodyContext->csrfToken)->toBe('body-csrf')->and($bodyContext->publicToken)->toBe('body-token')->and($bodyContext->idempotencyKey)->toBeNull();
    $fallback = new FormSubmissionContext(ipAddress: '', request: null);
    expect($fallback->resolvedIpAddress())->toBe('0.0.0.0')->and($fallback->httpRequest())->toBeInstanceOf(Request::class);
});
test('custom submission receipts enforce durable replay and registration claims', function (): void {
    $service = app(CustomSubmissionReceiptService::class);
    $multiple = Form::factory()->create(['allow_multiple_registrations' => true]);
    expect($service->claim($multiple, ['subject' => 'No identity'], null, null)->receipt)->toBeInstanceOf(FormSubmissionReceipt::class);
    $claim = $service->claim($multiple, ['subject' => 'Stable'], null, 'retry-key');
    expect($claim)->not->toBeNull()->and($claim?->isReplay)->toBeFalse();
    $service->complete($claim, 'downstream-1');
    $replay = $service->claim($multiple, ['subject' => 'Stable'], null, 'retry-key');
    expect($replay?->isReplay)->toBeTrue()->and($replay?->receipt->result_id)->toBe('downstream-1');
    $service->complete(null, 'ignored');
    $service->complete($replay, 'ignored');
    $service->fail(null);
    $service->fail($replay);
    expect(fn () => $service->claim($multiple, ['subject' => 'Changed'], null, 'retry-key'))->toThrow(FormSubmissionRejectionException::class);
    $processing = $service->claim($multiple, ['subject' => 'Processing'], null, 'processing-key');
    expect(fn () => $service->claim($multiple, ['subject' => 'Processing'], null, 'processing-key'))->toThrow(FormSubmissionRejectionException::class);
    $service->fail($processing);
    expect($processing?->receipt->refresh()->state)->toBe(FormSubmissionReceiptState::Failed);
    $single = Form::factory()->create(['allow_multiple_registrations' => false]);
    $singleClaim = $service->claim($single, ['email' => 'Person@Example.test'], null, null);
    $service->complete($singleClaim, 'single-1');
    expect(fn () => $service->claim($single, ['email' => ' person@example.test '], null, null))->toThrow(FormSubmissionRejectionException::class)->and(fn () => $service->claim($single, ['subject' => 'Missing identity'], null, null))->toThrow(FormSubmissionRejectionException::class);
});
test('entry callback registry supports contracts container callbacks callables and lifecycle controls', function (): void {
    $form = Form::factory()->create(['handle' => 'callback-contract']);
    $entry = FormEntry::factory()->for($form)->create();
    $request = Request::create('/submit', 'POST');
    $registry = app(EntryCallbackRegistry::class);
    $closureCalls = 0;
    $arrayCallback = new class
    {
        public int $calls = 0;

        public function execute(Form $form, FormEntry $entry, array $context): void
        {
            $this->calls++;
        }
    };
    expect(fn () => $registry->register(' ', static fn (): null => null))->toThrow(FormException::class, 'non-empty');
    $registry->register('callback-contract', []);
    $registry->register('callback-contract', [new stdClass]);
    $contract = new FormsTestContractCallback;
    $registry->register('callback-contract', [$contract, FormsTestExecuteCallback::class, static function () use (&$closureCalls): void {
        $closureCalls++;
    }, [$arrayCallback, 'execute']]);
    expect(fn () => $registry->register('callback-contract', $contract))->toThrow(FormException::class, 'already registered');
    $registry->dispatch($form, $entry, formSubmissionContext($request)->toArray());
    expect(FormsTestContractCallback::$calls)->toBe(1)->and(FormsTestExecuteCallback::$calls)->toBe(1)->and($closureCalls)->toBe(1)->and($arrayCallback->calls)->toBe(1);
    $registry->forget(' ');
    $registry->forget('callback-contract');
    $registry->dispatch($form, $entry, formSubmissionContext($request)->toArray());
    $registry->register('callback-contract', $contract);
    $registry->clear();
    $registry->dispatch($form, $entry, formSubmissionContext($request)->toArray());
    expect(FormsTestContractCallback::$calls)->toBe(1);
});
test('public resolution schema and token issuance require a publicly available form', function (array $attributes): void {
    $form = Form::factory()->create(['handle' => 'not-public-form', ...$attributes]);
    $reader = app(FormReader::class);
    $unavailable = fn (FormSubmissionRejectionException $exception) => expect($exception->statusCode())->toBe(403);

    expect($reader->get('not-public-form')->id)->toBe($form->id)
        ->and(fn () => $reader->getPublic('not-public-form'))->toThrow($unavailable)
        ->and(fn () => $reader->schema('not-public-form'))->toThrow($unavailable)
        ->and(fn () => app(PublicFormTokenService::class)->issue($form))->toThrow($unavailable);
})->with([
    'draft' => [['status' => FormStatus::DRAFT]],
    'archived' => [['status' => FormStatus::ARCHIVED]],
    'outside window' => [['status' => FormStatus::ACTIVE, 'date_restricted' => true, 'available_from' => '2026-09-01 00:00:00', 'available_until' => null]],
]);
test('public resolution returns an active form inside its availability window', function (): void {
    $form = Form::factory()->create(['handle' => 'public-form', 'status' => FormStatus::ACTIVE]);
    expect(app(FormReader::class)->getPublic('public-form')->id)->toBe($form->id)
        ->and(app(FormReader::class)->schema('public-form')['formId'])->toBe($form->id);
});
test('public token lifetime is capped and defaulted by the configured ttl', function (): void {
    config()->set('nvl-forms.public.token_ttl_minutes', 15);
    $form = Form::factory()->create(['handle' => 'ttl-form']);
    $service = app(PublicFormTokenService::class);
    $payload = static fn (string $token): array => json_decode(base64_decode(strtr(explode('.', $token)[0], '-_', '+/')), true, flags: JSON_THROW_ON_ERROR);
    $capped = $service->issue($form, now()->addYear());
    $default = $service->issue($form);
    expect($payload($capped)['exp'] - $payload($capped)['iat'])->toBe(900)
        ->and($payload($default)['exp'] - $payload($default)['iat'])->toBe(900)
        ->and($payload($service->issue($form, now()->addMinutes(5)))['exp'])->toBe(now()->addMinutes(5)->timestamp);

    $key = (string) config('app.key');
    $keyBytes = base64_decode(substr($key, 7), true);
    $encoded = rtrim(strtr(base64_encode(json_encode(['v' => 2, 'site' => 'default', 'form_id' => $form->id, 'iat' => now()->timestamp, 'exp' => now()->addYear()->timestamp, 'nonce' => 'long-lived'], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    $longLived = $encoded.'.'.rtrim(strtr(base64_encode(hash_hmac('sha256', $encoded, (string) $keyBytes, true)), '+/', '-_'), '=');
    expect($service->validate($longLived, $form))->toBeFalse()
        ->and($service->issuedAt($longLived, $form))->toBeNull()
        ->and($service->validate($capped, $form))->toBeTrue();
});
test('validateForHandle rejects tokens when the form is no longer publicly available or site mismatches', function (): void {
    $form = Form::factory()->create(['handle' => 'handle-availability-form', 'status' => FormStatus::ACTIVE]);
    $service = app(PublicFormTokenService::class);
    $token = $service->issue($form, now()->addMinutes(5), 'storefront');

    expect($service->validateForHandle($token, 'handle-availability-form', 'storefront'))->toBeTrue()
        ->and($service->validateForHandle($token, 'handle-availability-form', 'other-site'))->toBeFalse();

    $form->update(['status' => FormStatus::ARCHIVED]);
    expect($service->validateForHandle($token, 'handle-availability-form', 'storefront'))->toBeFalse();

    $form->update([
        'status' => FormStatus::ACTIVE,
        'date_restricted' => true,
        'available_from' => now()->addHour(),
        'available_until' => null,
    ]);
    expect($service->validateForHandle($token, 'handle-availability-form', 'storefront'))->toBeFalse();
});
