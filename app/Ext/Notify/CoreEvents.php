<?php

namespace App\Ext\Notify;

use App\Models\Order;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

/**
 * Fires the cross-feature ext.* events (see briefs/events.md) from core flows, so each core edit
 * is a single line. Payloads are plain arrays without secrets; a listener error never breaks the
 * core flow.
 */
class CoreEvents
{
    public static function userRegistered(User $user, string $via = 'email'): void
    {
        self::fire('ext.user.registered', [
            'user_id' => (int)$user->id,
            'email' => $user->email,
            'invite_user_id' => $user->invite_user_id ? (int)$user->invite_user_id : null,
            'plan_id' => $user->plan_id ? (int)$user->plan_id : null,
            'via' => $via,
        ]);
    }

    public static function orderPaid(Order $order): void
    {
        self::fire('ext.order.paid', [
            'order_id' => (int)$order->id,
            'trade_no' => $order->trade_no,
            'user_id' => (int)$order->user_id,
            'total_amount' => (int)$order->total_amount,
            'type' => (int)$order->type,
            'plan_id' => $order->plan_id ? (int)$order->plan_id : null,
            'period' => $order->period,
            'paid_at' => (int)$order->paid_at,
        ]);
    }

    public static function ticketCreated(Ticket $ticket): void
    {
        self::fire('ext.ticket.created', self::ticketPayload($ticket, (int)$ticket->user_id, false));
    }

    public static function ticketReplied(Ticket $ticket, int $replyUserId, bool $byStaff): void
    {
        self::fire('ext.ticket.replied', self::ticketPayload($ticket, $replyUserId, $byStaff));
    }

    private static function ticketPayload(Ticket $ticket, int $actorId, bool $byStaff): array
    {
        return [
            'ticket_id' => (int)$ticket->id,
            'user_id' => (int)$ticket->user_id,
            'subject' => (string)$ticket->subject,
            'level' => (int)$ticket->level,
            'reply_user_id' => $actorId,
            'by_staff' => $byStaff,
        ];
    }

    private static function fire(string $event, array $payload): void
    {
        try {
            Event::dispatch($event, [$payload]);
        } catch (\Throwable $e) {
            Log::warning("{$event} listener failed: " . $e->getMessage());
        }
    }
}
