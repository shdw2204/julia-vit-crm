from homework import fixture, login, post, request

teacher = login('teacher@example.test', True)
foreign = login('foreign-teacher@example.test', True)
student = login('student@example.test')
other = login('other@example.test')

for client in (student, foreign):
    for section in ('branding', 'registration', 'mail', 'integrations', 'backups'):
        request(client, f'settings/{section}', 404)
    request(client, 'settings/backup/1', 404)
    form, _ = request(client, 'settings/profile')
    post(client, 'settings/branding', form, {'version':'0','crm_name':'Unauthorized'},status=404)

form, _ = request(teacher,'settings/branding')
post(teacher,'settings/branding',form,{'crm_name':'Synthetic system brand','version':'0'})
form, _ = request(teacher,'settings/branding')
assert 'Synthetic system brand' in form
post(teacher,'settings/branding',form,{'crm_name':'Stale version','version':'0'})
assert 'Stale version' not in request(teacher,'settings/branding')[0]
request(teacher,'settings/branding',403,{'version':'1','crm_name':'No token'})

profile, _ = request(student,'settings/profile')
post(student,'settings/profile',profile,{'version':'0','display_name':'Synthetic personal profile',
    'personal_timezone':'Pacific/Auckland','role':'teacher','scope_id':'1'})
assert 'Synthetic personal profile' in request(student,'settings/profile')[0]
assert 'Synthetic personal profile' not in request(other,'settings/profile')[0]
assert 'Synthetic personal profile' not in request(teacher,'settings/audit?category=settings')[0]
assert 'Synthetic personal profile' in request(student,'settings/audit?category=settings')[0]
assert 'crm-audit.csv' in request(student,'settings/audit.csv?category=settings')[1].get('Content-Disposition','')
request(student,'settings/branding',404)
assert 'material.txt' in request(teacher,'settings/storage?source=homework')[0]
assert 'material.txt' in request(student,'settings/storage?source=homework')[0]
assert 'material.txt' not in request(foreign,'settings/storage?source=homework')[0]
assert 'downloaded' in request(teacher,'settings/audit?category=files&source=learning')[0]
form, _ = request(teacher,'settings/mail')
post(teacher,'settings/mail',form,{'action':'test','address':'forbidden@example.test'})
assert 'Укажите разрешённый адрес' in request(teacher,'settings/mail')[0]

form, _ = request(teacher,'settings/mail')
post(teacher,'settings/mail',form,{'action':'test','address':'system-check@example.test'})
assert b'To: system-check@example.test' in (fixture/'mail.eml').read_bytes()


account = login('foreign-pupil@example.test')
old_session = login('foreign-pupil@example.test')
form, _ = request(account,'settings/account')
post(account,'settings/account',form,{'current':'local-calendar-test-password','next':'synthetic-changed-password','confirmation':'synthetic-changed-password'})
assert 'password_changed' in request(account,'settings/audit?category=security')[0]
request(old_session,'settings/account',302)
print('OK: system operator scope, CSRF, optimistic versions, profile isolation, audit CSV, SMTP recipient restriction and session revocation')
