<?php

declare(strict_types=1);

namespace Nvl\Forms\Services;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Nvl\Forms\Models\Form;
use Nvl\Support\Models\ConfiguredModelResolver;
use Nvl\Support\OwnerRegistry;
use ReflectionMethod;

/**
 * Resolves the one configured Form extension through the shared native model identity.
 *
 * @api
 */
final class FormModelRegistry
{
    /** @var class-string<Form>|null */
    private ?string $definition = null;

    private bool $validated = false;

    /** Retain deployment configuration and the shared identity registry. */
    public function __construct(
        private readonly Repository $configuration,
        private readonly OwnerRegistry $identities,
    ) {}

    /**
     * Resolve and freeze the concrete Form class before resource compilation.
     *
     * @internal
     *
     * @return class-string<Form>
     */
    public function prepare(): string
    {
        if ($this->definition !== null) {
            return $this->definition;
        }
        $configured = $this->configuration->get('nvl-forms.models.form', Form::class);
        if (! is_string($configured)) {
            throw new InvalidArgumentException('Form model configuration must name a concrete Form subclass.');
        }
        $class = (new ConfiguredModelResolver)->resolve($configured, Form::class);
        $this->identities->registerReplacement('forms.forms', Form::class, $class);

        return $this->definition = $class;
    }

    /** Validate native capabilities after Laravel installs Eloquent's dispatcher.
     * @return class-string<Form>
     */
    public function formClass(): string
    {
        $class = $this->prepare();
        if (! $this->validated) {
            $this->assertCapabilities(new $class, new Form);
            $this->validated = true;
        }

        return $class;
    }

    /**
     * Resolve the immutable model from native framework entry points.
     *
     * @internal
     *
     * @return class-string<Form>
     */
    public static function modelClass(): string
    {
        return Container::getInstance()->make(self::class)->formClass();
    }

    /**
     * Construct the configured root.
     *
     * @internal
     *
     * @param  array<string,mixed>  $attributes
     */
    public static function newInstance(array $attributes = []): Form
    {
        $class = Container::getInstance()->make(self::class)->formClass();

        return new $class($attributes);
    }

    /**
     * Persist a package-authored attribute map.
     *
     * @internal
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function create(array $attributes): Form
    {
        $model = self::newInstance();
        $model->forceFill($attributes)->save();

        return $model;
    }

    /**
     * Persist a package-authored replica.
     *
     * @internal
     */
    public static function persist(Form $model): Form
    {
        $model->saveQuietly();

        return $model;
    }

    /**
     * Create the exact configured query.
     *
     * @internal
     *
     * @return Builder<Form>
     */
    public static function query(): Builder
    {
        return self::newInstance()->newQuery();
    }

    /** Validate required casts, canonical query hooks, and native UUID identity. */
    private function assertCapabilities(Form $configured, Form $base): void
    {
        foreach ($base->getCasts() as $attribute => $cast) {
            if (($configured->getCasts()[$attribute] ?? null) !== $cast) {
                throw new InvalidArgumentException('Configured models must retain required package casts.');
            }
        }
        foreach (['save', 'delete', 'increment', 'decrement', 'incrementQuietly', 'decrementQuietly', 'incrementOrDecrement', 'incrementEach', 'decrementEach', 'incrementEachQuietly', 'decrementEachQuietly', 'incrementOrDecrementEach', 'newQueryForRestoration', 'newQuery', 'newModelQuery', 'registerGlobalScopes', 'newEloquentBuilder', 'newInstance', 'newFromBuilder', 'getConnection'] as $method) {
            if ((new ReflectionMethod($configured, $method))->getDeclaringClass()->getName()
                !== (new ReflectionMethod($base, $method))->getDeclaringClass()->getName()) {
                throw new InvalidArgumentException('Configured models must retain canonical query and persistence hooks.');
            }
        }
        if ($configured->getKeyName() !== $base->getKeyName() || $configured->getKeyType() !== 'string' || $configured->getIncrementing()) {
            throw new InvalidArgumentException('Configured models must retain native UUID identity.');
        }
    }
}
