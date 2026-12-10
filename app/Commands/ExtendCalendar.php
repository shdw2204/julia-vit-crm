<?php

namespace App\Commands;

use App\Libraries\Calendar\CalendarService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

class ExtendCalendar extends BaseCommand
{
    protected $group = 'CRM';
    protected $name = 'crm:calendar-extend';
    protected $description = 'Generate upcoming occurrences for calendar series.';

    public function run(array $params)
    {
        try {
            $zone = new DateTimeZone(config(\Config\Calendar::class)->timezone);
            $total = (new CalendarService(db_connect(), $zone, new DateTimeImmutable('now', $zone)))->extend();
            CLI::write("Calendar occurrences created: {$total}", 'green');
            return EXIT_SUCCESS;
        } catch (Throwable $e) {
            log_message('error', 'Calendar extension failed: {exception}', ['exception' => $e]);
            CLI::error('Calendar extension failed. See the application log.');
            return EXIT_ERROR;
        }
    }
}
