<?php

namespace App\Ext\Finance;

use App\Models\CommissionLog;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\Payment;

/**
 * Finance report (area: finance). All money in cents; periods in the app timezone.
 *
 * Per period (day or month):
 *  - order_count      paid orders with a gateway amount (total_amount > 0), status 1/3/4
 *  - income           sum of total_amount of those orders (what the gateway collected, w/o fee)
 *  - handling_fee     sum of handling_amount of those orders
 *  - deposit_income   part of income that came from top-up orders
 *  - balance_paid     balance spent on orders (balance_amount; not new money)
 *  - commission       commission paid out (v2_commission_log.get_amount)
 *  - refund_total / refund_balance / refund_original   refunds (v2_order_refund) by creation time
 *  - commission_clawback   commission taken back from inviters by refunds
 *  - net_income       income - refund_total - commission + commission_clawback
 * An order counts in the period of its paid_at (created_at when paid_at is empty).
 * Channels: income per payment method for the whole range, with its share of income.
 */
class FinanceReport
{
    const MAX_DAYS = 366;
    const MAX_MONTHS = 60;
    const PAID_STATUSES = [1, 3, 4];
    const METRICS = ['order_count', 'income', 'handling_fee', 'deposit_income', 'balance_paid', 'commission',
        'refund_total', 'refund_balance', 'refund_original', 'commission_clawback', 'net_income'];

    /**
     * @param string $startDate Y-m-d (inclusive)
     * @param string $endDate   Y-m-d (inclusive)
     * @param string $group     day|month
     */
    public static function build(string $startDate, string $endDate, string $group = 'day'): array
    {
        $start = strtotime($startDate . ' 00:00:00');
        $end = strtotime($endDate . ' 00:00:00 +1 day');
        if ($start === false || $end === false || $end <= $start) {
            throw new \InvalidArgumentException('日期范围无效');
        }
        if ($group === 'month') {
            $start = strtotime(date('Y-m-01 00:00:00', $start));
            $end = strtotime(date('Y-m-01 00:00:00', $end - 1) . ' +1 month');
        }
        $buckets = self::buckets($start, $end, $group);
        if (count($buckets) > ($group === 'month' ? self::MAX_MONTHS : self::MAX_DAYS)) {
            throw new \InvalidArgumentException($group === 'month' ? '按月统计最多 ' . self::MAX_MONTHS . ' 个月' : '按日统计最多 ' . self::MAX_DAYS . ' 天');
        }
        $rows = [];
        foreach ($buckets as $key) {
            $rows[$key] = array_merge(['period' => $key], array_fill_keys(self::METRICS, 0));
        }
        $format = $group === 'month' ? 'Y-m' : 'Y-m-d';
        $channels = [];

        $orders = Order::query()
            ->whereIn('status', self::PAID_STATUSES)
            ->where(function ($q) use ($start, $end) {
                $q->whereBetween('paid_at', [$start, $end - 1])
                    ->orWhere(function ($q) use ($start, $end) {
                        $q->whereNull('paid_at')->whereBetween('created_at', [$start, $end - 1]);
                    });
            })
            ->select(['id', 'type', 'period', 'payment_id', 'total_amount', 'handling_amount', 'balance_amount', 'paid_at', 'created_at'])
            ->cursor();
        foreach ($orders as $order) {
            $at = (int)($order->paid_at ?: $order->getRawOriginal('created_at'));
            $key = date($format, $at);
            if (!isset($rows[$key])) continue;
            $total = (int)$order->total_amount;
            $rows[$key]['balance_paid'] += (int)$order->balance_amount;
            if ($total <= 0) continue;
            $rows[$key]['order_count']++;
            $rows[$key]['income'] += $total;
            $rows[$key]['handling_fee'] += (int)$order->handling_amount;
            if ((int)$order->type === 9 || $order->period === 'deposit') {
                $rows[$key]['deposit_income'] += $total;
            }
            $pid = $order->payment_id ? (int)$order->payment_id : 0;
            if (!isset($channels[$pid])) $channels[$pid] = ['payment_id' => $pid, 'order_count' => 0, 'income' => 0, 'handling_fee' => 0];
            $channels[$pid]['order_count']++;
            $channels[$pid]['income'] += $total;
            $channels[$pid]['handling_fee'] += (int)$order->handling_amount;
        }

        foreach (CommissionLog::whereBetween('created_at', [$start, $end - 1])->select(['get_amount', 'created_at'])->cursor() as $log) {
            $key = date($format, (int)$log->getRawOriginal('created_at'));
            if (isset($rows[$key])) $rows[$key]['commission'] += (int)$log->get_amount;
        }

        foreach (OrderRefund::whereBetween('created_at', [$start, $end - 1])->select(['amount', 'method', 'commission_clawback', 'created_at'])->cursor() as $refund) {
            $key = date($format, (int)$refund->created_at);
            if (!isset($rows[$key])) continue;
            $rows[$key]['refund_total'] += (int)$refund->amount;
            $rows[$key][$refund->method === 'balance' ? 'refund_balance' : 'refund_original'] += (int)$refund->amount;
            $rows[$key]['commission_clawback'] += (int)$refund->commission_clawback;
        }

        $totals = array_merge(['period' => '合计'], array_fill_keys(self::METRICS, 0));
        foreach ($rows as $key => $row) {
            $rows[$key]['net_income'] = $row['income'] - $row['refund_total'] - $row['commission'] + $row['commission_clawback'];
            foreach (self::METRICS as $m) $totals[$m] += $rows[$key][$m];
        }

        $names = Payment::whereIn('id', array_filter(array_keys($channels)))->get(['id', 'name', 'payment'])->keyBy('id');
        $channelIncome = array_sum(array_column($channels, 'income'));
        $channelList = [];
        foreach ($channels as $pid => $c) {
            if ($pid === 0) {
                $c['name'] = '手动标记已支付 / 未记录支付方式';
                $c['payment'] = null;
            } elseif (isset($names[$pid])) {
                $c['name'] = $names[$pid]->name;
                $c['payment'] = $names[$pid]->payment;
            } else {
                $c['name'] = '支付方式 #' . $pid . '（已删除）';
                $c['payment'] = null;
            }
            $c['share'] = $channelIncome > 0 ? round($c['income'] * 100 / $channelIncome, 2) : 0;
            $channelList[] = $c;
        }
        usort($channelList, function ($a, $b) { return $b['income'] <=> $a['income']; });

        return [
            'start_date' => date('Y-m-d', $start),
            'end_date' => date('Y-m-d', $end - 1),
            'group' => $group,
            'rows' => array_values($rows),
            'totals' => $totals,
            'channels' => $channelList,
        ];
    }

    private static function buckets(int $start, int $end, string $group): array
    {
        $keys = [];
        $cursor = $start;
        $guard = 0;
        while ($cursor < $end && $guard++ < 4000) {
            $keys[] = date($group === 'month' ? 'Y-m' : 'Y-m-d', $cursor);
            $cursor = strtotime($group === 'month' ? '+1 month' : '+1 day', $cursor);
        }
        return $keys;
    }

    /** Excel-compatible CSV (UTF-8 with BOM), money in yuan. */
    public static function toCsv(array $report): string
    {
        $money = function ($cents) { return number_format($cents / 100, 2, '.', ''); };
        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['财务报表', $report['start_date'] . ' ~ ' . $report['end_date'], $report['group'] === 'month' ? '按月' : '按日']);
        fputcsv($out, ['周期', '订单数', '收入', '手续费', '其中充值收入', '余额消费', '佣金支出', '退款合计', '退款-退回余额', '退款-原路退回', '佣金追回', '净收入']);
        foreach (array_merge($report['rows'], [$report['totals']]) as $row) {
            fputcsv($out, [
                $row['period'], $row['order_count'], $money($row['income']), $money($row['handling_fee']), $money($row['deposit_income']),
                $money($row['balance_paid']), $money($row['commission']), $money($row['refund_total']), $money($row['refund_balance']),
                $money($row['refund_original']), $money($row['commission_clawback']), $money($row['net_income']),
            ]);
        }
        fputcsv($out, []);
        fputcsv($out, ['支付渠道', '订单数', '收入', '手续费', '占比(%)']);
        foreach ($report['channels'] as $c) {
            fputcsv($out, [self::csvCell($c['name']), $c['order_count'], $money($c['income']), $money($c['handling_fee']), $c['share']]);
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);
        return $csv;
    }

    /** Neutralise spreadsheet formulas (CSV injection) in admin-controlled text. */
    public static function csvCell($value): string
    {
        $value = (string)$value;
        return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
    }
}
