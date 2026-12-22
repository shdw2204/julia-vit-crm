<?php
use App\Libraries\Finance\Money;
use App\Libraries\Calendar\Schedule;
$id = (int)$student['id'];
$zone = \App\Libraries\UserTimeZone::forUser(db_connect(), (int)session('user_id'));
$plan = $summary['plan'];
$overview = $summary['overview'];
$percent = empty($plan['total']) ? 0 : (int)round(100*$plan['done']/$plan['total']);
?>
<details open class="course-overview">
    <summary><?= esc($overview['subject_name']) ?> · <?= esc($overview['direction_name']) ?> · <?= (int)$overview['exam_year'] ?></summary>
    <?php if (count($preparations)>1): ?>
        <form method="get" class="filter-bar" data-overview action="<?= site_url('teacher/students/'.$id) ?>">
            <input type="hidden" name="preparations" value="<?= $prepPage->number ?>">
            <input type="hidden" name="notes" value="<?= $notePage->number ?>">
            <input type="hidden" name="history" value="<?= $historyPage->number ?>">
            <select name="overview" aria-label="Подготовка для сводки">
                <?php foreach ($preparations as $choice): ?><option value="<?= (int)$choice['id'] ?>" <?= (int)$choice['id']===(int)$overview['id']?'selected':'' ?>><?= esc($choice['subject_name'].' · '.$choice['direction_name'].' · '.$choice['exam_year'].' · '.$choice['status']) ?></option><?php endforeach; ?>
            </select>
            <button type="submit" class="button secondary">Показать</button>
        </form>
    <?php endif; ?>
    <div class="course-grid">
        <section>
            <div class="page-head"><h3>Успехи ученика</h3>
                <a class="button secondary" href="<?= site_url('teacher/preparations/'.$overview['id']) ?>#progress-goals">Цели</a>
                <a class="button secondary" href="<?= site_url('teacher/progress/student/'.$id) ?>?preparation=<?= (int)$overview['id'] ?>">Результаты</a>
                <a class="button secondary" href="<?= site_url('teacher/analytics/progress/export') ?>?preparation=<?= (int)$overview['id'] ?>">Экспорт CSV</a>
                <a data-drawer-link class="button primary" href="<?= site_url('teacher/progress/create') ?>?preparation=<?= (int)$overview['id'] ?>">+ Результат</a>
            </div>
            <?= view('progress/card_chart',['chart'=>$summary['chart']]) ?>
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
        <div class="course-cash"><?= view('finance/card_metrics',[
            'finance'=>$summary['finance'],'income'=>$summary['income'],'receiptOptions'=>$summary['receiptOptions'],
            'selectedPreparation'=>(int)$overview['id'],
        ]) ?></div>
    </div>
</details>


