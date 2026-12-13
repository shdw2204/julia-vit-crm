        <?php $students = array_column($targets['preparations'],'full_name','student_id'); ?>
        <?php if ($students === []): ?><p>Нет подходящих активных подготовок.</p><?php endif; ?>
        <?php foreach (['student'=>'Ученику','preparation'=>'Подготовке','group'=>'Группе'] as $kind=>$label): ?>
            <details><summary><?= esc($label) ?></summary>
                <form data-drawer-form="Назначить план <?= esc(mb_strtolower($label), 'attr') ?>" method="post" class="progress-form" action="<?= site_url("$path/assign") ?>">
                    <?= csrf_field() ?><input type="hidden" name="target_type" value="<?= esc($kind,'attr') ?>">
                    <label>Получатель <select name="<?= esc($kind,'attr') ?>_id" required>
                        <option value="">Выберите</option>
                        <?php if ($kind === 'student'): ?>
                            <?php foreach ($students as $id=>$name): ?><option value="<?= (int) $id ?>"><?= esc($name) ?></option><?php endforeach; ?>
                        <?php else: ?>
                            <?php foreach ($targets[$kind === 'group' ? 'groups' : 'preparations'] as $item): ?>
                                <option value="<?= (int) $item['id'] ?>"><?= esc($item['name'] ?? ($item['full_name'] . ' · №' . $item['id'])) ?></option>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </select></label>
                    <label>Дата начала <input type="date" name="start_date"></label>
                    <label>Целевая дата завершения <input type="date" name="target_date"></label>
                    <button class="button secondary" type="submit">Назначить</button>
                </form>
            </details>
        <?php endforeach; ?>
