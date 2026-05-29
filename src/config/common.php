<?php
return [
    'components' => [
        'shop' => [
            'paysystemHandlers' => [
                'yapay' => [
                    'class' => \skeeks\cms\shop\yapay\YapayPaysystemHandler::class
                ]
            ],
        ],

        'log' => [
            'targets' => [
                [
                    'class'      => 'yii\log\FileTarget',
                    'levels'     => ['info', 'warning', 'error'],
                    'logVars'    => [],
                    'categories' => [\skeeks\cms\shop\yapay\YapayPaysystemHandler::class, \skeeks\cms\shop\yapay\controllers\V1Controller::class],
                    'logFile'    => '@runtime/logs/yapay-info.log',
                ],

                [
                    'class'      => 'yii\log\FileTarget',
                    'levels'     => ['error'],
                    'logVars'    => [],
                    'categories' => [\skeeks\cms\shop\yapay\YapayPaysystemHandler::class, \skeeks\cms\shop\yapay\controllers\V1Controller::class],
                    'logFile'    => '@runtime/logs/yapay-errors.log',
                ],
            ],
        ],
    ],
];