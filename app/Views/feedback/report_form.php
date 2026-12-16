<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<?php
use App\Libraries\Feedback\LearningReports;
$settings = $report ? json_decode($report['settings'],true,flags:JSON_THROW_ON_ERROR) : ['tone'=>'calm','sections'=>array_keys(LearningReports::SECTIONS)];
$values = static function ($key,$fallback='') { $value=old($key,$fallback,false); return is_string($value)||is_int($value)?(string)$value:''; };
$selected=(int)$values('preparation_id',$report['preparation_id'] ?? $prep);
$choice=array_column($preparations,null,'id')[$selected] ?? null;
$chosenSections=old('sections_present',null,false)!==null?old('sections',[],false):($settings['sections']??[]);
if (!is_array($chosenSections)) $chosenSections=[];
$base='teacher/feedback/reports/'.($report?(int)$report['id'].'/edit':'create');
?>
<div data-open-report data-drawer-page="<?= $report?'Настройки отчёта':'Новый отчёт' ?>" data-back="<?= site_url('teacher/feedback') ?>">
    <section class="panel">
        <?php if ($error=session()->getFlashdata('error')): ?><p role="alert"><?= esc($error) ?></p><?php endif; ?>
        <form class="progress-form student-form" method="post" action="<?= site_url($base) ?>" data-report-form>
            <?= csrf_field() ?>
            <input type="hidden" name="request_key" value="<?= esc($values('request_key',bin2hex(random_bytes(16))),'attr') ?>">
            <input type="hidden" name="revision" value="<?= (int)($report['revision'] ?? 0) ?>">
            <label>Ученик<select data-report-student aria-label="Ученик" <?= $report?'disabled':'' ?>>
                <option value="">Все ученики</option>
                <?php foreach (array_column($preparations,'full_name','student_id') as $id=>$name): ?><option value="<?= (int)$id ?>" <?= (int)($choice['student_id']??$student)===(int)$id?'selected':'' ?>><?= esc($name) ?></option><?php endforeach; ?>
            </select></label>
            <label>Подготовка
                <select required name="preparation_id" <?= $report?'disabled':'' ?>>
                    <option value="">Выберите подготовку</option>
                    <?php foreach ($preparations as $p): ?><option value="<?= (int)$p['id'] ?>" data-student="<?= esc($p['full_name'],'attr') ?>" data-student-id="<?= (int)$p['student_id'] ?>" data-start="<?= esc(\App\Libraries\Calendar\Schedule::fromUtc($p['created_at'],$today->getTimezone())->format('Y-m-d'),'attr') ?>" <?= (int)$p['id']===$selected?'selected':'' ?>><?= esc(implode(' · ',[$p['full_name'],$p['subject'],$p['direction'],$p['exam_year']])) ?></option><?php endforeach; ?>
                </select>
            </label>
            <?php if ($report): ?><input type="hidden" name="preparation_id" value="<?= $selected ?>"><?php endif; ?>
            <label>Название отчёта<input required maxlength="180" name="title" value="<?= esc($values('title',$report['title'] ?? ($choice?'Итоги обучения — '.$choice['full_name']:'Итоги обучения')),'attr') ?>"></label>
            <fieldset><legend>Период</legend>
                <div class="report-quick" data-report-today="<?= $today->format('Y-m-d') ?>">
                    <?php foreach (['week'=>'1 неделя','month'=>'30 дней','quarter'=>'3 месяца','year'=>'Год','all'=>'Всё время'] as $key=>$name): ?><button type="button" class="button secondary" data-report-period="<?= $key ?>"><?= $name ?></button><?php endforeach; ?>
                </div>
                <div class="form-grid">
                    <label>С <input type="date" required name="from" value="<?= esc($values('from',$report['period_from'] ?? $today->modify('-29 days')->format('Y-m-d')),'attr') ?>"></label>
                    <label>По <input type="date" required name="through" value="<?= esc($values('through',$report['period_through'] ?? $today->format('Y-m-d')),'attr') ?>"></label>
                </div>
            </fieldset>
            <fieldset><legend>Стиль и общая оценка</legend>
                <div class="report-tone" role="group" aria-label="Тон отчёта">
                <?php foreach (LearningReports::OPTIONS['tone'] as $value=>$name): ?><label><input type="radio" name="tone" value="<?= esc($value,'attr') ?>" <?= $values('tone',$settings['tone']??'calm')===$value?'checked':'' ?>><?= esc($name) ?></label><?php endforeach; ?></div>
                <?php foreach (['level'=>'Уровень ученика','dynamic'=>'Динамика обучения','homework'=>'Домашняя работа'] as $key=>$label): ?>
                    <label><?= $label ?><select name="<?= $key ?>"><?php foreach (LearningReports::OPTIONS[$key] as $value=>$name): ?><option value="<?= esc($value,'attr') ?>" <?= $values($key,$settings[$key] ?? '')===$value?'selected':'' ?>><?= esc($name) ?></option><?php endforeach; ?></select></label>
                <?php endforeach; ?>
            </fieldset>
            <fieldset><legend>Показатели в отчёте</legend>
                <input type="hidden" name="sections_present" value="1">
                <?php foreach (LearningReports::SECTIONS as $key=>$name): ?><label class="check-label"><input type="checkbox" name="sections[]" value="<?= $key ?>" <?= in_array($key,$chosenSections,true)?'checked':'' ?>><?= $name ?></label><?php endforeach; ?>
            </fieldset>
            <fieldset><legend>Наблюдения преподавателя</legend>
                <?php foreach (LearningReports::NOTES as $key=>$name): ?><label><?= $name ?><textarea rows="3" maxlength="3000" name="<?= $key ?>"><?= esc($values($key,$settings[$key] ?? '')) ?></textarea></label><?php endforeach; ?>
            </fieldset>
            <button type="submit" class="button primary"><?= $report?'Обновить отчёт':'Создать отчёт' ?></button>
        </form>
    </section>
</div>
<?= $this->endSection() ?>
