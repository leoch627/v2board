<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Self-service account deletion request (table v2_account_deletion, database/ext/80-account.sql).
 *
 * @property int $id
 * @property int $user_id
 * @property int $status        0 pending, 1 done, 2 cancelled
 * @property string|null $request_ip
 * @property int $requested_at
 * @property int $execute_at
 * @property int|null $cancelled_at
 * @property string|null $cancel_reason  login | user | admin
 * @property int|null $done_at
 */
class AccountDeletion extends Model
{
    const STATUS_PENDING = 0;
    const STATUS_DONE = 1;
    const STATUS_CANCELLED = 2;

    protected $table = 'v2_account_deletion';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'user_id' => 'integer',
        'status' => 'integer',
        'requested_at' => 'integer',
        'execute_at' => 'integer',
        'cancelled_at' => 'integer',
        'done_at' => 'integer',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp'
    ];
}
