<?php
use App\Libraries\Teaching;
use App\Libraries\Learning\{LearningStore,LearningAssignments,LearningPlanLessons};

// Existing two-member group from finance_smoke, with two historically possible assignments.
$makeGroupPlan = static function (string $title) use ($db): array {
    $db->table('learning_programs')->insert(['teacher_id'=>1,'request_key'=>bin2hex(random_bytes(16)),
        'created_at'=>'2027-01-01 10:00:00','updated_at'=>'2027-01-01 10:00:00']);
    $program = (int)$db->insertID();
    $db->table('learning_versions')->insert(['program_id'=>$program,'number'=>1,'title'=>$title,'description'=>'',
        'subject_id'=>1,'direction_id'=>1,'exam_year'=>2027,'duration_hours'=>10,'difficulty'=>'basic',
        'published_at'=>'2027-01-01 10:00:00','created_at'=>'2027-01-01 10:00:00','updated_at'=>'2027-01-01 10:00:00']);
    $version = (int)$db->insertID();
    $parent = bin2hex(random_bytes(16));
    $db->table('learning_nodes')->insert(['version_id'=>$version,'node_key'=>$parent,'depth'=>1,'position'=>1,'title'=>'Synthetic section',
        'description'=>'','goal'=>'','expected'=>'','duration_minutes'=>90]);
    $node = bin2hex(random_bytes(16));
    $db->table('learning_nodes')->insert(['version_id'=>$version,'node_key'=>$node,'parent_key'=>$parent,'depth'=>2,'position'=>1,'title'=>'Synthetic topic',
        'description'=>'','goal'=>'','expected'=>'','duration_minutes'=>90]);
    $db->table('learning_groups')->insert(['program_id'=>$program,'group_id'=>1,'created_at'=>'2027-06-01 10:00:00']);
    $batch = (int)$db->insertID();
    $ids = [];
    foreach ($db->table('group_memberships')->where('group_id',1)->orderBy('id')->get()->getResultArray() as $m) {
        $db->table('learning_assignments')->insert(['program_id'=>$program,'version_id'=>$version,'student_id'=>$m['student_id'],
            'preparation_id'=>$m['preparation_id'],'group_assignment_id'=>$batch,'membership_id'=>$m['id'],'created_at'=>'2027-06-01 10:00:00']);
        $ids[] = (int)$db->insertID();
    }
    return [$program,$node,$ids];
};
[$program,$node,$members] = $makeGroupPlan('Group plan fixture A');
[$duplicate,$otherNode,$otherMembers] = $makeGroupPlan('Historical duplicate fixture B');
verified(count($members)===2 && count($otherMembers)===2,'two active group batches with two assignments each');
$cal = $calendar('2027-08-13 09:00:00');
$teaching = new Teaching($db,1);
$makeEntry = static fn(string $day): int => $cal->create(['type'=>'lesson','target'=>'group:1','title'=>'Group link fixture',
    'starts_at'=>$day.'T10:00','ends_at'=>$day.'T11:00','accept_outside_hours'=>'1'],1);
$ambiguous = $makeEntry('2036-08-14');
foreach ([true,false] as $single) {
    $cal->withScheduleWrite(fn()=>$teaching->link('group:1',[['id'=>$ambiguous]],$single));
}
verified($db->table('learning_plan_lessons')->where('entry_id',$ambiguous)->countAllResults()===0,
    'ambiguous active group plan never auto-links either single lesson or weekly slot');
$db->table('learning_programs')->where('id',$duplicate)->update(['archived_at'=>'2027-08-13 09:00:00']);
$unique = $makeEntry('2036-08-15');
$cal->withScheduleWrite(fn()=>$teaching->link('group:1',[['id'=>$unique]],true));
$ls = new LearningStore($db);
$assignments = new LearningAssignments($ls);
$lessons = new LearningPlanLessons($ls);
foreach ($members as $i=>$id) {
    $plan = $assignments->find(1,true,$id);
    $lessons->change(1,$id,'edit',['assignment_revision'=>$plan['revision'],'entry_id'=>$unique,'calendar_id'=>$unique,
        'position'=>1,'node_key'=>$node,'teacher_comment'=>"Participant comment $i",'note_revision'=>0]);
    $db->table('learning_states')->insert(['assignment_id'=>$id,'node_key'=>$node,'status'=>$i?'done':'in_progress',
        'priority'=>'normal','teacher_comment'=>"Participant progress $i",'skip_reason'=>'','author_id'=>1,
        'updated_at'=>'2027-08-13 10:00:00','revision'=>1]);
}
$groupSnapshot = static function () use ($db,$members): array {
    $result = [];
    foreach (['learning_plan_lessons','learning_states','learning_history'] as $table) {
        $result[$table] = $db->table($table)->whereIn('assignment_id',$members)->get()->getResultArray();
    }
    $result['notes'] = $db->table('teaching_notes')->whereIn('preparation_id',[1,2])->get()->getResultArray();
    return $result;
};
$before = $groupSnapshot();
$check = static function (string $status) use ($assignments,$lessons,$members,$node,$unique,$groupSnapshot,$before,$db,$otherMembers): void {
    foreach ($members as $i=>$id) {
        $rows = $lessons->rows($assignments->find(1,true,$id),true);
        verified(count($rows)===1 && (int)$rows[0]['id']===$unique && $rows[0]['status']===$status
            && $rows[0]['node_key']===$node && $rows[0]['teacher_comment']==="Participant comment $i",
            "participant $i retains topic, comment and same calendar ID ($status)");
    }
    verified($groupSnapshot()===$before && $db->table('learning_plan_lessons')->whereIn('assignment_id',$otherMembers)->countAllResults()===0,
        "both participants retain exact progress, history, notes and plan rows ($status); archived plan untouched");
};
$check('scheduled');
$cal->withScheduleWrite(fn()=>$teaching->link('group:1',[['id'=>$unique]],true));
$check('scheduled');
$cal->reschedule($unique,['starts_at'=>'2036-08-16T12:00','ends_at'=>'2036-08-16T13:00','reason'=>'Synthetic move','accept_outside_hours'=>'1'],1);
$check('scheduled');
$cal->cancel($unique,['reason'=>'Synthetic cancel'],1);
$check('cancelled');
