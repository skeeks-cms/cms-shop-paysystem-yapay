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
                    'categories' => [\skeeks\cms\shop\yapay\YapayPaysystemHandler::class, \skeeks\cms\shop\yapay\controllers\YapayController::class],
                    'logFile'    => '@runtime/logs/dolyame-info.log',
                ],

                [
                    'class'      => 'yii\log\FileTarget',
                    'levels'     => ['error'],
                    'logVars'    => [],
                    'categories' => [\skeeks\cms\shop\yapay\YapayPaysystemHandler::class, \skeeks\cms\shop\yapay\controllers\YapayController::class],
                    'logFile'    => '@runtime/logs/dolyame-errors.log',
                ],
            ],
        ],
    ],
];