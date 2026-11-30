<?php

namespace App\Console\Commands;

use App\Services\SubscriptionLifecycleService;
use Illuminate\Console\Command;

class ProcessSubscriptionLifecycleCommand extends Command
{
    protected $signature = 'tedallal:process-subscriptions {--dry-run : Preview due lifecycle reminders without sending} {--no-delay : Skip anti-ban delay between messages}';

    protected $description = 'Evaluate restaurant subscriptions, send value-driven WhatsApp lifecycle reminders, and activate grace period notices';

    public function handle(SubscriptionLifecycleService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $noDelay = (bool) $this->option('no-delay');

        $result = $service->processDailyLifecycle($dryRun, $noDelay);

        $this->info(sprintf(
            'Checked: %d | Dispatched: %d | Skipped: %d | Failed: %d',
            $result['checked'],
            $result['dispatched'],
            $result['skipped'],
            $result['failed']
        ));

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
