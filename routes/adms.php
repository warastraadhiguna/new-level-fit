<?php

use App\Http\Controllers\AdmsAttendanceController;
use Illuminate\Support\Facades\Route;

Route::match(['get', 'post'], 'iclock/cdata', [AdmsAttendanceController::class, 'data']);
Route::get('iclock/getrequest', [AdmsAttendanceController::class, 'poll']);
Route::get('iclock/ping', [AdmsAttendanceController::class, 'poll']);
