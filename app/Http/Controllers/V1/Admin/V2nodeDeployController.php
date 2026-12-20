<?php

namespace App\Http\Controllers\V1\Admin;

use App\Ext\Settings\V2nodeSettings;
use App\Http\Controllers\Controller;
use App\Models\ServerV2node;

/** Area "v2node": data for the one-click deploy page (public/assets/ext/admin/72-v2node-deploy.js). */
class V2nodeDeployController extends Controller
{
    public function fetch()
    {
        $nodes = ServerV2node::orderBy('sort', 'ASC')
            ->get(['id', 'name', 'host', 'protocol', 'parent_id', 'show'])
            ->map(function ($n) {
                return [
                    'id' => (int)$n->id,
                    'name' => (string)$n->name,
                    'host' => (string)$n->host,
                    'protocol' => (string)$n->protocol,
                    'parent_id' => $n->parent_id ? (int)$n->parent_id : null,
                    'show' => (int)$n->show,
                ];
            })->values();

        return response([
            'data' => [
                'script_url' => (string)V2nodeSettings::value('v2node_deploy_script_url'),
                'api_host' => V2nodeSettings::apiHost(),
                'api_key' => (string)config('v2board.server_token', ''),
                'gh_proxy' => (string)V2nodeSettings::value('v2node_gh_proxy'),
                'audit' => [
                    'mode' => (string)V2nodeSettings::value('v2node_audit_mode'),
                    'endpoint' => (string)V2nodeSettings::value('v2node_audit_endpoint'),
                    'has_token' => (string)V2nodeSettings::value('v2node_audit_token') !== '',
                    'interval' => (int)V2nodeSettings::value('v2node_audit_interval'),
                ],
                'nodes' => $nodes,
            ],
        ]);
    }
}
