<?php

declare(strict_types=1);

namespace ClientFence\Mod\Oppricing;

use ClientFence\Mod\Oppricing\Decimal as D;

final class Decisions
{
    public function __construct(private readonly Store $store)
    {
    }

    public function approve(array $ids, int $actor): int
    {
        if (!$ids || !array_is_list($ids) || count($ids) > 100) {
            throw new \InvalidArgumentException('Select between one and 100 proposals.');
        }

        return $this->store->exclusive(fn () => $this->store->db->transactional(
            fn () => $this->applyLocked($ids, 'staff:' . $actor, false)
        ));
    }

    /** Called only inside both the session lock and a DBAL transaction. */
    public function applyLocked(array $ids, string $actor, bool $automatic): int
    {
        [$s, $run, $context] = $this->inputs();
        if ($automatic && ($s['mode'] !== 'automatic' || $run['actor'] !== 'cron')) {
            throw new \InvalidArgumentException('Automatic mode is not authorised.');
        }
        $db = $this->store->db;
        $groups = [];
        foreach (array_unique(array_map(Policy::id(...), $ids)) as $id) {
            $row = $db->fetchAssociative('SELECT * FROM oppricing_proposal WHERE id=? AND run_id=? FOR UPDATE', [$id, $run['id']]);
            if (!$row || !in_array($row['status'], $automatic ? ['pending'] : ['pending', 'review'], true)) {
                throw new \InvalidArgumentException('Stale, already processed or ineligible selection.');
            }
            $p = Store::decode($row['detail']);
            if (!$p['approvable'] || ($automatic && $p['change']['review'])) {
                throw new \InvalidArgumentException('Resolve the review reason before applying.');
            }
            $groups[$row['tld']][$row['operation']] = ['id' => $id, 'p' => $p];
        }
        ksort($groups);
        $written = 0;
        foreach ($groups as $name => $group) {
            $current = $this->store->host->tld($name, true);
            // A sibling operation may already have been applied from this exact run.
            // Only its complete recorded post-write image can supersede the original preview.
            $receipt = $db->fetchOne(
                "SELECT a.detail FROM oppricing_audit a JOIN oppricing_proposal p ON p.id=a.proposal_id
                 WHERE p.run_id=? AND p.tld=? AND a.action IN ('applied','rollback') ORDER BY a.id DESC LIMIT 1",
                [$run['id'], $name]
            );
            $recorded = $receipt ? Store::decode($receipt)['after'] : null;
            $target = $current;
            foreach ($group as $op => $decision) {
                $p = $decision['p'];
                if ($current !== ($recorded ?? $p['tld']) || $current[Catalogue::FIELDS[$op]] !== $p['old']
                    || Policy::lock($current, $s, $op) !== '') {
                    throw new \InvalidArgumentException('TLD changed since preview. Refresh prices and review again.');
                }
                $this->evidence($p, $context, $s['scope']);
                $target[Catalogue::FIELDS[$op]] = $p['new'];
            }
            foreach ($group as $op => $decision) {
                $p = $decision['p'];
                $calculation = $this->validatePrice($p, $target, $s, $context);
                $current = $this->store->host->update($current, $op, $p['new']);
                $this->store->audit('applied', $actor, [
                    'old' => $p['old'], 'new' => $p['new'], 'after' => $current, 'calculation' => $calculation,
                    'currency' => $p['currency'], 'revision' => $s['revision'], 'authorised_by' => $automatic ? $s['enabled_by'] : null,
                ], $decision['id']);
                $db->update('oppricing_proposal', ['status' => 'applied'], ['id' => $decision['id']]);
                ++$written;
            }
        }

        return $written;
    }

    private function inputs(): array
    {
        $s = $this->store->state(true);
        $run = $this->store->last($s['revision']);
        if ($s['mode'] === 'off' || !$run || $run['status'] !== 'ready'
            || $run['scope'] !== $s['scope'] || (int) $run['account'] !== $s['account'] || (bool) $run['sandbox'] !== $s['sandbox']
            || !Policy::fresh((int) $run['started'], time())) {
            throw new \InvalidArgumentException('Enable Review and complete a fresh scan for this account.');
        }
        $this->store->host->guard($s, true);
        $context = $this->store->host->context(true);
        if ($context['reason'] !== '' || $context['write_warning'] !== '') {
            throw new \InvalidArgumentException('Pricing context is unsafe.');
        }

        return [$s, $run, $context];
    }

    private function evidence(array $p, array $context, #[\SensitiveParameter] string $renewalKey): void
    {
        if ($p['operation'] === 'renew') {
            Renewals::verify($this->store->db, $p['tld']['tld'], $p['quotes'], $renewalKey);
        }
        if (empty($p['terms']) || !Policy::fresh($p['observed'], time())
            || $p['currency'] !== $context['currency'] || $p['tax'] !== $context['tax']
            || $p['exchange'] !== Host::exchange($context, $p['cost']['currency'], time())) {
            throw new \InvalidArgumentException('Stale, missing or changed cost, term, tax or FX evidence.');
        }
    }

    private function validatePrice(array $p, array $target, array $s, array $context): array
    {
        $op = $p['operation'];
        $check = Planner::propose($op, $target, $s, $context, $p['item'], $p['quotes'], $p['observed'], time());
        if (empty($check['terms'])) {
            throw new \InvalidArgumentException('Pricing inputs no longer qualify.');
        }
        $calculation = Planner::assess($check, $target[Catalogue::FIELDS[$op]]);
        if ($calculation['reason'] !== '') {
            throw new \InvalidArgumentException('The chosen prices conflict across terms. Review the TLD.');
        }

        return $calculation;
    }

    public function rollback(int $event, int $actor, ?string $confirmation = null): array
    {
        return $this->store->exclusive(fn () => $this->store->db->transactional(function () use ($event, $actor, $confirmation): array {
            [$s, $run, $context] = $this->inputs();
            $db = $this->store->db;
            $record = $db->fetchAssociative(
                "SELECT a.detail, p.operation, p.tld, p.id, p.run_id FROM oppricing_audit a
                 JOIN oppricing_proposal p ON p.id=a.proposal_id JOIN oppricing_run r ON r.id=p.run_id
                 WHERE a.id=? AND a.action='applied' AND r.scope=? AND p.status='applied' FOR UPDATE",
                [$event, $s['scope']]
            );
            if (!$record) {
                throw new \InvalidArgumentException('No reversible decision for this account.');
            }
            $change = Store::decode($record['detail']);
            $name = $record['tld'];
            $op = $record['operation'];
            $current = $this->store->host->tld($name, true);
            $latest = $this->store->latestOffer((int) $run['id'], $name, $op);
            $p = Store::decode($latest['detail']);
            $field = Catalogue::FIELDS[$op];
            $other = array_diff(array_values(Catalogue::FIELDS), [$field]);
            $ignore = array_flip([...$other, 'updated_at']);
            if ($change['currency'] !== $context['currency'] || array_diff_key($current, $ignore) !== array_diff_key($change['after'], $ignore)
                || Policy::lock($current, $s, $op) !== '' || $p['tld']['id'] !== $current['id']) {
                throw new \InvalidArgumentException('The price, assignment, periods or lock changed after the decision.');
            }
            $latestEvent = $db->fetchOne(
                "SELECT MAX(a.id) FROM oppricing_audit a JOIN oppricing_proposal p ON p.id=a.proposal_id
                 WHERE p.tld=? AND p.operation=? AND a.action IN ('applied','rollback')", [$name, $op]
            );
            if ((int) $latestEvent !== $event) {
                throw new \InvalidArgumentException('A newer decision supersedes this event.');
            }
            $this->evidence($p, $context, $s['scope']);
            $fresh = Planner::propose($op, $current, $s, $context, $p['item'], $p['quotes'], $p['observed'], time());
            if (empty($fresh['terms'])) {
                throw new \InvalidArgumentException('No safe terms for a rollback.');
            }
            $risk = Planner::assess($fresh, $change['old']);
            $preview = ['event' => $event, 'tld' => $name, 'operation' => $op, 'old' => $change['new'],
                'new' => $change['old'], 'currency' => $p['currency'], 'risk' => $risk, 'evidence' => (int) $latest['id']];
            $preview['confirmation'] = hash('sha256', Store::encode([$preview, $current, $s['revision'], $actor]));
            if ($confirmation === null) {
                return $preview;
            }
            if (!hash_equals($preview['confirmation'], $confirmation) || $risk['reason'] !== '') {
                throw new \InvalidArgumentException('Review rollback again. Below-cost or policy-breaking reversals are blocked.');
            }
            $after = $this->store->host->update($current, $op, $change['old']);
            unset($preview['confirmation']);
            $this->store->audit('rollback', 'staff:' . $actor, $preview + ['after' => $after], (int) $record['id']);
            $db->update('oppricing_proposal', ['status' => 'reverted'], ['id' => $record['id']]);
            if ((int) $latest['id'] !== (int) $record['id']) {
                $db->update('oppricing_proposal', ['status' => 'reverted'], ['id' => $latest['id']]);
            }

            return $preview + ['applied' => true];
        }));
    }
}
