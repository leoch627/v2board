<?php

namespace App\Console\Commands;

use App\Ext\Account\AccountDeletionService;
use Illuminate\Console\Command;

/**
 * Anonymises accounts whose self-service deletion grace period has ended (#17).
 * Scheduled hourly (see App\Console\Kernel, "// account").
 */
class AccountProcessDeletions extends Command
{
    protected $signature = 'account:process-deletions';

    protected $description = '执行冷静期已结束的账户注销申请（匿名化）';

    public function handle()
    {
        $result = (new AccountDeletionService())->processDue();
        $this->info("deleted: {$result['done']}, cancelled (logged in again): {$result['cancelled']}");
        return 0;
    }
}
