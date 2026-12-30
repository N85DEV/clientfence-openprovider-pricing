<?php

declare(strict_types=1);

namespace ClientFence\Mod\Oppricing;

use Doctrine\DBAL\Connection;

final class Store
{
    public readonly Connection $db;

    public function __construct(public readonly Host $host)
    {
        $this->db = $host->db;
    }

    /** Serialise slices, configuration and decisions across PHP workers. No database transaction spans HTTP. */
    public function exclusive(callable $action): mixed
    {
        $name = 'oppricing:' . substr(hash('sha256', (string) $this->db->fetchOne('SELECT DATABASE()')), 0, 40);
        if ((int) $this->db->fetchOne('SELECT GET_LOCK(?, 0)', [$name]) !== 1) {
            throw new \DomainException('Pricing is already busy. Retry when the current step finishes.');
        }
        try {
            return $action();
        } finally {
            $this->db->fetchOne('SELECT RELEASE_LOCK(?)', [$name]);
        }
    }

    public static function encode(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    public static function decode(string $data): array
    {
        return json_decode($data, true, 64, JSON_THROW_ON_ERROR);
    }

    public function state(bool $lock = false): array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM oppricing_state WHERE id = 1' . ($lock ? ' FOR UPDATE' : ''));
        if (!$row) {
            throw new \RuntimeException('Pricing migration missing.');
        }

        return ['revision' => (int) $row['revision']] + self::decode($row['settings']);
    }

    public function last(int $revision): ?array
    {
        return $this->db->fetchAssociative('SELECT * FROM oppricing_run WHERE revision = ? ORDER BY id DESC LIMIT 1', [$revision]) ?: null;
    }

    public function audit(string $action, string $actor, array $detail, ?int $proposal = null): int
    {
        $this->db->insert('oppricing_audit', [
            'proposal_id' => $proposal, 'action' => $action, 'actor' => $actor, 'occurred' => time(),
            'detail' => self::encode($detail),
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function configure(int $actor, array $input, bool $mayAutomate): void
    {
        $this->exclusive(function () use ($actor, $input, $mayAutomate): void {
            $this->db->transactional(function () use ($actor, $input, $mayAutomate): void {
                $s = $this->state(true);
                if (Policy::id($input['revision'] ?? 0) !== $s['revision']) {
                    throw new \InvalidArgumentException('Settings changed. Reload and review them.');
                }
                $kind = $input['kind'] ?? '';
                if ($kind === 'stop') {
                    $s['mode'] = 'off';
                    $s['enabled_by'] = 0;
                } elseif ($kind === 'global') {
                    $account = $this->host->account(Policy::id($input['account'] ?? null), Policy::flag($input['sandbox'] ?? null), true);
                    $mode = $input['mode'] ?? '';
                    if (!in_array($mode, ['review', 'automatic', 'off'], true) || !is_array($input['rules'] ?? null)) {
                        throw new \InvalidArgumentException('Choose a mode and provide the pricing rules.');
                    }
                    if (($s['base'] ?? '') !== $account['base'] || $s['binding'] !== $account['binding']
                        || $s['account'] !== $account['account'] || $s['sandbox'] !== $account['sandbox']) {
                        $s['tlds'] = [];
                        $s['scope'] = bin2hex(random_bytes(16));
                        if ($mode === 'automatic') {
                            throw new \InvalidArgumentException('Verify all currency amounts in Review and enrol operations first.');
                        }
                    }
                    $context = $this->host->context();
                    if ($mode === 'automatic' && (!$mayAutomate || !Policy::flag($input['impact'] ?? false)
                        || !$this->host->mayAutomate($actor) || $context['reason'] !== '' || $context['write_warning'] !== '')) {
                        throw new \InvalidArgumentException('Verify the pricing context, staff rights and impact acknowledgement.');
                    }
                    $s = $account + $s;
                    $s['mode'] = $mode;
                    $s['enabled_by'] = $mode === 'automatic' ? $actor : 0;
                    $s['rules'] = Engine::rules($input['rules']);
                    foreach (array_keys($s['tlds']) as $name) {
                        foreach (Catalogue::OPS as $op) {
                            Policy::rule($s, $name, $op);
                        }
                    }
                } elseif ($kind === 'tld') {
                    $this->host->guard($s, true);
                    $name = Catalogue::name($input['tld'] ?? null);
                    $tld = $this->host->tld($name, true);
                    $action = $input['operation'] ?? '';
                    $opt = $input['opt'] ?? null;
                    if (Policy::id($input['tld_id'] ?? 0) !== (int) $tld['id']
                        || (int) $tld['tld_registrar_id'] !== $s['account'] || !in_array($action, ['all', ...Catalogue::OPS], true)
                        || !is_array($opt) || !array_is_list($opt) || count($opt) > 3 || !is_array($input['rules'] ?? null)) {
                        throw new \InvalidArgumentException('Choose an assigned TLD and valid operations.');
                    }
                    foreach ($opt as $op) {
                        if (!in_array($op, Catalogue::OPS, true)) {
                            throw new \InvalidArgumentException('Unknown operation.');
                        }
                    }
                    if (($s['tlds'][$name]['id'] ?? null) !== (int) $tld['id']) {
                        $s['tlds'][$name] = ['id' => (int) $tld['id']];
                    }
                    $s['tlds'][$name]['opt'] = array_values(array_unique($opt));
                    foreach (['excluded', 'locked', 'paused'] as $flag) {
                        $s['tlds'][$name][$flag] = Policy::flag($input[$flag] ?? null);
                    }
                    $s['tlds'][$name][$action] = Policy::override($input['rules']);
                    foreach (Catalogue::OPS as $op) {
                        Policy::rule($s, $name, $op);
                    }
                    // Configuration permission alone must never grant automatic publishing rights.
                    if ($s['mode'] === 'automatic') {
                        $s['mode'] = 'review';
                        $s['enabled_by'] = 0;
                    }
                } else {
                    throw new \InvalidArgumentException('Unknown settings action.');
                }
                $revision = $s['revision'];
                unset($s['revision']);
                $this->db->update('oppricing_state', ['revision' => $revision + 1, 'settings' => self::encode($s)], ['id' => 1]);
                $this->db->executeStatement(
                    "UPDATE oppricing_run SET status='cancelled', finished=? WHERE revision=? AND status IN ('fetching','pricing')",
                    [time(), $revision]
                );
                unset($s['binding'], $s['scope']);
                $this->audit('settings', 'staff:' . $actor, ['revision' => $revision + 1] + $s);
            });
        });
    }

    public function record(int $run, string $actor, array $p): int
    {
        $this->db->insert('oppricing_proposal', [
            'run_id' => $run, 'tld' => $p['tld']['tld'], 'operation' => $p['operation'],
            'status' => $p['status'], 'reason' => $p['reason'], 'detail' => self::encode($p),
        ]);
        $id = (int) $this->db->lastInsertId();
        // The proposal is immutable evidence. Only the searchable decision status can advance.
        $this->audit('proposed', $actor, ['run' => $run, 'old' => $p['old'], 'new' => $p['new']], $id);

        return $id;
    }

    public function latestOffer(int $run, string $tld, string $op): array
    {
        $row = $this->db->fetchAssociative(
            'SELECT * FROM oppricing_proposal WHERE run_id=? AND tld=? AND operation=?', [$run, $tld, $op]
        );
        if (!$row) {
            throw new \InvalidArgumentException('A current proposal is required.');
        }

        return $row;
    }

    public function alert(): void
    {
        try {
            $this->host->alert();
        } catch (\Throwable) {
            // Never echo provider, template or SMTP errors. The dashboard retains the failed status.
            error_log('Openprovider pricing needs review. Staff notification delivery could not be confirmed.');
        }
    }
}
