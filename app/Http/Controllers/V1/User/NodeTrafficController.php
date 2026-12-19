<?php

namespace App\Http\Controllers\V1\User;

use App\Ext\Nodes\UserNodeTraffic;
use App\Ext\Settings\NodesSettings;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/** Area "nodes" (user): my traffic by node for a date range. */
class NodeTrafficController extends Controller
{
    public function fetch(Request $request)
    {
        if (!NodesSettings::on('node_user_stat_user_visible')) {
            abort(403, '该功能未开启');
        }
        [$period, $start, $end] = UserNodeTraffic::range($request->only(['period', 'start', 'end']));
        $data = UserNodeTraffic::forUser((int)$request->user['id'], $period, $start, $end);
        return response(['data' => $data]);
    }
}
