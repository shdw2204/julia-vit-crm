<?php

namespace App\Libraries\Finance;

use App\Libraries\Ownership;
use DomainException;
use RuntimeException;

final class FinanceService
{
    private Packages $packages;
    private Payments $payments;

    public function __construct(private FinanceStore $store)
    {
        $this->packages = new Packages($store);
        $this->payments = new Payments($store);
    }

    public function execute(string $action, array $input, int $actor, string $key): int
    {
        return $this->store->request($actor, $key, $action, $input, function () use ($action, $input, $actor): int {
            $id = fn () => $this->store->integer($input, 'id');
            $prep = fn () => $this->store->integer($input, 'preparation_id');
            $reason = fn () => $this->store->text($input, 'reason');
            $amount = fn () => Money::cents($input['amount'] ?? '');
            return match ($action) {
                'receive' => $this->receive($input, $actor),
                'draft' => $this->payments->draft($input, $actor),
                'confirm' => $this->payments->confirm($id(), $actor),
                'delete_draft' => $this->payments->deleteDraft($id(), $actor, $reason()),
                'allocate' => $this->payments->allocate($id(), $prep(), $amount(), $actor, $reason()),
                'correct_receipt' => $this->payments->correct($id(), $amount(), $actor, $reason()),
                'reverse_allocation' => $this->payments->reverseAllocation($id(), $actor, $reason()),
                'tariff' => $this->packages->tariff($input, $actor),
                'buy' => $this->packages->buy($prep(), $input, $actor),
                'freeze' => $this->packages->freeze($id(), $input, $actor),
                'thaw' => $this->packages->thaw($id(), $actor, $reason()),
                'extend' => $this->packages->extend($id(), $this->store->integer($input, 'days', 36500), $actor, $reason()),
                'void_package' => $this->packages->void($id(), $actor, $reason()),
                'post_debit' => $this->postDebit($id(), $actor),
                'refund' => $this->refund($id(), $actor, $reason()),
                default => throw new DomainException('Неизвестная операция.'),
            };
        });
    }

    private function postDebit(int $participant, int $actor): int
    {
        $row = $this->store->row('calendar_participants', $participant);
        (new Ownership($this->store->db))->requireLesson((int) $row['entry_id'], $actor);
        if (!in_array($row['charge_decision'],['charge','half'],true)) {
            throw new DomainException('В календаре нет действующего решения о списании.');
        }
        $debit = $this->syncLocked($participant, $actor);
        if ($debit === null) {
            throw new DomainException('Для списания нужен доступный пакет этой подготовки.');
        }
        return $debit;
    }

    /** Called inside the calendar's transaction, after recording its final decision. */
    public function syncLocked(int $participant, int $actor): ?int
    {
        $db = $this->store->db;
        $row = $this->store->row('calendar_participants', $participant);
        $access = new Ownership($db);
        $access->requireLesson((int) $row['entry_id'], $actor);
        $access->requirePreparation((int) $row['preparation_id'], $actor);
        $occupied = $db->table('finance_slots')->where('active_participant_id', $participant)->get()->getRowArray();
        if ($occupied !== null) {
            $access->require('finance_ledger', (int) $occupied['active_debit_id'], FinanceOwnership::ledger('owned', $actor));
        }
        if (!in_array($row['charge_decision'],['charge','half'],true)) {
            if ($occupied !== null) {
                $debit = $this->store->row('finance_ledger', (int) $occupied['active_debit_id']);
                $this->reverseDebit($debit, $occupied, $actor, 'Решение календаря изменено.');
            }
            return null;
        }
        $rate = $row['charge_decision']==='half' ? 50 : 100;
        if ($occupied !== null) {
            $debit = $this->store->row('finance_ledger',(int)$occupied['active_debit_id']);
            $prior = json_decode($debit['details'] ?? '{}',true,512,JSON_THROW_ON_ERROR);
            if ((int)($prior['rate'] ?? 100) === $rate) return (int)$debit['id'];
            // A correction changes only the money, never the purchased slot or its FIFO position.
            $this->reverseDebit($debit,$occupied,$actor,'Исправление процента списания.');
        }

        $entry = $this->store->row('calendar_entries', (int) $row['entry_id']);
        if ($entry['type'] !== 'lesson' || ! in_array($entry['status'], ['confirmed', 'cancelled'], true)) {
            return null;
        }
        $preparation = (int) $row['preparation_id'];
        $this->packages->maintain($preparation, $actor);
        $available = $this->packages->debitCandidates($preparation, $actor);
        if ($occupied !== null) {
            $slot = $occupied + $this->store->row('finance_packages',(int)$occupied['package_id']);
        } elseif ($available === []) {
            if ($rate === 50) throw new DomainException('Нет доступного занятия в пакете.');
            return null;
        } else {
            $slot = $available[0];
        }
        $package = (int) $slot['package_id'];
        if ($slot['activated_on'] === null) {
            $expiry = $this->store->addDays($this->store->today, (int) $slot['validity_days'] + (int) $slot['added_validity_days']);
            $this->store->update('finance_packages', ['id' => $package], [
                'activated_on' => $this->store->today, 'expires_before' => $expiry,
            ]);
        }
        $decision = $db->query(<<<'SQL'
SELECT id, reason FROM calendar_history WHERE entity_type='entry' AND entity_id=?
AND action IN ('charge_decision','charge_default') AND CAST(after_state->>'$.id' AS UNSIGNED)=?
ORDER BY id DESC LIMIT 1
SQL, [$entry['id'], $participant])->getRowArray();
        $face = (int)$slot['amount_cents'];
        $amount = $rate === 50 ? intdiv($face,2) : $face;
        if ((new PackageBalance($this->store))->amount($package) < $amount) {
            throw new DomainException('Недостаточно денежных средств для списания в этом пакете.');
        }
        $id = $this->store->event('debit', $actor, $decision['reason'] ?? 'Решение о списании из календаря.', [
            'amount_cents' => $amount, 'lesson_count' => 1,
            'package_id' => $package, 'preparation_id' => $preparation, 'slot_no' => $slot['slot_no'],
            'participant_id' => $participant, 'entry_id' => $entry['id'],
            'details' => ['rate'=>$rate,'slot_cents'=>$face,'retained_cents'=>$face-$amount,'attendance' => $row['attendance'], 'source' => $row['charge_source'],
                'decision_history_id' => $decision['id'] ?? null, 'lesson_starts_at' => $entry['starts_at']],
        ]);
        $this->store->update('finance_slots', ['package_id' => $package, 'slot_no' => $slot['slot_no']], [
            'active_participant_id' => $participant, 'active_debit_id' => $id,
        ]);
        $remaining = count($available) - 1;
        if ($occupied === null && $remaining <= 2) {
            $this->store->notice($preparation, $id, 'remaining', $remaining);
        }
        return $id;
    }

    private function refund(int $id, int $actor, string $reason): int
    {
        $db = $this->store->db;
        (new Ownership($db))->require('finance_ledger', $id, FinanceOwnership::ledger('owned', $actor));
        $debit = $this->store->row('finance_ledger', $id);
        if ($debit['kind'] !== 'debit') {
            throw new DomainException('Выберите исходное списание занятия.');
        }
        $existing = $db->table('finance_ledger')->where('reverses_id', $id)->get()->getRowArray();
        if ($existing !== null) {
            return (int) $existing['id'];
        }
        $slot = $db->table('finance_slots')->where('active_debit_id', $id)->get()->getRowArray();
        if ($slot === null) {
            throw new DomainException('Это списание уже снято или требует сверки.');
        }
        $participant = $this->store->row('calendar_participants', (int) $debit['participant_id']);
        $update = ['charge_decision' => 'no_charge', 'charge_source' => 'manual'];
        $this->store->update('calendar_participants', ['id' => $participant['id']], $update);
        $this->store->insert('calendar_history', [
            'entity_type' => 'entry', 'entity_id' => $participant['entry_id'], 'action' => 'charge_decision',
            'actor_id' => $actor, 'occurred_at' => $this->store->timestamp, 'reason' => $reason,
            'before_state' => $this->store->json($participant),
            'after_state' => $this->store->json(array_replace($participant, $update)),
        ]);
        return $this->reverseDebit($debit, $slot, $actor, $reason);
    }

    private function reverseDebit(array $debit, array $slot, int $actor, string $reason): int
    {
        if ((int) $slot['active_debit_id'] !== (int) $debit['id']
            || (int) $slot['package_id'] !== (int) $debit['package_id']
            || (int) $slot['slot_no'] !== (int) $debit['slot_no']) {
            throw new RuntimeException('Active debit and package slot are inconsistent.');
        }
        $this->packages->maintain((int) $debit['preparation_id'], $actor);
        $context = array_intersect_key($debit, array_flip(['package_id', 'preparation_id', 'participant_id', 'slot_no', 'entry_id']));
        $details = json_decode($debit['details'] ?? '{}',true,512,JSON_THROW_ON_ERROR);
        $event = $this->store->event('return', $actor, $reason, $context + [
            'amount_cents' => -(int) $debit['amount_cents'], 'lesson_count' => -1, 'reverses_id' => $debit['id'],
            'details'=>['rate'=>$details['rate'] ?? 100,'slot_cents'=>(int)$slot['amount_cents'],
                ...(array_key_exists('retained_cents',$details)
                    ? ['retained_cents'=>-(int)$details['retained_cents']]
                    : ['waived_cents'=>-(int)($details['waived_cents'] ?? 0)])],
        ]);
        $this->store->update('finance_slots', ['package_id' => $debit['package_id'], 'slot_no' => $debit['slot_no']], [
            'active_debit_id' => null, 'active_participant_id' => null,
        ]);
        return $event;
    }

    private function receive(array $input, int $actor): int
    {
        $prep = $this->store->integer($input, 'preparation_id');
        $count = $this->store->integer($input, 'quantity', 10000);
        // draft locks the preparation and computes the net amount using transferable funds.
        $id = $this->payments->draft($input, $actor);
        $net = (int)$this->store->row('finance_payments', $id)['amount_cents'];
        $reader = new FinanceRead($this->store, $actor);
        $terms = $reader->receiptOptions([$prep])[0] ?? throw new DomainException('Проверьте условия подготовки.');
        $price = Payments::receiptPrice($terms, $count);
        if (($input['net'] ?? '') !== (string)$net || ($input['gross'] ?? '') !== (string)$price) {
            throw new DomainException('Цена или остаток изменились. Обновите карточку и проверьте сумму.');
        }
        $matches = array_values(array_filter($reader->tariffs(currentOnly:true),
            static fn($t) => (int)$t['lesson_count'] === $count && (int)$t['price_cents'] === $price));
        $tariff = count($matches) === 1 ? (string)$matches[0]['id'] : '';
        if (($input['matched'] ?? '') !== $tariff) {
            throw new DomainException('Тариф изменился. Обновите карточку.');
        }
        $reason = 'Получение оплаты и продажа пакета по подготовке.';
        $this->payments->confirm($id, $actor, $reason);
        $allocation = $this->payments->allocate($id, $prep, $net, $actor, $reason);
        $this->packages->buy($prep, [
            'tariff_id'=>$tariff, 'name'=>'Занятия по подготовке', 'lesson_count'=>(string)$count,
            'validity_days'=>$input['validity_days'] ?? '', 'amount'=>\App\Libraries\Teaching::rubles($price),
            'funding_ids'=>(string)$allocation, 'reason'=>$reason,
        ], $actor);
        return $id;
    }
}
