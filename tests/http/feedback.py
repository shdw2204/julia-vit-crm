import concurrent.futures
from datetime import datetime, timedelta, timezone
import re
from threading import Barrier
from urllib.parse import urlencode

from homework import browser, login, post, request, root

teacher = login('teacher@example.test', True)
student = login('student@example.test')
other = login('other@example.test')
foreign = login('foreign-teacher@example.test', True)
for client in (teacher,student):
    timezone_form, _ = request(client,'profile/timezone')
    post(client,'profile/timezone',timezone_form,{'timezone':'UTC'})
request(browser(), 'student/feedback', 302)
request(student, 'teacher/feedback', 302)
request(foreign, 'teacher/feedback?student=10', 404)
request(foreign, 'teacher/feedback?lesson=100', 404)
assert 'История обратной связи' in request(teacher, 'teacher/students/10')[0]
assert 'Внутренняя запись для аудита' in request(teacher, 'teacher/students/10')[0]
assert 'Отзывы о занятии' in request(student, 'student/calendar/100')[0]
assert 'Отзывы о занятии' in request(teacher, 'teacher/calendar/100')[0]


def form_key(page, path):
    return re.search(r'<form[^>]+action="' + re.escape(root + path) + r'"[^>]*>.*?name="request_key" value="([a-f0-9]{32})"',
                     page, re.S)[1]


def submit(client, path, fields, page=None, status=303):
    html = request(client, path)[0] if page is None else page
    payload = {'request_key': form_key(html, path)} | fields
    return post(client, path, html, payload, status=status)[1].get('Location', '').removeprefix(root)


def feedback_link(page, role, participant=None):
    target = r'([0-9]+)' if participant is None else str(participant)
    return re.search(r'href="' + re.escape(root + role + '/feedback/review/') + target + '"', page)


roster, _ = request(student, 'student/feedback?lesson=100')
participant = feedback_link(roster, 'student')[1]
teacher_review = 'teacher/feedback/review/' + participant
student_review = 'student/feedback/review/' + participant
request(other, student_review, 404)
request(foreign, teacher_review, 404)
outside, _ = request(other, 'student/feedback?lesson=100')
assert not feedback_link(outside, 'student', participant)
fields = {'body': 'Обсудили дроби на занятии', 'scale': 'ten', 'score': '8',
          'liked': 'Хорошо разобрали примеры', 'difficulty': 'Сложные дроби', 'suggestions': 'Повторить правила'}
teacher_page, _ = request(teacher, teacher_review)
request(teacher, teacher_review, 403, fields)
first_key = form_key(teacher_page, teacher_review)
teacher_thread = submit(teacher, teacher_review, fields, teacher_page)
assert re.fullmatch(r'teacher/feedback/[0-9]+', teacher_thread), teacher_thread
student_thread = teacher_thread.replace('teacher/', 'student/', 1)
shown, _ = request(student, student_thread)
assert '8 из 10' in shown and 'Сложные дроби' in shown and 'Хорошо разобрали примеры' in shown
request(other, student_thread, 404)
request(foreign, teacher_thread, 404)
foreign_page, _ = request(foreign, 'teacher/feedback/create')
post(foreign, teacher_thread + '/reply', foreign_page, {'request_key':'1' * 32, 'body':'Попытка чужого ответа'}, status=404)
fresh, _ = request(teacher, 'teacher/feedback/create')
_, headers = post(teacher, teacher_review, fresh, fields | {'request_key':first_key})
assert headers['Location'] == root + teacher_thread
fresh, _ = request(teacher, 'teacher/feedback/create')
post(teacher, teacher_review, fresh, fields | {'request_key':'2' * 32})
assert 'Отзыв уже сохранён' in request(teacher, teacher_review)[0]
assert 'Новый отзыв преподавателя о занятии' in request(student, 'notifications?category=feedback')[0]
assert root + student_thread in request(student, 'notifications?category=feedback')[0]
assert 'Обсудили дроби на занятии' not in request(student, 'notifications?category=feedback')[0]
print('OK: confirmed lesson, frozen roster, scale, CSRF, reviewer and thread isolation, retries and scoped notice')

created_by_student = submit(student, student_review, fields | {'body':'Отзыв ученика о дробях','scale':'five','score':'4'})
assert re.fullmatch(r'student/feedback/[0-9]+', created_by_student), created_by_student
assert 'Отзыв ученика о дробях' in request(teacher, created_by_student.replace('student/', 'teacher/', 1))[0]
assert 'Новый отзыв ученика о занятии' in request(teacher,'notifications?category=feedback')[0]
assert 'Новый отзыв ученика о занятии' not in request(foreign,'notifications?category=feedback')[0]
assert 'Отзыв ученика о дробях' in request(teacher,'teacher/feedback?lesson=100&origin=student&group=25')[0]
assert 'Отзыв ученика о дробях' not in request(teacher,'teacher/feedback?lesson=100&origin=teacher')[0]
recommendation = {'body':'Персональная рекомендация', 'preparation_id':'11','category':'practice',
                  'strengths':'Уверенный счёт','focus':'Анализ ошибок','next':'Пройти два примера'}
foreign_page, _ = request(foreign,'teacher/feedback/create')
submit(foreign,'teacher/feedback/create',recommendation,foreign_page,status=404)
teacher_rec = submit(teacher,'teacher/feedback/create',recommendation)
assert re.fullmatch(r'teacher/feedback/[0-9]+', teacher_rec), teacher_rec
student_rec = teacher_rec.replace('teacher/', 'student/', 1)
assert 'Пройти два примера' in request(student,student_rec)[0]
assert 'Персональная рекомендация' in request(student,'student/feedback?status=waiting')[0]
assert 'Новая рекомендация преподавателя' in request(student,'notifications?category=feedback')[0]
assert 'Персональная рекомендация' not in request(other,'student/feedback')[0]
print('OK: independent student review, scoped recommendations and feedback filters')

one, _ = request(student, student_rec)
submit(student, student_rec + '/reply', {'body':'Первый ответ ученика'}, one)
assert 'Первый ответ ученика' in request(teacher,'teacher/feedback?status=waiting')[0]
assert 'Новый ответ в обсуждении' in request(teacher,'notifications?category=feedback')[0]
reply, _ = request(teacher,teacher_rec)
submit(teacher,teacher_rec + '/reply',{'body':'Ответ преподавателя'},reply)
shown, _ = request(student,student_rec)
assert 'Первый ответ ученика' in shown and 'Ответ преподавателя' in shown
own_id = re.search(re.escape(student_rec) + r'/message/([0-9]+)/edit', shown)[1]
own_path = student_rec + '/message/' + own_id + '/edit'
submit(student, own_path, {'body':'Исправленный ответ ученика','version':'1'}, shown)
shown, _ = request(student,student_rec)
assert 'История исправлений' in shown and 'Первый ответ ученика → Исправленный ответ ученика' in shown
other_path = own_path.replace('student/','teacher/',1)
teacher_page, _ = request(teacher,teacher_rec)
post(teacher,other_path,teacher_page,{'request_key':'3' * 32,'body':'Чужая правка','version':'2'},status=404)
post(student,student_thread+'/message/'+own_id+'/edit',shown,{'request_key':'4' * 32,'body':'Подмена обсуждения','version':'2'},status=404)
assert 'Чужая правка' not in request(student,student_rec)[0]
teacher_page, _ = request(teacher,teacher_rec)
submit(teacher,teacher_rec+'/process',{},teacher_page)
assert 'Обработано' in request(student,student_rec)[0]
assert 'Ответ преподавателя' in request(teacher,'teacher/feedback?status=processed')[0]
print('OK: bidirectional replies, revisions, mismatched and foreign message IDs, processed status')

history, _ = request(teacher, 'teacher/feedback?student=10&preparation=11')
assert '#attempt-' in history and 'Практическая работа с баллами' in history
assert 'Проверка по занятию' in history and 'teacher/progress/result/' in history
for view in (history, request(student,'student/feedback')[0],request(student,student_rec)[0]):
    assert 'Внутренняя запись для аудита' not in view
assert 'Внутренняя запись для аудита' not in request(student,'notifications?category=feedback')[0]
today = datetime.now(timezone.utc).date().isoformat()
found, _ = request(teacher,'teacher/feedback?' + urlencode({'student':10,'from':today,'through':today,'search':'Исправленный ответ'}))
assert 'Исправленный ответ ученика' in found and root + teacher_rec in found
past = (datetime.now(timezone.utc) - timedelta(days=1)).date().isoformat()
assert root + teacher_rec not in request(teacher,'teacher/feedback?' + urlencode({
    'student':10,'through':past,'search':'Исправленный ответ'}))[0]
print('OK: original source links, private notes excluded, local date and text filtering')

settings, _ = request(student,'notifications/settings')
post(student,'notifications/settings',settings,{'channels[homework][internal]':'1','quiet_start':'22:00','quiet_end':'07:00'})
visible_before = request(student,'notifications?category=feedback')[0].count('Новый ответ в обсуждении')
teacher_two = login('teacher@example.test',True)
path = teacher_rec + '/reply'


def race(shared=False):
    pages = [request(client,teacher_rec)[0] for client in (teacher,teacher_two)]
    args = [{'request_key':form_key(page,path),'body':'Первое параллельное сообщение' if i == 0 else 'Второе параллельное сообщение'}
            for i,page in enumerate(pages)]
    if shared:
        args = [{'request_key':args[0]['request_key'],'body':'Единственное повторное сообщение'}] * 2
    gate = Barrier(2)

    def send(client, page, fields):
        gate.wait(timeout=10)
        return post(client,path,page,fields)[1]['Location']

    with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
        sent = [pool.submit(send,client,page,fields) for client,page,fields in zip((teacher,teacher_two),pages,args)]
        assert all(job.result() == root + teacher_rec for job in sent)


race()
race(shared=True)
shown, _ = request(student,student_rec)
assert shown.count('id="message-') == 6 and 'Первое параллельное сообщение' in shown and 'Второе параллельное сообщение' in shown
assert shown.count('Единственное повторное сообщение') == 1 and 'Ожидает вашего ответа' in shown
assert request(student,'notifications?category=feedback')[0].count('Новый ответ в обсуждении') == visible_before
assert 'Единственное повторное сообщение' not in request(other,'student/feedback')[0]

settings, _ = request(student,'profile/timezone')
utc_page, _ = request(student,student_rec)
old = re.findall(r'\b(\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}:\d{2})\b',utc_page)[0]
post(student,'profile/timezone',settings,{'timezone':'Asia/Tokyo'})
assert 'Asia/Tokyo' in request(student,student_rec)[0]
new = datetime.strptime(old,'%d.%m.%Y %H:%M:%S') + timedelta(hours=9)
assert new.strftime('%d.%m.%Y %H:%M:%S') in request(student,student_rec)[0]
print('OK: separate sessions, concurrent replies, idempotent retry, enabled and disabled notices, UTC history in local zone')
