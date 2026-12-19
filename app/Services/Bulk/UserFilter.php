<?php

namespace App\Services\Bulk;

use App\Models\User;
use Illuminate\Support\Facades\Validator;

/**
 * The admin user filter format of UserController::fetch / dumpCSV / sendMail
 * (area: rbac / bulk ops), with the key/condition validation of UserFetch:
 *
 *   filter[0][key]=plan_id & filter[0][condition]== & filter[0][value]=3
 *
 * Same semantics as the core filter: "模糊" means LIKE %value%, d and
 * transfer_enable are given in GB, invite_by_email matches the inviter's
 * email, plan_id "null" means no plan.
 */
class UserFilter
{
    const KEYS = ['id', 'email', 'transfer_enable', 'device_limit', 'd', 'expired_at', 'uuid', 'token', 'invite_by_email', 'invite_user_id', 'plan_id', 'banned', 'remarks', 'is_admin'];
    const CONDITIONS = ['>', '<', '=', '>=', '<=', '模糊', '!='];

    /** @return array normalised list of filters; throws ValidationException when invalid */
    public static function validate($filters): array
    {
        if ($filters === null || $filters === '') return [];
        Validator::make(['filter' => $filters], [
            'filter' => 'array|max:50',
            'filter.*' => 'array',
            'filter.*.key' => 'required|in:' . implode(',', self::KEYS),
            'filter.*.condition' => 'required|in:' . implode(',', self::CONDITIONS),
            'filter.*.value' => 'required',
        ], [
            'filter.*.key.required' => '过滤键不能为空',
            'filter.*.key.in' => '过滤键参数有误',
            'filter.*.condition.required' => '过滤条件不能为空',
            'filter.*.condition.in' => '过滤条件参数有误',
            'filter.*.value.required' => '过滤值不能为空',
        ])->validate();
        $out = [];
        foreach ($filters as $filter) {
            if (!is_scalar($filter['value'])) {
                throw \Illuminate\Validation\ValidationException::withMessages(['filter' => ['过滤值格式有误']]);
            }
            $out[] = ['key' => $filter['key'], 'condition' => $filter['condition'], 'value' => (string)$filter['value']];
        }
        return $out;
    }

    /** Applies validated filters to a User query builder. */
    public static function apply(array $filters, $builder)
    {
        foreach ($filters as $filter) {
            $key = $filter['key'];
            $condition = $filter['condition'];
            $value = $filter['value'];
            if ($condition === '模糊') {
                $condition = 'like';
                $value = '%' . $value . '%';
            }
            if ($key === 'd' || $key === 'transfer_enable') {
                $value = (float)$value * 1073741824;
            }
            if ($key === 'invite_by_email') {
                $inviter = User::where('email', $condition, $value)->first();
                $builder->where('invite_user_id', $inviter ? $inviter->id : 0);
                continue;
            }
            if ($key === 'plan_id' && $value === 'null') {
                $builder->whereNull('plan_id');
                continue;
            }
            $builder->where($key, $condition, $value);
        }
        return $builder;
    }

    public static function query(array $filters)
    {
        return self::apply($filters, User::query());
    }
}
