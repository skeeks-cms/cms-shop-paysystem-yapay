<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 * @author Semenov Alexander <semenov@skeeks.com>
 */

namespace skeeks\cms\shop\yapay;

use skeeks\cms\backend\widgets\SelectModelDialogStorageFileSrcWidget;
use skeeks\cms\helpers\StringHelper;
use skeeks\cms\shop\models\ShopBill;
use skeeks\cms\shop\models\ShopOrder;
use skeeks\cms\shop\models\ShopPayment;
use skeeks\cms\shop\paysystem\PaysystemHandler;
use skeeks\yii2\form\fields\FieldSet;
use skeeks\yii2\form\fields\HtmlBlock;
use skeeks\yii2\form\fields\SelectField;
use skeeks\yii2\form\fields\WidgetField;
use yii\helpers\ArrayHelper;
use yii\helpers\Json;
use yii\helpers\Url;
use yii\httpclient\Client;

/**
 * @author Semenov Alexander <semenov@skeeks.com>
 */
class YapayPaysystemHandler extends PaysystemHandler
{
    /** @var string Merchant API key from Yandex Pay console. In sandbox it can equal merchant_id. */
    public $api_key = '';

    /**
     * @var string
     */
    public $env = 'dev';

    /** @var string[] CARD, SPLIT or both */
    public $available_payment_methods = ['SPLIT', 'CARD'];

    /** @var string FULLPAYMENT or SPLIT */
    public $preferred_payment_method = 'SPLIT';

    /** @var string Split plan: 2, 4, 6; available only after Yandex approval */
    public $public_constructor = '';

    /** @var int Link lifetime in seconds, 180..604800 */
    public $ttl = 1800;

    static public function descriptorConfig()
    {
        return array_merge(parent::descriptorConfig(), [
            'name' => \Yii::t('skeeks/shop/app', 'Yandex Split'),
        ]);
    }

    public function rules()
    {
        return ArrayHelper::merge(parent::rules(), [
            [['api_key', 'preferred_payment_method', 'public_constructor'], 'string'],
            [['ttl'], 'integer'],
            [['env'], 'string'],
            [['available_payment_methods'], 'safe'],
        ]);
    }

    public function attributeLabels()
    {
        return ArrayHelper::merge(parent::attributeLabels(), [
            'api_key'                   => 'Yandex Pay API key',
            'available_payment_methods' => 'Доступные способы оплаты',
            'preferred_payment_method'  => 'Предпочтительный способ оплаты',
            'public_constructor'        => 'План Сплита',
            'env'        => 'Режим',
            'ttl'                       => 'Время жизни ссылки, сек.',
        ]);
    }

    public function attributeHints()
    {
        return ArrayHelper::merge(parent::attributeHints(), [
            'available_payment_methods' => 'Например: SPLIT или CARD,SPLIT. Для чистого Сплита оставьте SPLIT.',
            'public_constructor' => '2, 4 или 6. Поле доступно только после согласования с Яндексом; можно оставить пустым.',
            'env' => 'В тестовом режиме запросы идут к сервису: https://sandbox.pay.yandex.ru/api/merchant/v1/ в рабочем режиме: https://pay.yandex.ru/api/merchant/v1/',
        ]);
    }

    public function getBaseApiUrl()
    {
        if ($this->env == 'dev') {
            return 'https://sandbox.pay.yandex.ru/api/merchant/v1/';
        } else {
            return 'https://pay.yandex.ru/api/merchant/v1/';
        }
    }

    public function getConfigFormFields()
    {
        $webhook = Url::to(['/yapay'], true);

        return [
            'main' => [
                'class'  => FieldSet::class,
                'name'   => 'Основные',
                'fields' => [
                    'info' => [
                        'class' => HtmlBlock::class,
                        'content' => <<<HTML
<div class="sx-block">
<p>Укажите в личном кабинете YaPay webhook {$webhook}</p>
</div>
HTML

                    ],
                    'env' => [
                        'class' => SelectField::class,
                        'multiple' => false,
                        'items' => [
                            'dev' => "Тестовый режим",
                            'product' => "Рабочий режим",
                        ]
                    ],

                    'api_key',
                    'available_payment_methods' => [
                        'class' => SelectField::class,
                        'multiple' => true,
                        'items' => [
                            'CARD' => "Карта",
                            'SPLIT' => "Сплит",
                        ]
                    ],
                    'preferred_payment_method' => [
                        'class' => SelectField::class,
                        'items' => [
                            'CARD' => "Карта",
                            'SPLIT' => "Сплит",
                        ]
                    ],
                    'public_constructor',
                    'ttl',
                ],
            ],
        ];
    }

    public function sendRequest($action, $data = [], $post = true)
    {
        $url = rtrim($this->getBaseApiUrl(), '/') . '/' . ltrim($action, '/');
        $uuid = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4));

        $client = new Client([
            //'transport' => 'yii\httpclient\CurlTransport',
        ]);

        \Yii::info("YandexSplit request to {$url}: " . print_r($data, true), static::class);

        $request = $client->createRequest()
            ->setMethod($post ? 'POST' : 'GET')
            ->setUrl($url)
            ->setFormat(Client::FORMAT_JSON)
            ->setHeaders([
                'Authorization'     => 'Api-Key ' . $this->api_key,
                'X-Request-ID'      => $uuid,
                'X-Request-Attempt' => '0',
            ]);
            /*->setOptions([
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT        => 20,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_SSLVERSION     => CURL_SSLVERSION_TLSv1_2,
            ]);*/

        if ($post) {
            $request->setData($data);
        }

        $response = $request->send();
        \Yii::info("YandexSplit response from {$url}: " . $response->content, static::class);

        return $response;
    }

    protected static function money($value)
    {
        return number_format((float)$value, 2, '.', '');
    }

    public static function getUniqueOrderId(ShopBill $shopBill)
    {
        return 'sx_' . $shopBill->shop_order_id . '_' . $shopBill->id;
    }

    public static function getCartForOrder(ShopOrder $shopOrder, ShopBill $bill = null)
    {
        $items = [];
        $discount = (float)$shopOrder->discount_amount;
        $i = 0;

        foreach ($shopOrder->shopOrderItems as $shopOrderItem) {
            $i++;
            $unitPrice = (float)$shopOrderItem->money->amount;
            $quantity = (float)$shopOrderItem->quantity;
            $lineTotal = $unitPrice * $quantity;

            if ($discount > 0) {
                if ($lineTotal >= $discount) {
                    $lineTotal -= $discount;
                    $discount = 0;
                } else {
                    $discount -= $lineTotal;
                    $lineTotal = 0;
                }
            }

            $discountedUnitPrice = $quantity > 0 ? $lineTotal / $quantity : $lineTotal;

            $items[] = [
                'productId'           => (string)($shopOrderItem->id ?: $i),
                'title'               => StringHelper::substr($shopOrderItem->name, 0, 128),
                'quantity'            => [
                    'count'     => self::money($quantity),
                    'available' => self::money($quantity),
                    'label'     => 'шт.',
                ],
                'unitPrice'           => self::money($unitPrice),
                'discountedUnitPrice' => self::money($discountedUnitPrice),
                'subtotal'            => self::money($unitPrice * $quantity),
                'total'               => self::money($lineTotal),
            ];
        }

        if ((float)$shopOrder->moneyDelivery->amount > 0) {
            $deliveryAmount = (float)$shopOrder->moneyDelivery->amount;
            $items[] = [
                'productId'           => 'delivery',
                'title'               => StringHelper::substr($shopOrder->shopDelivery->name, 0, 128),
                'quantity'            => [
                    'count'     => '1.00',
                    'available' => '1.00',
                    'label'     => 'шт.',
                ],
                'unitPrice'           => self::money($deliveryAmount),
                'discountedUnitPrice' => self::money($deliveryAmount),
                'subtotal'            => self::money($deliveryAmount),
                'total'               => self::money($deliveryAmount),
            ];
        }

        $amount = $bill ? $bill->money->amount : $shopOrder->money->amount;

        return [
            'externalId' => $bill ? self::getUniqueOrderId($bill) : (string)$shopOrder->id,
            'items'      => $items,
            'total'      => [
                'amount' => self::money($amount),
                'label'  => 'Итого',
            ],
        ];
    }

    protected function normalizePaymentMethods()
    {
        if (is_array($this->available_payment_methods)) {
            return array_values(array_filter($this->available_payment_methods));
        }

        return array_values(array_filter(array_map('trim', explode(',', (string)$this->available_payment_methods))));
    }

    public function actionPayOrder(ShopOrder $shopOrder)
    {
        $mutex = new \yii\mutex\MysqlMutex(['db' => ShopOrder::getDb()]);
        $lockName = 'yapay-pay-order-' . $shopOrder->id;
        if (!$mutex->acquire($lockName, 10)) {
            throw new \yii\base\UserException('Оплата уже открывается. Повторите попытку через несколько секунд.');
        }
        try {
            return $this->payOrderUnderLock($shopOrder);
        } finally {
            $mutex->release($lockName);
        }
    }

    protected function assertOrderUnpaid(ShopOrder $shopOrder)
    {
        if (!$shopOrder->refresh()) {
            throw new \yii\base\UserException('Заказ не найден.');
        }
        if ($shopOrder->paid_at) {
            throw new \yii\base\UserException('Заказ уже оплачен. Повторная оплата не требуется.');
        }
    }

    protected function savePaymentBill(ShopBill $bill)
    {
        if (!$bill->save()) {
            throw new \yii\base\UserException('Не удалось сохранить попытку оплаты. Повторите позже.');
        }
    }

    protected function savedPaymentUrl(ShopBill $bill)
    {
        return ArrayHelper::getValue($bill->external_data, 'data.paymentUrl')
            ?: ArrayHelper::getValue($bill->external_data, 'paymentUrl');
    }

    protected function readRemoteOrder(ShopBill $bill)
    {
        $id = $bill->external_id ?: self::getUniqueOrderId($bill);
        $response = $this->sendRequest('orders/' . rawurlencode($id), [], false);
        if ((int)$response->statusCode === 404
            && ArrayHelper::getValue($response->data, 'reasonCode') === 'ORDER_NOT_FOUND'
            && !$this->savedPaymentUrl($bill)) {
            return null;
        }
        $order = ArrayHelper::getValue($response->data, 'data.order');
        if (!$response->isOk || ArrayHelper::getValue($response->data, 'status') !== 'success'
            || !is_array($order) || ($order['orderId'] ?? null) !== $id) {
            throw new \yii\base\UserException('Не удалось проверить состояние оплаты в Яндекс Пэй. Повторите позже.');
        }
        return $order;
    }

    protected function pendingPaymentUrl(ShopBill $bill, array $order)
    {
        // Only a confirmed terminal failure permits a new payment attempt.
        // PENDING also covers Split's cooling period, regardless of local TTL.
        if (($order['paymentStatus'] ?? null) !== 'PENDING') {
            throw new \yii\base\UserException('Платёж уже обработан или обрабатывается. Новая оплата не создана.');
        }
        $url = $order['paymentUrl'] ?? $this->savedPaymentUrl($bill);
        if (!$url) {
            throw new \yii\base\UserException('Яндекс Пэй пока не вернул ссылку на оплату. Повторите позже.');
        }
        return $url;
    }

    protected function payOrderUnderLock(ShopOrder $shopOrder)
    {
        $this->assertOrderUnpaid($shopOrder);
        $bill = $this->getShopBill($shopOrder);
        if ($bill->paid_at) {
            throw new \yii\base\UserException('Этот счёт уже оплачен.');
        }
        $remote = $this->readRemoteOrder($bill);
        if ($remote !== null) {
            if (!in_array($remote['paymentStatus'] ?? null, ['FAILED', 'VOIDED'], true)) {
                return \Yii::$app->response->redirect($this->pendingPaymentUrl($bill, $remote));
            }
            $this->assertOrderUnpaid($shopOrder);
            $transaction = ShopOrder::getDb()->beginTransaction();
            try {
                $bill->closed_at = time();
                $bill->reason_closed = 'Попытка Яндекс Сплит завершена: ' . $remote['paymentStatus'];
                $history = (array)$bill->external_data;
                $history['last_order_status'] = $remote;
                $bill->external_data = $history;
                $this->savePaymentBill($bill);
                $bill = $this->createShopBill($shopOrder);
                $transaction->commit();
            } catch (\Throwable $e) {
                $transaction->rollBack();
                throw $e;
            }
        }

        // Keep the attempt identity durable before HTTP. If the response is lost,
        // the next request reads this same remote order instead of creating another.
        $this->assertOrderUnpaid($shopOrder);
        if (!$bill->external_id) {
            $bill->external_id = self::getUniqueOrderId($bill);
            $this->savePaymentBill($bill);
        }

        $data = [
            'orderId'                 => $bill->external_id,
            'currencyCode'            => 'RUB',
            'cart'                    => self::getCartForOrder($shopOrder, $bill),
            'availablePaymentMethods' => $this->normalizePaymentMethods(),
            'preferredPaymentMethod'  => $this->preferred_payment_method ?: 'SPLIT',
            'orderSource'             => 'CMS_PLUGIN',
            'purpose'                 => 'Оплата заказа №' . $shopOrder->id,
            'metadata'                => (string)$bill->code,
            'ttl'                     => (int)$this->ttl,
            'redirectUrls'            => [
                'onSuccess' => Url::to(['/yapay/v1/success', 'code' => urlencode($bill->code)], true),
                'onError'   => Url::to(['/yapay/v1/fail', 'code' => urlencode($bill->code)], true),
                'onAbort'   => Url::to(['/yapay/v1/fail', 'code' => urlencode($bill->code)], true),
            ],
        ];

        if ($shopOrder->contact_phone) {
            $data['billingPhone'] = $shopOrder->contact_phone;
            $data['risk']['billingPhone'] = $shopOrder->contact_phone;
        }
        if ($this->public_constructor) {
            $data['publicConstructor'] = (string)$this->public_constructor;
        }

        $response = $this->sendRequest('orders', $data);

        if (ArrayHelper::getValue($response->data, 'reasonCode') === 'ORDER_ALREADY_EXISTS') {
            $existing = $this->readRemoteOrder($bill);
            if ($existing !== null) {
                return \Yii::$app->response->redirect($this->pendingPaymentUrl($bill, $existing));
            }
        }
        if (!$response->isOk || ArrayHelper::getValue($response->data, 'status') !== 'success') {
            throw new \yii\base\UserException('Яндекс Пэй не смог создать ссылку на оплату. Повторите позже.');
        }

        $bill->external_data = $response->data;
        $this->savePaymentBill($bill);

        return \Yii::$app->response->redirect($this->pendingPaymentUrl($bill, ['paymentStatus' => 'PENDING']));
    }
}
