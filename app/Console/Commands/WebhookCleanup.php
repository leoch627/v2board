<?php

namespace App\Console\Commands;

use App\Ext\Settings\WebhookSettings;
use App\Models\WebhookDelivery;
use Illuminate\Console\Command;

/**
 * Deletes webhook delivery log rows older than webhook_log_retention_days (area: notify).
 * Runs daily (see App\Console\Kernel, "// notify").
 */
class WebhookCleanup extends Command
{
    protected $signature = 'webhook:cleanup';

    protected $description = '清理过期的 Webhook 投递日志';

    const CHUNK = 5000;

    public function handle()
    {
        $days = (int)WebhookSettings::value('webhook_log_retention_days');
        $total = 0;
        if ($days > 0) {
            $before = time() - $days * 86400;
            do {
                $deleted = WebhookDelivery::where('created_at', '<', $before)
                    ->where('status', '!=', WebhookDelivery::STATUS_PENDING)
                    ->limit(self::CHUNK)->delete();
                $total += $deleted;
            } while ($deleted === self::CHUNK);
        }
        $this->info("webhook deliveries: {$total} deleted");
        return 0;
    }
}
