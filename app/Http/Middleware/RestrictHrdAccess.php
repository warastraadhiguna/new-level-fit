<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Http\Request;
class RestrictHrdAccess
{
    public function handle(Request $request, Closure $next)
    {
        if (!$request->user() || !$request->user()->isHrd()) return $next($request);
        $route=optional($request->route())->getName();
        $access=app(\App\Support\RoleFeatureAccess::class);
        if ($access->hasExplicitRouteGrant($request->user(),$request->route())) return $next($request);
        if ($route==='dashboard' && $request->isMethod('GET')) return redirect()->route('hrd.home');
        $feature=$access->featureForRoute($request->route());
        if (in_array($feature,['employees','revenue','tip_tap_transfer','attendance_shifts','attendance_positions','attendance_schedules','attendance_leaves','attendance_reports'],true) && $access->allows($request->user(),$feature)) return $next($request);
        abort_unless(in_array($route,[
            'hrd.home','login','logout',
            'employees.index','employees.store','employees.edit','employees.update','employees.destroy',
        ],true),403,'Akun HRD tidak memiliki akses ke halaman ini.');
        return $next($request);
    }
}
