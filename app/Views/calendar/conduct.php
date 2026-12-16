<?php
use App\Libraries\Teaching;
$conduct = $canConfirm || $entry['status']==='confirmed';
$selectedConduct=$canConfirm ? old('conduct','1',false)!=='0' : $conduct;
$previous = old('people', [], false);
$inputFor = static function (int $id, string $key, string $default) use ($previous): string {
    $value = $previous[$id][$key] ?? null;
    return is_string($value) ? $value : $default;
};
?>
<form class="panel student-form" action="<?= site_url($path.'/complete') ?>" method="post">
    <?= csrf_field() ?>
    <h3><?= $conduct ? 'Проведение занятия' : 'Тема и комментарий' ?> · <?= (int)(($displayEnd->getTimestamp()-$displayStart->getTimestamp())/60) ?> мин</h3>
    <?php if ($canConfirm): ?>
    <label>Статус занятия<select name="conduct" data-conduct-choice required>
        <option value="0" data-icon="○" <?= !$selectedConduct?'selected':'' ?>>Запланировано</option>
        <option value="1" data-icon="✓" <?= $selectedConduct?'selected':'' ?>>Проведено</option>
    </select></label>
    <?php else: ?><input type="hidden" name="conduct" value="<?= (int)$conduct ?>"><?php endif; ?>
    <?php foreach ($cards as $pid=>$card): $prefix = 'people['.(int)$pid.']'; ?>
    <fieldset>
        <legend><?= esc($card['full_name']) ?></legend>
        <p class="muted"><?= (int)($balances[$pid]['lessons']??0) ?> доступных занятий · Баланс <?= esc(\App\Libraries\Finance\Money::label($balances[$pid]['cents']??0)) ?></p>
        <?php $details = $context[$pid] ?? null; if ($details): ?>
            <p><a href="<?= site_url('teacher/preparations/'.$pid) ?>"><?= esc($details['subject'].' · '.$details['direction'].' · '.$details['exam_year']) ?></a></p>
            <?php foreach ($details['plans'] as $plan): ?>
                <p><a href="<?= site_url('teacher/learning/plan/'.(int)$plan['id']) ?>"><?= esc($plan['title']) ?></a>
                <?php if ($plan['start_date'] || $plan['target_date']): ?><small><?= esc(($plan['start_date'] ?? '—').' — '.($plan['target_date'] ?? '—')) ?></small><?php endif; ?></p>
                <?php if ($plan['section']): ?><p>Раздел: <?= esc($plan['section']) ?></p><?php endif; ?>
                <?php if ($plan['topic']): ?><p>Тема плана: <?= esc($plan['topic']) ?></p><?php endif; ?>
            <?php endforeach; ?>
        <?php endif; ?>
        <input type="hidden" name="<?= $prefix ?>[check]" value="<?= esc($card['check']) ?>">
        <label>Стоимость занятия, ₽<input name="<?= $prefix ?>[price]" inputmode="decimal" value="<?= esc($inputFor($pid, 'price', Teaching::rubles($card['price'])), 'attr') ?>"></label>
        <?php if ($conduct): ?>
        <div data-conduct-fields <?= !$selectedConduct?'hidden style="display:none"':'' ?>><div class="form-grid">
            <label>Посещаемость<select name="<?= $prefix ?>[attendance]" required <?= !$selectedConduct?'disabled':'' ?>>
                <option value="">Выберите</option>
                <?php foreach (['present'=>'Присутствовал','absent'=>'Отсутствовал','excused'=>'Уважительная причина'] as $k=>$label): ?>
                <option value="<?= $k ?>" <?= $inputFor($pid, 'attendance', $card['attendance'] ?? '')===$k?'selected':'' ?>><?= $label ?></option>
                <?php endforeach; ?>
            </select></label>
            <label>Оплата занятия<select data-charge data-half="<?= Teaching::rubles($card['half_amount']) ?>" data-amount="<?= Teaching::rubles($card['amount']) ?>" name="<?= $prefix ?>[decision]" required <?= !$selectedConduct?'disabled':'' ?>>
                <option value="">Выберите</option>
                <?php foreach (['charge'=>'Списать 100%','half'=>'Списать 50%','unpaid'=>'Не оплачено','no_charge'=>'Не списывать (0%)'] as $k=>$label): ?>
                <option value="<?= $k ?>" <?= $inputFor($pid, 'decision', $card['charge_decision'] ?? '')===$k?'selected':'' ?> <?= in_array($k,['charge','half'],true) && $card['amount']===null?'disabled':'' ?>><?= $label ?></option>
                <?php endforeach; ?>
            </select></label>
        </div>
        <p>Из пакета · <output><?= Teaching::rubles(match($inputFor($pid, 'decision', $card['charge_decision'] ?? '')) {
            'charge'=>(int)$card['amount'],'half'=>$card['half_amount'],default=>0
        }) ?> ₽</output>
        <?= $card['amount']===null?' · Нет доступных занятий':' · Одно занятие при 50% или 100%' ?></p></div>
        <?php endif; ?>
        <label>Тема<input name="<?= $prefix ?>[topic]" maxlength="150" placeholder="<?= esc($entry['title'],'attr') ?>" value="<?= esc($inputFor($pid, 'topic', $card['note']['topic']), 'attr') ?>"></label>
        <label>Комментарий преподавателя<textarea name="<?= $prefix ?>[private_note]" rows="2" maxlength="500"><?= esc($inputFor($pid, 'private_note', $card['note']['private_note'])) ?></textarea></label>
    </fieldset>
    <?php endforeach; ?>
    <?php if ($entry['status']==='confirmed'): ?><label>Причина исправления посещаемости или оплаты<input name="reason" maxlength="255" value="<?= esc((string) old('reason', '', false), 'attr') ?>"></label><?php endif; ?>
    <button class="button primary" type="submit"><?= $canConfirm?'Провести занятие':'Сохранить результат' ?></button>
</form>


