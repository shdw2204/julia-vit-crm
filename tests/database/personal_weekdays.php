<?php

// Use the real creation path and compare committed-to-transaction rows with
// a calendar-day walk independent of both PersonalRule and Schedule.
(static function ($db, $calendar): void {
    $monday = new DateTimeImmutable('2028-01-03 10:00:00', new DateTimeZone('UTC'));
    $cases = $events = 0;
    for ($weekday = 1; $weekday <= 7; ++$weekday) {
        $start = $monday->modify('+'.($weekday - 1).' days');
        for ($mask = 1; $mask <= 127; ++$mask) {
            $input = [
                'type' => 'personal', 'personal_mode' => 'informational',
                'starts_at' => $start->format('Y-m-d H:i'),
                'ends_at' => $start->modify('+30 minutes')->format('Y-m-d H:i'),
                'frequency' => 'weekdays', 'finish' => 'count',
            ];
            for ($day = 1; $day <= 7; ++$day) {
                if ($mask & (1 << ($day - 1))) {
                    $input['day_'.$day] = '1';
                }
            }

            // Roll back each set of 20 series to keep the synthetic fixture small.
            if (!$db->transBegin()) throw new RuntimeException('Cannot start weekday fixture.');
            try {
                $expected = [];
                $date = $start;
                for ($count = 1; $count <= 20; ++$count) {
                    while (!isset($input['day_'.$date->format('N')])) {
                        $date = $date->modify('+1 day');
                    }
                    $expected[] = $date->format('Y-m-d H:i:s');
                    $title = "PR34 weekday=$weekday mask=$mask count=$count";
                    $calendar->create($input + ['title'=>$title, 'times'=>(string)$count], 1);
                    $rows = $db->query("SELECT s.until_date, e.starts_at, e.status
                        FROM calendar_series s LEFT JOIN calendar_entries e ON e.series_id=s.id
                        WHERE s.teacher_id=1 AND s.title=? ORDER BY e.starts_at", [$title])->getResultArray();
                    if (count($rows) !== $count || $rows[0]['until_date'] !== $date->format('Y-m-d')
                        || array_column($rows,'starts_at') !== $expected
                        || array_unique(array_column($rows,'status')) !== ['scheduled']) {
                        throw new RuntimeException($title.' expected '.json_encode($expected).' got '.json_encode($rows));
                    }
                    ++$cases;
                    $events += count($rows);
                    $date = $date->modify('+1 day');
                }
            } finally {
                $db->transRollback();
            }
        }
        echo "OK: personal weekdays start=$weekday cumulative series=$cases events=$events\n";
    }
    check($cases === 17780 && $events === 186690, 'all weekday count series have exact dates, counts and inclusive end dates');
})($db, $pc);
