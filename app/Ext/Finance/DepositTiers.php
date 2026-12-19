<?php

namespace App\Ext\Finance;

/** Parses config v2board.deposit_bounus ("amount:bonus" strings in yuan), same rule as OrderService::getbounus. */
class DepositTiers
{
    /** @return array<int, array{amount:int, bonus:int}> cents, sorted by amount */
    public static function tiers(): array
    {
        $raw = config('v2board.deposit_bounus', []);
        if (!is_array($raw) || empty($raw) || $raw[0] === null) {
            return [];
        }
        $tiers = [];
        foreach ($raw as $tier) {
            if (!is_string($tier) || strpos($tier, ':') === false) continue;
            list($amount, $bonus) = explode(':', $tier, 2);
            if (!is_numeric($amount) || !is_numeric($bonus)) continue;
            $tiers[] = ['amount' => (int)((float)$amount * 100), 'bonus' => (int)((float)$bonus * 100)];
        }
        usort($tiers, function ($a, $b) { return $a['amount'] <=> $b['amount']; });
        return $tiers;
    }

    public static function bonusFor(int $amount): int
    {
        $add = 0;
        foreach (self::tiers() as $tier) {
            if ($amount >= $tier['amount']) {
                $add = max($add, $tier['bonus']);
            }
        }
        return $add;
    }
}
