<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\CustomTenantModel;
use Spatie\Multitenancy\Contracts\IsTenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class SettingController extends Controller
{
    public function show(Request $request)
    {
        $tenantId = app(IsTenant::class)::current()?->id ?? 'central';
        $cacheKey = "api_app_settings_tenant_{$tenantId}";

        $data = Cache::remember($cacheKey, 600, function () {
            $logo = Setting::getSetting('company_logo');
            $companyName = Setting::getSetting('company_name');

            return [
                'showSwitchCameraButton' => (bool) Setting::getSetting('show_switch_camera_button', false),
                'faceRawMin' => (float) Setting::getSetting('face_raw_min', 0.20),
                'faceRawIdeal' => (float) Setting::getSetting('face_raw_ideal', 0.22),
                'faceRawMax' => (float) Setting::getSetting('face_raw_max', 0.50),
                'cropScale' => (float) Setting::getSetting('crop_scale', 0.7),
                'showKeypadScreen' => (bool) Setting::getSetting('show_keypad_screen', true),
                'showCameraScreen' => (bool) Setting::getSetting('show_camera_screen', true),
                'name' => $companyName,
                'company_name' => $companyName,
                'address' => Setting::getSetting('address'),
                'logo' => $logo ? Storage::disk('public')->url($logo) : null,
                'enableInTransitOrderStatus' => (bool) Setting::getSetting('enable_in_transit_order_status', false),
                'updatedAt' => now()->toIso8601String(),
            ];
        });

        return response()->json($data)
    ->header('Cache-Control', 'public, max-age=300');
    }

    public function getCompanyLogo()
    {
        $tenantId = app(IsTenant::class)::current()?->id ?? 'central';
        $cacheKey = "api_company_logo_tenant_{$tenantId}";

        $logoUrl = Cache::remember($cacheKey, 600, function () {
            $logo = Setting::getSetting('company_logo');
            return $logo ? Storage::disk('public')->url($logo) : null;
        });

        return response()->json([
            'logo_url' => $logoUrl,
        ]);
    }

    public function getTenantModules()
    {
        $tenant = app(IsTenant::class)::current();

        if (!$tenant) {
            return response()->json([
                'success' => true,
                'data' => [],
                'tenant' => null,
            ]);
        }

        $cacheKey = "api_tenant_modules_{$tenant->id}";

        $data = Cache::remember($cacheKey, 600, function () use ($tenant) {
            $customTenant = $tenant instanceof CustomTenantModel
                ? $tenant
                : CustomTenantModel::find($tenant->id);

            return [
                'success' => true,
                'data' => $customTenant->modules ?? [],
                'tenant' => $customTenant->name,
            ];
        });

        return response()->json($data);
    }
}