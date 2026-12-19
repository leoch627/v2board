<?php

namespace App\Console\Commands;

use App\Ext\TwoFactor\TwoFactorService;
use App\Models\User;
use Illuminate\Console\Command;

/** Emergency reset when an admin lost the authenticator (e.g. with "force 2FA for admins" on). */
class ExtTwoFactorReset extends Command
{
    protected $signature = 'ext:2fa-reset {email : 用户邮箱}';
    protected $description = '重置指定用户的两步验证（丢失验证器时使用）';

    public function handle()
    {
        $user = User::where('email', $this->argument('email'))->first();
        if (!$user) {
            $this->error('用户不存在');
            return 1;
        }
        if (!TwoFactorService::reset((int)$user->id)) {
            $this->info('该用户未开启两步验证');
            return 0;
        }
        $this->info('已重置用户 ' . $user->email . ' 的两步验证');
        return 0;
    }
}
