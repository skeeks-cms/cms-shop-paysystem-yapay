<?php
/**
 * Yandex Split / Yandex Pay callbacks controller for SkeekS CMS shop.
 */

namespace skeeks\cms\shop\yapay\controllers;

use skeeks\cms\shop\models\ShopBill;
use skeeks\cms\shop\models\ShopPayment;
use skeeks\cms\shop\yapay\YapayPaysystemHandler;
use yii\base\Exception;
use yii\helpers\ArrayHelper;
use yii\helpers\Json;
use yii\web\Controller;

class V1Controller extends Controller
{
    public $enableCsrfValidation = false;

    protected function findBillByCode($code)
    {
        if (!$code) {
            throw new Exception('Bill not found');
        }

        if (!$bill = ShopBill::find()->cmsSite()->where(['code' => $code])->one()) {
            throw new Exception('Bill not found');
        }

        return $bill;
    }

    protected function markBillAsPaid(ShopBill $bill, array $externalData)
    {
        if ($bill->paid_at) {
            return true;
        }

        $transaction = \Yii::$app->db->beginTransaction();

        try {
            $payment = new ShopPayment();
            $payment->cms_user_id = $bill->cms_user_id;
            $payment->shop_pay_system_id = $bill->shop_pay_system_id;
            $payment->shop_order_id = $bill->shop_order_id;
            $payment->amount = $bill->amount;
            $payment->currency_code = $bill->currency_code;
            $payment->comment = 'Оплата Яндекс Сплит по счету №' . $bill->id . ' от ' . \Yii::$app->formatter->asDate($bill->created_at);
            $payment->external_data = $externalData;

            if (!$payment->save()) {
                throw new Exception('Не сохранился платеж: ' . print_r($payment->errors, true));
            }

            $bill->isNotifyUpdate = false;
            $bill->paid_at = time();
            $bill->shop_payment_id = $payment->id;
            $bill->external_data = ArrayHelper::merge((array)$bill->external_data, $externalData);

            if (!$bill->save()) {
                throw new Exception('Не обновился счет: ' . print_r($bill->errors, true));
            }

            $bill->shopOrder->paid_at = time();
            $bill->shopOrder->save();

            $transaction->commit();
            return true;
        } catch (\Exception $e) {
            $transaction->rollBack();
            \Yii::error($e->getMessage(), self::class);
            return false;
        }
    }

    public function actionWebhook()
    {
        $jwt = trim(file_get_contents('php://input'));

        \Yii::info("Yandex webhook JWT: ".$jwt, static::class);

        $parts = explode('.', $jwt);

        if (count($parts) !== 3) {
            Yii::$app->response->statusCode = 400;
            return 'INVALID';
        }

        $payload = json_decode(
            base64_decode(strtr($parts[1], '-_', '+/')),
            true
        );

        \Yii::info($payload, static::class);

        $orderId = ArrayHelper::getValue($payload, 'order.orderId');
        $status  = ArrayHelper::getValue($payload, 'order.paymentStatus');

        $bill = ShopBill::find()
            ->cmsSite()
            ->where(['external_id' => $orderId])
            ->one();

        if (!$bill) {
            \Yii::$app->response->statusCode = 404;
            return 'NOT FOUND';
        }

        if ($status === 'CAPTURED') {
            $this->markBillAsPaid($bill, $payload);
        }

        \Yii::$app->response->statusCode = 200;
        return 'OK';
    }

    public function _actionWebhook()
    {
        $dataJson = file_get_contents('php://input');
        \Yii::info('YandexSplit notification ' . $dataJson, static::class);
        $data = $dataJson ? Json::decode($dataJson) : [];

        $orderId = ArrayHelper::getValue($data, 'order.orderId');
        if (!$orderId) {
            $orderId = ArrayHelper::getValue($data, 'operation.orderId');
        }

        /** @var ShopBill $bill */
        $bill = null;
        if ($orderId) {
            $bill = ShopBill::find()->cmsSite()->where(['external_id' => $orderId])->one();
        }
        if (!$bill && ($code = ArrayHelper::getValue($data, 'order.metadata'))) {
            $bill = ShopBill::find()->cmsSite()->where(['code' => $code])->one();
        }
        if (!$bill && ($code = \Yii::$app->request->get('code'))) {
            $bill = $this->findBillByCode($code);
        }
        if (!$bill) {
            throw new Exception('Bill not found');
        }

        $paymentStatus = ArrayHelper::getValue($data, 'order.paymentStatus');

        if (in_array($paymentStatus, ['CAPTURED'], true)) {
            return $this->markBillAsPaid($bill, $data);
        }

        if (in_array($paymentStatus, ['FAILED', 'VOIDED'], true)) {
            $bill->closed_at = time();
            $bill->save();
        }

        return true;
    }

    public function actionRefund()
    {
        $bill = $this->findBillByCode(\Yii::$app->request->get('code'));

        /** @var YapayPaysystemHandler $handler */
        $handler = $bill->shopPaySystem->handler;
        $orderId = YapayPaysystemHandler::getUniqueOrderId($bill);

        $response = $handler->sendRequest("orders/{$orderId}/refund", [
            'refundAmount' => number_format((float)$bill->money->amount, 2, '.', ''),
        ]);

        print_r($response->content);
        die;
    }

    public function actionCancel()
    {
        $bill = $this->findBillByCode(\Yii::$app->request->get('code'));

        /** @var YapayPaysystemHandler $handler */
        $handler = $bill->shopPaySystem->handler;
        $orderId = YapayPaysystemHandler::getUniqueOrderId($bill);

        $response = $handler->sendRequest("orders/{$orderId}/cancel", []);

        print_r($response->content);
        die;
    }

    public function actionSuccess()
    {
        $bill = $this->findBillByCode(\Yii::$app->request->get('code'));
        return $this->redirect($bill->shopOrder->getPublicUrl(\Yii::$app->request->get()));
    }

    public function actionFail()
    {
        \Yii::info('YandexSplit fail ' . file_get_contents('php://input'), static::class);
        $bill = $this->findBillByCode(\Yii::$app->request->get('code'));
        return $this->redirect($bill->shopOrder->getPublicUrl(\Yii::$app->request->get()));
    }
}
