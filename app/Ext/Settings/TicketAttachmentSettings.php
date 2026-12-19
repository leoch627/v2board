<?php

namespace App\Ext\Settings;

/** Settings of ticket image attachments (#19). See app/Ext/TicketAttachment. */
class TicketAttachmentSettings
{
    const DEFAULTS = [
        'ticket_attachment_enable' => 0,
        'ticket_attachment_max_kb' => 2048,
        'ticket_attachment_max_count' => 3,
    ];

    public static function get(string $key)
    {
        return config('v2board.' . $key, self::DEFAULTS[$key] ?? null);
    }

    public static function definitions(): array
    {
        return [
            'group' => 'ticket_attachment',
            'title' => '工单图片附件',
            'order' => 81,
            'fields' => [
                'ticket_attachment_enable' => [
                    'label' => '启用工单图片附件',
                    'type' => 'switch',
                    'default' => self::DEFAULTS['ticket_attachment_enable'],
                    'help' => '用户和管理员可在工单对话中上传 jpg / png / webp / gif 图片。文件保存在 storage/app/ext-tickets（不可公开访问），仅工单所属用户和管理员可查看。',
                ],
                'ticket_attachment_max_kb' => [
                    'label' => '单张图片大小上限（KB）',
                    'type' => 'number',
                    'default' => self::DEFAULTS['ticket_attachment_max_kb'],
                    'rules' => 'integer|min:16|max:20480',
                ],
                'ticket_attachment_max_count' => [
                    'label' => '每条消息最多图片数',
                    'type' => 'number',
                    'default' => self::DEFAULTS['ticket_attachment_max_count'],
                    'rules' => 'integer|min:1|max:10',
                ],
            ],
        ];
    }
}
