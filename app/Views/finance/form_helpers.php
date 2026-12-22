<?php
$openForm = static function (string $action, string $back, ?int $id = null): void {
    $labels = [
        'receive' => 'Добавить оплату', 'draft' => 'Добавить платёж', 'buy' => 'Создать пакет', 'tariff' => 'Сохранить версию тарифа',
        'confirm' => 'Подтвердить поступление', 'delete_draft' => 'Удалить черновик',
        'allocate' => 'Распределить оплату', 'correct_receipt' => 'Скорректировать сумму',
        'reverse_allocation' => 'Отменить распределение', 'thaw' => 'Разморозить пакет',
        'freeze' => 'Заморозить пакет', 'extend' => 'Продлить пакет', 'void_package' => 'Аннулировать пакет',
        'refund' => 'Вернуть занятие', 'post_debit' => 'Провести списание',
    ];
    ?>
    <form data-drawer-form="<?= esc($labels[$action], 'attr') ?>" class="student-form finance-inline" method="post" action="<?= site_url('teacher/finance/action/' . $action) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="request_key" value="<?= bin2hex(random_bytes(16)) ?>">
        <input type="hidden" name="back" value="<?= esc($back, 'attr') ?>">
        <?php if ($id !== null): ?><input type="hidden" name="id" value="<?= $id ?>"><?php endif; ?>
    <?php
};
$reasonField = static function (): void {
    ?><label>Основание <input name="reason" maxlength="255" required></label><?php
};
$prepField = static function (array $preparations, array $credits = []): void {
    ?>
    <label>Подготовка
        <select name="preparation_id" required>
            <option value="">Выберите</option>
            <?php foreach ($preparations as $p): ?>
                <option value="<?= (int) $p['id'] ?>">
                    <?= esc($p['full_name'] . ' · ' . $p['subject'] . ' · ' . $p['direction'] . ' · ' . $p['exam_year'] . ' · ' . ($p['format']==='group'?'Группа':'Индивидуально')) ?>
                    <?= isset($credits[$p['id']]) ? ' · ' . esc(\App\Libraries\Finance\Money::label($credits[$p['id']])) : '' ?>
                </option>
            <?php endforeach; ?>
        </select>
    </label>
    <?php
};
$termsFields = static function (bool $required): void {
    $require = $required ? 'required' : '';
    ?>
    <label>Название <input name="name" maxlength="150" <?= $require ?>></label>
    <div class="form-grid">
        <label>Стоимость в рублях <input name="amount" inputmode="decimal" placeholder="10000,00" <?= $require ?>></label>
        <label>Целое количество занятий <input type="number" name="lesson_count" min="1" max="10000" step="1" <?= $require ?>></label>
        <label>Срок в календарных днях <input type="number" name="validity_days" min="1" max="36500" step="1" <?= $require ?>></label>
    </div>
    <?php
};
$states = [
    'ready' => 'До первого списания', 'active' => 'Действует', 'used' => 'Занятия использованы', 'frozen' => 'Заморожен',
    'expired' => 'Истёк', 'voided' => 'Аннулирован',
];
$eventsLabels = [
    'received' => 'Поступление', 'receipt_correction' => 'Корректировка поступления', 'allocated' => 'Распределение',
    'allocation_reversed' => 'Возврат в нераспределённые', 'package_created' => 'Покупка пакета',
    'package_voided' => 'Аннулирование пакета', 'debit' => 'Списание занятия', 'return' => 'Возврат занятия',
    'freeze' => 'Заморозка', 'thaw' => 'Разморозка', 'extension' => 'Продление', 'expiry' => 'Истечение пакета',
    'draft_deleted' => 'Удаление черновика оплаты', 'tariff_created' => 'Создание тарифа', 'tariff_revised' => 'Изменение тарифа',
];
