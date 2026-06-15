<?php
// functions.php
require_once __DIR__ . '/db.php';

/**
 * Check slot free
 */
function isSlotFree($pdo, $staff_id, $date, $start_time, $end_time) {
    $sql = "SELECT COUNT(*) FROM bookings WHERE staff_id = :staff_id AND date = :date AND NOT (end_time <= :start_time OR start_time >= :end_time)";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':staff_id'=>$staff_id, ':date'=>$date, ':start_time'=>$start_time, ':end_time'=>$end_time]);
    return ((int)$stmt->fetchColumn() === 0);
}

/**
 * findEarliestSlotForStaff
 */
function findEarliestSlotForStaff($pdo, $staff, $date, $durationMinutes, $stepMinutes = 5) {
    $map = ['Mon'=>'mon','Tue'=>'tue','Wed'=>'wed','Thu'=>'thu','Fri'=>'fri','Sat'=>'sat','Sun'=>'sun'];
    $dowKey = $map[date('D', strtotime($date))];
    $working = [];
    if (!empty($staff['working_hours'])) $working = json_decode($staff['working_hours'], true);
    if (empty($working) || empty($working[$dowKey])) return null;
    foreach ($working[$dowKey] as $interval) {
        list($startWindow, $endWindow) = explode('-', $interval);
        $cursor = new DateTime("{$date} {$startWindow}");
        $windowEnd = new DateTime("{$date} {$endWindow}");
        while ($cursor < $windowEnd) {
            $slotStart = clone $cursor;
            $slotEnd = (clone $slotStart)->add(new DateInterval('PT' . $durationMinutes . 'M'));
            if ($slotEnd > $windowEnd) break;
            $s = $slotStart->format('H:i:s');
            $e = $slotEnd->format('H:i:s');
            if (isSlotFree($pdo, $staff['id'], $date, $s, $e)) {
                return ['start'=>$s,'end'=>$e,'staff_id'=>$staff['id']];
            }
            $cursor->add(new DateInterval('PT' . $stepMinutes . 'M'));
        }
    }
    return null;
}

function findEarliestSlotAnyStaff($pdo, $business_id, $date, $durationMinutes, $stepMinutes = 5) {
    $stmt = $pdo->prepare("SELECT * FROM staff WHERE business_id = :b AND is_active = 1 ORDER BY id ASC");
    $stmt->execute([':b'=>$business_id]);
    $staffs = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($staffs as $s) {
        $slot = findEarliestSlotForStaff($pdo, $s, $date, $durationMinutes, $stepMinutes);
        if ($slot) return $slot;
    }
    return null;
}

/** Notifications helper */
function notify($pdo, $business_id, $staff_id, $user_type, $user_ref, $title, $body, $meta = null) {
    $stmt = $pdo->prepare("INSERT INTO notifications (business_id,staff_id,user_type,user_ref,title,body,meta) VALUES (?,?,?,?,?,?,?)");
    $stmt->execute([$business_id,$staff_id,$user_type,$user_ref,$title,$body,$meta ? json_encode($meta) : null]);
}
