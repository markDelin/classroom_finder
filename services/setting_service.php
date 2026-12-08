<?php
declare(strict_types=1);

// Settings Service: validation + persistence shared by settings page POST and AJAX autosave.
require_once __DIR__ . '/../config/database.php';

const SETTING_INT_KEYS = [
    'min_duration_minutes'    => [5, 480, 'Minimum occupancy (minutes)'],
    'max_duration_minutes'    => [15, 1440, 'Maximum occupancy (minutes)'],
    'duration_step_minutes'   => [5, 120, 'Duration picker step (minutes)'],
    'landing_refresh_seconds' => [5, 600, 'Landing page refresh (seconds)'],
    'campus_radius_meters'    => [1, 10000, 'Campus geofence radius (meters)'],
];

const SETTING_STRING_KEYS = [
    'app_name'        => 80,
    'school_name'     => 80,
    'school_address'  => 120,
    'school_contact'  => 120,
];

/**
 * Validate + persist subset of settings present in $data.
 * Returns ['ok'=>bool,'errors'=>list<string>,'saved'=>list<string>,'values'=>map].
 * Only keys present in $data are touched (autosave sends one field).
 */
function settings_save(array $data): array
{
    $errors = [];
    $saved  = [];

    foreach (SETTING_STRING_KEYS as $key => $maxLen) {
        if (!array_key_exists($key, $data)) {
            continue;
        }
        $v = trim((string)$data[$key]);
        if ($key === 'app_name' && $v === '') {
            continue; // empty app_name means "use default"; leave stored value alone
        }
        if (mb_strlen($v) > $maxLen) {
            $errors[] = "$key must be at most $maxLen characters.";
            continue;
        }
        set_setting($key, $v);
        $saved[] = $key;
    }

    foreach (['campus_latitude' => [-90.0, 90.0], 'campus_longitude' => [-180.0, 180.0]] as $key => [$lo, $hi]) {
        if (!array_key_exists($key, $data)) {
            continue;
        }
        $v = filter_var($data[$key], FILTER_VALIDATE_FLOAT);
        if ($v === false || !is_finite((float)$v) || (float)$v < $lo || (float)$v > $hi) {
            $errors[] = "$key must be between $lo and $hi.";
            continue;
        }
        set_setting($key, (string)$v);
        $saved[] = $key;
    }

    $priorMin = get_setting('min_duration_minutes', '');
    $priorMax = get_setting('max_duration_minutes', '');

    foreach (SETTING_INT_KEYS as $key => [$min, $max, $label]) {
        if (!array_key_exists($key, $data)) {
            continue;
        }
        $v = filter_var($data[$key], FILTER_VALIDATE_INT);
        if ($v === false || $v < $min || $v > $max) {
            $errors[] = "$label must be between $min and $max.";
            continue;
        }
        set_setting($key, (string)$v);
        $saved[] = $key;
    }

    if (array_key_exists('scan_day_start', $data) || array_key_exists('scan_day_end', $data)) {
        $start5 = substr(trim((string)($data['scan_day_start'] ?? get_setting('scan_day_start', '07:00'))), 0, 5);
        $end5   = substr(trim((string)($data['scan_day_end'] ?? get_setting('scan_day_end', '19:00'))), 0, 5);
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $start5) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $end5)) {
            $errors[] = 'Operating hours must be valid times (HH:MM).';
        } elseif ($start5 >= $end5) {
            $errors[] = 'Daily scanning start time must be earlier than end time.';
        } else {
            set_setting('scan_day_start', $start5);
            set_setting('scan_day_end', $end5);
            $saved[] = 'scan_day_start';
            $saved[] = 'scan_day_end';
        }
    }

    // Cross-field: restore prior pair when resulting min > max.
    if (in_array('min_duration_minutes', $saved, true) || in_array('max_duration_minutes', $saved, true)) {
        if (get_setting_int('min_duration_minutes', 15) > get_setting_int('max_duration_minutes', 480)) {
            if ($priorMin !== '') { set_setting('min_duration_minutes', $priorMin); }
            if ($priorMax !== '') { set_setting('max_duration_minutes', $priorMax); }
            $saved = array_values(array_diff($saved, ['min_duration_minutes', 'max_duration_minutes']));
            $errors[] = 'Minimum occupancy cannot exceed maximum.';
        }
    }

    return ['ok' => $errors === [], 'errors' => $errors, 'saved' => $saved];
}
