UPDATE users SET timezone='Europe/Berlin' WHERE id=2;
UPDATE student_groups SET teacher_id=1 WHERE id=25;
UPDATE group_memberships SET joined_at='2026-01-01' WHERE group_id=25;
UPDATE calendar_entries SET teacher_id=1 WHERE id=100;
INSERT INTO users (id,email,password_hash,role,status,email_verified_at)
SELECT 4,'foreign-teacher@example.test',password_hash,'teacher','active',UTC_TIMESTAMP() FROM users WHERE id=1;
INSERT INTO students (id,full_name,created_by) VALUES
    (30,'Existing invited card',1),(31,'Card for resend',1),(32,'Expired link',1),(33,'Revoked link',1),
    (34,'Used link',1),(35,'Foreign fixture',4);
INSERT INTO students (full_name,created_by)
WITH RECURSIVE seq(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM seq WHERE n<750)
SELECT 'Page-fixture',1 FROM seq;
INSERT INTO student_invitations (student_id,email,token_hash,issued_at,expires_at,status,delivery) VALUES
    (31,'resend@example.test',UNHEX(SHA2(REPEAT('d',64),256)),UTC_TIMESTAMP()-INTERVAL 1 HOUR,UTC_TIMESTAMP()+INTERVAL 1 HOUR,'pending','sent'),
    (32,'expired@example.test',UNHEX(SHA2(REPEAT('a',64),256)),UTC_TIMESTAMP()-INTERVAL 2 DAY,UTC_TIMESTAMP()-INTERVAL 1 DAY,'pending','sent'),
    (33,'revoked@example.test',UNHEX(SHA2(REPEAT('b',64),256)),UTC_TIMESTAMP()-INTERVAL 1 HOUR,UTC_TIMESTAMP()+INTERVAL 1 HOUR,'revoked','sent'),
    (34,'used@example.test',UNHEX(SHA2(REPEAT('c',64),256)),UTC_TIMESTAMP()-INTERVAL 1 HOUR,UTC_TIMESTAMP()+INTERVAL 1 HOUR,'used','sent');
INSERT INTO calendar_series (id,teacher_id,title,preparation_id,anchor_local,timezone,duration_minutes,frequency,repeat_every)
VALUES (80,1,'private-series-name',11,'2027-03-28 01:30:00','Europe/Berlin',60,'weekly',1);
INSERT INTO calendar_entries (id,teacher_id,type,title,preparation_id,series_id,occurrence_local,starts_at,ends_at,status,conflict_note)
VALUES (810,1,'lesson','private-lesson-title',11,80,'2027-03-28 01:30:00','2027-03-28 00:30:00','2027-03-28 01:30:00','conflict','private-lesson-note');
INSERT INTO calendar_entries (id,teacher_id,type,title,preparation_id,starts_at,ends_at,status) VALUES
    (811,1,'lesson','Only second student',12,'2027-03-28 10:00:00','2027-03-28 11:00:00','scheduled'),
    (813,1,'lesson','Cancelled lesson',11,'2027-03-28 12:00:00','2027-03-28 13:00:00','cancelled'),
    (814,NULL,'lesson','Quarantined lesson',11,'2027-03-28 19:00:00','2027-03-28 20:00:00','scheduled');
INSERT INTO calendar_entries (id,teacher_id,type,title,starts_at,ends_at,status)
VALUES (812,1,'personal','private-staff-title','2027-03-28 12:00:00','2027-03-28 13:00:00','scheduled');
INSERT INTO calendar_entries (id,teacher_id,type,title,group_id,starts_at,ends_at,status)
VALUES (815,1,'lesson','Shared fixture lesson',25,'2027-03-28 15:00:00','2027-03-28 16:00:00','scheduled');
INSERT INTO calendar_history (entity_type,entity_id,action,actor_id,occurred_at,after_state)
VALUES ('entry',810,'rescheduled',1,UTC_TIMESTAMP(),JSON_OBJECT('id',810));
INSERT INTO calendar_participants (entry_id,preparation_id,student_id) VALUES (813,11,10);
INSERT INTO finance_tariffs (id,name,lesson_count,price_cents,validity_days) VALUES
    (40,'money-test-<b>',3,1001,90),(41,'foreign-tariff-only',2,1000,90);
INSERT INTO finance_tariff_owners VALUES (40,1),(41,4);
INSERT INTO system_preferences (scope_id,version,values_json)
VALUES (0,1,JSON_OBJECT('payment_available',true,'payment_test',true,'payment_merchant','SyntheticMerchant'));
INSERT INTO system_backups (requested_by,status) VALUES (1,'queued');
