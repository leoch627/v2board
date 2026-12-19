<?php

namespace App\Http\Controllers\V1\User;

use App\Ext\TicketAttachment\TicketAttachmentException;
use App\Ext\TicketAttachment\TicketAttachmentService;
use App\Http\Controllers\Controller;
use App\Models\Ticket;
use App\Models\TicketAttachment;
use Illuminate\Http\Request;

/**
 * Ticket image attachments for the ticket owner (#19). Routes: AccountRoute.php.
 */
class TicketAttachmentController extends Controller
{
    private function ownTicket(Request $request, $ticketId): Ticket
    {
        $ticket = Ticket::where('id', (int)$ticketId)->where('user_id', $request->user['id'])->first();
        if (!$ticket) {
            abort(404, __('Ticket does not exist'));
        }
        return $ticket;
    }

    private function ownAttachment(Request $request): TicketAttachment
    {
        $request->validate(['id' => 'required|integer|min:1']);
        $a = TicketAttachment::find((int)$request->input('id'));
        if (!$a) {
            abort(404, '附件不存在');
        }
        $ticket = $this->ownTicket($request, $a->ticket_id);
        // staged uploads are private to their uploader until the message is sent
        if ($a->message_id === null && (int)$a->uploader_id !== (int)$request->user['id']) {
            abort(404, '附件不存在');
        }
        $a->setRelation('ticket', $ticket);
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
        $ticket = $this->ownTicket($request, $request->input('ticket_id'));
        if ($ticket->status) {
            abort(422, __('The ticket is closed and cannot be replied'));
        }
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
        $ticket = $this->ownTicket($request, $request->input('ticket_id'));
        return response(['data' => (new TicketAttachmentService())->listForTicket($ticket->id, (int)$request->user['id'])]);
    }

    public function file(Request $request)
    {
        return TicketAttachmentService::response($this->ownAttachment($request));
    }

    public function delete(Request $request)
    {
        $a = $this->ownAttachment($request);
        if ((int)$a->uploader_id !== (int)$request->user['id']) {
            abort(403, '只能删除自己上传的图片');
        }
        if ($a->ticket->status) {
            abort(422, __('The ticket is closed and cannot be replied'));
        }
        TicketAttachmentService::delete($a);
        return response(['data' => true]);
    }
}
