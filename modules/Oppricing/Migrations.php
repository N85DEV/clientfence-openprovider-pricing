<?php

declare(strict_types=1);

namespace ClientFence\Mod\Oppricing;

final class Migrations
{
    public static function steps(): array
    {
        return [1 => self::install(...), 2 => self::providerBackoff(...)];
    }

    private static function providerBackoff(\Pimple\Container $di): void
    {
        $db = $di['dbal'];
        if (!$db->fetchOne("SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE()
                AND table_name='oppricing_run' AND column_name='retry_after'")) {
            $db->executeStatement('ALTER TABLE oppricing_run ADD retry_after BIGINT NULL,
                ADD INDEX oppricing_schedule (account, sandbox, actor, started)');
        }
    }

    private static function install(\Pimple\Container $di): void
    {
        $db = $di['dbal'];
        $tables = [
            'state' => 'id INT PRIMARY KEY, revision INT NOT NULL, settings LONGTEXT NOT NULL',
            'run' => 'id BIGINT AUTO_INCREMENT PRIMARY KEY, revision INT NOT NULL, account BIGINT NOT NULL, scope CHAR(32) NOT NULL,
                sandbox TINYINT NOT NULL, actor VARCHAR(40) NOT NULL, started BIGINT NOT NULL, finished BIGINT,
                status VARCHAR(16) NOT NULL, message VARCHAR(255) NOT NULL DEFAULT \'\',
                cursor_pos INT NOT NULL DEFAULT 0, total INT, INDEX (revision, id), INDEX (scope, status, id)',
            'catalogue' => 'run_id BIGINT NOT NULL, tld VARCHAR(253) NOT NULL, observed BIGINT NOT NULL,
                item TEXT NOT NULL, PRIMARY KEY (run_id, tld)',
            'work' => 'run_id BIGINT NOT NULL, tld VARCHAR(253) NOT NULL, evidence MEDIUMTEXT NOT NULL,
                done TINYINT NOT NULL DEFAULT 0, PRIMARY KEY (run_id, tld), INDEX (run_id, done)',
            'proposal' => 'id BIGINT AUTO_INCREMENT PRIMARY KEY, run_id BIGINT NOT NULL, tld VARCHAR(253) NOT NULL,
                operation VARCHAR(10) NOT NULL, status VARCHAR(16) NOT NULL, reason VARCHAR(255) NOT NULL,
                detail MEDIUMTEXT NOT NULL, UNIQUE (run_id, tld, operation), INDEX (tld, operation, id)',
            'audit' => 'id BIGINT AUTO_INCREMENT PRIMARY KEY, proposal_id BIGINT, action VARCHAR(20) NOT NULL,
                actor VARCHAR(40) NOT NULL, occurred BIGINT NOT NULL, detail MEDIUMTEXT NOT NULL,
                INDEX (proposal_id, id)',
        ];
        foreach ($tables as $name => $definition) {
            $db->executeStatement("CREATE TABLE IF NOT EXISTS oppricing_$name ($definition) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        $db->executeStatement(
            'INSERT INTO oppricing_state (id, revision, settings) VALUES (1, 1, ?) ON DUPLICATE KEY UPDATE id = id',
            [json_encode(Policy::initial(), JSON_THROW_ON_ERROR)]
        );
    }
}
