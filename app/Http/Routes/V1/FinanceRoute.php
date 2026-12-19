<?php
namespace App\Http\Routes\V1;

use Illuminate\Contracts\Routing\Registrar;

/**
 * Area "finance": balance ledger + top-up page, order refunds, finance reports, coupon rules.
 */
class FinanceRoute
{
    public function map(Registrar $router)
    {
        $router->group([
            'prefix' => config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key')))),
            'middleware' => ['admin', 'log'],
        ], function ($router) {
            $router->get('/ext/finance/ledger/fetch', 'V1\\Admin\\BalanceLedgerController@fetch');
            $router->get('/ext/finance/refund/order', 'V1\\Admin\\OrderRefundController@order');
            $router->post('/ext/finance/refund/create', 'V1\\Admin\\OrderRefundController@create');
            $router->get('/ext/finance/refund/fetch', 'V1\\Admin\\OrderRefundController@fetch');
            $router->get('/ext/finance/report/fetch', 'V1\\Admin\\FinanceReportController@fetch');
            $router->get('/ext/finance/report/export', 'V1\\Admin\\FinanceReportController@export');
            $router->get('/ext/finance/coupon/summary', 'V1\\Admin\\CouponRuleController@summary');
            $router->post('/ext/finance/coupon/rule/save', 'V1\\Admin\\CouponRuleController@save');
            $router->get('/ext/finance/coupon/orders', 'V1\\Admin\\CouponRuleController@orders');
        });
        $router->group([
            'prefix' => 'user',
            'middleware' => 'user',
        ], function ($router) {
            $router->get('/ext/finance/deposit/info', 'V1\\User\\BalanceController@depositInfo');
            $router->get('/ext/finance/deposit/bonus', 'V1\\User\\BalanceController@bonusPreview');
            $router->get('/ext/finance/ledger', 'V1\\User\\BalanceController@ledger');
        });
    }
}
