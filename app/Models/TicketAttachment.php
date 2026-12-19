<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Image attached to a ticket message (table v2_ticket_attachment, database/ext/80-account.sql).
 * The file is storage/app/ext-tickets/{file_name}; never expose file_name to clients.
 *
 * @property int $id
 * @property int $ticket_id
 * @property int|null $message_id   NULL while staged for the uploader's next message
 * @property int $uploader_id
 * @property string $file_name
 * @property string $mime
 * @property int $size
 * @property int $width
 * @property int $height
 */
class TicketAttachment extends Model
{
    protected $table = 'v2_ticket_attachment';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $hidden = ['file_name'];
    protected $casts = [
        'ticket_id' => 'integer',
        'message_id' => 'integer',
        'uploader_id' => 'integer',
        'size' => 'integer',
        'width' => 'integer',
        'height' => 'integer',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp'
    ];
}
