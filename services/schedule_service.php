<?php
declare(strict_types=1);

// Schedule Service: weekly recurring timetables, slot conflict checks, and force-open overrides.
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/geofence.php';

const SCHEDULE_DAY_NAMES = [
    1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'
];

// Fetch single schedule slot by ID
function schedule_get(int $id): ?array
{
    if ($id <= 0) {
        return null;
    }
    $st = db()->prepare('SELECT * FROM class_schedules WHERE id = ? LIMIT 1');
    $st->execute([$id]);
    $row = $st->fetch();
    return $row ?: null;
}

// Check if a classroom has an active recurring schedule at the given day and time
function schedule_get_active_slot(int $classroomId, int $dayOfWeek, string $time): ?array
{
    if ($classroomId <= 0) {
        return null;
    }
    $st = db()->prepare(
        'SELECT id, subject, start_time, end_time, section, instructor
         FROM class_schedules
         WHERE classroom_id = ? AND is_active = 1 AND day_of_week = ?
           AND start_time <= ? AND end_time > ?
         LIMIT 1'
    );
    $st->execute([$classroomId, $dayOfWeek, $time, $time]);
    $slot = $st->fetch();
    return $slot ?: null;
}

function schedule_upcoming_for_rooms(array $roomIds, ?int $now = null): array
{
    $roomIds = array_values(array_unique(array_filter(array_map('intval', $roomIds), static fn(int $id): bool => $id > 0)));
    if (!$roomIds) {
        return [];
    }
    $now ??= time();
    $today = date('Y-m-d', $now);
    $horizon = strtotime('+7 days', $now);
    $placeholders = implode(',', array_fill(0, count($roomIds), '?'));
    $result = array_fill_keys($roomIds, ['slots' => [], 'next' => null]);
    $st = db()->prepare("SELECT * FROM class_schedules
        WHERE classroom_id IN ($placeholders) AND is_active = 1
        ORDER BY day_of_week, start_time, id");
    $st->execute($roomIds);
    foreach ($st->fetchAll() as $slot) {
        $result[(int)$slot['classroom_id']]['slots'][] = $slot;
    }
    $st = db()->prepare("SELECT fo.schedule_id, fo.exc_date
        FROM schedule_force_open fo JOIN class_schedules cs ON cs.id = fo.schedule_id
        WHERE cs.classroom_id IN ($placeholders) AND fo.exc_date BETWEEN ? AND ?");
    $st->execute([...$roomIds, $today, date('Y-m-d', $horizon)]);
    $opened = [];
    foreach ($st->fetchAll() as $exception) {
        $opened[$exception['schedule_id'] . ':' . $exception['exc_date']] = true;
    }
    foreach ($result as &$room) {
        for ($offset = 0; $offset <= 7; $offset++) {
            $day = strtotime($today . " +$offset days");
            $date = date('Y-m-d', $day);
            foreach ($room['slots'] as $slot) {
                if ((int)$slot['day_of_week'] !== (int)date('N', $day)
                    || isset($opened[$slot['id'] . ':' . $date])) {
                    continue;
                }
                $start = strtotime($date . ' ' . $slot['start_time']);
                $end = strtotime($date . ' ' . $slot['end_time']);
                if ($end <= $now || $start > $horizon) {
                    continue;
                }
                $room['next'] = $slot + [
                    'starts_at' => date('Y-m-d H:i:s', $start),
                    'ends_at' => date('Y-m-d H:i:s', $end),
                ];
                break 2;
            }
        }
    }
    unset($room);
    return $result;
}

function schedule_find_conflict(int $classroomId, int $day, string $start, string $end, int $excludeId): ?array
{
    $st = db()->prepare(
        'SELECT subject FROM class_schedules
         WHERE classroom_id = ? AND day_of_week = ? AND is_active = 1 AND id <> ?
           AND start_time < ? AND end_time > ?
         LIMIT 1'
    );
    $st->execute([$classroomId, $day, $excludeId, $end, $start]);
    return $st->fetch() ?: null;
}

function schedule_save_slot(array $data, ?int $id = null, ?int $adminId = null): array
{
    $classroomId = (int)($data['classroom_id'] ?? 0);
    $day         = (int)($data['day_of_week'] ?? 0);
    $startT      = trim((string)($data['start_time'] ?? ''));
    $endT        = trim((string)($data['end_time'] ?? ''));
    $subject     = trim((string)($data['subject'] ?? ''));
    $section     = trim((string)($data['section'] ?? ''));
    $instructor  = trim((string)($data['instructor'] ?? ''));

    if (!$classroomId || !isset(SCHEDULE_DAY_NAMES[$day])
        || !preg_match('/^\d{2}:\d{2}$/', $startT) || !preg_match('/^\d{2}:\d{2}$/', $endT)) {
        return ['ok' => false, 'error' => 'Please fill in the room, weekday and both times.'];
    }

    foreach ([$startT, $endT] as $t) {
        [$hh, $mm] = array_map('intval', explode(':', $t));
        if ($hh > 23 || $mm > 59) {
            return ['ok' => false, 'error' => 'Please use real clock times (HH:MM).'];
        }
    }

    if ($subject === '') {
        return ['ok' => false, 'error' => 'Please enter the subject / course.'];
    }

    $start = $startT . ':00';
    $end   = $endT . ':00';
    if (strcmp($end, $start) <= 0) {
        return ['ok' => false, 'error' => 'The end time must be after the start time.'];
    }

    $slotId = $id !== null && $id > 0 ? $id : 0;
    $pdo = db();
    try {
        $pdo->beginTransaction();
        $st = $pdo->prepare('SELECT id FROM classrooms WHERE id = ? FOR UPDATE');
        $st->execute([$classroomId]);
        if (!$st->fetch()) {
            throw new RuntimeException('Classroom does not exist.');
        }
        if ($slotId > 0) {
            $st = $pdo->prepare('SELECT id FROM class_schedules WHERE id = ? FOR UPDATE');
            $st->execute([$slotId]);
            if (!$st->fetch()) {
                throw new RuntimeException('Schedule does not exist.');
            }
        }
        if ($clash = schedule_find_conflict($classroomId, $day, $start, $end, $slotId)) {
            throw new RuntimeException("Overlaps an existing class ({$clash['subject']}) on " . SCHEDULE_DAY_NAMES[$day] . '. Adjust the times.');
        }

        $values = [$classroomId, $day, $start, $end, $subject, $section !== '' ? $section : null, $instructor !== '' ? $instructor : null];
        $creating = $slotId === 0;
        if ($creating) {
            $pdo->prepare(
                'INSERT INTO class_schedules (classroom_id, day_of_week, start_time, end_time, subject, section, instructor)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute($values);
            $slotId = (int)$pdo->lastInsertId();
        } else {
            $values[] = $slotId;
            $pdo->prepare(
                'UPDATE class_schedules
                 SET classroom_id = ?, day_of_week = ?, start_time = ?, end_time = ?, subject = ?, section = ?, instructor = ?
                 WHERE id = ?'
            )->execute($values);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e instanceof PDOException) {
            error_log('schedule_save_slot failed: ' . $e->getMessage());
        }
        return ['ok' => false, 'error' => $e instanceof RuntimeException && !($e instanceof PDOException)
            ? $e->getMessage() : 'Database error while saving schedule.'];
    }

    if (function_exists('log_action')) {
        log_action($creating ? 'SCHEDULE_CREATE' : 'SCHEDULE_EDIT', $adminId, $classroomId, SCHEDULE_DAY_NAMES[$day] . " {$startT}–{$endT} {$subject}");
    }
    return [
        'ok' => true,
        'message' => $creating
            ? 'Class schedule added. The room is blocked during this slot every ' . SCHEDULE_DAY_NAMES[$day] . '.'
            : 'Class schedule updated.',
        'id' => $slotId,
    ];
}

function schedule_delete_slot(int $id, ?int $adminId = null): array
{
    if ($id <= 0) {
        return ['ok' => false, 'error' => 'Invalid schedule ID.'];
    }
    db()->prepare('DELETE FROM class_schedules WHERE id = ?')->execute([$id]);
    if (function_exists('log_action')) {
        log_action('SCHEDULE_DELETE', $adminId, null, 'Deleted schedule #' . $id);
    }
    return ['ok' => true, 'message' => 'Schedule removed.'];
}

function schedule_toggle_slot(int $id, ?int $adminId = null): array
{
    if ($id <= 0) {
        return ['ok' => false, 'error' => 'Invalid schedule ID.'];
    }
    $slot = schedule_get($id);
    if (!$slot) {
        return ['ok' => false, 'error' => 'Schedule does not exist.'];
    }

    $pdo = db();
    try {
        $pdo->beginTransaction();
        $st = $pdo->prepare('SELECT id FROM classrooms WHERE id = ? FOR UPDATE');
        $st->execute([(int)$slot['classroom_id']]);
        if (!$st->fetch()) {
            throw new RuntimeException('Classroom does not exist.');
        }
        $st = $pdo->prepare('SELECT * FROM class_schedules WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        $current = $st->fetch();
        if (!$current || (int)$current['classroom_id'] !== (int)$slot['classroom_id']) {
            throw new RuntimeException('Schedule changed — reload and try again.');
        }
        if (!(int)$current['is_active'] && ($clash = schedule_find_conflict(
            (int)$current['classroom_id'], (int)$current['day_of_week'],
            $current['start_time'], $current['end_time'], $id
        ))) {
            throw new RuntimeException("Overlaps an existing class ({$clash['subject']}). Adjust the times before resuming.");
        }
        $pdo->prepare('UPDATE class_schedules SET is_active = 1 - is_active WHERE id = ?')->execute([$id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e instanceof PDOException) {
            error_log('schedule_toggle_slot failed: ' . $e->getMessage());
        }
        return ['ok' => false, 'error' => $e instanceof RuntimeException && !($e instanceof PDOException)
            ? $e->getMessage() : 'Database error while toggling schedule.'];
    }
    if (function_exists('log_action')) {
        log_action('SCHEDULE_TOGGLE', $adminId, null, 'Toggled schedule #' . $id);
    }
    return ['ok' => true, 'message' => 'Schedule status toggled.'];
}

function schedule_force_open(int $classroomId, int $userId, string $reason, string $details = '', $latitude = null, $longitude = null, $accuracy = null): array
{
    if ($classroomId <= 0 || $userId <= 0) {
        return ['ok' => false, 'error' => 'Invalid request parameters.', 'code' => 400];
    }

    if (!geofence_check($latitude, $longitude, $accuracy)) {
        return ['ok' => false, 'error' => 'Opening a room requires a valid location within the configured campus geofence.', 'code' => 403];
    }

    if (!in_array($reason, ['lecturer_absent', 'emergency', 'ended_early', 'other'], true)) {
        return ['ok' => false, 'error' => 'Please pick a valid reason for opening this room.', 'code' => 400];
    }

    $nowTime = date('H:i:s');
    $dayOfWeek = (int)date('N');
    $slot = schedule_get_active_slot($classroomId, $dayOfWeek, $nowTime);

    if (!$slot) {
        return ['ok' => false, 'error' => 'There is no scheduled class in this room right now.', 'code' => 409];
    }

    $today = date('Y-m-d');
    $st = db()->prepare('SELECT id, user_id FROM schedule_force_open WHERE schedule_id = ? AND exc_date = ? LIMIT 1');
    $st->execute([(int)$slot['id'], $today]);
    $prior = $st->fetch();

    if ($prior) {
        $isOurs = (int)$prior['user_id'] === $userId;
        return [
            'ok' => true,
            'message' => $isOurs
                ? 'Room is already open from your earlier report.'
                : 'Room was just opened by another lecturer.',
            'id' => (int)$prior['id'],
            'already' => true,
            'until' => date('Y-m-d ') . $slot['end_time'],
            'slot' => $slot,
        ];
    }

    $detailsClean = mb_substr(trim($details), 0, 160);
    try {
        $ins = db()->prepare(
            'INSERT INTO schedule_force_open (classroom_id, schedule_id, exc_date, user_id, reason, details)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([(int)$classroomId, (int)$slot['id'], $today, $userId, $reason, $detailsClean !== '' ? $detailsClean : null]);
        $newId = (int)db()->lastInsertId();
    } catch (Throwable $e) {
        if ($e instanceof PDOException && (int)($e->errorInfo[1] ?? 0) === 1062) {
            try {
                $st = db()->prepare('SELECT id, user_id FROM schedule_force_open WHERE schedule_id = ? AND exc_date = ? LIMIT 1');
                $st->execute([(int)$slot['id'], $today]);
                if ($winner = $st->fetch()) {
                    return [
                        'ok' => true,
                        'message' => (int)$winner['user_id'] === $userId
                            ? 'Room is already open from your earlier report.'
                            : 'Room was just opened by another lecturer.',
                        'id' => (int)$winner['id'],
                        'already' => true,
                        'until' => $today . ' ' . $slot['end_time'],
                        'slot' => $slot,
                    ];
                }
            } catch (Throwable $lookupError) {
                error_log('schedule_force_open lookup failed: ' . $lookupError->getMessage());
            }
        }
        error_log('schedule_force_open failed: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Could not open the room. Please try again.', 'code' => 500];
    }

    if (function_exists('log_action')) {
        log_action(
            'FORCE_OPEN',
            $userId,
            $classroomId,
            "Opened room ({$slot['subject']}, reason: {$reason})"
        );
    }

    return [
        'ok' => true,
        'message' => 'Room is open until ' . (function_exists('fmt_time') ? fmt_time($slot['end_time']) : $slot['end_time']) . '.',
        'id' => $newId,
        'already' => false,
        'until' => date('Y-m-d ') . $slot['end_time'],
        'slot' => $slot,
    ];
}

function schedule_revert_force_open(int $forceOpenId, ?int $adminId = null): array
{
    if ($forceOpenId <= 0) {
        return ['ok' => false, 'error' => 'Invalid force-open ID.'];
    }
    db()->prepare('DELETE FROM schedule_force_open WHERE id = ?')->execute([$forceOpenId]);
    if (function_exists('log_action')) {
        log_action('FORCE_OPEN_REVERT', $adminId, null, 'Reverted force-open #' . $forceOpenId);
    }
    return ['ok' => true, 'message' => 'Force-open reverted — the scheduled class blocks the room again.'];
}

// Upload ready-printed schedule sheet (PDF, PNG, JPG, WEBP) for a classroom
function schedule_upload_sheet(int $classroomId, array $file, ?int $adminId = null): array
{
    if ($classroomId <= 0) {
        return ['ok' => false, 'error' => 'Please select a classroom.'];
    }

    $room = db()->prepare('SELECT id, building, room_number, schedule_file FROM classrooms WHERE id = ? LIMIT 1');
    $room->execute([$classroomId]);
    $roomData = $room->fetch();
    if (!$roomData) {
        return ['ok' => false, 'error' => 'Classroom not found.'];
    }

    if (empty($file) || !isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
        $err = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        $msg = match ($err) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'File is too large (exceeds server upload limit).',
            UPLOAD_ERR_NO_FILE => 'No file was selected.',
            default => 'Upload error (code ' . $err . ').',
        };
        return ['ok' => false, 'error' => $msg];
    }

    if ($file['size'] > 12 * 1024 * 1024) {
        return ['ok' => false, 'error' => 'File size cannot exceed 12MB.'];
    }

    $ext = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
    $allowedExts = ['pdf', 'png', 'jpg', 'jpeg', 'webp'];
    if (!in_array($ext, $allowedExts, true)) {
        return ['ok' => false, 'error' => 'Only PDF and image files (PNG, JPG, WEBP) are allowed.'];
    }

    if (class_exists('finfo')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file((string)$file['tmp_name']);
        $allowedMimes = ['application/pdf', 'image/png', 'image/jpeg', 'image/webp'];
        if (!in_array($mime, $allowedMimes, true)) {
            return ['ok' => false, 'error' => 'Invalid file format. Upload a genuine PDF or image.'];
        }
    }

    $uploadDir = __DIR__ . '/../assets/uploads/schedules';
    // ponytail: write PHP-deny guard even when dir pre-exists.
    if (!is_dir($uploadDir)) {
        @mkdir($uploadDir, 0755, true);
    }
    if (!is_file($uploadDir . '/.htaccess')) {
        @file_put_contents($uploadDir . '/.htaccess', "Options -ExecCGI\nRemoveHandler .php .phtml .php3 .php4 .php5 .php7\n<FilesMatch \"\\.(?i:php|phtml|php3|php4|php5|php7)$\">\n  Order Deny,Allow\n  Deny from all\n</FilesMatch>\n");
    }

    if (!empty($roomData['schedule_file'])) {
        $oldPath = __DIR__ . '/../' . ltrim($roomData['schedule_file'], '/\\');
        if (is_file($oldPath)) {
            @unlink($oldPath);
        }
    }

    $safeName = 'sched_r' . $classroomId . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    $targetPath = $uploadDir . '/' . $safeName;

    if (!move_uploaded_file((string)$file['tmp_name'], $targetPath)) {
        return ['ok' => false, 'error' => 'Could not save the uploaded file. Check folder write permissions.'];
    }

    $relPath = 'assets/uploads/schedules/' . $safeName;
    $upd = db()->prepare('UPDATE classrooms SET schedule_file = ?, schedule_updated_at = NOW() WHERE id = ?');
    $upd->execute([$relPath, $classroomId]);

    if (function_exists('log_action')) {
        log_action('SCHEDULE_SHEET_UPLOAD', $adminId, $classroomId, "Uploaded ready schedule sheet for {$roomData['building']} {$roomData['room_number']}");
    }

    return ['ok' => true, 'message' => 'Ready printed schedule sheet uploaded successfully.'];
}

// Remove ready-printed schedule sheet for a classroom
function schedule_delete_sheet(int $classroomId, ?int $adminId = null): array
{
    if ($classroomId <= 0) {
        return ['ok' => false, 'error' => 'Invalid classroom.'];
    }

    $st = db()->prepare('SELECT id, building, room_number, schedule_file FROM classrooms WHERE id = ? LIMIT 1');
    $st->execute([$classroomId]);
    $room = $st->fetch();
    if (!$room) {
        return ['ok' => false, 'error' => 'Classroom not found.'];
    }

    if (!empty($room['schedule_file'])) {
        $path = __DIR__ . '/../' . ltrim($room['schedule_file'], '/\\');
        if (is_file($path)) {
            @unlink($path);
        }
    }

    db()->prepare('UPDATE classrooms SET schedule_file = NULL, schedule_updated_at = NULL WHERE id = ?')->execute([$classroomId]);

    if (function_exists('log_action')) {
        log_action('SCHEDULE_SHEET_DELETE', $adminId, $classroomId, "Removed schedule sheet for {$room['building']} {$room['room_number']}");
    }

    return ['ok' => true, 'message' => 'Ready printed schedule sheet removed.'];
}

// Import schedule slots from CSV generated by external systems
function schedule_import_csv(string $tmpFilePath, bool $replaceExisting = false, ?int $adminId = null): array
{
    if (!is_file($tmpFilePath) || filesize($tmpFilePath) === 0) {
        return ['ok' => false, 'error' => 'CSV file is empty or could not be read.'];
    }

    $handle = fopen($tmpFilePath, 'r');
    if (!$handle) {
        return ['ok' => false, 'error' => 'Failed to open CSV file.'];
    }

    // Strip UTF-8 BOM if present
    $bom = fread($handle, 3);
    if ($bom !== "\xEF\xBB\xBF") {
        rewind($handle);
    }

    $header = fgetcsv($handle);
    if (!$header) {
        fclose($handle);
        return ['ok' => false, 'error' => 'CSV file contains no header row.'];
    }

    $colMap = [];
    foreach ($header as $idx => $colName) {
        $norm = strtolower(trim((string)$colName));
        $norm = preg_replace('/[^a-z0-9_]/', '', str_replace([' ', '-'], '_', $norm));
        $colMap[$norm] = $idx;
    }

    $findCol = static function (array $aliases) use ($colMap): ?int {
        foreach ($aliases as $alias) {
            if (isset($colMap[$alias])) {
                return $colMap[$alias];
            }
        }
        return null;
    };

    $cRoom       = $findCol(['room', 'room_number', 'room_no', 'classroom', 'room_num']);
    $cBuilding   = $findCol(['building', 'bldg', 'location']);
    $cDay        = $findCol(['day', 'day_of_week', 'weekday', 'days']);
    $cStart      = $findCol(['start', 'start_time', 'time_start', 'from']);
    $cEnd        = $findCol(['end', 'end_time', 'time_end', 'to']);
    $cSubject    = $findCol(['subject', 'course', 'course_description', 'title', 'subject_code']);
    $cSection    = $findCol(['section', 'course_section', 'class', 'year_section', 'year']);
    $cInstructor = $findCol(['instructor', 'teacher', 'lecturer', 'prof', 'faculty']);

    if ($cRoom === null || $cDay === null || $cStart === null || $cEnd === null || $cSubject === null) {
        fclose($handle);
        return [
            'ok' => false,
            'error' => 'CSV missing required headers. Required: Room, Day, Start Time, End Time, Subject. (Optional: Building, Section, Instructor).'
        ];
    }

    $allRooms = db()->query('SELECT id, room_number, building FROM classrooms')->fetchAll();
    $roomsByExact = [];
    $roomsByNumberOnly = [];
    foreach ($allRooms as $r) {
        $numKey = strtolower(trim((string)$r['room_number']));
        $bldgKey = strtolower(trim((string)$r['building']));
        $roomsByExact[$bldgKey . '::' . $numKey] = (int)$r['id'];
        $roomsByNumberOnly[$numKey][] = (int)$r['id'];
    }

    $dayLookup = [
        '1' => 1, 'mon' => 1, 'monday' => 1,
        '2' => 2, 'tue' => 2, 'tues' => 2, 'tuesday' => 2,
        '3' => 3, 'wed' => 3, 'wednesday' => 3,
        '4' => 4, 'thu' => 4, 'thur' => 4, 'thurs' => 4, 'thursday' => 4,
        '5' => 5, 'fri' => 5, 'friday' => 5,
        '6' => 6, 'sat' => 6, 'saturday' => 6,
        '7' => 7, 'sun' => 7, 'sunday' => 7,
    ];

    $rowsToInsert = [];
    $rowErrors = [];
    $lineNum = 1;
    $touchedRoomIds = [];

    while (($row = fgetcsv($handle)) !== false) {
        $lineNum++;
        if (count(array_filter($row, static fn($v) => trim((string)$v) !== '')) === 0) {
            continue;
        }

        $rawRoom       = trim((string)($row[$cRoom] ?? ''));
        $rawBldg       = $cBuilding !== null ? trim((string)($row[$cBuilding] ?? '')) : '';
        $rawDay        = strtolower(trim((string)($row[$cDay] ?? '')));
        $rawStart      = trim((string)($row[$cStart] ?? ''));
        $rawEnd        = trim((string)($row[$cEnd] ?? ''));
        $rawSubject    = trim((string)($row[$cSubject] ?? ''));
        $rawSection    = $cSection !== null ? trim((string)($row[$cSection] ?? '')) : '';
        $rawInstructor = $cInstructor !== null ? trim((string)($row[$cInstructor] ?? '')) : '';

        if ($rawRoom === '' || $rawSubject === '') {
            $rowErrors[] = "Line {$lineNum}: Room and Subject are required.";
            continue;
        }

        $classroomId = null;
        $numKey = strtolower($rawRoom);
        if ($rawBldg !== '') {
            $exactKey = strtolower($rawBldg) . '::' . $numKey;
            $classroomId = $roomsByExact[$exactKey] ?? null;
        }
        if (!$classroomId && isset($roomsByNumberOnly[$numKey])) {
            if (count($roomsByNumberOnly[$numKey]) === 1) {
                $classroomId = $roomsByNumberOnly[$numKey][0];
            } else {
                $rowErrors[] = "Line {$lineNum}: Ambiguous room '{$rawRoom}' exists in multiple buildings. Include Building column.";
                continue;
            }
        }
        if (!$classroomId) {
            $rowErrors[] = "Line {$lineNum}: Room '{$rawRoom}' " . ($rawBldg ? "({$rawBldg}) " : '') . "not found.";
            continue;
        }

        $dayOfWeek = $dayLookup[$rawDay] ?? null;
        if (!$dayOfWeek) {
            $rowErrors[] = "Line {$lineNum}: Invalid weekday '{$rawDay}'.";
            continue;
        }

        $formatTime = static function (string $t): ?string {
            $t = trim($t);
            $ts = strtotime($t);
            return $ts !== false ? date('H:i:00', $ts) : null;
        };
        $startT = $formatTime($rawStart);
        $endT   = $formatTime($rawEnd);
        if (!$startT || !$endT) {
            $rowErrors[] = "Line {$lineNum}: Invalid time format.";
            continue;
        }
        if (strcmp($endT, $startT) <= 0) {
            $rowErrors[] = "Line {$lineNum}: End time must be after start time.";
            continue;
        }

        $touchedRoomIds[$classroomId] = true;
        $rowsToInsert[] = [
            'classroom_id' => $classroomId,
            'day_of_week'  => $dayOfWeek,
            'start_time'   => $startT,
            'end_time'     => $endT,
            'subject'      => mb_substr($rawSubject, 0, 120),
            'section'      => $rawSection !== '' ? mb_substr($rawSection, 0, 80) : null,
            'instructor'   => $rawInstructor !== '' ? mb_substr($rawInstructor, 0, 120) : null,
        ];
    }
    fclose($handle);

    if (empty($rowsToInsert)) {
        return [
            'ok' => false,
            'error' => 'No valid rows found. ' . implode(' ', array_slice($rowErrors, 0, 3)),
        ];
    }

    $pdo = db();
    $insertedCount = 0;
    try {
        $pdo->beginTransaction();

        if ($replaceExisting && !empty($touchedRoomIds)) {
            $roomList = array_keys($touchedRoomIds);
            $placeholders = implode(',', array_fill(0, count($roomList), '?'));
            $pdo->prepare("DELETE FROM class_schedules WHERE classroom_id IN ({$placeholders})")->execute($roomList);
        }

        // ponytail: reject overlaps (within CSV or vs DB) instead of inserting conflicting slots.
        $accepted = [];
        $conflictStmt = $pdo->prepare(
            'SELECT subject FROM class_schedules
             WHERE classroom_id = ? AND day_of_week = ? AND is_active = 1
               AND start_time < ? AND end_time > ? LIMIT 1'
        );
        $keptRows = [];
        $skipped = 0;
        foreach ($rowsToInsert as $r) {
            $key = $r['classroom_id'] . ':' . $r['day_of_week'];
            $clash = false;
            foreach ($accepted[$key] ?? [] as $a) {
                if ($r['start_time'] < $a[1] && $r['end_time'] > $a[0]) { $clash = true; break; }
            }
            if (!$clash) {
                $conflictStmt->execute([$r['classroom_id'], $r['day_of_week'], $r['end_time'], $r['start_time']]);
                $clash = $conflictStmt->fetch() !== false;
            }
            if ($clash) { $skipped++; continue; }
            $accepted[$key][] = [$r['start_time'], $r['end_time']];
            $keptRows[] = $r;
        }
        $rowsToInsert = $keptRows;

        $ins = $pdo->prepare(
            'INSERT INTO class_schedules (classroom_id, day_of_week, start_time, end_time, subject, section, instructor, is_active)
             VALUES (?, ?, ?, ?, ?, ?, ?, 1)'
        );

        foreach ($rowsToInsert as $r) {
            $ins->execute([
                $r['classroom_id'],
                $r['day_of_week'],
                $r['start_time'],
                $r['end_time'],
                $r['subject'],
                $r['section'],
                $r['instructor'],
            ]);
            $insertedCount++;
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('schedule_import_csv failed: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Database error during CSV import: ' . $e->getMessage()];
    }

    if (function_exists('log_action')) {
        log_action('SCHEDULE_CSV_IMPORT', $adminId, null, "Imported {$insertedCount} slots for " . count($touchedRoomIds) . " rooms (replace=" . ($replaceExisting ? 'yes' : 'no') . ")");
    }

    $msg = "Imported {$insertedCount} schedule slot(s) for " . count($touchedRoomIds) . " classroom(s).";
    if (!empty($rowErrors)) {
        $msg .= ' (' . count($rowErrors) . ' rows skipped with issues).';
    }
    if (isset($skipped) && $skipped > 0) {
        $msg .= " ({$skipped} overlapping row(s) skipped).";
    }

    return [
        'ok' => true,
        'message' => $msg,
        'imported' => $insertedCount,
        'rooms' => count($touchedRoomIds),
        'warnings' => array_slice($rowErrors, 0, 5),
    ];
}
