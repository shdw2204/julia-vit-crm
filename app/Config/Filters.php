<?php

namespace Config;

use CodeIgniter\Config\Filters as BaseFilters;
use CodeIgniter\Filters\CSRF;
use CodeIgniter\Filters\DebugToolbar;
use CodeIgniter\Filters\ForceHTTPS;
use CodeIgniter\Filters\Honeypot;
use CodeIgniter\Filters\InvalidChars;
use CodeIgniter\Filters\SecureHeaders;
use App\Filters\AuthFilter;
use App\Filters\TeacherFilter;
use App\Filters\WriteGateFilter;

class Filters extends BaseFilters
{
    public array $aliases = [
        'assets' => \App\Filters\AssetVersion::class,
        'csrf'          => CSRF::class,
        'toolbar'       => DebugToolbar::class,
        'forcehttps'    => ForceHTTPS::class,
        'honeypot'      => Honeypot::class,
        'invalidchars'  => InvalidChars::class,
        'secureheaders' => SecureHeaders::class,
        'auth'          => AuthFilter::class,
        'teacher'       => TeacherFilter::class,
        'writegate'     => WriteGateFilter::class,
    ];

    public array $required = ['before' => ['forcehttps'], 'after' => []];

    public array $globals = [
        'before' => [
            'writegate' => ['except' => ['payments/robokassa/result']],
            'csrf' => ['except' => ['payments/robokassa/result']],
        ],
        'after' => [
            'assets',
            'toolbar',
        ],
    ];

    public array $methods = [];
    public array $filters = [];
}
