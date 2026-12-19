<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Third-party account binding (table v2_user_oauth, see database/ext/20-oauth.sql).
 *
 * @property int $id
 * @property int $user_id
 * @property string $provider          github | google | telegram
 * @property string $provider_user_id  stable id at the provider (never the username)
 * @property string|null $provider_username
 * @property string|null $provider_email
 */
class UserOAuth extends Model
{
    protected $table = 'v2_user_oauth';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'user_id' => 'integer',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp'
    ];
}
