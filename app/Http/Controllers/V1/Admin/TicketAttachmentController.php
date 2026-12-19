<?php

namespace App\Http\Controllers\V1\Admin;

use App\Ext\TicketAttachment\TicketAttachmentException;
use App\Ext\TicketAttachment\TicketAttachmentService;
use App\Http\Controllers\Controller;
use App\Models\Ticket;
use App\Models\TicketAttachment;
use Illuminate\Http\Request;

/**
 * Ticket image attachments in the admin ticket view (#19). Routes: AccountRoute.php.
 */
class TicketAttachmentController extends Controller
{
    private function ticket($ticketId): Ticket
    {
        $ticket = Ticket::find((int)$ticketId);
        if (!$ticket) {
            abort(404, '工单不存在');
        }
        return $ticket;
    }

    private function attachment(Request $request): TicketAttachment
    {
        $request->validate(['id' => 'required|integer|min:1']);
        $a = TicketAttachment::find((int)$request->input('id'));
        if (!$a || ($a->message_id === null && (int)$a->uploader_id !== (int)$request->user['id'])) {
            abort(404, '附件不存在');
        }
        return $a;
    }

    public function upload(Request $request)
    {
        if (!TicketAttachmentService::enabled()) {
            abort(403, '工单附件未开启');
        }
        $request->validate([
            'ticket_id' => 'required|integer|min:1',
            'file' => 'required|file',
        ]);
        $ticket = $this->ticket($request->input('ticket_id'));
        try {
            $a = (new TicketAttachmentService())->store($ticket, (int)$request->user['id'], $request->file('file'));
        } catch (TicketAttachmentException $e) {
            abort(422, $e->getMessage());
        }
        return response(['data' => TicketAttachmentService::present($a, (int)$request->user['id'])]);
    }

    public function fetch(Request $request)
    {
        $request->validate(['ticket_id' => 'required|integer|min:1']);
        $ticket = $this->ticket($request->input('ticket_id'));
        return response(['data' => (new TicketAttachmentService())->listForTicket($ticket->id, (int)$request->user['id'])]);
    }

    public function file(Request $request)
    {
        return TicketAttachmentService::response($this->attachment($request));
    }

    public function delete(Request $request)
    {
        TicketAttachmentService::delete($this->attachment($request));
        return response(['data' => true]);
    }
}
