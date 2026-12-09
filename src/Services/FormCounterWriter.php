<?php

declare(strict_types=1);

namespace Nvl\Forms\Services;

use Nvl\Forms\Exceptions\FormException;
use Nvl\Forms\Models\Form;

/**
 * Owns the narrow counter capability required by public Forms without granting management writes.
 *
 * @internal
 */
final readonly class FormCounterWriter
{
    /** Increment one fixed statistic on a native Form.
     * @param  array{last_used_at?:string,first_used_at?:string}  $extra
     */
    public function increment(Form $form, string $counter, array $extra = []): void
    {
        if (! in_array($counter, ['views_count', 'submissions_count', 'spam_count'], true)) {
            throw new FormException('Unknown Forms bookkeeping counter.');
        }

        $form->increment($counter, 1, $extra);
    }
}
