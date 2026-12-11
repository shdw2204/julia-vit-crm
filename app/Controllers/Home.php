<?php

namespace App\Controllers;

class Home extends BaseController
{
    public function index()
    {
        return view('dashboard/home', [
            'pageTitle' => session('user_role') === 'teacher' ? 'CRM преподавателя' : 'Кабинет ученика',
        ]);
    }
}
