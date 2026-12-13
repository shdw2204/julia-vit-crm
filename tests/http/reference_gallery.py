"""Generate native-size comparisons only from real Chromium captures and owner originals."""
import base64
import io
import json
import os
from html import escape
from pathlib import Path

from PIL import Image, ImageChops, ImageStat


def gallery(folder):
    env = json.loads((folder / 'reference-geometry.json').read_text(encoding='utf-8'))
    sha = os.environ.get('REVIEW_SHA', 'local')
    sections = []
    for name, title in [('plan', 'Учебный план'), ('calendar', 'Календарь · неделя'),
                        ('students','Ученики'),('groups','Группы'),('finance','Финансы'),('feedback','Обратная связь'),
                        ('student-create','Новый ученик'),('student-edit','Редактирование ученика'),
                        ('group-edit','Редактирование группы'),('payment','Регистрация платежа'),
                        ('recommendation','Рекомендация вместо настроек отчёта')]:
        stem = 'reference-' + name
        original = Path(__file__).with_name('references') / (name + '.webp')
        actual = folder / (stem + '.png')
        a = Image.open(original).convert('RGB')
        b = Image.open(actual).convert('RGB')
        assert a.size == b.size == tuple(env[stem]['viewport'])
        delta = ImageChops.difference(a, b)
        red, green, blue = delta.split()
        peak = ImageChops.lighter(ImageChops.lighter(red, green), blue)
        changed = sum(peak.histogram()[17:]) * 100 / (a.width * a.height)
        mae = sum(ImageStat.Stat(delta).mean) / 3
        images = [a, b, Image.blend(a, b, .5), peak.point(lambda p: min(255, p * 4))]
        labels = ['Оригинал', 'CRM', 'Наложение', 'Карта различий']
        controls, frames = [], []
        for i, (image, label) in enumerate(zip(images, labels)):
            controls.append(f'<button aria-pressed="{str(i == 1).lower()}" onclick="show(this,{i})">{label}</button>')
            data = io.BytesIO()
            image.save(data, 'PNG')
            if i != 1:
                (folder / f'{name}-{("original","actual","overlay","diff")[i]}.png').write_bytes(data.getvalue())
            encoded = base64.b64encode(data.getvalue()).decode()
            hidden = '' if i == 1 else 'hidden'
            frames.append(f'<img {hidden} alt="{label}" src="data:image/png;base64,{encoded}">')
        geometry = escape(json.dumps(env[stem], ensure_ascii=False, indent=2))
        sections.append(f"""<section><h2>{title} · {a.width} × {a.height}</h2>
<p>Разница более 16 из 255 хотя бы в одном канале охватывает {changed:.2f}% кадра.
Средняя абсолютная разница RGB составляет {mae:.2f} из 255.</p>
<nav>{''.join(controls)}</nav><figure>{''.join(frames)}</figure>
<details><summary>Параметры Chromium и геометрия</summary><pre>{geometry}</pre></details></section>""")
    (folder / 'index.html').write_text("""<!doctype html><html lang="ru"><meta charset="utf-8">
<title>Julia Vit CRM · PR 27</title>
<style>body{margin:0;color:#242134;background:#f6f6fc;font:16px/1.5 system-ui}main{margin:2%}
nav{background:#fff;position:sticky;top:0;padding:10px;display:flex;gap:6px;flex-wrap:wrap}
button{border:1px solid #ccc;padding:9px 14px;border-radius:8px;background:white;cursor:pointer;font:inherit}
button[aria-pressed=true]{background:#352c64;color:white}figure{overflow:auto;margin:0}img{display:block}
img[hidden]{display:none}pre{overflow:auto}</style><main><h1>Julia Vit CRM · PR #27</h1>
<p>Коммит <code>""" + escape(sha) + """</code>. Снимки в исходном размере. Наложение 50 %.
Карта показывает максимальную абсолютную разницу каналов RGB, усиленную в четыре раза.
Чёрный означает совпадение. Процент рассчитан по всему кадру до усиления. Различия в тексте и навигации включены.</p>
<p>По умолчанию открывается месяц. Для сравнения выбрана неделя 7–13 декабря 2026 года.
В плане шесть занятий 9, 14, 16, 21, 23 и 28 декабря в 16 часов по Москве.
Первое проведено. Данные CRM синтетические.</p>""" + ''.join(sections) + """
</main><script>function show(b,i){const s=b.closest('section');
s.querySelectorAll('img').forEach((a,j)=>a.hidden=i!==j);
s.querySelectorAll('button').forEach((a,j)=>a.setAttribute('aria-pressed',i===j))}</script></html>""",
        encoding='utf-8')
