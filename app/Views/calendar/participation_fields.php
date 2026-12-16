<?php use App\Libraries\Teaching; ?>
<?php if ($tableMode): ?><td><?php else: ?><label>Посещаемость<?php endif; ?>
<select name="<?= $prefix ?>[attendance]" aria-label="<?= esc('Посещаемость · '.$card['full_name'],'attr') ?>" required <?= !$selectedConduct?'disabled':'' ?>>
                <option value="">Выберите</option>
                <?php foreach (['present'=>'Присутствовал','absent'=>'Отсутствовал','excused'=>'Уважительная причина'] as $k=>$label): ?>
                <option value="<?= $k ?>" <?= $inputFor($pid, 'attendance', $card['attendance'] ?? '')===$k?'selected':'' ?>><?= $label ?></option>
                <?php endforeach; ?>
            </select>
<?php if ($tableMode): ?></td><td><?php else: ?></label><label>Оплата занятия<?php endif; ?>
<select data-charge data-half="<?= Teaching::rubles($card['half_amount']) ?>" data-amount="<?= Teaching::rubles($card['amount']) ?>" name="<?= $prefix ?>[decision]" aria-label="<?= esc('Оплата · '.$card['full_name'],'attr') ?>" required <?= !$selectedConduct?'disabled':'' ?>>
                <option value="">Выберите</option>
                <?php foreach (['charge'=>'Списать 100%','half'=>'Списать 50%','unpaid'=>'Не оплачено','no_charge'=>'Не списывать (0%)'] as $k=>$label): ?>
                <option value="<?= $k ?>" <?= $inputFor($pid, 'decision', $card['charge_decision'] ?? '')===$k?'selected':'' ?> <?= in_array($k,['charge','half'],true) && $card['amount']===null?'disabled':'' ?>><?= $label ?></option>
                <?php endforeach; ?>
            </select>
<?php if ($tableMode): ?></td><td><?php else: ?></label><p>Из пакета · <?php endif; ?>
<output><?= Teaching::rubles(match($inputFor($pid, 'decision', $card['charge_decision'] ?? '')) {
            'charge'=>(int)$card['amount'],'half'=>$card['half_amount'],default=>0
        }) ?> ₽</output>
<?php if ($tableMode): ?></td><?php else: ?></p><?php endif; ?>
