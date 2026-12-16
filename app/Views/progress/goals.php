<?php
use App\Libraries\Progress\ProgressGoals;
use App\Libraries\Progress\ProgressScore;
use App\Libraries\Calendar\Schedule;
$latest=ProgressGoals::latest($goalHistory);
$label=static fn($value)=>$value===null?'Не установлена':ProgressScore::label((string)$value);
$input=static function(string $field,string $fallback=''): string { $value=old($field,$fallback,false);return is_string($value)?$value:$fallback; };
$action=site_url(($teacher?'teacher':'student').'/progress/goals/'.(int)$goalPrep['id']);
?>
<section class="panel" id="progress-goals">
    <h3>Целевые баллы</h3>
    <?php if (!$teacher): foreach (['success','error'] as $kind): if ($message=session()->getFlashdata($kind)): ?><p class="notice <?= $kind ?>" role="<?= $kind==='error'?'alert':'status' ?>"><?= esc($message) ?></p><?php endif; endforeach; endif; ?>
    <p class="muted"><?= $teacher?'Утвердите предложенные цели или задайте свои.':'Предложите цели преподавателю. На графике отображаются только утверждённые значения.' ?></p>
    <?php if (!$latest): ?><p>Утверждённых целей пока нет.</p><?php endif; ?>
    <?php foreach ($latest as $rows):
        $approved=$rows['approval']??null;$proposal=$rows['proposal']??null;
        $pending=$proposal && (!$approved || (int)$proposal['id']>(int)$approved['id']);
        $current=$pending?$proposal:($approved??$proposal);
        $edited=$input('scale')===$current['scale'] && $input('max_score')===$current['max_score']; ?>
        <article class="card-chart">
            <h4><?= esc(ProgressScore::SCALES[$current['scale']]) ?> · максимум <?= esc($label($current['max_score'])) ?></h4>
            <p>Утверждено: минимум <strong><?= esc($label($approved['minimum_score']??null)) ?></strong> · желаемый <strong><?= esc($label($approved['desired_score']??null)) ?></strong></p>
            <?php if ($pending): ?><p>Ожидает решения: минимум <?= esc($label($proposal['minimum_score'])) ?> · желаемый <?= esc($label($proposal['desired_score'])) ?></p><?php endif; ?>
            <?php if (($goalPrep['status']??'active')==='active'): ?>
            <form method="post" class="inline-create" action="<?= esc($action,'attr') ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="scale" value="<?= esc($current['scale'],'attr') ?>">
                <input type="hidden" name="max_score" value="<?= esc($current['max_score'],'attr') ?>">
                <label>Минимальный <input type="number" step="0.01" min="0" max="<?= esc($current['max_score'],'attr') ?>" name="minimum_score" value="<?= esc($edited?$input('minimum_score',(string)($current['minimum_score']??'')):($current['minimum_score']??''),'attr') ?>"></label>
                <label>Желаемый <input type="number" step="0.01" min="0" max="<?= esc($current['max_score'],'attr') ?>" name="desired_score" value="<?= esc($edited?$input('desired_score',(string)($current['desired_score']??'')):($current['desired_score']??''),'attr') ?>"></label>
                <button type="submit" class="button secondary"><?= $teacher?'Утвердить':'Предложить' ?></button>
            </form>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
    <?php if (($goalPrep['status']??'active')==='active'): ?>
    <details <?= !$latest?'open':'' ?>><summary><?= $teacher?'Установить цели для шкалы':'Предложить цели для шкалы' ?></summary>
        <form method="post" action="<?= esc($action,'attr') ?>" class="inline-create">
            <?= csrf_field() ?>
            <label>Шкала <select name="scale"><?php foreach (ProgressScore::SCALES as $key=>$name): ?><option value="<?= esc($key,'attr') ?>" <?= $input('scale')===$key?'selected':'' ?>><?= esc($name) ?></option><?php endforeach; ?></select></label>
            <label>Максимум (для баллов) <input name="max_score" type="number" step="0.01" min="0.01" max="9999999.99" placeholder="Например, 100" value="<?= esc($input('max_score'),'attr') ?>"></label>
            <label>Минимальный <input name="minimum_score" type="number" step="0.01" min="0" value="<?= esc($input('minimum_score'),'attr') ?>"></label>
            <label>Желаемый <input name="desired_score" type="number" step="0.01" min="0" value="<?= esc($input('desired_score'),'attr') ?>"></label>
            <button type="submit" class="button primary"><?= $teacher?'Утвердить цели':'Предложить цели' ?></button>
        </form>
        <?php if ($teacher): ?><p class="muted">Чтобы снять цель, оставьте её поле пустым. Для процентной шкалы максимум 100, для шкал 1–5 и 1–10 — 5 и 10.</p><?php endif; ?>
    </details>
    <?php endif; ?>
    <?php if ($goalHistory): ?><details><summary>История целевых баллов</summary>
        <div class="table-wrap"><table><thead><tr><th>Дата и время</th><th>Действие</th><th>Шкала</th><th>Минимальный</th><th>Желаемый</th></tr></thead><tbody>
        <?php foreach ($goalHistory as $row): ?><tr><td><?= esc(Schedule::fromUtc($row['occurred_at'], $goalZone)->format('d.m.Y H:i')) ?></td><td><?= $row['kind']==='approval'?'Утверждено преподавателем':'Предложено учеником' ?></td><td><?= esc(ProgressScore::SCALES[$row['scale']].' / '.$label($row['max_score'])) ?></td><td><?= esc($label($row['minimum_score'])) ?></td><td><?= esc($label($row['desired_score'])) ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
    </details><?php endif; ?>
</section>
