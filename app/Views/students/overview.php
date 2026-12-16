<?php
use App\Libraries\Finance\Money;
use App\Libraries\Calendar\Schedule;
$id = (int)$student['id'];
$zone = \App\Libraries\UserTimeZone::forUser(db_connect(), (int)session('user_id'));
$plan = $summary['plan'];
$percent = empty($plan['total']) ? 0 : (int)round(100*$plan['done']/$plan['total']);
?>
<details open class="course-overview">
    <summary><?= esc($preparations[0]['subject_name']) ?> · <?= esc($preparations[0]['direction_name']) ?> · <?= (int)$preparations[0]['exam_year'] ?></summary>
    <div class="course-grid">
        <section>
            <h3><a href="<?= site_url('teacher/progress/student/'.$id) ?>">Успехи ученика ↗</a></h3>
            <div class="score-plot">
                <?php if (!$summary['scores']): ?>Добавьте первый результат
                <?php else: ?>
                    <svg viewBox="0 0 500 140" role="img" aria-label="Последние результаты в процентах">
                        <?php foreach ($summary['scores'] as $i=>$score):
                            $value = max(0,min(100,100*$score['score']/$score['max_score'])); ?>
                            <circle cx="<?= 8+484*$i/max(1,count($summary['scores'])-1) ?>" cy="<?= 132-1.24*$value ?>" r="5" fill="currentColor"><title><?= round($value,1) ?>%</title></circle>
                        <?php endforeach; ?>
                    </svg>
                <?php endif; ?>
            </div>
        </section>
        <section>
            <h3><a href="<?= $plan ? site_url('teacher/learning/plan/'.(int)$plan['id']) : site_url('teacher/learning/plans').'?student='.$id ?>">Учебный план ↗</a></h3>
            <div class="summary-tile"><b>Прогресс выполнения</b> <?= $percent ?>%
                <progress value="<?= $percent ?>" max="100"></progress>
                <?= $plan ? 'Проведено '.(int)$plan['done'].' из '.(int)$plan['total'] : 'План пока не назначен' ?>
            </div>
            <div class="lesson-dates">
                <?php foreach (['last_at'=>'Последнее занятие','next_at'=>'Следующее занятие'] as $key=>$name): ?>
                    <div><?= $name ?><div class="summary-tile"><?= empty($plan[$key]) ? '—' : esc(Schedule::fromUtc($plan[$key],$zone)->format(\App\Libraries\System\TeacherDisplay::pattern('datetime'))) ?></div></div>
                <?php endforeach; ?>
            </div>
        </section>
        <section class="course-cash">
            <h3>Оплаты <a class="button primary" href="<?= site_url('teacher/finance/payments') ?>?student=<?= $id ?>">＋ Добавить платёж</a></h3>
            <div class="cash-row">
                <div class="summary-tile">Доступно занятий<strong><?= (int)$summary['available'] ?></strong>Баланс <?= esc(Money::label($summary['money_balance'])) ?></div>
                <div class="summary-tile">Общий доход<strong><?= esc(Money::label($summary['income']['total'])) ?></strong>Списания за всё время</div>
                <div class="summary-tile">Доход за месяц<strong><?= esc(Money::label($summary['income']['month_sum'])) ?></strong>Списания за текущий месяц</div>
            </div>
        </section>
    </div>
</details>

