<?php

namespace Tests\Feature\Finance;

use App\Ext\Finance\FinanceReport;
use App\Models\CommissionLog;
use App\Models\OrderRefund;

class FinanceReportTest extends FinanceTestCase
{
    private function ts(string $datetime): int
    {
        return strtotime($datetime);
    }

    private function seedData(): array
    {
        $user = $this->createUser();
        $alipay = $this->createPayment(['name' => '支付宝']);
        $wechat = $this->createPayment(['name' => '微信']);
        $o1 = $this->createOrder($user, ['total_amount' => 1000, 'handling_amount' => 30, 'payment_id' => $alipay->id, 'paid_at' => $this->ts('2026-03-01 10:00'), 'created_at' => $this->ts('2026-03-01 09:59')]);
        $this->createOrder($user, ['total_amount' => 3000, 'payment_id' => $wechat->id, 'type' => 9, 'period' => 'deposit', 'paid_at' => $this->ts('2026-03-01 23:59:59')]);
        $this->createOrder($user, ['total_amount' => 0, 'balance_amount' => 500, 'paid_at' => $this->ts('2026-03-02 08:00')]);
        // renewal by balance: no paid_at, counted by created_at
        $this->createOrder($user, ['total_amount' => 0, 'balance_amount' => 200, 'paid_at' => null, 'created_at' => $this->ts('2026-03-02 09:00')]);
        $this->createOrder($user, ['total_amount' => 600, 'payment_id' => $alipay->id, 'paid_at' => $this->ts('2026-04-05 12:00')]);
        // admin marked paid: no payment_id
        $this->createOrder($user, ['total_amount' => 400, 'paid_at' => $this->ts('2026-03-03 12:00')]);
        // excluded: unpaid / cancelled / out of range
        $this->createOrder($user, ['total_amount' => 9999, 'status' => 0, 'paid_at' => $this->ts('2026-03-01 12:00')]);
        $this->createOrder($user, ['total_amount' => 9999, 'status' => 2, 'paid_at' => $this->ts('2026-03-01 12:00')]);
        $this->createOrder($user, ['total_amount' => 9999, 'paid_at' => $this->ts('2026-02-28 23:59:59')]);

        CommissionLog::create(['invite_user_id' => 1, 'user_id' => $user->id, 'trade_no' => $o1->trade_no, 'order_amount' => 1000, 'get_amount' => 100, 'created_at' => $this->ts('2026-03-02 01:00')]);
        foreach ([['2026-03-02 02:00', 300, 'balance', 20], ['2026-03-03 02:00', 100, 'original', 0]] as $r) {
            OrderRefund::create(['order_id' => $o1->id, 'trade_no' => $o1->trade_no, 'user_id' => $user->id, 'amount' => $r[1], 'method' => $r[2], 'commission_clawback' => $r[3], 'created_at' => $this->ts($r[0])]);
        }
        return [$alipay, $wechat];
    }

    public function testDailyAggregates()
    {
        [$alipay, $wechat] = $this->seedData();
        $report = FinanceReport::build('2026-03-01', '2026-03-03', 'day');
        $rows = collect($report['rows'])->keyBy('period');
        $this->assertSame(['2026-03-01', '2026-03-02', '2026-03-03'], $rows->keys()->all());

        $d1 = $rows['2026-03-01'];
        $this->assertSame([2, 4000, 30, 3000, 0], [$d1['order_count'], $d1['income'], $d1['handling_fee'], $d1['deposit_income'], $d1['balance_paid']]);
        $this->assertSame(4000, $d1['net_income']);
        $d2 = $rows['2026-03-02'];
        $this->assertSame([0, 0, 700, 100, 300, 300, 0, 20], [$d2['order_count'], $d2['income'], $d2['balance_paid'], $d2['commission'], $d2['refund_total'], $d2['refund_balance'], $d2['refund_original'], $d2['commission_clawback']]);
        $this->assertSame(0 - 300 - 100 + 20, $d2['net_income']);
        $d3 = $rows['2026-03-03'];
        $this->assertSame([1, 400, 100, 100], [$d3['order_count'], $d3['income'], $d3['refund_total'], $d3['refund_original']]);

        $t = $report['totals'];
        $this->assertSame([3, 4400, 700, 100, 400, 20], [$t['order_count'], $t['income'], $t['balance_paid'], $t['commission'], $t['refund_total'], $t['commission_clawback']]);
        $this->assertSame(4400 - 400 - 100 + 20, $t['net_income']);

        $channels = collect($report['channels'])->keyBy('payment_id');
        $this->assertSame([3000, 1, 68.18], [$channels[$wechat->id]['income'], $channels[$wechat->id]['order_count'], $channels[$wechat->id]['share']]);
        $this->assertSame([1000, 30, 22.73, '支付宝'], [$channels[$alipay->id]['income'], $channels[$alipay->id]['handling_fee'], $channels[$alipay->id]['share'], $channels[$alipay->id]['name']]);
        $this->assertSame(400, $channels[0]['income']);
        $this->assertSame($wechat->id, $report['channels'][0]['payment_id']); // sorted by income
    }

    public function testMonthlyGroupingAndEmptyPeriods()
    {
        $this->seedData();
        $report = FinanceReport::build('2026-03-15', '2026-05-02', 'month');
        $this->assertSame('2026-03-01', $report['start_date']);
        $this->assertSame('2026-05-31', $report['end_date']);
        $rows = collect($report['rows'])->keyBy('period');
        $this->assertSame(['2026-03', '2026-04', '2026-05'], $rows->keys()->all());
        $this->assertSame(4400, $rows['2026-03']['income']);
        $this->assertSame(600, $rows['2026-04']['income']);
        $this->assertSame(0, $rows['2026-05']['income']);
        $this->assertSame(5000, $report['totals']['income']);
    }

    public function testRangeValidation()
    {
        $this->expectException(\InvalidArgumentException::class);
        FinanceReport::build('2026-03-02', '2026-03-01', 'day');
    }

    public function testAdminJsonAndCsvEndpoints()
    {
        $this->seedData();
        $admin = $this->createAdmin();
        $h = $this->asUser($admin);
        $res = $this->getJson($this->adminApi('/ext/finance/report/fetch?start_date=2026-03-01&end_date=2026-03-31&group=day'), $h)->assertOk();
        $this->assertCount(31, $res->json('data.rows'));
        $this->assertSame(4400, $res->json('data.totals.income'));

        $csv = $this->get($this->adminApi('/ext/finance/report/export?start_date=2026-03-01&end_date=2026-04-30&group=month'), $h);
        $csv->assertOk();
        $this->assertStringContainsString('text/csv', $csv->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename="finance-report-2026-03-01-2026-04-30-month.csv"', $csv->headers->get('Content-Disposition'));
        $body = $csv->getContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);
        $this->assertStringContainsString('2026-03,3,44.00,0.30,30.00,7.00,1.00,4.00,3.00,1.00,0.20,39.20', $body);
        $this->assertStringContainsString('合计,4,50.00', $body);
        $this->assertStringContainsString('微信,1,30.00', $body);

        $this->getJson($this->adminApi('/ext/finance/report/fetch?start_date=2025-01-01&end_date=2026-03-01&group=day'), $h)->assertStatus(422);
        $this->getJson($this->adminApi('/ext/finance/report/fetch?group=week'), $h)->assertStatus(422);
        $this->getJson($this->adminApi('/ext/finance/report/fetch'), $h)->assertOk(); // defaults: last 30 days
        $this->getJson($this->adminApi('/ext/finance/report/fetch'), $this->asUser($this->createUser()))->assertStatus(403);
    }

    public function testCsvCellNeutralisesFormulas()
    {
        $this->assertSame("'=1+1", FinanceReport::csvCell('=1+1'));
        $this->assertSame('支付宝', FinanceReport::csvCell('支付宝'));
    }
}
