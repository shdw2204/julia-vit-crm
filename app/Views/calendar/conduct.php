<?php
use App\Libraries\Teaching;
$conduct = $canConfirm || $entry['status']==='confirmed';
$groupMode=$entry['group_id']!==null;
$selectedConduct=$canConfirm ? old('conduct','1',false)!=='0' : $conduct;
$previous = old('people', [], false);
$inputFor = static function (int $id, string $key, string $default) use ($previous): string {
    $value = $previous[$id][$key] ?? null;
    return is_string($value) ? $value : $default;
};
?>
<form class="panel student-form" data-drawer-primary-form action="<?= site_url($path.'/complete') ?>" method="post">
    <?= csrf_field() ?>
    <h3><?= $conduct ? 'Проведение занятия' : 'Тема и комментарий' ?> · <?= (int)(($displayEnd->getTimestamp()-$displayStart->getTimestamp())/60) ?> мин</h3>
    <?php if ($canConfirm): ?>
    <label>Статус занятия<select name="conduct" data-conduct-choice required>
        <option value="0" data-icon="○" data-tone="planned" <?= !$selectedConduct?'selected':'' ?>>Запланировано</option>
        <option value="1" data-icon="✓" data-tone="confirmed" <?= $selectedConduct?'selected':'' ?>>Проведено</option>
    </select></label>
    <?php else: ?><input type="hidden" name="conduct" value="<?= (int)$conduct ?>"><?php endif; ?>
    <?php if ($groupMode):
        $topics = array_unique(array_map(static fn ($row) => (string)$row['note']['topic'], $cards));
        $mixed = count($topics) > 1;
        $common = old('group_topic', $mixed ? '' : reset($topics), false);
    ?>
        <label>Тема занятия для всей группы
            <input name="group_topic" maxlength="150" value="<?= esc(is_string($common) ? $common : '', 'attr') ?>" placeholder="Введите тему один раз">
        </label>
        <?php if ($mixed): ?>
            <input type="hidden" name="keep_topics" value="1">
            <p class="muted">У учеников разные темы. Оставьте поле пустым, чтобы сохранить их. Новая тема заменит все прежние.</p>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($conduct && $groupMode): ?>
    <div data-conduct-fields class="lesson-decision-table" <?= !$selectedConduct?'hidden style="display:none"':'' ?>>
        <table aria-label="Посещаемость и списание участников"><thead><tr><th>Ученик</th><th>Посещение</th><th>Списание</th><th>Сумма</th></tr></thead><tbody>
        <?php foreach ($cards as $pid=>$card): $prefix='people['.(int)$pid.']'; ?>
            <tr data-charge-row><td><strong><?= esc($card['full_name']) ?></strong><small><?= (int)($balances[$pid]['lessons']??0) ?> зан. · <?= esc(\App\Libraries\Finance\Money::label($balances[$pid]['cents']??0)) ?></small></td>
                <?= view('calendar/participation_fields',compact('prefix','pid','card','inputFor','selectedConduct')+['tableMode'=>true]) ?>
            </tr>
        <?php endforeach; ?>
        </tbody></table>
        <p class="muted">Посещение и списание независимы. При 50% и 100% расходуется одно целое занятие.</p>
    </div>
    <?php endif; ?>
    <?php foreach ($cards as $pid=>$card): $prefix = 'people['.(int)$pid.']'; ?>
    <?php if ($groupMode): ?><details data-person-options="<?= (int)$pid ?>" <?= isset($previous[$pid]) ? 'open' : '' ?>><summary><?= esc($card['full_name']) ?> · стоимость и комментарий</summary><?php endif; ?>
    <fieldset>
        <legend><?= esc($card['full_name']) ?></legend>
        <p class="muted"><?= (int)($balances[$pid]['lessons']??0) ?> доступных занятий · Баланс <?= esc(\App\Libraries\Finance\Money::label($balances[$pid]['cents']??0)) ?></p>
        <?php $details = $context[$pid] ?? null; if ($details): ?>
            <p><a href="<?= site_url('teacher/preparations/'.$pid) ?>"><?= !empty($details['school_grade'])?(int)$details['school_grade'].' класс · ':'' ?><?= esc($details['subject'].' · '.$details['direction'].' · '.$details['exam_year']) ?></a></p>
            <?php foreach ($details['plans'] as $plan): ?>
                <p><a href="<?= site_url('teacher/learning/plan/'.(int)$plan['id']) ?>"><?= esc($plan['title']) ?></a>
                <?php if ($plan['start_date'] || $plan['target_date']): ?><small><?= esc(($plan['start_date'] ?? '—').' — '.($plan['target_date'] ?? '—')) ?></small><?php endif; ?></p>
                <?php if ($plan['section']): ?><p>Раздел: <?= esc($plan['section']) ?></p><?php endif; ?>
                <?php if ($plan['topic']): ?><p>Тема плана: <?= esc($plan['topic']) ?></p><?php endif; ?>
            <?php endforeach; ?>
        <?php endif; ?>
        <input type="hidden" name="<?= $prefix ?>[check]" value="<?= esc($card['check']) ?>">
        <label>Стоимость занятия, ₽<input name="<?= $prefix ?>[price]" inputmode="decimal" value="<?= esc($inputFor($pid, 'price', Teaching::rubles($card['price'])), 'attr') ?>"></label>
        <?php if ($conduct && !$groupMode): ?>
        <div data-conduct-fields <?= !$selectedConduct?'hidden style="display:none"':'' ?>>
            <?= view('calendar/participation_fields',compact('prefix','pid','card','inputFor','selectedConduct')+['tableMode'=>false]) ?>
            <p class="muted"><?= $card['amount']===null?'Нет доступных занятий':'Одно занятие при 50% или 100%' ?></p>
        </div>
        <?php endif; ?>
        <?php if ($groupMode && $mixed): ?><p>Тема: <?= esc($card['note']['topic'] ?: '—') ?></p><?php endif; ?>
        <?php if (!$groupMode): ?><label>Тема<input name="<?= $prefix ?>[topic]" maxlength="150" placeholder="<?= esc($entry['title'],'attr') ?>" value="<?= esc($inputFor($pid, 'topic', $card['note']['topic']), 'attr') ?>"></label>
        <?php endif; ?>
        <label>Комментарий преподавателя<textarea name="<?= $prefix ?>[private_note]" rows="2" maxlength="500"><?= esc($inputFor($pid, 'private_note', $card['note']['private_note'])) ?></textarea></label>
    </fieldset>
    <?php if ($groupMode): ?></details><?php endif; ?>
    <?php endforeach; ?>
    <?php if ($entry['status']==='confirmed'): ?><label>Причина исправления посещаемости или оплаты<input name="reason" maxlength="255" value="<?= esc((string) old('reason', '', false), 'attr') ?>"></label><?php endif; ?>
    <button class="button primary" type="submit" data-drawer-primary-label="Сохранить и закрыть"><?= $canConfirm?'Провести занятие':'Сохранить результат' ?></button>
</form>



