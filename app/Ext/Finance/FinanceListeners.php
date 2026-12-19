<?php

namespace App\Ext\Finance;

use Illuminate\Contracts\Events\Dispatcher;

/** Event subscriber of the finance area (registered in EventServiceProvider::$subscribe). */
class FinanceListeners
{
    public function subscribe(Dispatcher $events): void
    {
        $events->listen(BalanceLedger::EVENT, [self::class, 'onBalanceChanged']);
    }

    public function onBalanceChanged($payload): void
    {
        BalanceLedger::record($payload);
    }
}
