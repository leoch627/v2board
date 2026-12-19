<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * TOTP two-factor state of one user (table v2_user_two_factor, see database/ext/40-auth.sql).
 * Never expose `secret` or `recovery_codes` through an API: use App\Ext\TwoFactor\TwoFactorService.
 *
 * @property int $id
 * @property int $user_id
 * @property string $secret          encrypted base32 secret
 * @property int $enabled            0 = enrolment pending, 1 = active
 * @property int $last_used_step     last accepted TOTP step (replay protection)
 * @property string|null $recovery_codes  JSON list of hashed one-time codes
 * @property int|null $enabled_at
 */
class UserTwoFactor extends Model
{
    protected $table = 'v2_user_two_factor';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $hidden = ['secret', 'recovery_codes'];
    protected $casts = [
        'user_id' => 'integer',
        'enabled' => 'integer',
        'last_used_step' => 'integer',
        'enabled_at' => 'integer',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp'
    ];
}
