<?php

namespace App\Http\Controllers\V1\Admin;

use App\Http\Controllers\Controller;
use App\Utils\ExtSettings;
use Illuminate\Http\Request;

class ExtSettingController extends Controller
{
    public function fetch()
    {
        return response(['data' => ExtSettings::fetch()]);
    }

    public function save(Request $request)
    {
        ExtSettings::save($request->except(['auth_data', 'user']));
        return response(['data' => true]);
    }
}
