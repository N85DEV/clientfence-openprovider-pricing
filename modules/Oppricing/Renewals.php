<?php

declare(strict_types=1);

namespace ClientFence\Mod\Oppricing;

use Doctrine\DBAL\Connection;

/**
 * A standard-name quote alone cannot rule out premium renewals. Stream the existing names to
 * the owning account's price endpoint. Persist only progress, a keyed aggregate change check and risk.
 */
final class Renewals
{
    private const SOURCE = 'SELECT id,sld,tld_registrar_id,period FROM service_domain WHERE tld IN (?,?)';

    public static function advance(
        Connection $db,
        Provider $provider,
        array $tld,
        array &$evidence,
        #[\SensitiveParameter] string $key,
    ): bool
    {
        $state = $evidence['portfolio'] ?? ['after' => 0, 'digest' => '', 'checked' => 0, 'reason' => '', 'done' => false];
        if ($state['done']) {
            return false;
        }
        $name = $tld['tld'];
        $row = $db->fetchAssociative(self::SOURCE . ' AND id>? ORDER BY id LIMIT 1', [$name, substr($name, 1), $state['after']]);
        if (!$row) {
            $state['done'] = true;
        } else {
            $original = (int) $row['period'];
            $period = min(9, $original);
            $sld = strtolower((string) $row['sld']);
            $expected = $evidence['renew:' . $period] ?? null;
            if ((int) $row['tld_registrar_id'] !== (int) $tld['tld_registrar_id']) {
                $state['reason'] = 'Existing renewals use another registrar';
            } elseif (!self::validLabel($sld) || !in_array($original, Policy::periods($tld), true) || empty($expected['cost'])
                || ($expected['reason'] ?? '') !== '' || Decimal::cmp($expected['cost']['amount'], '0') <= 0) {
                $state['reason'] = 'Existing renewal name or term cannot be verified';
            } else {
                $actual = $provider->quote($name, 'renew', $period, $sld);
                if ($actual['reason'] !== '' || $actual['cost'] !== $expected['cost']) {
                    $state['reason'] = 'Existing premium, promotional or nonstandard renewal';
                }
                ++$state['checked'];
            }
            $state['after'] = (int) $row['id'];
            $state['digest'] = self::digest($key, $state['digest'], $row);
            $state['done'] = $state['reason'] !== '';
        }
        $evidence['portfolio'] = $state;

        return true;
    }

    public static function validLabel(string $sld): bool
    {
        return preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $sld) === 1;
    }

    public static function verify(Connection $db, string $name, array $quotes, #[\SensitiveParameter] string $key): void
    {
        $state = $quotes['portfolio'] ?? [];
        if (empty($state['done']) || $state['reason'] !== '') {
            throw new \InvalidArgumentException('Verify existing renewal costs before applying.');
        }
        $digest = '';
        foreach ($db->iterateAssociative(self::SOURCE . ' ORDER BY id FOR UPDATE', [$name, substr($name, 1)]) as $row) {
            $digest = self::digest($key, $digest, $row);
        }
        if (!hash_equals($digest, $state['digest'])) {
            throw new \InvalidArgumentException('Renewal inventory changed. Recheck prices.');
        }
    }

    private static function digest(
        #[\SensitiveParameter] string $key,
        string $prior,
        #[\SensitiveParameter] array $row,
    ): string
    {
        return hash_hmac('sha256', $prior . Store::encode($row), $key);
    }
}
