-- Only loaded into the disposable CI schema after the financial checks.
START TRANSACTION;
INSERT INTO users (email,password_hash,role,status,email_verified_at,timezone)
    SELECT 'reference-teacher@example.test',password_hash,'teacher','active',UTC_TIMESTAMP(),'Europe/Moscow'
    FROM users WHERE email='teacher@example.test';
SET @reference_teacher = LAST_INSERT_ID();
INSERT INTO users (email,password_hash,role,status,email_verified_at,timezone)
    SELECT 'reference-learner@example.test',password_hash,'student','active',UTC_TIMESTAMP(),'Europe/Moscow'
    FROM users WHERE email='teacher@example.test';
SET @reference_learner = LAST_INSERT_ID();
INSERT INTO students (user_id,full_name,created_by) VALUES (@reference_learner,'hyhyh',@reference_teacher);
SET @reference_student = LAST_INSERT_ID();
INSERT INTO preparations (student_id,subject_id,direction_id,exam_year,format,created_by)
    VALUES (@reference_student,1,1,2027,'individual',@reference_teacher);
SET @reference_prep = LAST_INSERT_ID();

INSERT INTO learning_programs (teacher_id,request_key,created_at,updated_at)
    VALUES (@reference_teacher,'7265666572656e63652d70726f677261',UTC_TIMESTAMP(),UTC_TIMESTAMP());
SET @reference_program = LAST_INSERT_ID();
INSERT INTO learning_versions (program_id,number,title,description,subject_id,direction_id,exam_year,
    duration_hours,difficulty,published_at,created_at,updated_at)
    VALUES (@reference_program,1,'nhbhbhbb','',1,1,2027,9,'basic',UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP());
SET @reference_version = LAST_INSERT_ID();
INSERT INTO learning_assignments (program_id,version_id,preparation_id,student_id,start_date,target_date,created_at)
    VALUES (@reference_program,@reference_version,@reference_prep,@reference_student,'2026-12-09','2026-12-31',UTC_TIMESTAMP());
SET @reference_assignment = LAST_INSERT_ID();

INSERT INTO calendar_work_hours (teacher_id,weekday,starts_at,ends_at,active,timezone)
    SELECT @reference_teacher,day_of_week,'09:00','19:00',TRUE,'Europe/Moscow'
    FROM (SELECT 1 AS day_of_week UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5) weekdays;

INSERT INTO calendar_entries (teacher_id,type,title,preparation_id,starts_at,ends_at,status,confirmed_by,confirmed_at)
    SELECT @reference_teacher,'lesson',IF(slot.pos=1,'hbhbhbhb','Занятие'),@reference_prep,
        TIMESTAMP(slot.date_at,'13:00:00'),TIMESTAMP(slot.date_at,'14:30:00'),
        IF(slot.pos=1,'confirmed','scheduled'),IF(slot.pos=1,@reference_teacher,NULL),
        IF(slot.pos=1,TIMESTAMP(slot.date_at,'14:30:00'),NULL)
    FROM (SELECT 1 AS pos,'2026-12-09' AS date_at UNION ALL SELECT 2,'2026-12-14'
        UNION ALL SELECT 3,'2026-12-16' UNION ALL SELECT 4,'2026-12-21'
        UNION ALL SELECT 5,'2026-12-23' UNION ALL SELECT 6,'2026-12-28') slot;
INSERT INTO calendar_participants (entry_id,preparation_id,student_id,attendance,charge_decision)
    SELECT id,@reference_prep,@reference_student,'present','no_charge'
    FROM calendar_entries WHERE teacher_id=@reference_teacher AND status='confirmed';
INSERT INTO learning_plan_lessons (assignment_id,entry_id,position,teacher_comment)
    SELECT @reference_assignment,id,ROW_NUMBER() OVER (ORDER BY starts_at),''
    FROM calendar_entries WHERE teacher_id=@reference_teacher;
INSERT INTO feedback_threads (teacher_id,student_id,preparation_id,category,origin,waiting_for,created_at,updated_at)
    VALUES (@reference_teacher,@reference_student,@reference_prep,'recommendation','teacher','student','2026-12-09 13:00:00','2026-12-09 13:00:00');
INSERT INTO feedback_messages (thread_id,author_id,author_role,body,created_at)
    VALUES (LAST_INSERT_ID(),@reference_teacher,'teacher','Итоги обучения','2026-12-09 13:00:00');
INSERT INTO student_groups (teacher_id,subject_id,direction_id,exam_year,name,status)
    VALUES (@reference_teacher,1,1,2027,'sdasdas','active');
SET @reference_group = LAST_INSERT_ID();
INSERT INTO students (created_by,full_name) VALUES (@reference_teacher,'Иван'),(@reference_teacher,'Мария');
INSERT INTO preparations (student_id,subject_id,direction_id,exam_year,format,created_by)
    SELECT id,1,1,2027,'group',@reference_teacher FROM students
    WHERE created_by=@reference_teacher AND id<>@reference_student;
INSERT INTO group_memberships (group_id,preparation_id,student_id,created_by)
    SELECT @reference_group,id,student_id,@reference_teacher FROM preparations
    WHERE created_by=@reference_teacher AND format='group';
COMMIT;

-- Isolated two-student group for the teacher calendar/plan integration.
INSERT INTO student_groups (teacher_id,subject_id,direction_id,exam_year,name,status)
    VALUES (1,1,1,2027,'Практикум PR29','active');
SET @practice_group = LAST_INSERT_ID();
INSERT INTO students (created_by,full_name) VALUES (1,'Участник А PR29'),(1,'Участник Б PR29');
INSERT INTO preparations (student_id,subject_id,direction_id,exam_year,format,created_by)
    SELECT id,1,1,2027,'group',1 FROM students WHERE created_by=1 AND full_name LIKE 'Участник % PR29';
INSERT INTO group_memberships (group_id,preparation_id,student_id,joined_at,created_by)
    SELECT @practice_group,p.id,p.student_id,UTC_TIMESTAMP(6)-INTERVAL 1 DAY,1 FROM preparations p JOIN students s ON s.id=p.student_id
    WHERE p.created_by=1 AND s.full_name LIKE 'Участник % PR29';
INSERT INTO student_groups (teacher_id,subject_id,direction_id,exam_year,name,status)
    VALUES (1,1,1,2027,'Контрольная группа PR29','active');
SET @control_group = LAST_INSERT_ID();
INSERT INTO students (created_by,full_name) VALUES (1,'Участник В PR29');
SET @control_student = LAST_INSERT_ID();
INSERT INTO preparations (student_id,subject_id,direction_id,exam_year,format,created_by)
    VALUES (@control_student,1,1,2027,'group',1);
INSERT INTO group_memberships (group_id,preparation_id,student_id,joined_at,created_by)
    VALUES (@control_group,LAST_INSERT_ID(),@control_student,UTC_TIMESTAMP(6)-INTERVAL 1 DAY,1);
