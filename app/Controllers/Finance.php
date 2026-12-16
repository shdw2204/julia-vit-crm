<?php

namespace App\Controllers;

use App\Libraries\Finance\FinanceRead;
use App\Libraries\Finance\FinanceOwnership;
use App\Libraries\Ownership;
use App\Libraries\ListPage;
use App\Libraries\Finance\FinanceService;
use App\Libraries\Finance\FinanceStore;
use App\Libraries\UserTimeZone;
use CodeIgniter\Exceptions\PageNotFoundException;
use DomainException;
use Throwable;

class Finance extends BaseController
{
    private const TABS = [
        'overview' => 'Сводка', 'payments' => 'Оплаты', 'unallocated' => 'Нераспределённые',
        'packages' => 'Пакеты', 'expired' => 'Истёкшие пакеты', 'journal' => 'Журнал',
        'corrections' => 'Списания к проведению и корректировки', 'tariffs' => 'Тарифы',
    ];

    public function teacher(string $tab = 'overview'): string
    {
        if (! isset(self::TABS[$tab])) {
            throw PageNotFoundException::forPageNotFound();
        }
        $store = FinanceStore::connect();
        $reader = new FinanceRead($store, (int) session('user_id'));
        $before = $this->cursor('before') ?: PHP_INT_MAX;
        $after = $this->cursor('after');
        $pager = new ListPage($this->request->getGet('page'));
        $data = match ($tab) {
            'overview' => [
                'totals' => $reader->totals(),
                'trend'=>$this->trend($store),
                'check' => $reader->latestCheck(),
            ],
            'payments', 'unallocated' => [
                'payments' => $reader->payments($tab === 'unallocated', $before),
                'students' => $tab === 'payments' ? $this->paymentStudents($store) : [],
            ],
            'packages', 'expired' => [
                'packages' => $reader->packages(page: $pager, expired: $tab === 'expired'),
                'prepOptions' => $tab === 'packages' ? $reader->preparations() : [],
                'tariffs' => $tab === 'packages' ? $reader->tariffs(currentOnly: true) : [],
                'credits' => $tab === 'packages' ? $reader->credits() : [],
            ],
            'journal' => ['events' => $reader->journal($before)],
            'corrections' => ['waiting' => $reader->waiting($after), 'events' => $reader->journal($before)],
            'tariffs' => ['tariffs' => $pager->take($reader->tariffs($pager)), 'currentTariffs' => $reader->tariffs(currentOnly: true)],
        };
        if (in_array($tab,['overview','journal'],true)) {
            $data['students'] = $this->paymentStudents($store);
        }
        if (in_array($tab,['payments','overview','journal'],true)) {
            $actor = (int)session('user_id');
            $scope = Ownership::preparation('p',$actor);
            $retained = \App\Libraries\Finance\PackageBalance::residual('k.id');
            $packageScope = FinanceOwnership::package('k',$actor);
            $data['receiptOptions'] = $store->db->query("SELECT p.id,p.student_id,p.format,p.exam_year,s.full_name,
                sub.name AS subject,d.name AS direction,c.unit_cents,c.package_count,c.package_cents,
                (SELECT COALESCE(SUM($retained),0) FROM finance_packages k WHERE k.preparation_id=p.id
                    AND k.voided_at IS NULL AND ($packageScope)) AS retained_cents
                FROM preparations p JOIN students s ON s.id=p.student_id JOIN subjects sub ON sub.id=p.subject_id
                JOIN directions d ON d.id=p.direction_id JOIN teaching_conditions c ON c.preparation_id=p.id
                WHERE ($scope) AND (c.unit_cents>0 OR c.package_cents>0) ORDER BY s.full_name,p.exam_year")->getResultArray();
        }
        return $this->financeView('teacher', $store, $data + [
            'suggestedStudent'=>$this->cursor('student'),
            'pageTitle' => 'Финансы', 'tabs' => self::TABS, 'tab' => $tab, 'pager' => $pager,
        ]);
    }

    private function paymentStudents(FinanceStore $store): array
    {
        return $store->db->table('students')->select('id, full_name')
            ->where('created_by',(int)session('user_id'))->orderBy('full_name')->orderBy('id')->get()->getResultArray();
    }

    private function trend(FinanceStore $store): array
    {
        $end = new \DateTimeImmutable($store->today, $store->zone);
        $start = $end->modify('-29 days');
        $period = $this->request->getGet('period');
        $days = ['week'=>7,'month'=>30,'quarter'=>90,'year'=>365];
        if (is_string($period) && isset($days[$period])) {
            $start = $end->modify('-' . ($days[$period]-1) . ' days');
        } elseif ($period === 'all') {
            $start = null;
        } else {
            foreach (['from','through'] as $name) {
                $value = $this->request->getGet($name);
                if (!is_string($value) || !preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/D',$value)) continue;
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d',$value,$store->zone);
                if ($date && $date->format('Y-m-d') === $value) {
                    if ($name === 'from') $start = $date;
                    else $end = $date;
                }
            }
        }
        if ($start && $start > $end) [$start,$end] = [$end,$start];
        $bucket = $this->request->getGet('bucket');
        if (!in_array($bucket,['day','week','month'],true)) $bucket = 'day';
        if (!$start || $start->diff($end)->days > 730) $bucket = 'month';
        $format = ['day'=>'Y-m-d','week'=>'o-W','month'=>'Y-m'][$bucket];
        $scope = FinanceOwnership::ledger('l',(int)session('user_id'));
        $cash = FinanceRead::netSql('receipt');
        $earned = FinanceRead::netSql('lesson');
        $key = $bucket === 'month' ? "DATE_FORMAT(l.effective_on,'%Y-%m-01')" : 'l.effective_on';
        $rows = $store->db->query("SELECT $key AS day_key, $cash AS received, $earned AS earned
            FROM finance_ledger l WHERE l.effective_on BETWEEN ? AND ? AND ($scope)
            GROUP BY day_key ORDER BY day_key",[$start?->format('Y-m-d') ?? '1000-01-01',$end->format('Y-m-d')])->getResultArray();
        $points = [];
        $empty = ['received'=>0,'earned'=>0];
        if ($start) {
            for ($day=$start; $day <= $end; $day=$day->modify('+1 day')) {
                $points[$day->format($format)] = $empty;
                if ($bucket === 'month') $day = $day->modify('last day of this month');
            }
        }
        foreach ($rows as $row) {
            $label = (new \DateTimeImmutable($row['day_key'],$store->zone))->format($format);
            $points[$label] ??= $empty;
            foreach ($empty as $field=>$_) $points[$label][$field] += (int)$row[$field];
        }
        return ['from'=>$start?->format('Y-m-d') ?? '', 'through'=>$end->format('Y-m-d'),
            'bucket'=>$bucket, 'points'=>$points,'period'=>is_string($period) ? $period : ($this->request->getGet('from') ? '' : 'month')];
    }

    public function payment(int $id): string
    {
        $store = FinanceStore::connect();
        $reader = new FinanceRead($store, (int) session('user_id'));
        try {
            (new Ownership($store->db))->require('finance_payments', $id, FinanceOwnership::payment('owned', (int) session('user_id')));
            $payment = $store->row('finance_payments', $id);
            $payment['receipt'] = $store->db->table('teacher_receipts')->where('payment_id',$id)->get()->getRowArray();
        } catch (DomainException $e) {
            throw PageNotFoundException::forPageNotFound($e->getMessage());
        }
        $pager = new ListPage($this->request->getGet('page'));
        return $this->financeView('payment', $store, [
            'pageTitle' => 'Оплата №' . $id, 'tabs' => self::TABS, 'payment' => $payment,
            'balance' => (new \App\Libraries\Finance\Payments($store))->paymentBalance($id, (int) session('user_id')),
            'student' => $payment['student_id'] === null ? null : $store->row('students', (int) $payment['student_id']),
            'allocations' => $pager->take($reader->paymentAllocations($id, $pager)), 'pager' => $pager, 'prepOptions' => $reader->preparations(),
        ]);
    }

    public function action(string $action)
    {
        $input = array_filter($this->request->getPost(), 'is_string');
        $key = $input['request_key'] ?? '';
        $back = $input['back'] ?? '';
        unset($input['request_key'], $input['back'], $input[csrf_token()]);
        if (! isset(self::TABS[$back]) && ! preg_match('#^payment/[1-9][0-9]{0,17}$#D', $back)) {
            $back = 'overview';
        }
        try {
            if ($action === 'draft') {
                if (!isset($input['preparation_id']) && trim($input['student_id'] ?? '') === '') {
                    throw new DomainException('Выберите ученика для регистрации платежа.');
                }
                if (trim($input['reference'] ?? '') !== '') {
                    throw new DomainException('Для ручного платежа номер Robokassa не принимается. Обновите форму.');
                }
                unset($input['reference']);
            }
            $result = (new FinanceService(FinanceStore::connect()))->execute($action, $input, (int) session('user_id'), $key);
            $destination = match ($action) {
                'draft' => 'payment/' . $result,
                'delete_draft' => 'payments',
                default => $back,
            };
            return redirect()->to(site_url('teacher/finance/' . $destination))->with('success', 'Операция сохранена.');
        } catch (DomainException $e) {
            $message = $e->getMessage();
        } catch (Throwable $e) {
            log_message('error', 'Finance request failed: {exception}', ['exception' => $e]);
            $message = 'Финансовая операция не сохранена. Проверьте журнал приложения.';
        }
        return redirect()->to(site_url('teacher/finance/' . $back))->with('error', $message);
    }

    public function student(): string
    {
        $store = FinanceStore::connect();
        $student = $this->studentId($store);
        $reader = new FinanceRead($store);
        $pager = new ListPage($this->request->getGet('page'));
        $prepPage = new ListPage($this->request->getGet('preparations'));
        return $this->financeView('student', $store, [
            'pageTitle' => 'Мои занятия и пакеты', 'studentId' => $student,
            'testCheckout' => $student !== null && (new \App\Libraries\Finance\Robokassa($store))->isolated(),
            'preparations' => $student === null ? [] : $prepPage->take($reader->preparations($student, $prepPage)),
            'prepPage' => $prepPage,
            'packages' => $student === null ? [] : $reader->packages($student, $pager),
            'balances' => $student === null ? [] : $reader->studentBalances($student),
            'moneyBalances' => $student === null ? [] : $reader->studentMoneyBalances($student),
            'pager' => $pager, 'journalBefore' => $this->cursor('before'),
            'events' => $student === null ? [] : $reader->journal($this->cursor('before') ?: PHP_INT_MAX, $student),
            'notifications' => $student === null ? [] : $reader->notifications($student),
        ]);
    }

    public function readNotice(int $id)
    {
        $store = FinanceStore::connect();
        $student = $this->studentId($store);
        if ($student !== null) {
            $scope = FinanceRead::studentNoticeScope();
            $store->db->query(<<<SQL
UPDATE finance_notifications n JOIN preparations p ON p.id=n.preparation_id
JOIN finance_ledger l ON l.id=n.ledger_id
SET n.read_at=? WHERE n.id=? AND p.student_id=? AND n.read_at IS NULL AND ($scope)
SQL, [$store->timestamp, $id, $student]);
        }
        return redirect()->to(site_url('student/finance'));
    }

    private function studentId(FinanceStore $store): ?int
    {
        if (session('user_role') !== 'student') {
            throw PageNotFoundException::forPageNotFound();
        }
        $student = $store->db->table('students')->select('id')->where('user_id', session('user_id'))->get()->getRowArray();
        return $student === null ? null : (int) $student['id'];
    }

    private function cursor(string $key): int
    {
        return (int) filter_var($this->request->getGet($key), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    }

    private function financeView(string $view, FinanceStore $store, array $data): string
    {
        return view('finance/' . $view, $data + [
            'today' => $store->today, 'financeZone' => $store->zone,
            'zone' => UserTimeZone::forUser($store->db, (int) session('user_id')),
        ]);
    }
}

