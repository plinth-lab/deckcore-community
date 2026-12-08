<?php

namespace Plinth\DeckCore\Core\Migration;

use Plinth\DeckCore\Core\Storage\SqlExecutorInterface;

/** Applies unapplied migrations transactionally and verifies checksums of prior runs. */
class MigrationRunner
{
    const INCOMPLETE_DESCRIPTION = '__flowdesk_incomplete__';

    private $executor;

    public function __construct(SqlExecutorInterface $executor)
    {
        $this->executor = $executor;
    }

    public function migrate(array $migrations)
    {
        $this->ensureLedger();
        $appliedRows = $this->executor->fetchAll(
            'SELECT `migration_id`, `description`, `checksum` FROM `flowdesk_migration` ORDER BY `migration_id` ASC',
            []
        );
        $known = [];
        foreach ($appliedRows as $row) {
            if (isset($row['migration_id'])) {
                $known[(string)$row['migration_id']] = [
                    'checksum' => isset($row['checksum']) ? (string)$row['checksum'] : '',
                    'description' => isset($row['description']) ? (string)$row['description'] : '',
                ];
            }
        }

        $applied = [];
        $skipped = [];
        $previousId = '';
        foreach ($migrations as $migration) {
            if (!$migration instanceof Migration) {
                throw new \InvalidArgumentException('DeckCore migrations must contain Migration instances');
            }
            if ($previousId !== '' && strcmp($migration->id(), $previousId) <= 0) {
                throw new \InvalidArgumentException('DeckCore migrations must use unique ascending ids');
            }
            $previousId = $migration->id();

            if (isset($known[$migration->id()])) {
                if (!hash_equals($known[$migration->id()]['checksum'], $migration->checksum())) {
                    throw new \RuntimeException('DeckCore migration checksum mismatch: ' . $migration->id());
                }
                if ($known[$migration->id()]['description'] === self::INCOMPLETE_DESCRIPTION) {
                    throw new \RuntimeException('DeckCore migration is incomplete and requires verification before retry: ' . $migration->id());
                }
                $skipped[] = $migration->id();
                continue;
            }

            $this->executor->execute(
                'INSERT INTO `flowdesk_migration` (`migration_id`, `description`, `checksum`, `applied_at`)'
                . ' VALUES (:migration_id, :description, :checksum, NOW())',
                [
                    'migration_id' => $migration->id(),
                    'description' => self::INCOMPLETE_DESCRIPTION,
                    'checksum' => $migration->checksum(),
                ]
            );
            foreach ($migration->statements() as $statement) {
                $this->executor->execute($statement, []);
            }
            $this->executor->execute(
                'UPDATE `flowdesk_migration` SET `description` = :description, `applied_at` = NOW()'
                . ' WHERE `migration_id` = :migration_id AND `checksum` = :checksum',
                [
                    'migration_id' => $migration->id(),
                    'description' => $migration->description(),
                    'checksum' => $migration->checksum(),
                ]
            );
            $applied[] = $migration->id();
        }

        return ['applied' => $applied, 'skipped' => $skipped];
    }

    private function ensureLedger()
    {
        $this->executor->execute(
            'CREATE TABLE IF NOT EXISTS `flowdesk_migration` ('
            . ' `migration_id` varchar(32) NOT NULL,'
            . ' `description` varchar(255) NOT NULL DEFAULT \'\','
            . ' `checksum` char(64) NOT NULL,'
            . ' `applied_at` datetime NOT NULL,'
            . ' PRIMARY KEY (`migration_id`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT=\'DeckCore migration ledger\'',
            []
        );
    }
}
