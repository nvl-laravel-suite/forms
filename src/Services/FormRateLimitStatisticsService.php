<?php

declare(strict_types=1);

namespace Nvl\Forms\Services;

use Illuminate\Database\Eloquent\Builder;
use Nvl\Forms\Models\Form;
use Nvl\Forms\Models\FormRateLimit;
use Nvl\Forms\Support\FormsConfiguration;
use Nvl\Support\Ownership\Contracts\OwnershipBoundary;

/**
 * Read-only service for rate-limit statistics and maintenance operations.
 *
 * @internal
 */
final class FormRateLimitStatisticsService
{
    /** Create the ownership-scoped statistics service. */
    public function __construct(private readonly OwnershipBoundary $boundary) {}

    /**
     * Clean up old rate limit records that do not hold a live block.
     *
     * A record whose block has expired is removed like an unblocked one; a live or
     * indefinite block is retained, matching Form retention.
     *
     * @return int Number of deleted records
     */
    public function cleanupExpiredRecords(): int
    {
        /** @var int $deleted */
        $deleted = $this->cleanupCandidates()->delete();

        return $deleted;
    }

    /**
     * Get statistics for rate limiting across all forms.
     *
     * @return array{total_blocked_ips: int, total_violations: int, active_rate_limit_windows: int, cleanup_needed: int}
     */
    public function getGlobalStatistics(): array
    {
        $totalBlocked = $this->currentlyBlocked($this->boundary->query(FormRateLimit::query(), 'forms.rates'))->count();
        $totalViolationsValue = $this->boundary->query(FormRateLimit::query(), 'forms.rates')->sum('violation_count');
        $totalViolations = (int) $totalViolationsValue;
        $activeWindows = $this->boundary->query(FormRateLimit::query(), 'forms.rates')->where('window_start', '>', now()->subHour())->count();

        return [
            'total_blocked_ips' => $totalBlocked,
            'total_violations' => $totalViolations,
            'active_rate_limit_windows' => $activeWindows,
            'cleanup_needed' => $this->cleanupCandidates()->count(),
        ];
    }

    /**
     * Get rate limit statistics for a specific form.
     *
     * @param  Form  $form  The form to get statistics for
     * @param  int  $days  Number of days to look back
     * @return array{total_violations: int, blocked_ips: int, most_violations: int, top_violating_ips: array<string, int>}
     */
    public function getFormStatistics(Form $form, int $days = 30): array
    {
        $this->boundary->assertRecord($form, 'forms.forms');
        $startDate = now()->subDays($days)->toDateString();

        $baseQuery = $form->rateLimits()
            ->whereDate('created_at', '>=', $startDate);

        $totalViolations = (int) (clone $baseQuery)->sum('violation_count');
        $blockedIps = $this->currentlyBlocked((clone $baseQuery)->getQuery())->count();
        $maximum = (clone $baseQuery)->max('violation_count');
        $mostViolations = is_numeric($maximum) ? (int) $maximum : 0;

        /** @var array<string, int> $top */
        $top = (clone $baseQuery)
            ->where('violation_count', '>', 0)
            ->orderByDesc('violation_count')
            ->limit(10)
            ->pluck('violation_count', 'ip_address')
            ->map(fn ($v) => is_numeric($v) ? (int) $v : 0)
            ->toArray();

        return [
            'total_violations' => $totalViolations,
            'blocked_ips' => $blockedIps,
            'most_violations' => $mostViolations,
            'top_violating_ips' => $top,
        ];
    }

    /**
     * Select rows older than the cleanup age that do not hold a live block.
     *
     * @return Builder<FormRateLimit>
     */
    private function cleanupCandidates(): Builder
    {
        $now = now();

        return $this->boundary->query(FormRateLimit::query(), 'forms.rates')
            ->where('window_start', '<', $now->copy()->subDays($this->cleanupAfterDays()))
            ->where(static function (Builder $blocks) use ($now): void {
                $blocks->where('is_blocked', false)->orWhere(static function (Builder $expired) use ($now): void {
                    $expired->where('is_blocked', true)->whereNotNull('blocked_until')->where('blocked_until', '<', $now);
                });
            });
    }

    /**
     * Restrict a query to live blocks: flagged rows whose block has no end or ends in the future.
     *
     * @param  Builder<FormRateLimit>  $query
     * @return Builder<FormRateLimit>
     */
    private function currentlyBlocked(Builder $query): Builder
    {
        $now = now();

        return $query->where('is_blocked', true)->where(static function (Builder $live) use ($now): void {
            $live->whereNull('blocked_until')->orWhere('blocked_until', '>', $now);
        });
    }

    /**
     * Resolve the configured cleanup retention in days.
     */
    private function cleanupAfterDays(): int
    {
        return FormsConfiguration::positiveInteger(
            'nvl-forms.security.ip_blocking.cleanup_after_days',
            7,
        );
    }
}
