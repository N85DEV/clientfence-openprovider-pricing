<?php

declare(strict_types=1);

namespace ClientFence\Mod\Oppricing;

/** A resumable catalogue cursor and work list shared by the cron hook and staff preview. */
final class Scan
{
    private const SLICE_NS = 8_000_000_000;

    public function __construct(private readonly Store $store, private readonly ?Provider $fixture = null)
    {
    }

    public function tick(?int $staff = null, ?int $continuation = null, ?int $revision = null): array
    {
        return $this->store->exclusive(function () use ($staff, $continuation, $revision): array {
            $s = $this->store->state();
            $db = $this->store->db;
            $last = $this->store->last($s['revision']);
            if ($staff !== null && $revision !== $s['revision']) {
                throw new \InvalidArgumentException('Refresh the page after a configuration change.');
            }
            if (!$s['account'] || ($staff === null && $s['mode'] === 'off')) {
                return ['status' => 'off'];
            }
            $running = in_array($last['status'] ?? '', ['fetching', 'pricing'], true);
            if ($continuation !== null && (!$last || $continuation !== (int) $last['id'] || !$running)) {
                return ['status' => 'complete'];
            }
            if ($running && $last['actor'] === 'cron' && $staff !== null) {
                throw new \InvalidArgumentException('A scheduled run is already in progress.');
            }
            $identity = [$s['account'], (int) $s['sandbox']];
            $now = time();
            // A settings save must not reset throttling. Bound each legacy delay at its original failure.
            $retry = (int) $db->fetchOne(
                'SELECT MAX(LEAST(retry_after, COALESCE(finished, started) + ?))
                 FROM oppricing_run WHERE account=? AND sandbox=? AND retry_after>?',
                [RetryLater::MAX_SECONDS, ...$identity, $now]
            );
            if ($retry > $now) {
                return ['status' => 'failed', 'message' => 'Provider rate limit. Retry after ' . gmdate('Y-m-d H:i:s', $retry) . ' UTC.'];
            }
            if (!$running) {
                if ($staff === null) {
                    $scheduled = $db->fetchOne("SELECT MAX(started) FROM oppricing_run WHERE account=? AND sandbox=? AND actor='cron'", $identity);
                    if ($scheduled && time() < (int) $scheduled + Policy::DAY) {
                        return ['status' => 'not_due'];
                    }
                }
                $db->insert('oppricing_run', [
                    'revision' => $s['revision'], 'account' => $s['account'], 'scope' => $s['scope'], 'sandbox' => (int) $s['sandbox'],
                    'actor' => $staff === null ? 'cron' : 'staff:' . $staff, 'started' => time(), 'status' => 'fetching',
                ]);
                $last = $this->store->last($s['revision']);
            }
            $id = (int) $last['id'];
            $deadline = hrtime(true) + self::SLICE_NS;
            try {
                if (!Policy::fresh((int) $last['started'], time())) {
                    throw new \RuntimeException('Expired run.');
                }
                $this->store->host->guard($s);
                $provider = $this->fixture ?? $this->store->host->provider($s);
                $context = $this->store->host->context();
                do {
                    if ($last['status'] === 'fetching') {
                        $this->page($provider, $s, $last);
                    } elseif (!$this->priceOne($provider, $s, $last, $context)) {
                        return $this->finish($last, $s);
                    }
                    $last = $this->store->last($s['revision']);
                } while (hrtime(true) < $deadline);

                return ['status' => $last['status'], 'run' => $id, 'cursor' => $last['cursor_pos'], 'total' => $last['total']];
            } catch (\Throwable $error) {
                $message = match (true) {
                    $error instanceof \InvalidArgumentException => 'Check registrar ownership, native sync, tax and currency settings.',
                    $error instanceof RetryLater => 'Provider rate limit. Retry after ' . gmdate('Y-m-d H:i:s', $error->until) . ' UTC.',
                    default => 'Price verification incomplete. Check provider availability, configuration and current inputs.',
                };
                $db->update('oppricing_run', ['status' => 'failed', 'finished' => time(), 'message' => $message,
                    'retry_after' => $error instanceof RetryLater ? $error->until : null], ['id' => $id]);
                $this->store->audit('failed', $last['actor'], ['run' => $id, 'message' => $message]);
                $this->store->alert();

                return ['status' => 'failed', 'message' => $message, 'run' => $id];
            }
        });
    }

    private function page(Provider $provider, array $settings, array $run): void
    {
        $db = $this->store->db;
        $offset = (int) $run['cursor_pos'];
        $page = $provider->page($offset, $run['total'] === null ? null : (int) $run['total']);
        $db->transactional(static function () use ($db, $page, $offset, $run, $settings): void {
            $args = [];
            $time = time();
            foreach ($page['items'] as $name => $item) {
                array_push($args, $run['id'], $name, $time, Store::encode($item));
            }
            $values = implode(',', array_fill(0, count($page['items']), '(?,?,?,?)'));
            $db->executeStatement("INSERT INTO oppricing_catalogue (run_id,tld,observed,item) VALUES $values", $args);
            $next = $offset + count($page['items']);
            $complete = $next === $page['total'];
            if ($complete) {
                if ((int) $db->fetchOne('SELECT COUNT(*) FROM oppricing_catalogue WHERE run_id=?', [$run['id']]) !== $next) {
                    throw new \RuntimeException('Incomplete catalogue.');
                }
                $db->executeStatement(
                    "INSERT INTO oppricing_work (run_id,tld,evidence) SELECT ?,tld,'{}' FROM tld WHERE tld_registrar_id=?",
                    [$run['id'], $settings['account']]
                );
            }
            $db->update('oppricing_run', [
                'cursor_pos' => $next, 'total' => $page['total'], 'status' => $complete ? 'pricing' : 'fetching',
            ], ['id' => $run['id']]);
        });
    }

    private function priceOne(Provider $provider, array $settings, array $run, array $context): bool
    {
        $db = $this->store->db;
        $work = $db->fetchAssociative(
            'SELECT w.tld,w.evidence,c.observed,c.item FROM oppricing_work w LEFT JOIN oppricing_catalogue c
             ON c.run_id=w.run_id AND c.tld=w.tld WHERE w.run_id=? AND w.done=0 ORDER BY w.tld LIMIT 1',
            [$run['id']]
        );
        if (!$work) {
            return false;
        }
        $name = $work['tld'];
        $tld = $this->store->host->tld($name);
        $item = $work['item'] === null ? null : Store::decode($work['item']);
        $quotes = Store::decode($work['evidence']);
        $key = ['run_id' => $run['id'], 'tld' => $name];
        $snapshot = hash('sha256', Store::encode($tld));
        if (isset($quotes['baseline']) && !hash_equals($quotes['baseline'], $snapshot)) {
            throw new \InvalidArgumentException('TLD was edited during quote collection.');
        }
        $quotes['baseline'] = $snapshot;
        if ($item !== null && $context['reason'] === '') {
            foreach (Planner::needs($tld, $item, $settings) as $id => [$op, $years]) {
                if (!isset($quotes[$id])) {
                    $quotes[$id] = $provider->quote($name, $op, $years);
                    $db->update('oppricing_work', ['evidence' => Store::encode($quotes)], $key);

                    return true;
                }
            }
            if (Policy::lock($tld, $settings, 'renew') === '' && isset($quotes['renew:1'])
                && Renewals::advance($db, $provider, $tld, $quotes)) {
                $db->update('oppricing_work', ['evidence' => Store::encode($quotes)], $key);

                return true;
            }
        }
        $db->transactional(function () use ($db, $run, $settings, $context, $item, $quotes, $tld, $work, $key): void {
            foreach (Catalogue::OPS as $op) {
                $p = Planner::propose($op, $tld, $settings, $context, $item, $quotes, (int) $work['observed'], time());
                $this->store->record((int) $run['id'], $run['actor'], $p);
            }
            $db->update('oppricing_work', ['done' => 1], $key);
        });

        return true;
    }

    private function finish(array $run, array $s): array
    {
        $db = $this->store->db;
        $this->store->host->guard($s);
        $id = (int) $run['id'];
        $counts = $db->transactional(function () use ($db, $run, $id, $s): array {
            $db->update('oppricing_run', ['status' => 'ready', 'finished' => time()], ['id' => $id]);
            if ($run['actor'] === 'cron' && $s['mode'] === 'automatic') {
                if (!$this->store->host->mayAutomate($s['enabled_by'])) {
                    throw new \InvalidArgumentException('Automatic authorisation no longer valid.');
                }
                $ids = $db->fetchFirstColumn(
                    "SELECT id FROM oppricing_proposal WHERE run_id=? AND status='pending' ORDER BY tld,operation", [$id]
                );
                if ($ids) {
                    (new Decisions($this->store))->applyLocked($ids, 'cron', true);
                }
            }
            return $db->fetchAllKeyValue('SELECT status,COUNT(*) FROM oppricing_proposal WHERE run_id=? GROUP BY status', [$id]);
        });
        if (!empty($counts['failed']) || !empty($counts['review']) || (!empty($counts['pending']) && $s['mode'] === 'review')) {
            $this->store->alert();
        }

        return ['status' => 'ready', 'run' => $id, 'counts' => $counts];
    }
}
