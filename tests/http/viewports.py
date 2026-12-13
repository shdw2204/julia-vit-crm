"""Check actual authenticated HTML and stylesheet geometry in a local Chromium."""
from html import escape, unescape
import re
import shutil
import subprocess
import sys
from tempfile import TemporaryDirectory
from pathlib import Path
from urllib.request import urlopen

from homework import login, request, root

browser = shutil.which('chromium') or shutil.which('google-chrome')
if not browser:
    raise SystemExit('Chromium is required for viewport geometry')

sizes = [(360,800),(390,844),(768,1024),(1280,800),(1920,1080)]
teacher = login('teacher@example.test',True)
student = login('student@example.test' if '--final' in sys.argv else 'other@example.test')
if '--final' in sys.argv:
    pages = {'teacherInvitation':request(teacher,'teacher/students/30')[0],
             'studentCheckout':request(student,'student/finance/checkout')[0],
             'studentCalendar':request(student,'student/calendar?week=2027-03-28')[0]}
else:
    pages = {'teacher':request(teacher,'teacher/analytics')[0],
             'student':request(student,'student/learning')[0],
             'teacherSettings':request(teacher,'settings/branding')[0],
             'studentSettings':request(student,'settings/profile')[0],
             'teacherCalendar':request(teacher,'teacher/calendar')[0],
             'studentCalendar':request(student,'student/calendar')[0],
             'teacherInvitation':request(teacher,'teacher/students/12')[0],
             'teacherAccounts':request(teacher,'teacher/accounts')[0],
             'teacherCards':request(teacher,'teacher/students')[0],
             'teacherGroups':request(teacher,'teacher/preparations/12')[0],
             'teacherFinance':request(teacher,'teacher/finance')[0],
             'teacherPlans':request(teacher,'teacher/learning/plans')[0],
             'teacherHomework':request(teacher,'teacher/homework')[0],
             'teacherProgress':request(teacher,'teacher/progress')[0],
             'teacherFeedback':request(teacher,'teacher/feedback')[0],
             'teacherNotifications':request(teacher,'notifications')[0],
             'teacherAudit':request(teacher,'settings/audit')[0],
             'studentFinance':request(student,'student/finance')[0],
             'studentHomework':request(student,'student/homework')[0],
             'studentProgress':request(student,'student/progress')[0],
             'studentFeedback':request(student,'student/feedback')[0],
             'studentNotifications':request(student,'notifications')[0]}

def inline(match):
    url = unescape(match[1])
    if not url.startswith(root+'assets/'):
        return ''
    with urlopen(url,timeout=5) as response:
        return '<style>'+response.read().decode()+'</style>'

with TemporaryDirectory() as folder:
    file = Path(folder) / 'geometry.html'
    frames = []
    for role, page in pages.items():
        page = re.sub(r'<script\b[^>]*>.*?</script>','',page,flags=re.S|re.I)
        page = re.sub(r'<link\b(?=[^>]*\brel="stylesheet")[^>]*\bhref="([^"]+)"[^>]*>',inline,page)
        for width,height in sizes:
            frames.append(f'<iframe id="{role}-{width}x{height}" style="width:{width}px;height:{height}px;border:0" srcdoc="{escape(page,quote=True)}"></iframe>')
    file.write_text('<meta charset="utf-8"><pre id="result"></pre>'+''.join(frames)+'''<script>
window.addEventListener('load', () => {
    document.getElementById('result').textContent = [...document.querySelectorAll('iframe')].map(frame => {
        const d = frame.contentDocument;
        const overflow = Math.max(0, d.documentElement.scrollWidth - d.documentElement.clientWidth);
        const activeNav = d.querySelector('nav[aria-label] a[href]');
        activeNav?.focus();
        const focusable = activeNav && d.activeElement === activeNav && activeNav.tabIndex >= 0;
        return frame.id + ':' + frame.contentWindow.innerWidth + ':' + overflow
            + ':' + (focusable && d.querySelector('button[type=submit]') ? 'navigation' : 'missing');
    }).join('|');
});
</script>''')
    for attempt in range(2):
        profile = Path(folder) / f'profile-{attempt}'
        command = [browser,'--headless','--no-sandbox','--disable-gpu','--disable-background-networking',
                   '--disable-dev-shm-usage','--host-resolver-rules=MAP * ~NOTFOUND','--dump-dom',
                   '--virtual-time-budget=2000',f'--user-data-dir={profile}',file.as_uri()]
        try:
            run = subprocess.run(command,capture_output=True,text=True,timeout=45,check=True)
            break
        except subprocess.TimeoutExpired:
            if attempt == 1:
                raise
            print('Chromium timed out. Retrying once with a fresh profile.')
    data = re.search(r'<pre id="result">([^<]+)</pre>',run.stdout)[1]
    checks = data.split('|')
    assert len(checks) == len(pages) * len(sizes), data
    for check in checks:
        identifier,width,overflow,state = check.split(':')
        assert identifier.split('-')[1].startswith(width+'x') and state == 'navigation',check
        assert int(overflow) <= 1, check
    print('OK: Chromium measured five viewports per page for both roles; CSS overflow px: '+data)
