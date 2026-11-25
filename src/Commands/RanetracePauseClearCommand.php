<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Ranetrace\Laravel\Services\RanetraceBatchBuffer;
use Ranetrace\Laravel\Services\RanetracePauseManager;
use Ranetrace\Laravel\Support\InternalLogger;

class RanetracePauseClearCommand extends Command
{
    protected $signature = 'ranetrace:pause-clear
                            {--global : Clear global pause}
                            {--feature= : Clear pause for specific feature (errors, events, logs, page_visits, javascript_errors)}
                            {--all : Clear all pauses (global and all features)}';

    protected $description = 'Clear Ranetrace pause states to resume processing';

    public function handle(RanetracePauseManager $pauseManager): int
    {
        $global = $this->option('global');
        $feature = $this->option('feature');
        $all = $this->option('all');

        // Dispatch to the requested clear, in priority order.
        if ($all) {
            return $this->clearAllPauses($pauseManager);
        }

        if ($global) {
            return $this->clearGlobalPause($pauseManager);
        }

        if ($feature) {
            return $this->clearFeaturePause($pauseManager, $feature);
        }

        // No option provided.
        $this->error('You must specify at least one option: --global, --feature, or --all');
        $this->newLine();
        $this->line('Examples:');
        $this->line('  php artisan ranetrace:pause-clear --global');
        $this->line('  php artisan ranetrace:pause-clear --feature=errors');
        $this->line('  php artisan ranetrace:pause-clear --all');

        return self::FAILURE;
    }

    /**
     * Clear all pauses (global and all features).
     */
    protected function clearAllPauses(RanetracePauseManager $pauseManager): int
    {
        $this->line('Clearing all pauses...');
        $this->newLine();

        $clearedCount = 0;

        // Clear global
        if ($pauseManager->getGlobalPause()) {
            $this->clearGlobalPause($pauseManager, false);
            $clearedCount++;
        } else {
            $this->line('  Global pause: <fg=gray>Not set</>');
        }

        // Clear all features
        $features = RanetraceBatchBuffer::TYPES;
        foreach ($features as $feature) {
            if ($pauseManager->getFeaturePause($feature)) {
                $this->clearFeaturePause($pauseManager, $feature, false);
                $clearedCount++;
            } else {
                $this->line("  Feature '{$feature}': <fg=gray>Not paused</>");
            }
        }

        $this->newLine();

        if ($clearedCount === 0) {
            $this->info('No pauses were active.');
        } else {
            $this->info("Successfully cleared {$clearedCount} pause(s).");
        }

        return self::SUCCESS;
    }

    /**
     * Clear global pause.
     */
    protected function clearGlobalPause(RanetracePauseManager $pauseManager, bool $showMessages = true): int
    {
        $pauseData = $pauseManager->getGlobalPause();

        if (! $pauseData) {
            if ($showMessages) {
                $this->info('Global pause is not set.');
            }

            return self::SUCCESS;
        }

        if ($showMessages) {
            $this->line('Current global pause:');
            $this->line('  Reason: '.$pauseData['reason']);
            $this->line('  Paused until: '.$pauseData['paused_until']);
            $this->line('  Time remaining: '.$this->formatTimeRemaining($pauseData['paused_until']));
            $this->newLine();
        }

        if ($showMessages && ! $this->confirm('Clear global pause and resume all processing?', true)) {
            $this->line('Cancelled.');

            return self::SUCCESS;
        }

        $pauseManager->clearGlobalPause();

        if ($showMessages) {
            $this->info('✓ Global pause cleared successfully.');
            $this->line('  All features will resume processing on next ranetrace:work execution.');
        } else {
            $this->line('  Global pause: <fg=green>Cleared</>');
        }

        return self::SUCCESS;
    }

    /**
     * Clear feature-specific pause.
     */
    protected function clearFeaturePause(RanetracePauseManager $pauseManager, string $feature, bool $showMessages = true): int
    {
        // Validate feature name
        $validFeatures = RanetraceBatchBuffer::TYPES;
        if (! in_array($feature, $validFeatures, true)) {
            if ($showMessages) {
                $this->error("Invalid feature: {$feature}");
                $this->line('Valid features: '.implode(', ', $validFeatures));
            }

            return self::FAILURE;
        }

        $pauseData = $pauseManager->getFeaturePause($feature);

        if (! $pauseData) {
            if ($showMessages) {
                $this->info("Feature '{$feature}' is not paused.");
            }

            return self::SUCCESS;
        }

        if ($showMessages) {
            $this->line("Current pause for '{$feature}':");
            $this->line('  Reason: '.$pauseData['reason']);
            $this->line('  Paused until: '.$pauseData['paused_until']);
            $this->line('  Time remaining: '.$this->formatTimeRemaining($pauseData['paused_until']));
            $this->newLine();
        }

        if ($showMessages && ! $this->confirm("Clear pause for '{$feature}' and resume processing?", true)) {
            $this->line('Cancelled.');

            return self::SUCCESS;
        }

        $pauseManager->clearFeaturePause($feature);

        if ($showMessages) {
            $this->info("✓ Pause cleared for '{$feature}'.");
            $this->line('  This feature will resume processing on next ranetrace:work execution.');
            $this->newLine();
            $this->warn('Note: if the underlying issue is not resolved, the pause may be set again.');

            // Provide contextual help based on pause reason
            $this->provideContextualHelp($pauseData['reason']);
        } else {
            $this->line("  Feature '{$feature}': <fg=green>Cleared</>");
        }

        return self::SUCCESS;
    }

    /**
     * Provide contextual help based on pause reason.
     */
    protected function provideContextualHelp(string $reason): void
    {
        $this->newLine();
        $this->line('Troubleshooting tips:');

        match ($reason) {
            '401' => $this->line('  • Check that RANETRACE_KEY is valid and not revoked'),
            '403' => $this->line('  • Verify subscription is active, email is verified, and feature access is enabled'),
            '413' => $this->line('  • Payload too large, which indicates a client bug. Investigate the batch sizes'),
            '422' => $this->line('  • The request body was rejected as malformed, which indicates a client bug. The wrapper key is missing, its value is not a list, or the list is empty. Check recent changes to how batches are sent'),
            '429' => $this->line('  • Rate limited: reduce the batch frequency or raise the rate limit with the API provider'),
            '500' => $this->line("  • Ranetrace backend error: check the backend API's health and logs"),
            default => $this->line('  • Check ranetrace_internal logs for more details'),
        };

        $this->line('  • Run: php artisan ranetrace:status');

        // Today's file and not the channel's configured path: the channel
        // writes a file per day, with the date in its name.
        $logFile = InternalLogger::todaysFile();

        $this->line($logFile === ''
            ? '  • Turn internal logging on to have a log to review'
            : '  • Review: '.$this->displayPath($logFile));
    }

    /**
     * A path as a user reads it in a terminal: relative to the application's
     * base path when it lies under it, whole otherwise.
     */
    protected function displayPath(string $path): string
    {
        $base = base_path().DIRECTORY_SEPARATOR;

        return str_starts_with($path, $base) ? mb_substr($path, mb_strlen($base)) : $path;
    }

    /**
     * Format time remaining until pause expires.
     */
    protected function formatTimeRemaining(string $pausedUntil): string
    {
        $until = Carbon::parse($pausedUntil);
        $now = Carbon::now();

        if ($until->isPast()) {
            return 'expired (will clear on next check)';
        }

        $diff = $now->diff($until);

        $parts = [];
        if ($diff->h > 0) {
            $parts[] = "{$diff->h}h";
        }
        if ($diff->i > 0) {
            $parts[] = "{$diff->i}m";
        }
        if ($diff->s > 0 || empty($parts)) {
            $parts[] = "{$diff->s}s";
        }

        return implode(' ', $parts);
    }
}
