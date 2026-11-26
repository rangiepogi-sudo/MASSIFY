<?php
declare(strict_types=1);
require __DIR__.'/lib.php';
$actor=need_role('admin','student');
$termId=filter_var($_GET['term_id']??null,FILTER_VALIDATE_INT);
if(!$termId||$termId<1){http_response_code(400);exit('Select a valid semester.');}
$term=one('SELECT * FROM academic_terms WHERE id=?',[$termId]);
if(!$term){http_response_code(404);exit('Semester not found.');}
$rows=academic_term_attendance($term,$actor['role']==='student'?(int)$actor['id']:null);
function semester_csv_safe(mixed $value): string {
    $text=(string)($value??'');
    return preg_match('/^[\s]*[=+@\-\\t\\r]/u',$text)?"'".$text:$text;
}
$filename=preg_replace('/[^A-Za-z0-9_-]+/','_',str_replace('–','-',(string)$term['academic_year'].'_'.$term['name']));
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="massify_semester_'.trim((string)$filename,'_').'.csv"');
header('Cache-Control: private, no-store');
$out=fopen('php://output','w');
fputcsv($out,['Semester','Academic Year','Student ID','Student Name','Mass Type','Mass/Event','Venue','Date','Credits','Verified At']);
foreach($rows as $row) {
    $rowData=[
        $term['name'],$term['academic_year'],$row['school_id'],$row['full_name'],
        in_array($row['kind'],['sunday','legacy'],true)?'Regular Mass':'Special Mass',
        $row['title'],$row['venue'],$row['starts_at'],$row['credits'],$row['verified_at']
    ];
    fputcsv($out,array_map('semester_csv_safe',$rowData));
}
fclose($out);
audit((int)$actor['id'],'semester_report.exported','Exported '.$term['name'].' '.$term['academic_year'].' attendance with '.count($rows).' records.');
