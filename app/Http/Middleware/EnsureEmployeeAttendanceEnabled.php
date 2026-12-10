<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Http\Request;
class EnsureEmployeeAttendanceEnabled
{
    public function handle(Request $request, Closure $next)
    {
        abort_unless(
            (bool) optional($request->user()->branchStore)->face_enrollment_enabled,
            404,
            'Halaman tidak ditemukan.'
        );
        return $next($request);
    }
}
