<?php
declare(strict_types=1);

function manila_now(): DateTimeImmutable { return new DateTimeImmutable('now',new DateTimeZone('Asia/Manila')); }
function sunday_title(int $order): string { return [1=>'First Sunday Mass',2=>'Second Sunday Mass',3=>'Third Sunday Mass'][$order]??'Sunday Mass'; }
function credit_condition(string $alias='a'): string {
    return "$alias.status='verified' AND (($alias.verification_mode='post_event' AND $alias.verified_at IS NOT NULL AND $alias.verifier_id IS NOT NULL) OR ($alias.verification_mode='two_step' AND $alias.entry_at IS NOT NULL AND $alias.exit_at>$alias.entry_at AND $alias.entry_verifier_id IS NOT NULL AND $alias.exit_verifier_id IS NOT NULL))";
}
function student_totals(int $id): array {
    return one("SELECT COALESCE(SUM(CASE WHEN m.kind='sunday' THEN 1 ELSE 0 END),0) sunday,COALESCE(SUM(CASE WHEN m.kind='special' THEN a.attendance_credit ELSE 0 END),0) special,COALESCE(SUM(CASE WHEN a.verification_mode='post_event' THEN a.attendance_credit ELSE 1 END),0) credits FROM attendance a JOIN mass_sessions m ON m.id=a.session_id WHERE a.student_id=? AND ".credit_condition(),[$id])??['sunday'=>0,'special'=>0,'credits'=>0];
}
function student_program_options(): array {
    return [
        'BSIT'=>'BSIT','BLIS'=>'BLIS','BS Criminology'=>'BS Criminology','BEED'=>'BEED','BSED'=>'BSED',
        'BS Psychology'=>'BS Psychology','BSTM'=>'BSTM','BSBA'=>'BSBA','ValEd'=>'ValEd','AB Economics'=>'AB Economics',
        'Junior/Senior High School'=>'Junior/Senior High School'
    ];
}
function student_level_options(): array {
    return ['1'=>'Year 1','2'=>'Year 2','3'=>'Year 3','4'=>'Year 4','7'=>'Grade 7','8'=>'Grade 8','9'=>'Grade 9','10'=>'Grade 10','11'=>'Grade 11','12'=>'Grade 12'];
}
function valid_student_program_level(string $program,string $level): bool {
    if(!array_key_exists($program,student_program_options()))return false;
    return $program==='Junior/Senior High School'
        ?in_array($level,['7','8','9','10','11','12'],true)
        :in_array($level,['1','2','3','4'],true);
}
function student_level_label(string $program,string $level): string {
    if($level==='')return '';
    return ($program==='Junior/Senior High School'?'Grade ':'Year ').$level;
}
function validate_academic_term_dates(string $startsOn,string $endsOn): array {
    $zone=new DateTimeZone('Asia/Manila');
    $dates=[];
    foreach(['starts_on'=>$startsOn,'ends_on'=>$endsOn] as $key=>$value) {
        $date=DateTimeImmutable::createFromFormat('!Y-m-d',$value,$zone);
        $errors=DateTimeImmutable::getLastErrors();
        if(!$date||$date->format('Y-m-d')!==$value||($errors!==false&&($errors['warning_count']||$errors['error_count']))) {
            throw new DomainException('Enter valid start and end dates for the semester.');
        }
        $dates[$key]=$date;
    }
    if($dates['starts_on']>$dates['ends_on'])throw new DomainException('The semester end date must be on or after its start date.');
    return $dates;
}
function academic_term_attendance(array $term,?int $studentId=null): array {
    $conditions=['m.starts_at>=?','m.starts_at<DATE_ADD(?,INTERVAL 1 DAY)',credit_condition('a')];
    $params=[$term['starts_on'],$term['ends_on']];
    if($studentId!==null){$conditions[]='a.student_id=?';$params[]=$studentId;}
    return all("SELECT u.school_id,u.full_name,m.title,m.kind,m.venue,m.starts_at,
                CASE WHEN a.verification_mode='post_event' THEN a.attendance_credit ELSE 1 END AS credits,
                COALESCE(a.verified_at,a.exit_at) AS verified_at
                FROM attendance a JOIN users u ON u.id=a.student_id
                JOIN mass_sessions m ON m.id=a.session_id
                WHERE ".implode(' AND ',$conditions)."
                ORDER BY m.starts_at,u.full_name", $params);
}
function ensure_student_card(int $student): array {
    $card=one('SELECT * FROM student_qr_identifiers WHERE student_id=?',[$student]);
    if($card)return $card;
    sql('INSERT INTO student_qr_identifiers(student_id,qr_identifier) VALUES(?,?) ON DUPLICATE KEY UPDATE student_id=VALUES(student_id)',[$student,'MF1-'.strtoupper(bin2hex(random_bytes(16)))]);
    return one('SELECT * FROM student_qr_identifiers WHERE student_id=?',[$student]);
}
function scan_gate(array $event,?DateTimeImmutable $now=null): array {
    $now=($now??manila_now())->setTimezone(new DateTimeZone('Asia/Manila'));
    $closed=['open'=>false,'reason'=>'SCANNING CLOSED OR MASS NOT YET COMPLETED'];
    if(!in_array($event['kind']??'',['sunday','special'],true)||!empty($event['deleted_at'])||($event['status']??'')!=='scheduled'||($event['completion_status']??'')!=='completed'||empty($event['completed_at'])||empty($event['completed_by'])||!(int)($event['verification_open']??0))return $closed;
    try {
        $zone=new DateTimeZone('Asia/Manila');$start=new DateTimeImmutable($event['starts_at'],$zone);$end=new DateTimeImmutable($event['ends_at'],$zone);$completed=new DateTimeImmutable($event['completed_at'],$zone);
    } catch(Throwable $e) { return $closed; }
    if($start>=$end||$completed>$now||$now<$end)return $closed;
    if($event['kind']==='sunday') {
        try {$scanStart=new DateTimeImmutable($event['scan_start'],$zone);$scanEnd=new DateTimeImmutable($event['scan_end'],$zone);}
        catch(Throwable $e) {return $closed;}
        if($scanStart<$end||$scanEnd<=$scanStart||$now<$scanStart||$now>=$scanEnd)return $closed;
        if($now->format('N')!=='7'||$now->format('Y-m-d')!==($event['service_date']??'')||$start->format('Y-m-d')!==$now->format('Y-m-d')||$end->format('Y-m-d')!==$now->format('Y-m-d')||$now->format('H:i:s')<'06:00:00'||$now->format('H:i:s')>='11:00:00')return $closed;
    }
    return ['open'=>true,'reason'=>'Scanning Open'];
}
function event_status_label(array $event): string {
    if(!empty($event['deleted_at']))return 'Deleted';
    if(($event['completion_status']??'')==='cancelled')return 'Cancelled';
    if(($event['completion_status']??'')==='completed')return 'Completed';
    $now=manila_now()->format('Y-m-d H:i:s');
    if($event['starts_at']<=$now&&$event['ends_at']>$now)return 'Ongoing';
    if($event['ends_at']<=$now)return 'Awaiting completion';
    return 'Scheduled';
}
function eligible_events(array $actor): array {
    $events=all("SELECT * FROM mass_sessions WHERE kind IN ('sunday','special') AND deleted_at IS NULL AND completion_status='completed' ORDER BY starts_at DESC");
    return array_values(array_filter($events,fn($m)=>scan_gate($m)['open']));
}
function schedule_datetime(string $value): string {
    $value=str_replace('T',' ',trim($value));$zone=new DateTimeZone('Asia/Manila');
    $date=DateTimeImmutable::createFromFormat('!Y-m-d H:i',$value,$zone);
    if(!$date||$date->format('Y-m-d H:i')!==$value)throw new DomainException('Enter valid dates and times in Philippine time.');
    return $date->format('Y-m-d H:i:s');
}
function event_input(): array {
    $r=['title'=>request_string('title',160),'description'=>request_string('description',4000),'category_id'=>(int)($_POST['category_id']??0),'venue'=>request_string('venue',140),'church_name'=>request_string('church_name',160),'organizer'=>request_string('organizer',160),'instructions'=>request_string('instructions',4000),'attendance_required'=>(($_POST['attendance_required']??'')==='1'?1:0),'credit_value'=>filter_var($_POST['credit_value']??null,FILTER_VALIDATE_INT),'completion_status'=>request_string('completion_status',20)];
    foreach(['starts_at','ends_at'] as $key)$r[$key]=schedule_datetime((string)($_POST[$key]??''));
    if(!$r['title']||!$r['description']||!$r['venue']||!$r['church_name']||!$r['organizer']||!one('SELECT id FROM event_categories WHERE id=? AND active=1',[$r['category_id']]))throw new DomainException('Complete the title, description, category, location, church and organizer.');
    if($r['starts_at']>=$r['ends_at'])throw new DomainException('Event end must follow its start.');
    if($r['credit_value']===false||$r['credit_value']<0||$r['credit_value']>100)throw new DomainException('Attendance credit must be a whole number from 0 to 100.');
    validate_event_state($r['completion_status'],$r['starts_at'],$r['ends_at']);
    return $r;
}
function validate_event_state(string $state,string $start,string $end): void {
    $now=manila_now()->format('Y-m-d H:i:s');
    if(!in_array($state,['scheduled','ongoing','completed','cancelled'],true))throw new DomainException('Select a valid event status.');
    if($state==='completed'&&($now<$end||$now<$start))throw new DomainException('An ongoing or future Mass/event cannot be marked Completed.');
    if($state==='ongoing'&&($now<$start||$now>=$end))throw new DomainException('Ongoing status requires the event to be taking place now.');
}
function handle_schedule_action(string $action,array $u): string {
    if(in_array($action,['attendance_preview','attendance_confirm','attendance_auto_confirm'],true)) { post_event_scan($action,$u);return url('scan'); }
    if($action==='event_state' && ($_POST['operation']??'')==='complete')need_role('admin','verifier');else need_role('admin');
    $destination=match($action){'sunday_save'=>url('sunday'),'qr_manage'=>url('users'),default=>url('events')};
    $pdo=db();$pdo->beginTransaction();
    try {
        if($action==='event_save') {
            $r=event_input();$id=(int)($_POST['event_id']??0);
            $old=$id?one("SELECT * FROM mass_sessions WHERE id=? AND kind='special' AND deleted_at IS NULL FOR UPDATE",[$id]):null;
            if($id&&!$old)throw new DomainException('Event not found.');
            if($old&&one('SELECT id FROM attendance WHERE session_id=? LIMIT 1',[$id]))foreach(['starts_at','ends_at','credit_value'] as $key)if((string)$old[$key]!== (string)$r[$key])throw new DomainException('Schedules and credit values cannot change after attendance is recorded. Create a new event instead.');
            $r['status']=$r['completion_status']==='cancelled'?'closed':'scheduled';
            $r['completed_by']=$r['completion_status']==='completed'?$u['id']:null;$r['completed_at']=$r['completion_status']==='completed'?manila_now()->format('Y-m-d H:i:s'):null;
            if($id){$sets=implode(',',array_map(fn($key)=>$key.'=?',array_keys($r)));sql('UPDATE mass_sessions SET '.$sets.' WHERE id=?',[...array_values($r),$id]);}
            else { $fields=implode(',',array_keys($r));sql("INSERT INTO mass_sessions($fields,kind,created_by) VALUES(".implode(',',array_fill(0,count($r),'?')).",'special',?)",[...array_values($r),$u['id']]);$id=(int)$pdo->lastInsertId(); }
            audit((int)$u['id'],$old?'event.updated':'event.created','Special event '.$id,$id);
            flash('success','Catholic event saved. Scanning can be opened manually after event completion.');
        } elseif($action==='sunday_save') {
            $date=request_string('service_date',10);$day=DateTimeImmutable::createFromFormat('!Y-m-d',$date,new DateTimeZone('Asia/Manila'));
            $venue=request_string('venue',140);$church=request_string('church_name',160);$organizer=request_string('organizer',160);
            if(!$day||$day->format('Y-m-d')!==$date||$day->format('N')!=='7'||!$venue||!$church||!$organizer)throw new DomainException('Select a Sunday and complete the location, church and organizer.');
            $previousEnd=null;
            for($order=1;$order<=3;$order++) {
                $start=schedule_datetime($date.' '.request_string('start_'.$order,5));$end=schedule_datetime($date.' '.request_string('end_'.$order,5));
                if($start>=$end||$start<$date.' 06:00:00'||$end>=$date.' 11:00:00'||($previousEnd&&$start<$previousEnd))throw new DomainException('Configure all three services in order, without overlaps, between 6:00 AM and strictly before 11:00 AM (to permit scanning). Each start must precede its expected end.');
                $previousEnd=$end;
                $old=one("SELECT * FROM mass_sessions WHERE service_date=? AND mass_order=? FOR UPDATE",[$date,$order]);
                if($old&&one('SELECT id FROM attendance WHERE session_id=? LIMIT 1',[$old['id']])&&($old['starts_at']!==$start||$old['ends_at']!==$end))throw new DomainException('A Sunday service with attendance cannot be rescheduled.');
                if($old){if(!empty($old['deleted_at']))throw new DomainException('This Sunday service was deleted. Use another Sunday date.');$id=(int)$old['id'];sql('UPDATE mass_sessions SET venue=?,church_name=?,organizer=?,starts_at=?,ends_at=?,scan_start=?,scan_end=? WHERE id=?',[$venue,$church,$organizer,$start,$end,$end,$date.' 11:00:00',$id]);}
                else {sql("INSERT INTO mass_sessions(title,venue,church_name,organizer,starts_at,ends_at,scan_start,scan_end,kind,service_date,mass_order,attendance_required,created_by) VALUES(?,?,?,?,?,?,?,?,'sunday',?,?,1,?)",[sunday_title($order),$venue,$church,$organizer,$start,$end,$end,$date.' 11:00:00',$date,$order,$u['id']]);$id=(int)$pdo->lastInsertId();}
                audit((int)$u['id'],'sunday.configured',sunday_title($order).' on '.$date,$id);
            }
            flash('success','All three Sunday services saved. No exact service times were assumed.');
        } elseif($action==='event_state') {
            $id=(int)($_POST['session_id']??0);$op=request_string('operation',20);
            $m=one("SELECT * FROM mass_sessions WHERE id=? AND kind IN ('sunday','special') AND deleted_at IS NULL FOR UPDATE",[$id]);
            if(!$m)throw new DomainException('Mass or event not found.');
            $destination=$u['role']==='verifier'?url('dashboard'):url($m['kind']==='sunday'?'sunday':'events');
            if($op==='complete') {
                lock_verifier_actor($u);
                if(!can_verify((int)$u['id'],$id,$u['role'])||$m['completion_status']==='cancelled')throw new DomainException('You cannot complete this Mass or event.');
                validate_event_state('completed',$m['starts_at'],$m['ends_at']);
                sql("UPDATE mass_sessions SET completion_status='completed',completed_by=?,completed_at=? WHERE id=?",[$u['id'],manila_now()->format('Y-m-d H:i:s'),$id]);
            } elseif($op==='open') { $m['verification_open']=1;if(!scan_gate($m)['open'])throw new DomainException('SCANNING CLOSED OR MASS NOT YET COMPLETED. Opening verification cannot bypass its schedule.');sql('UPDATE mass_sessions SET verification_open=1 WHERE id=?',[$id]); }
            elseif($op==='close')sql('UPDATE mass_sessions SET verification_open=0 WHERE id=?',[$id]);
            elseif($op==='cancel')sql("UPDATE mass_sessions SET completion_status='cancelled',status='closed',verification_open=0 WHERE id=?",[$id]);
            elseif($op==='delete')sql("UPDATE mass_sessions SET deleted_at=?,verification_open=0,status='closed' WHERE id=?",[manila_now()->format('Y-m-d H:i:s'),$id]);
            else throw new DomainException('Unknown event operation.');
            audit((int)$u['id'],'event.'.$op,'Mass/event '.$id,$id);flash('success',$op==='open'?'Scanner opened.':($op==='close'?'Scanner closed.':'Event updated.'));
        } elseif($action==='category_save') {
            $id=(int)($_POST['category_id']??0);$name=request_string('name',100);
            if(!$name)throw new DomainException('Enter an event category name.');
            if($id)sql('UPDATE event_categories SET name=?,active=? WHERE id=?',[$name,isset($_POST['active'])?1:0,$id]);else sql('INSERT INTO event_categories(name) VALUES(?)',[$name]);
            audit((int)$u['id'],'category.saved',$name,$id?:null);flash('success','Event category saved.');
        } elseif($action==='qr_manage') {
            $id=(int)($_POST['student_id']??0);$op=request_string('operation',20);
            if(!one("SELECT id FROM users WHERE id=? AND role='student' FOR UPDATE",[$id]))throw new DomainException('Student not found.');
            ensure_student_card($id);
            if($op==='revoke')sql('UPDATE student_qr_identifiers SET revoked_at=? WHERE student_id=?',[manila_now()->format('Y-m-d H:i:s'),$id]);
            elseif($op==='regenerate')sql('UPDATE student_qr_identifiers SET qr_identifier=?,revoked_at=NULL WHERE student_id=?',['MF1-'.strtoupper(bin2hex(random_bytes(16))),$id]);
            else throw new DomainException('Invalid QR operation.');
            audit((int)$u['id'],'card.'.$op,'Student '.$id,$id);flash('success','Student QR identifier '.($op==='revoke'?'revoked.':'regenerated. Previous QR images are no longer valid.'));
        } else throw new DomainException('Unknown schedule action.');
        $pdo->commit();
    } catch(Throwable $ex) {$pdo->rollBack();throw $ex;}
    return $destination;
}
function assert_no_attendance(int $student,array $event): void {
    if(one('SELECT id FROM attendance WHERE student_id=? AND session_id=?',[$student,$event['id']]))throw new DomainException('ATTENDANCE ALREADY RECORDED');
    if($event['kind']==='sunday' && one('SELECT id FROM attendance WHERE student_id=? AND sunday_date=?',[$student,$event['service_date']]))throw new DomainException('ATTENDANCE ALREADY RECORDED for this Sunday. Only one Sunday Mass credit is allowed.');
}
function post_event_scan(string $action,array $u): void {
    need_role('admin','verifier');$qr=strtoupper(trim((string)($_POST['token']??'')));$id=(int)($_POST['session_id']??0);$studentId=null;$event=null;$pdo=db();
    try {
        $attempts=(int)(one('SELECT COUNT(*) n FROM scan_logs WHERE verifier_id=? AND created_at>DATE_SUB(NOW(),INTERVAL 1 MINUTE)',[$u['id']])['n']??0);
        if($attempts>=120)throw new DomainException('Scanner request limit reached. Please wait one minute.');
        if(in_array($action,['attendance_preview','attendance_auto_confirm'],true))unset($_SESSION['post_preview']);
        if(!preg_match('/^MF1-(?:[A-F0-9]{32}|[A-F0-9]{64})$/D',$qr))throw new DomainException('INVALID OR REVOKED MASS CARD QR');
        $event=one("SELECT * FROM mass_sessions WHERE id=? AND kind IN ('sunday','special') AND deleted_at IS NULL",[$id]);
        if(!$event||!can_scan($u['role']))throw new DomainException('Only active staff scanner accounts can scan attendance.');
        if(!scan_gate($event)['open'])throw new DomainException('SCANNING CLOSED OR MASS NOT YET COMPLETED');
        $student=one("SELECT u.id,u.full_name,u.school_id,p.course,p.year_level,p.section FROM student_qr_identifiers q JOIN users u ON u.id=q.student_id JOIN student_profiles p ON p.user_id=u.id WHERE q.qr_identifier=? AND q.revoked_at IS NULL AND u.active=1 AND u.role='student'",[$qr]);
        if(!$student)throw new DomainException('INVALID OR REVOKED MASS CARD QR');
        $studentId=(int)$student['id'];assert_no_attendance($studentId,$event);
        if($action==='attendance_preview') {
            $_SESSION['post_preview']=['student'=>$student,'session_id'=>$id,'event_title'=>$event['title'],'identifier_hash'=>hash('sha256',$qr),'token'=>$qr];
            log_scan((int)$u['id'],$studentId,$id,'post',$qr,'preview','Student found; attendance not yet recorded.');
            flash('info','STUDENT FOUND — Ready for Confirmation');return;
        }
        if($action==='attendance_confirm') {
            $preview=$_SESSION['post_preview']??null;
            if(!$preview||(int)$preview['session_id']!==$id||(int)$preview['student']['id']!==$studentId||!hash_equals($preview['identifier_hash'],hash('sha256',$qr)))throw new DomainException('Scan the student for the selected event again before confirming.');
            if(empty($_POST['identity_checked']))throw new DomainException('Confirm that you checked the student’s physical identity and presence.');
        } elseif($action!=='attendance_auto_confirm') throw new DomainException('Unknown attendance scan action.');
        $pdo->beginTransaction();
        $active=one("SELECT id FROM users WHERE id=? AND role='student' AND active=1 FOR UPDATE",[$studentId]);lock_verifier_actor($u);
        $event=one('SELECT * FROM mass_sessions WHERE id=? FOR UPDATE',[$id]);
        $card=one('SELECT * FROM student_qr_identifiers WHERE student_id=? FOR UPDATE',[$studentId]);
        if(!$active||!$card||$card['revoked_at']||!hash_equals($card['qr_identifier'],$qr))throw new DomainException('INVALID OR REVOKED MASS CARD QR');
        if(!$event||!can_scan($u['role'])||!scan_gate($event)['open'])throw new DomainException('SCANNING CLOSED OR MASS NOT YET COMPLETED');
        assert_no_attendance($studentId,$event);
        sql("INSERT INTO attendance(student_id,session_id,status,verification_mode,verified_at,verifier_id,attendance_credit,verification_method,sunday_date) VALUES(?,?,'verified','post_event',?,?,?,'qr',?)",[$studentId,$id,manila_now()->format('Y-m-d H:i:s'),$u['id'],$event['kind']==='sunday'?1:$event['credit_value'],$event['kind']==='sunday'?$event['service_date']:null]);
        log_scan((int)$u['id'],$studentId,$id,'post',$qr,'accepted','ATTENDANCE SUCCESSFULLY VERIFIED');
        audit((int)$u['id'],'attendance.post_verified','Student '.$studentId.'; selected '.$event['kind'].' '.$id,$id);
        $pdo->commit();unset($_SESSION['post_preview']);flash('success','ATTENDANCE SUCCESSFULLY VERIFIED — '.$student['full_name'].' / '.$event['title']);
    } catch(Throwable $ex) {
        if($pdo->inTransaction())$pdo->rollBack();unset($_SESSION['post_preview']);
        if(!str_contains($ex->getMessage(),'request limit'))log_scan((int)$u['id'],$studentId,$event['id']??null,'post',$qr,'rejected',mb_safe_substr($ex->getMessage(),250));
        if($ex instanceof PDOException&&$ex->getCode()==='23000')throw new DomainException('ATTENDANCE ALREADY RECORDED');
        throw $ex;
    }
}

function offline_scan_window(array $event, DateTimeImmutable $scannedAt): bool {
    if (!in_array($event['kind'] ?? '', ['sunday','special'], true)
        || !empty($event['deleted_at'])
        || ($event['status'] ?? '') !== 'scheduled'
        || ($event['completion_status'] ?? '') !== 'completed'
        || empty($event['completed_at']) || empty($event['completed_by'])) return false;
    try {
        $zone = new DateTimeZone('Asia/Manila');
        $start = new DateTimeImmutable($event['starts_at'], $zone);
        $end = new DateTimeImmutable($event['ends_at'], $zone);
        $completed = new DateTimeImmutable($event['completed_at'], $zone);
    } catch (Throwable $e) { return false; }
    if ($start >= $end || $completed > $scannedAt || $scannedAt < $end) return false;
    if (($event['kind'] ?? '') === 'sunday') {
        try {$scanStart = new DateTimeImmutable($event['scan_start'], $zone);$scanEnd = new DateTimeImmutable($event['scan_end'], $zone);}
        catch (Throwable $e) {return false;}
        if($scanStart<$end||$scanEnd<=$scanStart||$scannedAt<$scanStart||$scannedAt>=$scanEnd)return false;
        if ($scannedAt->format('N') !== '7'
            || $scannedAt->format('Y-m-d') !== ($event['service_date'] ?? '')
            || $start->format('Y-m-d') !== $scannedAt->format('Y-m-d')
            || $end->format('Y-m-d') !== $scannedAt->format('Y-m-d')
            || $scannedAt->format('H:i:s') < '06:00:00'
            || $scannedAt->format('H:i:s') >= '11:00:00') return false;
    }
    return true;
}

function sync_offline_scans(array $actor, array $scans): array {
    need_role('admin','verifier');
    if (count($scans) > 50) throw new DomainException('Sync at most 50 queued scans at a time.');
    $results = [];
    foreach ($scans as $item) {
        $scanId = is_array($item) ? (string)($item['id'] ?? '') : '';
        try {
            if (!is_array($item) || !preg_match('/^[0-9a-f-]{36}$/iD', $scanId)) throw new DomainException('Invalid offline scan record.');
            $qr = strtoupper(trim((string)($item['token'] ?? '')));
            $sessionId = filter_var($item['session_id'] ?? null, FILTER_VALIDATE_INT);
            $rawTime = (string)($item['scanned_at'] ?? '');
            if (!preg_match('/^MF1-(?:[A-F0-9]{32}|[A-F0-9]{64})$/D', $qr) || !$sessionId
                || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,3})?(?:Z|[+-]\d\d:\d\d)$/D', $rawTime)) {
                throw new DomainException('Invalid offline scan data.');
            }
            $captured = (new DateTimeImmutable($rawTime))->setTimezone(new DateTimeZone('Asia/Manila'));
            $capturedSql = $captured->format('Y-m-d H:i:s');
            $pdo = db(); $pdo->beginTransaction();
            $existing = one('SELECT id FROM attendance WHERE offline_scan_id=? FOR UPDATE', [$scanId]);
            if ($existing) { $pdo->commit(); $results[]=['id'=>$scanId,'accepted'=>true,'message'=>'Already synced']; continue; }
            $cardOwner = one("SELECT student_id FROM student_qr_identifiers WHERE qr_identifier=? AND revoked_at IS NULL", [$qr]);
            if (!$cardOwner) throw new DomainException('Permanent Mass Card is invalid or revoked.');
            $studentId = (int)$cardOwner['student_id'];
            $student = one("SELECT id FROM users WHERE id=? AND active=1 AND role='student' FOR UPDATE", [$studentId]);
            lock_verifier_actor($actor);
            $event = one('SELECT * FROM mass_sessions WHERE id=? FOR UPDATE', [$sessionId]);
            $card = one('SELECT * FROM student_qr_identifiers WHERE student_id=? FOR UPDATE', [$studentId]);
            if (!$student || !$card || $card['revoked_at'] || !hash_equals($card['qr_identifier'], $qr)) throw new DomainException('Student account or permanent QR is unavailable.');
            if (!$event || !can_scan($actor['role'])) throw new DomainException('Only active staff scanner accounts can scan attendance.');
            if ($captured > manila_now()->modify('+5 minutes')) throw new DomainException('Device scan time is in the future. Check the phone date and time.');
            if (!offline_scan_window($event, $captured)) throw new DomainException('Captured scan time is outside this event’s valid scanning window.');
            $gate = one("SELECT action FROM audit_logs WHERE entity_id=? AND action IN ('event.open','event.close') AND created_at<=? ORDER BY created_at DESC,id DESC LIMIT 1", [$sessionId,$capturedSql]);
            if (!$gate || $gate['action'] !== 'event.open') throw new DomainException('Scanning was not open at the captured phone time.');
            assert_no_attendance($studentId, $event);
            $credit = $event['kind'] === 'sunday' ? 1 : (int)$event['credit_value'];
            $serviceDate = $event['kind'] === 'sunday' ? $event['service_date'] : null;
            sql("INSERT INTO attendance(student_id,session_id,status,verification_mode,verified_at,verifier_id,attendance_credit,verification_method,offline_scan_id,sunday_date) VALUES(?,?,'verified','post_event',?,?,?,'qr',?,?)", [$studentId,$sessionId,$capturedSql,$actor['id'],$credit,$scanId,$serviceDate]);
            sql("INSERT INTO scan_logs(verifier_id,student_id,session_id,stage,token_prefix,outcome,reason,scanned_at) VALUES(?,?,?,'post',?,'accepted','Offline scan synced',?)", [$actor['id'],$studentId,$sessionId,substr(hash('sha256',$qr),0,10),$capturedSql]);
            audit((int)$actor['id'],'attendance.offline_synced','Offline scan '.$scanId.'; student '.$studentId.'; event '.$sessionId.'; captured '.$capturedSql,(int)$sessionId);
            $pdo->commit();
            $results[]=['id'=>$scanId,'accepted'=>true,'message'=>'Attendance saved with the phone scan time'];
        } catch (Throwable $error) {
            if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
            if ($error instanceof PDOException && $error->getCode()==='23000' && one('SELECT id FROM attendance WHERE offline_scan_id=?', [$scanId])) {
                $results[]=['id'=>$scanId,'accepted'=>true,'message'=>'Already synced'];
                continue;
            }
            $message = $error instanceof PDOException && $error->getCode()==='23000'
                ? 'Attendance already exists for this student and event.'
                : mb_safe_substr($error->getMessage(), 220);
            $results[]=['id'=>$scanId,'accepted'=>false,'message'=>$message];
        }
    }
    return $results;
}
