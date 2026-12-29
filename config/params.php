<?php

declare(strict_types=1);

use Perfbase\Yii3\Command\ClearCommand;
use Perfbase\Yii3\Command\ShowCommand;
use Perfbase\Yii3\Command\SyncCommand;
use Perfbase\Yii3\ConfigProvider;

return [
    'perfbase' => ConfigProvider::params(),
    'yiisoft/yii-console' => [
        'commands' => [
            'perfbase:sync' => SyncCommand::class,
            'perfbase:clear' => ClearCommand::class,
            'perfbase:show' => ShowCommand::class,
        ],
    ],
];
