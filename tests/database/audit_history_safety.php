<?php
use App\Libraries\System\{Audit,EventNames,TeacherDisplay};

// Codes read from the migrations and the event-writing services, not invented history.
$known = [
    'accounts'=>'approve reject block unblock revoke_session',
    'finance'=>'received receipt_correction allocated allocation_reversed package_created package_voided debit return freeze thaw extension expiry draft_deleted tariff_created tariff_revised robokassa_test_order_created robokassa_test_order_paid',
    'calendar'=>'created generated rescheduled confirmed attendance charge_decision disabled outside_hours superseded stopped changed conflict series_superseded series_revised charge_default vacation_conflict cancelled',
    'notifications'=>'sent failed retry skipped uncertain suppressed delivered sending cancelled',
    'homework'=>'created published edited cancelled archived answer_saved submitted accepted returned material_removed file_downloaded',
    'feedback'=>'created replied edited processed reviewed',
    'learning'=>'created copied archived new_version metadata structure published assigned progress linked upgrade dates lesson_generate lesson_recalculate lesson_add lesson_edit lesson_remove lesson_move recalculated lessons topic updated',
    'progress'=>'assessment_changed',
    'students'=>'profile_changed',
    'settings'=>'profile display registration branding security integrations mail files',
    'security'=>'signed_in signed_out password_changed password_reset password_recovered login_failed session_revoked',
    'files'=>'uploaded downloaded archived integrity_error',
    'registration'=>'registered invitation_issued invitation_resent invitation_sent invitation_delivery_failed invitation_revoked invitation_accepted',
    'backup'=>'queued running created failed interrupted checksum_verified restored restore_failed downloaded',
    'groups'=>'group_created group_updated member_added member_moved membership_ended',
    'preparations'=>'created status_changed', 'integration'=>'mail_test',
];
// Each recognized code must have a label; reject generic fallbacks except the explicit legacy profile code.
foreach ($known as $category=>$actions) {
    foreach (explode(' ',$actions) as $action) {
        verified(EventNames::action($category,$action)!=='Неизвестное историческое действие',"audit code $category.$action has a label");
    }
}
verified(EventNames::action('settings','historical_unknown_fixture')==='Неизвестное историческое действие','unrecognized code has honest fallback');
$db->table('system_events')->insert(['owner_id'=>1,'actor_id'=>null,'category'=>'settings','action'=>'historical_unknown_fixture',
    'object_id'=>null,'occurred_at'=>'2024-02-29 12:34:56.123456']);
$audit = new Audit($db);
$row = $audit->page(1,true,true,['action'=>'historical_unknown_fixture'])['rows'][0];
verified($row['action']==='historical_unknown_fixture' && $row['object_id']===null && $row['actor_id']===null
    && $row['before_state']===null && $row['after_state']===null,'historical absent object, actor and snapshots remain absent');
$db->table('users')->where('id',1)->update(['timezone'=>'Europe/Moscow']);
foreach (['d.m.Y'=>'29.02.2024','Y-m-d'=>'2024-02-29','d/m/Y'=>'29/02/2024'] as $date=>$expectedDate) {
    foreach (['H:i'=>'15:34','g:i A'=>'3:34 PM'] as $time=>$expectedTime) {
        $db->table('system_preferences')->replace(['scope_id'=>1,'version'=>1,
            'values_json'=>json_encode(['date_format'=>$date,'time_format'=>$time])]);
        $display = new TeacherDisplay(1);
        foreach (['2024-02-29 12:34','2024-02-29 12:34:56','2024-02-29 12:34:56.123456','2024-02-29T12:34:56Z','2024-02-29T15:34:56+03:00'] as $stamp) {
            verified($display->time($stamp)==="$expectedDate $expectedTime","historical timestamp $stamp format $date $time");
        }
        verified($display->time(null)==='—' && $display->time('0000-00-00 00:00:00')==='—'
            && $display->time('2024-02-30 12:34:56')==='—' && $display->time('unknown')==='—','missing or malformed dates are not fabricated');
    }
}
