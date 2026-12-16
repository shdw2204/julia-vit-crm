<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddStudentSchoolGrade extends Migration
{
    public function up()
    {
        $this->db->query('ALTER TABLE students ADD school_grade TINYINT UNSIGNED NULL, ADD CONSTRAINT chk_students_school_grade CHECK (school_grade IS NULL OR school_grade BETWEEN 1 AND 11)');
    }

    public function down()
    {
        if ($this->db->table('students')->where('school_grade IS NOT NULL', null, false)->countAllResults()) {
            throw new \RuntimeException('School grades exist; refusing to discard entered data.');
        }
        $this->db->query('ALTER TABLE students DROP CHECK chk_students_school_grade, DROP COLUMN school_grade');
    }
}
