<?php

declare(strict_types=1);

namespace ClientFence\Mod\Oppricing;

final class Dashboard
{
    private const PAGE = 50;

    public function __construct(private readonly Store $store)
    {
    }

    public function view(array $data): array
    {
        $state = $this->store->state();
        $public = $state;
        unset($public['binding'], $public['scope']);
        $db = $this->store->db;
        $account = $state['account'];
        try {
            $context = $this->store->host->context();
        } catch (\InvalidArgumentException) {
            // Keep history and the emergency Off control available with corrupt currency or tax metadata.
            $context = ['currency' => ($state['base'] ?? '') ?: 'Unknown', 'tax' => null,
                'reason' => 'Invalid tax or currency data. Check native settings. Writes are blocked.', 'write_warning' => ''];
        }
        $last = $this->store->last($state['revision']);
        $previous = $db->fetchOne(
            "SELECT MAX(finished) FROM oppricing_run WHERE scope=? AND status='ready'",
            [$state['scope']]
        );
        if ($last) {
            unset($last['scope']);
        }
        $ids = $account ? $db->fetchAllKeyValue('SELECT tld,id FROM tld WHERE tld_registrar_id=? ORDER BY tld', [$account]) : [];
        foreach ($public['tlds'] as $name => $policy) {
            if (($policy['id'] ?? null) !== (int) ($ids[$name] ?? 0)) {
                unset($public['tlds'][$name]);
            }
        }
        $ready = ($last['status'] ?? '') === 'ready';
        $result = [
            'settings' => $public, 'impact' => Policy::IMPACT, 'currency' => $context['currency'],
            'tax' => $context['tax'], 'context_warning' => $context['reason'] ?: $context['write_warning'],
            'accounts' => $this->store->host->accounts(), 'assigned' => array_keys($ids), 'assignment_ids' => $ids,
            'last' => $last, 'last_ok' => $previous ?: null, 'rows' => [], 'total' => 0, 'page' => 1,
            'eligible' => $ready && $context['write_warning'] === '' && $context['reason'] === '' && $state['mode'] !== 'off' && Policy::fresh((int) $last['started'], time()),
        ];
        if ($account) {
            try {
                $this->store->host->guard($state);
            } catch (\Throwable) {
                $result['context_warning'] = 'Verify the account, environment, base currency and native scheduled sync. Writes are blocked.';
                $result['eligible'] = false;
            }
        }
        if (!$ready) {
            return $result;
        }
        $query = $this->filter($data, (int) $last['id']);
        $page = min(100000, Policy::id($data['page'] ?? 1));
        $result['total'] = (int) $db->fetchOne('SELECT COUNT(*) ' . $query['from'], $query['args']);
        $result['page'] = $page;
        $result['rows'] = $this->rows($query, $state, $page);
        $result['counts'] = $db->fetchAllKeyValue(
            'SELECT status,COUNT(*) FROM oppricing_proposal WHERE run_id=? GROUP BY status', [$last['id']]
        );

        return $result;
    }

    private function filter(array $data, int $run): array
    {
        $search = $data['search'] ?? '';
        $status = $data['status'] ?? '';
        $op = $data['operation'] ?? '';
        if (!is_string($search) || !preg_match('/^[.a-z0-9-]{0,253}$/Di', $search)
            || !in_array($status, ['', 'new', 'unchanged', 'applied', 'pending', 'locked', 'review', 'failed', 'reverted'], true)
            || !in_array($op, ['', ...Catalogue::OPS], true)) {
            throw new \InvalidArgumentException('Invalid search or status filter.');
        }
        $new = $status === 'new';
        $sql = $new
            ? 'FROM oppricing_catalogue p LEFT JOIN tld t ON t.tld=CAST(p.tld AS BINARY) WHERE t.id IS NULL AND p.run_id=?'
            : 'FROM oppricing_proposal p LEFT JOIN tld t ON t.tld=CAST(p.tld AS BINARY) WHERE p.run_id=?';
        $args = [$run];
        if ($search !== '') {
            $sql .= ' AND p.tld LIKE ?';
            $args[] = '%' . strtolower($search) . '%';
        }
        if (!$new && $status !== '') {
            $sql .= ' AND p.status=?';
            $args[] = $status;
        }
        if (!$new && $op !== '') {
            $sql .= ' AND p.operation=?';
            $args[] = $op;
        }

        return ['from' => $sql, 'args' => $args, 'new' => $new, 'op' => $op];
    }

    private function rows(array $query, array $state, int $page): array
    {
        $db = $this->store->db;
        $order = $query['new'] ? 'p.tld' : 'p.tld,p.operation';
        $select = $query['new'] ? 'p.*' : "p.*,
            t.price_registration,t.price_renew,t.price_transfer,
            (SELECT earlier.detail FROM oppricing_proposal earlier JOIN oppricing_run r ON r.id=earlier.run_id
             WHERE r.scope=? AND r.status='ready' AND earlier.run_id<p.run_id
             AND earlier.tld=p.tld AND earlier.operation=p.operation ORDER BY earlier.id DESC LIMIT 1) AS prior_detail";
        $from = $query['from'];
        $args = $query['new'] ? $query['args'] : [$state['scope'], ...$query['args']];
        $sql = "SELECT $select $from ORDER BY $order LIMIT " . self::PAGE . ' OFFSET ' . (($page - 1) * self::PAGE);
        $rows = [];
        foreach ($db->fetchAllAssociative($sql, $args) as $row) {
            if ($query['new']) {
                $entry = Store::decode($row['item']);
                foreach ($query['op'] ? [$query['op']] : Catalogue::OPS as $op) {
                    $cost = $entry['cost'][$op];
                    $rows[] = [
                        'tld' => $row['tld'], 'operation' => $op, 'status' => 'review', 'approvable' => false,
                        'reason' => 'New extension. No activation or transfer changes.', 'cost' => $cost['amount'] ?? null,
                        'cost_currency' => $cost['currency'] ?? null, 'observed' => $row['observed'], 'years' => $op === 'transfer' ? 1 : $entry['min'],
                        'cost_years' => $op === 'transfer' ? 1 : $entry['min'],
                    ];
                }
                continue;
            }
            $p = Store::decode($row['detail']);
            $before = $row['prior_detail'] ? Store::decode($row['prior_detail'])['cost'] : null;
            $current = $row[Catalogue::FIELDS[$row['operation']]];
            $edited = $p['approvable'] && $current !== $p['old'] && in_array($row['status'], ['pending', 'review'], true);
            $rows[] = [
                'id' => $row['id'], 'tld' => $row['tld'], 'operation' => $row['operation'],
                'status' => $edited ? 'review' : $row['status'],
                'reason' => $edited ? 'Current price changed. Sync again.' : ($row['status'] === 'applied' ? '' : $row['reason']),
                'approvable' => !$edited && $p['approvable'] && in_array($row['status'], ['pending', 'review'], true),
                'cost' => $p['cost']['amount'] ?? null, 'cost_currency' => $p['cost']['currency'] ?? null,
                'previous_cost' => $before['amount'] ?? null, 'previous_currency' => $before['currency'] ?? null,
                'observed' => $p['observed'], 'rate' => isset($p['exchange']) ? ($p['exchange']['rate'] ?? '1') : null,
                'current' => $current, 'cost_years' => $p['operation'] === 'transfer' ? 1 : ($p['item']['min'] ?? null),
                'old' => $p['old'], 'new' => $p['new'], 'currency' => $p['currency'],
                'delta' => $p['change']['delta'] ?? null, 'percent' => $p['change']['percent'] ?? null,
                'payment' => $p['calculation']['payment'] ?? null, 'processing' => $p['calculation']['processing'] ?? null,
                'profit' => $p['calculation']['profit'] ?? null, 'margin' => $p['calculation']['margin'] ?? null,
                'years' => array_key_first($p['terms'] ?? []) ?? ($p['item']['min'] ?? null),
            ];
        }

        return $rows;
    }

    public function history(string $name, int $before = PHP_INT_MAX): array
    {
        $s = $this->store->state();
        $rows = $this->store->db->fetchAllAssociative(
            'SELECT a.id,a.actor,a.action,a.occurred,a.detail,p.operation,p.status,p.detail AS snapshot
             FROM oppricing_audit a JOIN oppricing_proposal p ON p.id=a.proposal_id JOIN oppricing_run r ON p.run_id=r.id
             WHERE r.scope=? AND p.tld=? AND a.id<? ORDER BY a.id DESC LIMIT 50',
            [$s['scope'], Catalogue::name($name), $before]
        );
        foreach ($rows as &$row) {
            $row['detail'] = Store::decode($row['detail']);
            $row['snapshot'] = self::publicSnapshot(Store::decode($row['snapshot']));
        }

        return $rows;
    }

    private static function publicSnapshot(array $snapshot): array
    {
        if (isset($snapshot['quotes']['portfolio']) && is_array($snapshot['quotes']['portfolio'])) {
            unset($snapshot['quotes']['portfolio']['digest'], $snapshot['quotes']['portfolio']['after']);
        }

        return $snapshot;
    }

    public function csv(array $filters): string
    {
        $s = $this->store->state();
        $run = $this->store->last($s['revision']);
        if (($run['status'] ?? '') !== 'ready') {
            throw new \InvalidArgumentException('Complete a refresh before exporting.');
        }
        $query = $this->filter($filters, (int) $run['id']);
        $stream = fopen('php://memory', 'w+');
        $fields = ['tld', 'operation', 'years', 'cost', 'cost_currency', 'observed', 'previous_cost', 'previous_currency',
            'rate', 'cost_years', 'old', 'current', 'new', 'currency', 'delta', 'percent', 'payment', 'processing', 'profit', 'margin', 'status', 'reason'];
        fputcsv($stream, $fields, ',', '"', '');
        for ($page = 1; ; ++$page) {
            $rows = $this->rows($query, $s, $page);
            if (!$rows) {
                break;
            }
            foreach ($rows as $row) {
                $record = [];
                foreach ($fields as $key) {
                    $value = (string) ($row[$key] ?? '');
                    if (preg_match('/^[\s=+@-]/', $value) && !preg_match('/^-\d+(?:\.\d+)?$/D', $value)) {
                        $value = "'" . $value;
                    }
                    $record[] = $value;
                }
                fputcsv($stream, $record, ',', '"', '');
            }
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }
}
