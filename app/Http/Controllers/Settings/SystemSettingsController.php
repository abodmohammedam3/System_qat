<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Support\SystemSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SystemSettingsController extends Controller
{
    /**
     * صفحة إعدادات النظام — تاب النسخ الاحتياطي.
     */
    public function index()
    {
        return view('settings.system.index', [
            'allowOverdraft' => SystemSetting::bool('allow_overdraft', false),
        ]);
    }

    /**
     * قراءة السياسات المحاسبية العامة.
     */
    public function general(): JsonResponse
    {
        return response()->json([
            'ok'   => true,
            'data' => [
                'allow_overdraft' => SystemSetting::bool('allow_overdraft', false),
            ],
        ]);
    }

    /**
     * تحديث السياسات المحاسبية العامة (مثل السماح بالسحب على المكشوف).
     */
    public function updateGeneral(Request $request): JsonResponse
    {
        $data = $request->validate([
            'allow_overdraft' => 'required|boolean',
        ]);

        SystemSetting::set(
            'allow_overdraft',
            (bool) $data['allow_overdraft'],
            'boolean',
            'السماح بالسحب على المكشوف من الصناديق والبنوك (مُعطّل افتراضياً لحماية الرصيد).',
            $request->user()?->id
        );

        return response()->json([
            'ok'      => true,
            'message' => 'تم حفظ السياسات المحاسبية بنجاح.',
            'data'    => [
                'allow_overdraft' => SystemSetting::bool('allow_overdraft', false),
            ],
        ]);
    }
}
