<?php

namespace App\Ext\TicketAttachment\Listeners;

use App\Ext\TicketAttachment\TicketAttachmentService;
use App\Models\TicketMessage;

/** On 'eloquent.created: App\Models\TicketMessage': attach the author's staged uploads to the new message. */
class BindStagedAttachments
{
    public function handle($message)
    {
        if (!$message instanceof TicketMessage) {
            return;
        }
        try {
            TicketAttachmentService::bindStaged($message);
        } catch (\Throwable $e) {
            // a failure here must never block the ticket reply itself
            report($e);
        }
    }
}
