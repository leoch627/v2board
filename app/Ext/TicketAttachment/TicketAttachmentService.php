<?php

namespace App\Ext\TicketAttachment;

use App\Ext\Settings\TicketAttachmentSettings;
use App\Models\Ticket;
use App\Models\TicketAttachment;
use App\Models\TicketMessage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Ticket image attachments (#19).
 *
 * Files: storage/app/ext-tickets/<32 hex>.<ext> on the 'local' disk (not web accessible),
 * served only through the authenticated endpoints (ticket owner or admin).
 * Type is taken from the file content (getimagesize + finfo must agree), never from
 * the client's name or Content-Type; only jpeg / png / webp / gif.
 *
 * Which message an upload belongs to: if the uploader wrote the latest message of the
 * ticket (e.g. a user waiting for the first reply) it is attached to that message;
 * otherwise it is staged (message_id NULL) and bound to the uploader's next message on
 * that ticket when it is created (listener BindStagedAttachments on TicketMessage::created).
 * Staged uploads older than STAGED_TTL are removed by `ticket-attachment:cleanup`.
 */
class TicketAttachmentService
{
    const DIR = 'ext-tickets';
    const STAGED_TTL = 86400;
    const MAX_PIXELS = 50000000;
    const TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];

    public static function enabled(): bool
    {
        return (bool)(int)TicketAttachmentSettings::get('ticket_attachment_enable');
    }

    public static function maxKb(): int
    {
        return max(1, (int)TicketAttachmentSettings::get('ticket_attachment_max_kb'));
    }

    public static function maxCount(): int
    {
        return max(1, (int)TicketAttachmentSettings::get('ticket_attachment_max_count'));
    }

    public static function disk()
    {
        return Storage::disk('local');
    }

    public static function path(TicketAttachment $a): string
    {
        return self::DIR . '/' . $a->file_name;
    }

    /**
     * @throws TicketAttachmentException
     */
    public function store(Ticket $ticket, int $uploaderId, UploadedFile $file): TicketAttachment
    {
        if (!$file->isValid()) {
            throw new TicketAttachmentException('上传失败');
        }
        $size = (int)$file->getSize();
        if ($size <= 0 || $size > self::maxKb() * 1024) {
            throw new TicketAttachmentException('图片不能超过 ' . self::maxKb() . ' KB');
        }
        $tmp = $file->getRealPath();
        $info = $tmp ? @getimagesize($tmp) : false;
        $finfo = $tmp ? (new \finfo(FILEINFO_MIME_TYPE))->file($tmp) : false;
        if (!$info || !isset(self::TYPES[$info['mime'] ?? '']) || $finfo !== $info['mime']) {
            throw new TicketAttachmentException('仅支持 jpg / png / webp / gif 图片');
        }
        $width = (int)$info[0];
        $height = (int)$info[1];
        if ($width <= 0 || $height <= 0 || $width * $height > self::MAX_PIXELS) {
            throw new TicketAttachmentException('图片尺寸无效或过大');
        }

        $messageId = $this->targetMessageId($ticket, $uploaderId);
        $query = TicketAttachment::where('ticket_id', $ticket->id);
        if ($messageId) {
            $query->where('message_id', $messageId);
        } else {
            $query->whereNull('message_id')->where('uploader_id', $uploaderId)
                ->where('created_at', '>=', time() - self::STAGED_TTL);
        }
        if ($query->count() >= self::maxCount()) {
            throw new TicketAttachmentException('每条消息最多 ' . self::maxCount() . ' 张图片');
        }

        $mime = $info['mime'];
        $name = bin2hex(random_bytes(16)) . '.' . self::TYPES[$mime];
        if (self::disk()->putFileAs(self::DIR, $file, $name) === false) {
            throw new TicketAttachmentException('保存失败');
        }
        return TicketAttachment::create([
            'ticket_id' => $ticket->id,
            'message_id' => $messageId,
            'uploader_id' => $uploaderId,
            'file_name' => $name,
            'mime' => $mime,
            'size' => $size,
            'width' => $width,
            'height' => $height,
        ]);
    }

    /** The uploader's own latest message if it is the latest message of the ticket. */
    private function targetMessageId(Ticket $ticket, int $uploaderId): ?int
    {
        $last = TicketMessage::where('ticket_id', $ticket->id)->orderBy('id', 'DESC')->first();
        if ($last && (int)$last->user_id === $uploaderId) {
            return (int)$last->id;
        }
        return null;
    }

    /** Binds the author's staged uploads to a newly created message. */
    public static function bindStaged(TicketMessage $message): int
    {
        return TicketAttachment::where('ticket_id', $message->ticket_id)
            ->where('uploader_id', $message->user_id)
            ->whereNull('message_id')
            ->where('created_at', '>=', time() - self::STAGED_TTL)
            ->update(['message_id' => $message->id, 'updated_at' => time()]);
    }

    /**
     * Attachments visible to $viewerId on a ticket: all bound ones plus the viewer's own staged ones.
     */
    public function listForTicket(int $ticketId, int $viewerId): array
    {
        return TicketAttachment::where('ticket_id', $ticketId)
            ->where(function ($q) use ($viewerId) {
                $q->whereNotNull('message_id')->orWhere('uploader_id', $viewerId);
            })
            ->orderBy('id')
            ->get()
            ->map(function (TicketAttachment $a) use ($viewerId) {
                return self::present($a, $viewerId);
            })->all();
    }

    public static function present(TicketAttachment $a, int $viewerId): array
    {
        return [
            'id' => (int)$a->id,
            'ticket_id' => (int)$a->ticket_id,
            'message_id' => $a->message_id === null ? null : (int)$a->message_id,
            'mime' => $a->mime,
            'size' => (int)$a->size,
            'width' => (int)$a->width,
            'height' => (int)$a->height,
            'mine' => (int)$a->uploader_id === $viewerId,
            'created_at' => (int)$a->getRawOriginal('created_at'),
        ];
    }

    public static function delete(TicketAttachment $a): void
    {
        self::disk()->delete(self::path($a));
        $a->delete();
    }

    public static function deleteForTickets(array $ticketIds): int
    {
        if (!$ticketIds) return 0;
        $n = 0;
        TicketAttachment::whereIn('ticket_id', $ticketIds)->chunkById(200, function ($rows) use (&$n) {
            foreach ($rows as $a) { self::delete($a); $n++; }
        });
        return $n;
    }

    public static function deleteByUploader(int $uploaderId): int
    {
        $n = 0;
        TicketAttachment::where('uploader_id', $uploaderId)->chunkById(200, function ($rows) use (&$n) {
            foreach ($rows as $a) { self::delete($a); $n++; }
        });
        return $n;
    }

    /** Removes expired staged uploads and attachments whose ticket no longer exists. */
    public static function cleanup(): int
    {
        $n = 0;
        TicketAttachment::whereNull('message_id')->where('created_at', '<', time() - self::STAGED_TTL)
            ->chunkById(200, function ($rows) use (&$n) {
                foreach ($rows as $a) { self::delete($a); $n++; }
            });
        TicketAttachment::whereNotExists(function ($q) {
            $q->selectRaw('1')->from('v2_ticket')->whereColumn('v2_ticket.id', 'v2_ticket_attachment.ticket_id');
        })->chunkById(200, function ($rows) use (&$n) {
            foreach ($rows as $a) { self::delete($a); $n++; }
        });
        return $n;
    }

    /** HTTP response streaming the image with safe headers. */
    public static function response(TicketAttachment $a)
    {
        $disk = self::disk();
        $path = self::path($a);
        if (!$disk->exists($path)) {
            abort(404, '文件不存在');
        }
        $ext = self::TYPES[$a->mime] ?? 'bin';
        return response($disk->get($path), 200, [
            'Content-Type' => isset(self::TYPES[$a->mime]) ? $a->mime : 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="ticket-' . (int)$a->ticket_id . '-' . (int)$a->id . '.' . $ext . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}
