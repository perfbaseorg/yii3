<?php

declare(strict_types=1);

namespace Perfbase\Yii3\Migration;

use Perfbase\Yii3\Buffer\BufferFactory;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;

/**
 * The table of traces that wait for `perfbase:sync` (sending mode
 * "database"), on the connection and with the name in `sending.database`.
 * For yiisoft/db-migration.
 */
final class M261229000000CreatePerfbaseTraces implements RevertibleMigrationInterface
{
    public function __construct(private BufferFactory $buffers)
    {
    }

    public function up(MigrationBuilder $b): void
    {
        $buffer = $this->buffers->database();

        foreach ($buffer->createTableSql() as $sql) {
            $buffer->db()->createCommand($sql)->execute();
        }
    }

    public function down(MigrationBuilder $b): void
    {
        $buffer = $this->buffers->database();

        $buffer->db()->createCommand($buffer->dropTableSql())->execute();
    }
}
