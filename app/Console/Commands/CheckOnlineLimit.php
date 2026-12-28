<?php

namespace App\Console\Commands;

use App\Services\OnlineLimitService;
use Illuminate\Console\Command;

class CheckOnlineLimit extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'check:onlineLimit';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '按套餐检查同时在线';

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        if (config('online_limit.mode', 'off') === 'off') return;
        (new OnlineLimitService())->run();
    }
}
