<?php

namespace App\Ext\PublicConfig;

use App\Ext\Account\AccountDeletionService;
use App\Ext\Settings\AccountSettings;
use App\Ext\TicketAttachment\TicketAttachmentService;

/** Feature switches of the account area for the JS modules. No secrets here. */
class Account
{
    public static function get(string $mode): array
    {
        $attachments = [
            'enabled' => TicketAttachmentService::enabled(),
            'max_kb' => TicketAttachmentService::maxKb(),
            'max_count' => TicketAttachmentService::maxCount(),
        ];
        if ($mode !== 'user') {
            return ['ticketAttachment' => $attachments];
        }
        return [
            'ticketAttachment' => $attachments,
            'account' => [
                'export' => (bool)(int)AccountSettings::get('account_export_enable'),
                'delete' => AccountDeletionService::enabled(),
                'devices' => (bool)(int)AccountSettings::get('account_devices_enable'),
            ],
        ];
    }
}
