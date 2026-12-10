<?php

namespace App\Support;

class AttendanceTiming
{
    public const LABELS = [
        'late' => 'Terlambat',
        'early' => 'Pulang awal',
        'on-time' => 'Masuk dan pulang sesuai shift',
        'late-early' => 'Terlambat dan pulang awal',
    ];

    public static function forRow(array $row): ?string
    {
        if ($row['late'] > 0) {
            return $row['early'] > 0 ? 'late-early' : 'late';
        }
        if ($row['early'] > 0) {
            return 'early';
        }
        return $row['check_in'] && $row['check_out'] && $row['start'] && $row['end'] ? 'on-time' : null;
    }
}
