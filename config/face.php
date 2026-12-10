<?php
return [
    'attendance_timezone' => env('ATTENDANCE_TIMEZONE', 'Asia/Jakarta'),
    'adms_bridge_token' => env('ADMS_BRIDGE_TOKEN'),
    'adms_bridge_serial' => env('ADMS_BRIDGE_SERIAL'),
    'adms_device_tokens' => json_decode((string) env('ADMS_DEVICE_TOKENS', '{}'), true),
];
