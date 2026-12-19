<?php

namespace App\Http\Controllers\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use Illuminate\Http\Request;

/**
 * Admin operation audit log viewer (area: audit).
 */
class AuditLogController extends Controller
{
    const LIST_COLUMNS = ['id', 'admin_id', 'admin_email', 'method', 'path', 'action', 'target_type', 'target_id', 'ip', 'status_code', 'created_at'];
    const EXPORT_LIMIT = 10000;

    public function fetch(Request $request)
    {
        $this->validateFilters($request);
        $request->validate([
            'current' => 'nullable|integer|min:1',
            'page_size' => 'nullable|integer|min:1|max:200',
        ]);
        $current = (int)($request->input('current') ?: 1);
        $pageSize = (int)($request->input('page_size') ?: 20);
        $builder = $this->filtered($request);
        $total = (clone $builder)->count();
        $rows = $builder->select(self::LIST_COLUMNS)
            ->orderBy('id', 'DESC')
            ->forPage($current, $pageSize)
            ->get();
        return response([
            'data' => $rows,
            'total' => $total,
        ]);
    }

    public function detail(Request $request)
    {
        $request->validate(['id' => 'required|integer|min:1']);
        $log = AdminAuditLog::find((int)$request->input('id'));
        if (!$log) {
            abort(404, '记录不存在');
        }
        $data = $log->toArray();
        $decoded = json_decode((string)$log->params, true);
        $data['params'] = is_array($decoded) ? $decoded : $log->params;
        return response(['data' => $data]);
    }

    public function export(Request $request)
    {
        $this->validateFilters($request);
        $builder = $this->filtered($request)->orderBy('id', 'DESC')->limit(self::EXPORT_LIMIT);
        $filename = 'admin-audit-log-' . date('Ymd-His') . '.csv';
        // built in memory (bounded by EXPORT_LIMIT): the global CORS middleware
        // needs an Illuminate Response, so a StreamedResponse can't be used here
        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF"); // BOM for Excel
        fputcsv($out, ['ID', '时间', '管理员ID', '管理员邮箱', '方法', '路径', '动作', '目标类型', '目标ID', '状态码', 'IP', 'User-Agent', '参数']);
        foreach ($builder->cursor() as $row) {
            fputcsv($out, array_map([self::class, 'csvCell'], [
                $row->id,
                date('Y-m-d H:i:s', (int)$row->created_at),
                $row->admin_id,
                $row->admin_email,
                $row->method,
                $row->path,
                $row->action,
                $row->target_type,
                $row->target_id,
                $row->status_code,
                $row->ip,
                $row->user_agent,
                $row->params,
            ]));
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);
        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** Neutralise spreadsheet formulas (CSV injection). */
    public static function csvCell($value): string
    {
        $value = (string)$value;
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }
        return $value;
    }

    private function validateFilters(Request $request): void
    {
        $request->validate([
            'admin' => 'nullable|string|max:64',
            'keyword' => 'nullable|string|max:128',
            'target_id' => 'nullable|string|max:64',
            'method' => 'nullable|string|in:POST,PUT,PATCH,DELETE',
            'status' => 'nullable|string|in:success,error',
            'date_from' => 'nullable|string|max:32',
            'date_to' => 'nullable|string|max:32',
        ]);
    }

    private function filtered(Request $request)
    {
        $builder = AdminAuditLog::query();
        $admin = $request->input('admin');
        if (is_string($admin) && trim($admin) !== '') {
            $admin = trim($admin);
            if (ctype_digit($admin)) {
                $builder->where('admin_id', (int)$admin);
            } else {
                $builder->where('admin_email', 'like', '%' . self::escapeLike($admin) . '%');
            }
        }
        $keyword = $request->input('keyword');
        if (is_string($keyword) && trim($keyword) !== '') {
            $like = '%' . self::escapeLike(trim($keyword)) . '%';
            $builder->where(function ($query) use ($like) {
                $query->where('action', 'like', $like)->orWhere('path', 'like', $like);
            });
        }
        $targetId = $request->input('target_id');
        if (is_string($targetId) && trim($targetId) !== '') {
            $builder->where('target_id', trim($targetId));
        }
        $method = $request->input('method');
        if (is_string($method) && $method !== '') {
            $builder->where('method', $method);
        }
        $status = $request->input('status');
        if ($status === 'success') {
            $builder->where('status_code', '<', 400);
        } elseif ($status === 'error') {
            $builder->where('status_code', '>=', 400);
        }
        $from = self::parseTime($request->input('date_from'), false);
        if ($from !== null) {
            $builder->where('created_at', '>=', $from);
        }
        $to = self::parseTime($request->input('date_to'), true);
        if ($to !== null) {
            $builder->where('created_at', '<=', $to);
        }
        return $builder;
    }

    /** Accepts a unix timestamp or a date string; a bare date as upper bound means end of that day. */
    public static function parseTime($value, bool $endOfDay): ?int
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $value = trim((string)$value);
        if ($value === '') {
            return null;
        }
        if (ctype_digit($value)) {
            return (int)$value;
        }
        $ts = strtotime($value);
        if ($ts === false) {
            abort(422, '日期格式不正确');
        }
        if ($endOfDay && preg_match('/^\d{4}-\d{1,2}-\d{1,2}$/', $value)) {
            $ts += 86399;
        }
        return $ts;
    }

    public static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
