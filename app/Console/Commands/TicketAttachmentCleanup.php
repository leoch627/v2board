<?php

namespace App\Console\Commands;

use App\Ext\TicketAttachment\TicketAttachmentService;
use Illuminate\Console\Command;

/**
 * Deletes staged ticket images that were never sent (older than a day) and images
 * of tickets that no longer exist (#19). Scheduled daily (App\Console\Kernel, "// account").
 */
class TicketAttachmentCleanup extends Command
{
    protected $signature = 'ticket-attachment:cleanup';

    protected $description = '清理未发送的工单图片和已删除工单的图片';

    public function handle()
    {
        $n = TicketAttachmentService::cleanup();
        $this->info("ticket attachments removed: {$n}");
        return 0;
    }
}
