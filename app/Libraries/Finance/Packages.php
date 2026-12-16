<?php

namespace App\Libraries\Finance;

use App\Libraries\Ownership;
use DateTimeImmutable;
use DomainException;
use RuntimeException;

final class Packages
{
    private Payments $payments;

    public function __construct(private FinanceStore $store)
    {
        $this->payments = new Payments($store);
    }

    private function requireTariff(int $id, int $teacher): void
    {
        if (! $this->store->db->table('finance_tariff_owners')->where(['tariff_id'=>$id,'teacher_id'=>$teacher])->countAllResults()) {
            throw new DomainException('Тариф недоступен.');
        }
    }

    private function terms(array $input): array
    {
        $price = Money::cents($input['amount'] ?? '');
        if ($price <= 0) {
            throw new DomainException('Укажите положительную стоимость пакета.');
        }
        return [
            'name' => $this->store->text($input, 'name', 150),
            'lesson_count' => $this->store->integer($input, 'lesson_count', 10000),
            'validity_days' => $this->store->integer($input, 'validity_days', 36500),
            'price_cents' => $price,
        ];
    }

    public function tariff(array $input, int $actor): int
    {
        (new Ownership($this->store->db))->teacher($actor);
        $terms = $this->terms($input);
        $previousId = ($input['previous_id'] ?? '') === '' ? null : $this->store->integer($input, 'previous_id');
        if ($previousId !== null) {
            $this->requireTariff($previousId, $actor);
        }
        $previous = $previousId === null ? null : $this->store->row('finance_tariffs', $previousId);
        if ($previousId !== null && $this->store->db->table('finance_tariffs')->where('previous_id', $previousId)->countAllResults()) {
            throw new DomainException('Тариф уже изменён. Выберите его действующую версию.');
        }
        $reason = $this->store->text($input, 'reason');
        $id = $this->store->insert('finance_tariffs', $terms + ['previous_id' => $previousId]);
        $this->store->insert('finance_tariff_owners', ['tariff_id'=>$id,'teacher_id'=>$actor]);
        $this->store->event($previous === null ? 'tariff_created' : 'tariff_revised', $actor, $reason, [
            'amount_cents' => $terms['price_cents'], 'lesson_count' => $terms['lesson_count'],
            'details' => ['before' => $previous, 'after' => $terms + ['id' => $id, 'previous_id' => $previousId]],
        ]);
        return $id;
    }

    public function buy(int $preparation, array $input, int $actor): int
    {
        (new Ownership($this->store->db))->requirePreparation($preparation, $actor);
        $tariffId = ($input['tariff_id'] ?? '') === '' ? null : $this->store->integer($input, 'tariff_id');
        if ($tariffId === null) {
            $terms = $this->terms($input);
        } else {
            $this->requireTariff($tariffId, $actor);
            $tariff = $this->store->row('finance_tariffs', $tariffId);
            if ($this->store->db->table('finance_tariffs')->where('previous_id', $tariffId)->countAllResults()) {
                throw new DomainException('Выберите действующую версию тарифа.');
            }
            $terms = array_intersect_key($tariff, array_flip(['name', 'lesson_count', 'price_cents', 'validity_days']));
        }
        $remaining = (int) $terms['price_cents'];
        $funding = [];
        $residualFunding = [];
        foreach ((new PackageBalance($this->store))->transferable($preparation,$actor) as $source) {
            $use = min($remaining,(int)$source['cents']);
            if ($use <= 0) break;
            $residualFunding[] = ['source_package_id'=>$source['id'],'amount_cents'=>$use];
            $remaining -= $use;
        }
        $allocations = $this->payments->availableAllocations($preparation, $actor);
        $selected = trim($input['funding_ids'] ?? '');
        if ($selected !== '') {
            if (strlen($selected) > 4000 || ! preg_match('/^[1-9][0-9]*(?: *, *[1-9][0-9]*)*$/D', $selected)) {
                throw new DomainException('Укажите номера распределений через запятую.');
            }
            $ids = array_unique(array_map('trim', explode(',', $selected)));
            $allocations = array_filter($allocations, static fn (array $row): bool =>
                (int) $row['available'] > 0 && in_array((string) $row['id'], $ids, true));
            if (count($allocations) !== count($ids)) {
                throw new DomainException('Выбранные распределения должны иметь остаток и принадлежать этой подготовке.');
            }
        }
        foreach ($allocations as $allocation) {
            $use = min($remaining, (int) $allocation['available']);
            if ($use <= 0) {
                continue;
            }
            $funding[] = ['allocation_id' => $allocation['id'], 'amount_cents' => $use];
            $remaining -= $use;
            if ($remaining === 0) {
                break;
            }
        }
        if ($remaining !== 0) {
            throw new DomainException('Для пакета недостаточно распределённых средств этой подготовки.');
        }
        $package = $terms + [
            'preparation_id' => $preparation, 'tariff_id' => $tariffId, 'purchased_at' => $this->store->timestamp,
        ];
        $id = $this->store->insert('finance_packages', $package);
        foreach ($funding as $row) {
            $this->store->insert('finance_funding', $row + ['package_id' => $id, 'preparation_id' => $preparation]);
        }
        foreach ($residualFunding as $row) {
            $this->store->insert('finance_residual_funding',$row + ['package_id'=>$id,'preparation_id'=>$preparation]);
        }
        $slots = [];
        for ($number = 1; $number <= (int) $terms['lesson_count']; $number++) {
            $slots[] = [
                'package_id' => $id, 'slot_no' => $number,
                'amount_cents' => Money::slot((int) $terms['price_cents'], (int) $terms['lesson_count'], $number),
            ];
        }
        foreach (array_chunk($slots, 250) as $chunk) {
            if ($this->store->db->table('finance_slots')->insertBatch($chunk) !== count($chunk)) {
                throw new RuntimeException('Could not create the exact number of package slots.');
            }
        }
        $this->store->event('package_created', $actor, $this->store->text($input, 'reason'), [
            'package_id' => $id, 'preparation_id' => $preparation, 'amount_cents' => $terms['price_cents'],
            'lesson_count' => $terms['lesson_count'], 'details' => ['terms' => $package, 'funding' => $funding,'retained_funding'=>$residualFunding],
        ]);
        return $id;
    }

    public function freeze(int $id, array $input, int $actor): int
    {
        (new Ownership($this->store->db))->require('finance_packages', $id, FinanceOwnership::package('owned', $actor));
        $package = $this->usableRecord($id);
        $this->maintain((int) $package['preparation_id'], $actor);
        $package = $this->usableRecord($id);
        if ($this->openFreeze($id) !== null || $this->expired($package)) {
            throw new DomainException('Заморозка уже открыта или срок пакета истёк.');
        }
        $lastDay = ($input['until'] ?? '') === '' ? null : $this->store->date($input['until']);
        if ($lastDay !== null && $lastDay < $this->store->today) {
            throw new DomainException('Дата окончания заморозки не может быть в прошлом.');
        }
        $freeze = [
            'package_id' => $id, 'starts_on' => $this->store->today,
            'scheduled_end_before' => $lastDay === null ? null : $this->store->addDays($lastDay, 1),
        ];
        $freezeId = $this->store->insert('finance_freezes', $freeze);
        return $this->lifecycle('freeze', $package, $actor, $this->store->text($input, 'reason'), [
            'details' => $freeze + ['freeze_id' => $freezeId],
        ]);
    }

    public function thaw(int $id, int $actor, string $reason): int
    {
        (new Ownership($this->store->db))->require('finance_packages', $id, FinanceOwnership::package('owned', $actor));
        $package = $this->usableRecord($id);
        $freeze = $this->openFreeze($id);
        if ($freeze === null) {
            throw new DomainException('У пакета нет открытой заморозки.');
        }
        $due = $freeze['scheduled_end_before'];
        if ($due !== null && $due <= $this->store->today) {
            return $this->finishFreeze($package, $freeze, $due, null, 'Автоматическое окончание заморозки.');
        }
        return $this->finishFreeze($package, $freeze, $this->store->today, $actor, $reason);
    }

    public function extend(int $id, int $days, int $actor, string $reason): int
    {
        (new Ownership($this->store->db))->require('finance_packages', $id, FinanceOwnership::package('owned', $actor));
        $package = $this->usableRecord($id);
        $this->maintain((int) $package['preparation_id'], $actor);
        $package = $this->usableRecord($id);
        $added = (int) $package['added_validity_days'] + $days;
        if ($added > 36500) {
            throw new DomainException('Превышено допустимое суммарное продление пакета.');
        }
        $update = ['added_validity_days' => $added];
        if ($package['expires_before'] !== null) {
            $base = $this->openFreeze($id) === null
                ? max($package['expires_before'], $this->store->today) : $package['expires_before'];
            $update['expires_before'] = $this->store->addDays($base, $days);
        }
        $this->store->update('finance_packages', ['id' => $id], $update);
        return $this->lifecycle('extension', $package, $actor, $reason, [
            'details' => ['days' => $days, 'before' => $package['expires_before'], 'after' => $update['expires_before'] ?? null],
        ]);
    }

    public function void(int $id, int $actor, string $reason): int
    {
        (new Ownership($this->store->db))->require('finance_packages', $id, FinanceOwnership::package('owned', $actor));
        $package = $this->store->row('finance_packages', $id);
        $ledger = $this->store->db->table('finance_ledger');
        if ($package['voided_at'] !== null) {
            return (int) $ledger->where(['kind' => 'package_voided', 'package_id' => $id])->get()->getRowArray()['id'];
        }
        $this->maintain((int) $package['preparation_id'], $actor);
        if ($this->openFreeze($id) !== null || $this->store->db->table('finance_slots')->where('package_id', $id)
            ->where('active_debit_id IS NOT NULL')->countAllResults()) {
            throw new DomainException('Перед аннулированием верните списания и завершите заморозку.');
        }
        $used = PackageBalance::transferred((string)$id);
        if ((int)$this->store->db->query("SELECT $used AS cents")->getRowArray()['cents'] > 0) {
            throw new DomainException('Остаток этого пакета уже использован для другого пакета. Сначала отмените связанный пакет.');
        }
        $purchase = $ledger->where(['kind' => 'package_created', 'package_id' => $id])->get()->getRowArray();
        if ($purchase === null) {
            throw new RuntimeException('Package has no purchase event.');
        }
        $this->store->update('finance_packages', ['id' => $id], ['voided_at' => $this->store->timestamp]);
        return $this->store->event('package_voided', $actor, $reason, [
            'package_id' => $id, 'preparation_id' => $package['preparation_id'],
            'amount_cents' => -(int) $package['price_cents'], 'lesson_count' => -(int) $package['lesson_count'],
            'reverses_id' => $purchase['id'],
        ]);
    }

    public function maintain(?int $preparation = null, ?int $teacher = null): void
    {
        if ($teacher === null && !is_cli()) {
            throw new DomainException('Общая сверка доступна системной команде.');
        }
        $query = $this->store->db->table('finance_packages k')->select('k.*')
            ->join('finance_freezes f', 'f.open_package_id=k.id', 'left')
            ->where('k.voided_at', null)
            ->groupStart()->where('f.scheduled_end_before <=', $this->store->today)
            ->orGroupStart()->where('f.id', null)->where('k.expires_before <=', $this->store->today)
            ->groupStart()->where('k.expired_recorded_on', null)->orWhere('k.expired_recorded_on != k.expires_before', null, false)
            ->groupEnd()->groupEnd()->groupEnd();
        if ($preparation !== null) {
            $query->where('k.preparation_id', $preparation);
        }
        if ($teacher !== null) {
            $query->where(FinanceOwnership::package('k', $teacher), null, false);
        }
        foreach ($query->orderBy('k.id')->get()->getResultArray() as $package) {
            if ($teacher === null) {
                $prep = $this->store->row('preparations', (int) $package['preparation_id']);
                try {
                    (new Ownership($this->store->db))->require('finance_packages', (int) $package['id'],
                        FinanceOwnership::package('owned', (int) $prep['created_by']));
                } catch (DomainException) {
                    continue;
                }
            }
            $id = (int) $package['id'];
            $freeze = $this->openFreeze($id);
            if ($freeze !== null) {
                $this->finishFreeze($package, $freeze, $freeze['scheduled_end_before'], null, 'Автоматическое окончание заморозки.');
                $package = $this->store->row('finance_packages', $id);
            }
            if ($this->expired($package) && $package['expired_recorded_on'] !== $package['expires_before']) {
                $unused = $this->unused($id);
                $balance = PackageBalance::money((string)$id);
                $residual = PackageBalance::residual((string)$id);
                $unused['cents'] = (int)$this->store->db->query("SELECT ($balance)-$residual AS cents")->getRowArray()['cents'];
                $this->store->update('finance_packages', ['id' => $id], ['expired_recorded_on' => $package['expires_before']]);
                $this->lifecycle('expiry', $package, null, 'Истечение срока действия пакета.', [
                    'effective_on' => $package['expires_before'],
                    'amount_cents' => $unused['cents'], 'lesson_count' => $unused['lessons'],
                ]);
            }
        }
    }

    public function unused(int $package): array
    {
        $row = $this->store->db->table('finance_slots')->select('COUNT(*) AS lessons, COALESCE(SUM(amount_cents),0) AS cents')
            ->where('package_id', $package)->where('active_debit_id', null)->get()->getRowArray();
        return ['lessons' => (int) $row['lessons'], 'cents' => (int) $row['cents']];
    }

    /** One FIFO slot to debit and enough lookahead to decide the low-balance notice. */
    public function debitCandidates(int $preparation, int $teacher): array
    {
        return $this->store->db->table('finance_slots s')
            ->select('s.*, k.activated_on, k.validity_days, k.added_validity_days, k.preparation_id')
            ->join('finance_packages k', 'k.id=s.package_id')->join('finance_freezes f', 'f.open_package_id=k.id', 'left')
            ->where('k.preparation_id', $preparation)->where(FinanceOwnership::package('k', $teacher), null, false)->where('k.voided_at', null)
            ->where('f.id', null)->where('s.active_debit_id', null)
            ->groupStart()->where('k.expires_before', null)->orWhere('k.expires_before >', $this->store->today)->groupEnd()
            ->orderBy('k.purchased_at')->orderBy('k.id')->orderBy('s.slot_no')->get(4)->getResultArray();
    }

    public function expired(array $package): bool
    {
        return $package['expires_before'] !== null && $package['expires_before'] <= $this->store->today;
    }

    private function openFreeze(int $id): ?array
    {
        return $this->store->db->table('finance_freezes')->where('open_package_id', $id)->get()->getRowArray();
    }

    private function finishFreeze(array $package, array $freeze, string $end, ?int $actor, string $reason): int
    {
        $days = (int) (new DateTimeImmutable($freeze['starts_on']))->diff(new DateTimeImmutable($end))->days;
        $update = ['ended_before' => $end];
        $this->store->update('finance_freezes', ['id' => $freeze['id']], $update);
        if ($package['expires_before'] !== null) {
            $expiry = $this->store->addDays($package['expires_before'], $days);
            $this->store->update('finance_packages', ['id' => $package['id']], ['expires_before' => $expiry]);
        }
        return $this->lifecycle('thaw', $package, $actor, $reason, [
            'effective_on' => $end,
            'details' => ['freeze_id' => $freeze['id'], 'days' => $days, 'expires_before' => $expiry ?? null],
        ]);
    }

    private function lifecycle(string $kind, array $package, ?int $actor, string $reason, array $extra): int
    {
        $event = $this->store->event($kind, $actor, $reason, $extra + [
            'package_id' => $package['id'], 'preparation_id' => $package['preparation_id'],
        ]);
        $this->store->notice((int) $package['preparation_id'], $event, $kind);
        return $event;
    }

    private function usableRecord(int $id): array
    {
        $package = $this->store->row('finance_packages', $id);
        if ($package['voided_at'] !== null) {
            throw new DomainException('Пакет аннулирован.');
        }
        return $package;
    }
}

