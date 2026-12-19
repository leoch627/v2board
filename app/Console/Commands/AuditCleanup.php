<?php

namespace App\Console\Commands;

use App\Ext\Settings\AuditSettings;
use App\Ext\Settings\SubscribeLogSettings;
use App\Models\AdminAuditLog;
use App\Models\SubscribeLog;
use Illuminate\Console\Command;

/**
 * Deletes audit / subscription log rows older than their retention setting.
 * Runs daily (see App\Console\Kernel, "// audit").
 */
class AuditCleanup extends Command
{
    protected $signature = 'audit:cleanup';

    protected $description = '清理过期的后台操作审计日志与订阅访问日志';

    const CHUNK = 5000;

    public function handle()
    {
        $audit = $this->purge(AdminAuditLog::class, (int)AuditSettings::value('audit_log_retention_days'));
        $sub = $this->purge(SubscribeLog::class, (int)SubscribeLogSettings::value('sub_log_retention_days'));
        $this->info("audit log: {$audit} deleted, subscribe log: {$sub} deleted");
        return 0;
    }

    private function purge(string $model, int $days): int
    {
        if ($days <= 0) {
            return 0; // keep forever
        }
        $before = time() - $days * 86400;
        $total = 0;
        do {
            $deleted = $model::where('created_at', '<', $before)->limit(self::CHUNK)->delete();
            $total += $deleted;
        } while ($deleted >= self::CHUNK);
        return $total;
    }
}
