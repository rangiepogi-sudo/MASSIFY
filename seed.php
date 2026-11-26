<?php
declare(strict_types=1);
/**
 * LOCAL DEMO ONLY — command-line seeder.
 * Usage from folder: php seed.php
 * If php is not on PATH, run C:\xampp\php\php.exe seed.php.
 * Remove this file and replace demo passwords before any live deployment.
 */
if(PHP_SAPI!=='cli'){http_response_code(403);exit('Only available from the command line.');}
require __DIR__.'/lib.php';

function seed_user(string $name,string $email,?string $studentId,string $role,string $password,?string $course=null,?string $year=null): int {
    $existing=one('SELECT id FROM users WHERE email=?',[$email]);
    if($existing)return (int)$existing['id'];
    sql('INSERT INTO users(full_name,email,school_id,password_hash,role) VALUES(?,?,?,?,?)',[$name,$email,$studentId,password_hash($password,PASSWORD_DEFAULT),$role]);
    $id=(int)db()->lastInsertId();
    if($role==='student')sql('INSERT INTO student_profiles(user_id,course,year_level) VALUES(?,?,?)',[$id,$course??'BSIT',$year??'3']);
    return $id;
}
try {
 $pass='MisaDemo2026!';
 $admin=seed_user('Campus Ministry Administrator','admin@demo.test',null,'admin',$pass);
 $staff=seed_user('Sister Maria Santos','verifier@demo.test',null,'verifier',$pass);
 $student=seed_user('Juan Dela Cruz','student@demo.test','BSIT-2026-001','student',$pass,'BSIT','3');
 
 $studentTwo=seed_user('Ana Reyes','student2@demo.test','BSIT-2026-002','student',$pass,'BSIT','2');
 ensure_student_card($student);ensure_student_card($studentTwo);
 $base=new DateTimeImmutable('now');
 // Entrance demo: currently open. The demo end is still in the future.
 $tests=[
   ['Entry Practice Mass','School Chapel',$base->modify('-5 minutes'),$base->modify('+40 minutes')],
   ['Exit Practice Mass','School Chapel',$base->modify('-75 minutes'),$base->modify('-5 minutes')],
   ['Next Sunday Mass','School Chapel',$base->modify('+3 days'),$base->modify('+3 days +1 hour')]
 ];
 foreach($tests as $i=>$m){
   $exists=one('SELECT id FROM mass_sessions WHERE title=? ORDER BY id DESC LIMIT 1',[$m[0]]);
   if($exists){$sid=(int)$exists['id'];
     // Reseed times to keep the live demo usable, but do NOT rewrite a session with actual scan records.
     $hasScans=(int)(one('SELECT COUNT(*) n FROM scan_logs WHERE session_id=?',[$sid])['n']??0);
     if(!$hasScans)sql("UPDATE mass_sessions SET starts_at=?,ends_at=?,status='scheduled' WHERE id=?",[$m[2]->format('Y-m-d H:i:s'),$m[3]->format('Y-m-d H:i:s'),$sid]);
   }else{
     sql('INSERT INTO mass_sessions(title,venue,starts_at,ends_at,created_by) VALUES(?,?,?,?,?)',[$m[0],$m[1],$m[2]->format('Y-m-d H:i:s'),$m[3]->format('Y-m-d H:i:s'),$admin]);
     $sid=(int)db()->lastInsertId();
   }
   sql('INSERT IGNORE INTO verifier_assignments(session_id,verifier_id) VALUES(?,?)',[$sid,$staff]);
   if($i===1){
      $att=one('SELECT id FROM attendance WHERE student_id=? AND session_id=?',[$student,$sid]);
      if(!$att)sql("INSERT INTO attendance(student_id,session_id,entry_at,entry_verifier_id,status) VALUES(?,?,? ,?,'pending')",[$student,$sid,$base->modify('-70 minutes')->format('Y-m-d H:i:s'),$staff]);
   }
 }

 // Open demonstration of the new post-event Mass Card workflow.
 $eventName='Completed Event Practice (Demo)';
 $special=one('SELECT id FROM mass_sessions WHERE title=? AND kind=\'special\' ORDER BY id DESC LIMIT 1',[$eventName]);
 $eventStart=$base->modify('-75 minutes')->format('Y-m-d H:i:s');
 $eventEnd=$base->modify('-15 minutes')->format('Y-m-d H:i:s');
 $eventScanEnd=$base->modify('+55 minutes')->format('Y-m-d H:i:s');
 $cat=(int)(one('SELECT id FROM event_categories WHERE name=?',['Holy Mass'])['id']??0);
 if(!$special){
    sql("INSERT INTO mass_sessions(title,description,venue,church_name,organizer,starts_at,ends_at,scan_start,scan_end,kind,category_id,attendance_required,credit_value,completion_status,completed_by,completed_at,verification_open,created_by) VALUES(?,?,?,?,?,?,?,?,?,'special',?,1,1,'completed',?,?,1,?)",[$eventName,'Fictitious practice event for testing permanent Mass Card verification.','School Chapel','Demo Parish','Campus Ministry',$eventStart,$eventEnd,$eventEnd,$eventScanEnd,$cat,$admin,$base->format('Y-m-d H:i:s'),$admin]);
    $specialId=(int)db()->lastInsertId();
 }else{
    $specialId=(int)$special['id'];
    if(!one('SELECT id FROM attendance WHERE session_id=? LIMIT 1',[$specialId]) && !one('SELECT id FROM scan_logs WHERE session_id=? LIMIT 1',[$specialId]))
        sql("UPDATE mass_sessions SET starts_at=?,ends_at=?,scan_start=?,scan_end=?,completion_status='completed',completed_by=?,completed_at=?,verification_open=1,status='scheduled' WHERE id=?",[$eventStart,$eventEnd,$eventEnd,$eventScanEnd,$admin,$base->format('Y-m-d H:i:s'),$specialId]);
 }
 sql('INSERT IGNORE INTO verifier_assignments(session_id,verifier_id) VALUES(?,?)',[$specialId,$staff]);
 echo "\nMASSIFY DEMO SETUP READY\n-----------------------------\n";
 echo "Administrator: admin@demo.test\nVerifier:      verifier@demo.test\nStudent:       student@demo.test or BSIT-2026-001\nSecond student:student2@demo.test\n";
 echo "Password for all: {$pass}\n\n";
 echo "Entry Practice Mass: test an entrance scan right now.\n";
 echo "Exit Practice Mass: the first student already has a pending entry; test the exit scan now.\n";
 echo "Completed Event Practice (Demo): scan the student permanent Mass Card after the practice event ends.\n";
 echo "Login as student in one browser and verifier in a second browser / incognito window.\n";
 echo "IMPORTANT: Remove seed.php and change passwords for non-demo use.\n";
} catch(Throwable $ex) {
 fwrite(STDERR,'Seed failed. Verify XAMPP MySQL is running and the database has been imported. Technical error: '.$ex->getMessage()."\n");
 exit(1);
}
