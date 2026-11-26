<?php
declare(strict_types=1);
require __DIR__.'/lib.php';
if ($_SERVER['REQUEST_METHOD']!=='POST') {http_response_code(405);exit('POST only');}
$action=(string)($_POST['action']??'');
$destination='index.php?page=dashboard';
try {
    check_csrf();
    if($action==='register') {
        $destination='index.php?page=register';
        if(me())throw new DomainException('Sign out before creating a student account.');
        $name=registration_text('full_name',120);$id=registration_text('school_id',40);
        $email=strtolower(registration_text('email',190));$course=registration_text('course',80);
        $year=registration_text('year_level',25);$section=registration_text('section',40);
        $_SESSION['registration_old']=compact('name','id','email','course','year','section');
        $pass=(string)($_POST['password']??'');$confirm=(string)($_POST['password_confirm']??'');
        if(utf8_length($name)<3||!preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/-]*$/D',$id)||!filter_var($email,FILTER_VALIDATE_EMAIL))throw new DomainException('Enter your complete name, a valid student ID, and a valid email address.');
        if(!valid_student_program_level($course,$year))throw new DomainException('Choose a valid program and matching year or grade.');
        if(strlen($pass)<10||strlen($pass)>72||str_contains($pass,"\0"))throw new DomainException('Use a password between 10 and 72 bytes without null characters.');
        if(!hash_equals($pass,$confirm))throw new DomainException('Passwords do not match.');
        if(one('SELECT id FROM users WHERE email=? OR school_id=? LIMIT 1',[$email,$id]))throw new DomainException('That email address or Student ID is already registered.');
        $pdo=db();$pdo->beginTransaction();
        try {
            // Public forms never choose a role. Unique keys also protect concurrent signups.
            sql("INSERT INTO users(full_name,email,school_id,password_hash,role) VALUES(?,?,?,?,'student')",[$name,$email,$id,password_hash($pass,PASSWORD_DEFAULT)]);
            $uid=(int)$pdo->lastInsertId();
            sql('INSERT INTO student_profiles(user_id,course,year_level,section) VALUES(?,?,?,?)',[$uid,$course,$year,$section]);
            ensure_student_card($uid);
            audit($uid,'student.registered','Public student registration.');
            $pdo->commit();
        } catch(Throwable $ex) {$pdo->rollBack();throw $ex;}
        unset($_SESSION['registration_old']);
        flash('success','Registration successful. Sign in to access your digital Mass Card.');
        redirect('index.php');
    }
    if($action==='login') {
        $destination='index.php';
        $email=strtolower(trim((string)($_POST['email']??'')));
        $password=(string)($_POST['password']??'');
        $u=str_contains($email,'@')?one('SELECT id,password_hash,active FROM users WHERE email=? LIMIT 1',[$email]):one('SELECT id,password_hash,active FROM users WHERE school_id=? LIMIT 1',[$email]);
        $now=time();
        $a=$_SESSION['login_attempts']??[];
        $a=array_values(array_filter($a,fn($t)=>$t>$now-900));
        if(count($a)>=8) throw new DomainException('Too many attempts. Please try again in 15 minutes.');
        if(!$u || !(int)$u['active'] || !password_verify($password,$u['password_hash'])) {
            $a[]=$now;$_SESSION['login_attempts']=$a;
            throw new DomainException('Invalid login details.');
        }
        session_regenerate_id(true);
        unset($_SESSION['login_attempts'],$_SESSION['csrf'],$_SESSION['scan_preview']);
        $_SESSION['user_id']=(int)$u['id'];
        flash('success','Welcome back. Your account is ready.');
        redirect(url());
    }
    $u=need_login();
    if(in_array($action,['event_save','sunday_save','event_state','category_save','qr_manage','attendance_preview','attendance_confirm','attendance_auto_confirm'],true)) {
        $destination=url(in_array($action,['attendance_preview','attendance_confirm','attendance_auto_confirm'],true)?'scan':($action==='sunday_save'?'sunday':($action==='qr_manage'?'users':'events')));
        $destination=handle_schedule_action($action,$u);
        redirect($destination);
    }
    if($action==='password') {
        $destination=url('dashboard');
        $old=(string)($_POST['old_password']??'');$new=(string)($_POST['new_password']??'');
        $row=one('SELECT password_hash FROM users WHERE id=?',[$u['id']]);
        if(!password_verify($old,$row['password_hash']) || strlen($new)<10 || strlen($new)>72 || str_contains($new,"\0"))throw new DomainException('Enter your correct current password and a new password between 10 and 72 bytes.');
        sql('UPDATE users SET password_hash=? WHERE id=?',[password_hash($new,PASSWORD_DEFAULT),$u['id']]);
        audit((int)$u['id'],'password.changed','Account holder changed password.');
        flash('success','Password changed.');
    } elseif($action==='dispute_create') {
        need_role('student');$destination=url('disputes');
        $sid=(int)($_POST['session_id']??0);$reason=request_string('reason',1500);
        if(strlen($reason)<12 || !one('SELECT id FROM mass_sessions WHERE id=? AND ends_at<NOW()',[$sid]))throw new DomainException('Choose a completed Mass session and write at least 12 characters describing the issue.');
        $dupe=one("SELECT id FROM disputes WHERE student_id=? AND session_id=? AND status='open'",[$u['id'],$sid]);
        if($dupe)throw new DomainException('An open review request already exists for this Mass.');
        sql('INSERT INTO disputes(student_id,session_id,reason) VALUES(?,?,?)',[$u['id'],$sid,$reason]);
        audit((int)$u['id'],'review.requested','Session ID '.$sid);
        flash('success','Your request was submitted for administrator review.');
    } elseif($action==='session_create') {
        need_role('admin');$destination=url('sessions');
        $title=request_string('title',160);$venue=request_string('venue',140);
        $start=str_replace('T',' ',(string)($_POST['starts_at']??''));$end=str_replace('T',' ',(string)($_POST['ends_at']??''));
        if(!$title||!$venue||!valid_datetime($start)||!valid_datetime($end)||strtotime($end)<=strtotime($start))throw new DomainException('Enter a valid title, venue, and Mass date/time range.');
        $pdo=db();$pdo->beginTransaction();
        try {
            sql('INSERT INTO mass_sessions(title,venue,starts_at,ends_at,created_by) VALUES(?,?,?,?,?)',[$title,$venue,$start,$end,$u['id']]);
            $sid=(int)$pdo->lastInsertId();
            audit((int)$u['id'],'session.created','Created Mass session '.$sid.' '.$title);
            $pdo->commit();
        }catch(Throwable $ex){$pdo->rollBack();throw $ex;}
        flash('success','Mass session created.');
    } elseif($action==='session_toggle') {
        need_role('admin');$destination=url('sessions');
        $sid=(int)($_POST['session_id']??0);$status=(string)($_POST['status']??'');
        if(!in_array($status,['scheduled','closed'],true)||!one("SELECT id FROM mass_sessions WHERE id=? AND kind='legacy'",[$sid]))throw new DomainException('Invalid legacy session.');
        sql('UPDATE mass_sessions SET status=? WHERE id=?',[$status,$sid]);
        audit((int)$u['id'],'session.status','Session '.$sid.' changed to '.$status);
        flash('success','Session updated.');
    } elseif($action==='user_create') {
        need_role('admin');$destination=url('users');
        $name=request_string('full_name',120);$email=strtolower(request_string('email',190));
        $id=request_string('school_id',40);$role=request_string('role',20);$pass=(string)($_POST['password']??'');
        if(strlen($name)<3||!filter_var($email,FILTER_VALIDATE_EMAIL)||!in_array($role,['student','verifier','admin'],true)||strlen($pass)<10||strlen($pass)>72||str_contains($pass,"\0"))throw new DomainException('Complete the form and use a password between 10 and 72 bytes.');
        if($role==='student'&&!$id)throw new DomainException('A student requires a school ID.');
        $course=$role==='student'?request_string('course',80):'';
        $year=$role==='student'?request_string('year_level',25):'';
        if($role==='student'&&!valid_student_program_level($course,$year))throw new DomainException('Choose a valid program and matching year or grade.');
        $pdo=db();$pdo->beginTransaction();
        try {
            sql('INSERT INTO users(full_name,email,school_id,password_hash,role) VALUES(?,?,?,?,?)',[$name,$email,$id?:null,password_hash($pass,PASSWORD_DEFAULT),$role]);
            $user_id=(int)$pdo->lastInsertId();
            if($role==='student') {
                sql('INSERT INTO student_profiles(user_id,course,year_level,section) VALUES(?,?,?,?)',[$user_id,$course,$year,request_string('section',40)]);
                ensure_student_card($user_id);
            }
            audit((int)$u['id'],'user.created','Created '.$role.' account '.$user_id);
            $pdo->commit();
        }catch(Throwable $ex){$pdo->rollBack();throw $ex;}
        flash('success','Account created. Share the temporary password privately and ask the user to change it.');
    } elseif($action==='user_toggle') {
        need_role('admin');$destination=url('users');
        $id=(int)($_POST['user_id']??0);$active=(int)($_POST['active']??-1);
        if($id===(int)$u['id']||!in_array($active,[0,1],true))throw new DomainException('Cannot change this account.');
        sql('UPDATE users SET active=? WHERE id=?',[$active,$id]);
        audit((int)$u['id'],'user.active','Account '.$id.' active='.$active);
        flash('success','User status updated.');
    } elseif($action==='dispute_resolve') {
        need_role('admin');$destination=url('disputes');
        $id=(int)($_POST['dispute_id']??0);$decision=request_string('decision',20);$note=request_string('admin_note',1500);
        if(!in_array($decision,['approved','rejected'],true)||strlen($note)<12)throw new DomainException('Provide a review decision and a reason of at least 12 characters.');
        $pdo=db();$pdo->beginTransaction();
        try {
            $d=one("SELECT * FROM disputes WHERE id=? AND status='open' FOR UPDATE",[$id]);
            if(!$d)throw new DomainException('This request is already resolved or unavailable.');
            if($decision==='approved') {
                sql("INSERT INTO attendance(student_id,session_id,status,manual_override,override_note) VALUES(?,?,'verified',1,?) ON DUPLICATE KEY UPDATE status='verified',manual_override=1,override_note=VALUES(override_note)",[$d['student_id'],$d['session_id'],mb_safe_substr($note,500)]);
            }
            sql('UPDATE disputes SET status=?,admin_note=?,reviewed_by=?,reviewed_at=NOW() WHERE id=?',[$decision,$note,$u['id'],$id]);
            audit((int)$u['id'],'review.'.$decision,'Request '.$id.'; note: '.$note);
            $pdo->commit();
        }catch(Throwable $ex){$pdo->rollBack();throw $ex;}
        flash('success','Review completed and audit recorded. Approved reviews without completed entrance and exit do not add attendance credit.');
    } elseif($action==='credit_revoke') {
        need_role('admin');$destination=url('reports');
        $id=(int)($_POST['attendance_id']??0);$reason=request_string('reason',500);
        if(strlen($reason)<12)throw new DomainException('Give a reason of at least 12 characters.');
        $pdo=db();$pdo->beginTransaction();
        try {
            $a=one("SELECT id FROM attendance WHERE id=? AND status='verified' FOR UPDATE",[$id]);
            if(!$a)throw new DomainException('Verified record not found.');
            sql("UPDATE attendance SET status='revoked',override_note=? WHERE id=?",[$reason,$id]);
            audit((int)$u['id'],'attendance.revoked','Attendance '.$id.': '.$reason);
            $pdo->commit();
        } catch(Throwable $ex) {$pdo->rollBack();throw $ex;}
        flash('success','Attendance credit revoked with audit record.');
    } elseif($action==='settings_update') {
        need_role('admin');$destination=url('reports');
        $required=(int)($_POST['required_masses']??0);
        if($required<1||$required>100)throw new DomainException('Required Masses must be between 1 and 100.');
        sql("INSERT INTO settings(setting_key,setting_value) VALUES('required_masses',?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)",[(string)$required]);
        audit((int)$u['id'],'settings.changed','Required Masses set to '.$required);
        flash('success','Attendance requirement updated.');
    } elseif($action==='academic_term_save') {
        need_role('admin');$destination=url('terms');
        $id=(int)($_POST['term_id']??0);
        $name=request_string('name',81);
        $academicYear=request_string('academic_year',21);
        $startsOn=request_string('starts_on',11);
        $endsOn=request_string('ends_on',11);
        if(!$name||!$academicYear||utf8_length($name)>80||utf8_length($academicYear)>20)throw new DomainException('Enter a semester name and academic year within the allowed length.');
        validate_academic_term_dates($startsOn,$endsOn);
        if($id&&!one('SELECT id FROM academic_terms WHERE id=?',[$id]))throw new DomainException('Semester not found.');
        if(one('SELECT id FROM academic_terms WHERE academic_year=? AND name=? AND id<>? LIMIT 1',[$academicYear,$name,$id]))throw new DomainException('A semester with this name already exists for that academic year.');
        if(one('SELECT id FROM academic_terms WHERE academic_year=? AND starts_on<=? AND ends_on>=? AND id<>? LIMIT 1',[$academicYear,$endsOn,$startsOn,$id]))throw new DomainException('Semester date ranges cannot overlap within the same academic year.');
        if($id)sql('UPDATE academic_terms SET name=?,academic_year=?,starts_on=?,ends_on=? WHERE id=?',[$name,$academicYear,$startsOn,$endsOn,$id]);
        else sql('INSERT INTO academic_terms(name,academic_year,starts_on,ends_on,created_by) VALUES(?,?,?,?,?)',[$name,$academicYear,$startsOn,$endsOn,$u['id']]);
        audit((int)$u['id'],$id?'academic_term.updated':'academic_term.created',$name.' / '.$academicYear.' ('.$startsOn.' to '.$endsOn.')',$id?:null);
        flash('success','Semester dates saved. Attendance reports will use the saved date range.');
    } elseif($action==='manual_verify') {
        // High-trust fallback for a student without access to their phone.
        // Limited to school administrators and fully audit-logged.
        need_role('admin');$destination=url('scan');
        $schoolId=request_string('school_id',40);$sid=(int)($_POST['session_id']??0);
        $stage=request_string('stage',8);$reason=request_string('reason',500);
        if(empty($_POST['identity_checked'])||strlen($reason)<12||!in_array($stage,['entry','exit'],true))throw new DomainException('Check the student’s physical school ID and provide a reason of at least 12 characters.');
        $student=one("SELECT id,full_name FROM users WHERE school_id=? AND role='student' AND active=1",[$schoolId]);
        $mass=one('SELECT * FROM mass_sessions WHERE id=?',[$sid]);
        if(!$student||!$mass||!stage_window($mass,$stage))throw new DomainException('Student not found, session invalid, or scanning window closed.');
        $pdo=db();$pdo->beginTransaction();
        try {
            $student=one("SELECT id,full_name FROM users WHERE id=? AND role='student' AND active=1 FOR UPDATE",[$student['id']]);
            lock_verifier_actor($u);
            $mass=one('SELECT * FROM mass_sessions WHERE id=? FOR UPDATE',[$sid]);
            if(!$student||!$mass||!stage_window($mass,$stage))throw new DomainException('Student or Mass verification window is no longer available.');
            $att=one('SELECT * FROM attendance WHERE student_id=? AND session_id=? FOR UPDATE',[$student['id'],$sid]);
            validate_attendance_stage($att,$stage);
            if($stage==='entry') {
                if($att && ($att['entry_at']||in_array($att['status'],['verified','revoked'],true)))throw new DomainException('An entry or finalized attendance record already exists.');
                if(!$att)sql("INSERT INTO attendance(student_id,session_id,entry_at,entry_verifier_id,entry_verification_type,status,manual_override,override_note) VALUES(?,?,NOW(),?,'manual','pending',1,?)",[$student['id'],$sid,$u['id'],'Manual entrance: '.$reason]);
                else sql("UPDATE attendance SET entry_at=NOW(),entry_verifier_id=?,entry_verification_type='manual',manual_override=1,override_note=?,status='pending' WHERE id=?",[$u['id'],'Manual entrance: '.$reason,$att['id']]);
            } else {
                if(!$att||!$att['entry_at']||$att['exit_at']||in_array($att['status'],['verified','revoked'],true))throw new DomainException('Valid pending entrance record required for exit.');
                if(time()<=strtotime($att['entry_at']))throw new DomainException('Check-out must occur after check-in. Wait a moment and try again.');
                sql("UPDATE attendance SET exit_at=NOW(),exit_verifier_id=?,exit_verification_type='manual',manual_override=1,override_note=?,status='verified' WHERE id=?",[$u['id'],'Manual exit: '.$reason,$att['id']]);
            }
            sql('UPDATE qr_tokens SET used_at=NOW() WHERE student_id=? AND session_id=? AND stage=? AND used_at IS NULL',[$student['id'],$sid,$stage]);
            log_scan((int)$u['id'],(int)$student['id'],$sid,$stage,'MANUAL','accepted','Admin authorized no-phone fallback');
            audit((int)$u['id'],'manual.'.$stage,'Student '.$student['id'].' Session '.$sid.' Reason: '.$reason);
            $pdo->commit();
        }catch(Throwable $ex){$pdo->rollBack();throw $ex;}
        flash('success','Manual '.$stage.' verification recorded for '.$student['full_name'].'. Audit log updated.');
    } elseif($action==='scan_preview' || $action==='scan_confirm') {
        need_role('verifier','admin');$destination=url('scan');
        if($action==='scan_preview')unset($_SESSION['scan_preview']);
        $token=strtoupper(trim((string)($_POST['token']??'')));
        if(!preg_match('/^MP1-[A-F0-9]{32}$/D',$token)){
            log_scan((int)$u['id'],null,null,null,$token,'rejected','Invalid QR format');
            throw new DomainException('Invalid, Expired, or Unrecognized QR Code. Ask the student to generate a new code.');
        }
        $r=one("SELECT q.*,u.full_name,u.school_id,u.active,u.role,p.course,p.year_level,p.section,m.title,m.venue,m.starts_at,m.ends_at,m.status AS mass_status
                  FROM qr_tokens q JOIN users u ON u.id=q.student_id LEFT JOIN student_profiles p ON p.user_id=u.id JOIN mass_sessions m ON m.id=q.session_id WHERE q.token_hash=?",[hash('sha256',$token)]);
        if(!$r) {log_scan((int)$u['id'],null,null,null,$token,'rejected','Unknown QR token');throw new DomainException('Invalid, Expired, or Unrecognized QR Code.');}
        $studentId=(int)$r['student_id'];$sessionId=(int)$r['session_id'];$stage=$r['stage'];
        $mass=['starts_at'=>$r['starts_at'],'ends_at'=>$r['ends_at'],'status'=>$r['mass_status']];
        if(!can_scan($u['role'])){log_scan((int)$u['id'],$studentId,$sessionId,$stage,$token,'rejected','Staff scanner access required');throw new DomainException('Only active staff scanner accounts can scan attendance.');}
        if($r['used_at']!==null || strtotime($r['expires_at'])<=time() || !stage_window($mass,$stage) || !(int)$r['active'] || $r['role']!=='student'){
            log_scan((int)$u['id'],$studentId,$sessionId,$stage,$token,'rejected','Used, expired, or wrong scan window');
            unset($_SESSION['scan_preview']);
            throw new DomainException('Invalid, Expired, or Unrecognized QR Code. This token may already be used or its scan window has closed.');
        }
        $attendance=one('SELECT * FROM attendance WHERE student_id=? AND session_id=?',[$studentId,$sessionId]);
        try {validate_attendance_stage($attendance,$stage);} catch(DomainException $ex) {
            unset($_SESSION['scan_preview']);log_scan((int)$u['id'],$studentId,$sessionId,$stage,$token,'rejected',$ex->getMessage());throw $ex;
        }
        if($action==='scan_preview') {
            $count=$_SESSION['preview_attempts']??[];$count=array_values(array_filter($count,fn($t)=>$t>time()-60));
            if(count($count)>=25)throw new DomainException('Too many scan previews. Please wait a minute.');
            $count[]=time();$_SESSION['preview_attempts']=$count;
            $_SESSION['scan_preview']=['token'=>$token,'name'=>$r['full_name'],'school_id'=>$r['school_id'],'title'=>$r['title'],'stage'=>$stage,'session_id'=>$sessionId,'course'=>$r['course']??'','year_level'=>$r['year_level']??'','section'=>$r['section']??'','attendance_status'=>$attendance?attendance_label($attendance):'Not checked in','expires_at'=>$r['expires_at']];
            flash('info','Student Found. Confirm the student’s physical school ID before recording attendance.');
        } else {
            if(empty($_POST['identity_checked']))throw new DomainException('Verify the student’s physical school ID before confirming.');
            if(!isset($_SESSION['scan_preview'])||!hash_equals((string)$_SESSION['scan_preview']['token'],$token))throw new DomainException('Start with QR preview before confirming.');
            $pdo=db();$pdo->beginTransaction();
            try {
                // Serialize token/attendance changes for this student across devices.
                $student=one('SELECT active,role FROM users WHERE id=? FOR UPDATE',[$studentId]);
                lock_verifier_actor($u);
                if(!$student || !(int)$student['active'] || $student['role']!=='student')throw new DomainException('Student account is unavailable.');
                $mass=one('SELECT * FROM mass_sessions WHERE id=? FOR UPDATE',[$sessionId]);
                if(!$mass || !can_scan($u['role']))throw new DomainException('Staff scanner access is no longer active.');
                $locked=one('SELECT * FROM qr_tokens WHERE token_hash=? FOR UPDATE',[hash('sha256',$token)]);
                if(!$locked||$locked['used_at']!==null||strtotime($locked['expires_at'])<=time())throw new DomainException('The token has already been used or has expired.');
                if(!stage_window($mass,$stage))throw new DomainException('The scanning window closed.');
                $att=one('SELECT * FROM attendance WHERE student_id=? AND session_id=? FOR UPDATE',[$studentId,$sessionId]);
                validate_attendance_stage($att,$stage);
                if($stage==='entry') {
                    if($att && $att['entry_at'])throw new DomainException('This student already checked in for this Mass.');
                    if($att && in_array($att['status'],['verified','revoked'],true))throw new DomainException('Attendance credit was already awarded or revoked. Ask an administrator to review.');
                    if(!$att)sql("INSERT INTO attendance(student_id,session_id,entry_at,entry_verifier_id,entry_verification_type,status) VALUES(?,?,NOW(),?,'qr','pending')",[$studentId,$sessionId,$u['id']]);
                    else sql("UPDATE attendance SET entry_at=NOW(),entry_verifier_id=?,entry_verification_type='qr',status='pending' WHERE id=?",[$u['id'],$att['id']]);
                    $result='Check-in recorded. Attendance is pending until exit verification.';
                } else {
                    if(!$att || !$att['entry_at'])throw new DomainException('Exit cannot be verified without a valid entrance record.');
                    if($att['exit_at']||in_array($att['status'],['verified','revoked'],true))throw new DomainException('Exit or attendance credit already finalized.');
                    if(time()<=strtotime($att['entry_at']))throw new DomainException('Check-out must occur after check-in. Wait a moment and scan again.');
                    sql("UPDATE attendance SET exit_at=NOW(),exit_verifier_id=?,exit_verification_type='qr',status='verified' WHERE id=?",[$u['id'],$att['id']]);
                    $result='Exit confirmed. One verified Mass attendance credit has been awarded.';
                }
                sql('UPDATE qr_tokens SET used_at=NOW() WHERE student_id=? AND session_id=? AND stage=? AND used_at IS NULL',[$studentId,$sessionId,$stage]);
                log_scan((int)$u['id'],$studentId,$sessionId,$stage,$token,'accepted',$result);
                audit((int)$u['id'],'scan.'.$stage,'Student '.$studentId.' / Mass '.$sessionId);
                $pdo->commit();
            }catch(Throwable $ex){$pdo->rollBack();unset($_SESSION['scan_preview']);log_scan((int)$u['id'],$studentId,$sessionId,$stage,$token,'rejected',mb_safe_substr($ex->getMessage(),250));throw $ex;}
            unset($_SESSION['scan_preview']);
            flash('success',$result);
        }
    } else {
        throw new DomainException('Unknown action.');
    }
} catch(DomainException $ex) {
    flash('error',$ex->getMessage());
} catch(PDOException $ex) {
    // Database details should never be shown to ordinary users.
    error_log('Massify SQL: '.$ex->getMessage());
    flash('error',$action==='register' && $ex->getCode()==='23000'?'That email address or Student ID is already registered.':'Unable to save. Check for duplicate records or ask the administrator to review the server logs.');
} catch(Throwable $ex) {
    error_log('Massify: '.$ex->getMessage());
    flash('error','An unexpected error occurred. Please try again.');
}
redirect($destination);

function valid_datetime(string $s): bool {
    $d=DateTime::createFromFormat('!Y-m-d H:i',$s);
    return (bool)$d && $d->format('Y-m-d H:i')===$s;
}

function registration_text(string $key,int $max): string {
    $value=$_POST[$key]??'';
    if(!is_string($value)||trim($value)===''||utf8_length(trim($value))>$max)throw new DomainException('Complete every registration field within its allowed length.');
    return trim($value);
}
