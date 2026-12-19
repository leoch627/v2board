<?php

namespace App\Http\Controllers\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\BulkUserJob;
use App\Services\Bulk\BulkUserService;
use App\Services\Bulk\UserFilter;
use Illuminate\Http\Request;

/**
 * Bulk user operations by filter (area: rbac / bulk ops).
 * Flow: preview (count + sample) -> execute with expected_count = previewed count.
 */
class BulkUserController extends Controller
{
    const LIST_COLUMNS = ['id', 'admin_id', 'admin_email', 'action', 'matched', 'succeeded', 'skipped', 'failed', 'status', 'created_at', 'finished_at'];

    public function preview(Request $request, BulkUserService $service)
    {
        $filters = UserFilter::validate($request->input('filter'));
        $action = $request->input('action');
        if ($action !== null && $action !== '') {
            $this->validateAction($action);
            BulkUserService::validateParams($action, $request->input('params'));
        }
        return response(['data' => $service->preview($filters)]);
    }

    public function execute(Request $request, BulkUserService $service)
    {
        $request->validate([
            'action' => 'required|string',
            'expected_count' => 'required|integer|min:0',
        ], [
            'expected_count.required' => '请先预览匹配的用户数',
        ]);
        $filters = UserFilter::validate($request->input('filter'));
        $action = $request->input('action');
        $this->validateAction($action);
        $params = BulkUserService::validateParams($action, $request->input('params'));
        $count = $service->count($filters);
        if ($count !== (int)$request->input('expected_count')) {
            abort(422, "匹配的用户数已变化（预览 {$request->input('expected_count')}，当前 {$count}），请重新预览");
        }
        if ($count === 0) abort(422, '没有匹配的用户');
        @set_time_limit(0);
        $user = $request->input('user');
        $job = $service->execute($filters, $action, $params, is_array($user) ? $user : []);
        return response(['data' => $this->present($job)]);
    }

    public function jobs(Request $request)
    {
        $request->validate([
            'current' => 'nullable|integer|min:1',
            'page_size' => 'nullable|integer|min:1|max:100',
        ]);
        $current = (int)($request->input('current') ?: 1);
        $pageSize = (int)($request->input('page_size') ?: 20);
        $builder = BulkUserJob::query();
        $total = (clone $builder)->count();
        $rows = $builder->select(self::LIST_COLUMNS)->orderBy('id', 'DESC')->forPage($current, $pageSize)->get();
        return response(['data' => $rows, 'total' => $total]);
    }

    public function detail(Request $request)
    {
        $request->validate(['id' => 'required|integer|min:1']);
        $job = BulkUserJob::find((int)$request->input('id'));
        if (!$job) abort(404, '记录不存在');
        return response(['data' => $this->present($job)]);
    }

    private function validateAction($action): void
    {
        if (!is_string($action) || !isset(BulkUserService::ACTIONS[$action])) {
            abort(422, '不支持的操作');
        }
    }

    private function present(BulkUserJob $job): array
    {
        $data = $job->toArray();
        $data['action_label'] = BulkUserService::ACTIONS[$job->action] ?? $job->action;
        return $data;
    }
}
