<?php
declare(strict_types=1);
require __DIR__.'/lib.php';
$actor=need_role('admin');
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="massify_attendance_'.date('Ymd_His').'.csv"');
header('Cache-Control: private, no-store');
$out=fopen('php://output','w');
function csv_safe(mixed $value): string {
    $s=(string)($value??'');
    if(preg_match('/^[\s]*[=+@\-\t\r]/u',$s))$s="'".$s;
    return $s;
}
fputcsv($out,['Student ID','Student Name','Program / school level','Year / grade','Section','Mass/Event','Type','Venue','Starts','Entry At','Entry Verifier','Entry Method','Exit At','Exit Verifier','Exit Method','Event Verified At','Event Verifier','Verification Mode','Status','Attendance Credit','Manual Override','Review Note']);
$credits=credit_condition('a');
$rows=all("SELECT st.school_id,st.full_name,p.course,p.year_level,p.section,m.title,m.kind,m.venue,m.starts_at,
 a.entry_at,ev.full_name AS entry_verifier,a.entry_verification_type,
 a.exit_at,xv.full_name AS exit_verifier,a.exit_verification_type,
 a.verified_at,pv.full_name AS event_verifier,a.verification_mode,a.status,
 CASE WHEN $credits THEN CASE WHEN a.verification_mode='post_event' THEN a.attendance_credit ELSE 1 END ELSE 0 END AS attendance_credit,
 a.manual_override,a.override_note
 FROM attendance a JOIN users st ON st.id=a.student_id
 LEFT JOIN student_profiles p ON p.user_id=st.id JOIN mass_sessions m ON m.id=a.session_id
 LEFT JOIN users ev ON ev.id=a.entry_verifier_id LEFT JOIN users xv ON xv.id=a.exit_verifier_id
 LEFT JOIN users pv ON pv.id=a.verifier_id ORDER BY m.starts_at DESC");
foreach($rows as $row){if($row['status']==='verified'&&!(int)$row['attendance_credit']&&($row['verification_mode']==='two_step'||!$row['verified_at']))$row['status']='Review approved';$row['year_level']=student_level_label((string)($row['course']??''),(string)($row['year_level']??''));fputcsv($out,array_map('csv_safe',array_values($row)));}
fclose($out);
audit((int)$actor['id'],'report.exported','Exported CSV with '.count($rows).' attendance records.');
