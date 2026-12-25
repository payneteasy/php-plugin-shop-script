<?php
require __DIR__ . '/vendor/autoload.php';

use \Payneteasy\Classes\Api\PaynetApi,
    \Payneteasy\Classes\Common\PaynetEasyLogger,
    \Payneteasy\Classes\Exception\PaynetEasyException;

/**
 * PayneteasyPayment Class
 *
 * This class provides methods to handle payment operations with Paynet API.
 */
class payneteasyPayment extends waPayment implements waIPayment
{  
    /** Extra status queries while the customer waits for a "processing" payment */
    private const STATUS_RETRIES = 3;

    /** Seconds between those status queries (not shorter than STATUS_WINDOW) */
    private const STATUS_RETRY_DELAY = 3;

    /**
     * Seconds during which a customer request makes at most one status request per order
     * to the gateway, and the same signed gateway notification is processed at most once.
     */
    private const STATUS_WINDOW = 3;

    /**
     * Seconds during which only one request per order waits for the payment status.
     */
    private const STATUS_WAIT_INTERVAL = 60;

    /**
     * @var int Minutes after which card data of an order with an unopened payment page is removed.
     */
    private const CARD_DATA_MAX_AGE = 15;

    /**
     * @var int Minutes during which the payment form of an unpaid attempt is shown again.
     */

    /**
     * @var int Seconds during which the card form shown on the payment page can be sent.
     */
    private const CARD_FORM_TTL = 3600;

    /**
     * Status of an attempt approved for another amount or currency: the order is left unchanged.
     */
    private const STATUS_AMOUNT_MISMATCH = 'amount_mismatch';

    /**
     * Status of the order when an attempt got no usable answer from the gateway and
     * no attempt is approved or in progress: the order is left unchanged and no new sale starts.
     */
    private const STATUS_UNKNOWN = 'unknown';

    private ?string $order_id = null;

    /**
     * Own gateway status of each attempt read by the last getPaymentStatusData() call:
     * gateway id => status ('reversed' for a refund or chargeback), NULL when it could not be read.
     */
    private array $attempt_statuses = [];
    private string $request_type;
    private PaynetEasyLogger $logger;
    
    
    /**
     * Get Paynet API instance
     *
     * This method initializes and returns an instance of the Paynet API using 
     * the provided configuration values.
     *
     * @return PaynetApi An instance of the PaynetApi
     */
    private function getPaynetApi() 
    {
        return new PaynetApi(
            $this->login,
            $this->control_key,
            $this->endpoint_id,
            $this->payment_method,
            $this->sandbox
        );
    }
    

    /**
     * Payment Method
     *
     * This method manages the payment process. It creates a new order, validates it,
     * retrieves the payment URL from PAYNET API, and then returns a view with the form URL.
     *
     * @param array $payment_form_data The form data for the payment
     * @param array $order_data The order data
     * @param bool $auto_submit Whether to auto-submit the form
     *
     * @return string The rendered view with the payment form
     *
     * @throws waException If the order currency is not supported
     */
    public function payment($payment_form_data, $order_data, $auto_submit = false)
    {
        $this->setPayneteasyLogger()
             ->setOption('additionalCommonText', 'payment-' . rand(1111, 9999));
        $order = waOrder::factory($order_data);

        // The card data of the order is kept only in memory for this request: it
        // leaves the database before anything else can fail or return early.
        try {
            $this->forgetCardData($order->id);
            $this->forgetStaleCardData();
        } catch (\Exception $e) {
            $this->logger->error('payment > cannot remove card data: ' . $e->getMessage() . '; Order id: ' . $order->id);
        }

        try {
            // if (!in_array($order->currency_id, $this->allowedCurrency())) {
            //     throw new waException($this->_w('Currency not supported.'));
            // }
            // A card sale without an answer: the gateway is asked for it by the order number first
            if ($this->hasUnknownMark((int)$order->id)) {
                $this->resolveLostSale((int)$order->id);
            }

            // The payment page can be shown many times (page reload, reopening the order).
            // A new sale must not be sent while a previous one exists and is approved or still processing.
            $stored_id = $this->getStoredPaynetOrderId($order->id);
            $has_payment = $stored_id !== null;
            $remote_status = '';
            if ($has_payment) {
                $status = $this->getPageStatus((int)$order->id);
                if ($status === null) {
                    // The attempt may be paid: no new sale while its status is not known
                    return $this->renderMessage($this->_w('The result of the payment is not known yet. Please do not pay for the order again: the store will check the payment and contact you.'));
                }
                $remote_status = trim((string)($status['status'] ?? ''));
            }

            if ($remote_status === self::STATUS_AMOUNT_MISMATCH) {
                return $this->renderMessage($this->_w('The payment is being checked. Please contact the store.'));
            }

            if ($remote_status === self::STATUS_UNKNOWN) {
                // The result of an earlier attempt is not known: no new sale now
                return $this->renderMessage($this->_w('The result of the payment is not known yet. Please do not pay for the order again: the store will check the payment and contact you.'));
            }

            if ($remote_status === 'reversed') {
                // The last operation of a payment is a refund or a chargeback (the money may have been
                // returned in full or in part): no new sale, the store checks the order
                $this->addOrderNote((int)$order->id, 'PaynetEasy: the last operation of the payment of the order is a refund or a chargeback. No new payment is offered to the customer: check the payment in the PaynetEasy merchant interface.');
                return $this->renderMessage($this->_w('The payment is being checked. Please contact the store.'));
            }

            if ($remote_status === 'approved') {
                // The gateway callback may have been lost: mark the order paid now
                if ($this->syncApprovedOrder($order->id, $status)) {
                    return $this->renderMessage($this->_w('The order has already been paid.'));
                }
                // Approved by the gateway, but not recorded by the shop (yet): no new payment
                return $this->renderMessage($this->_w('The result of the payment is not known yet. Please do not pay for the order again: the store will check the payment and contact you.'));
            }

            if ($this->payment_method == 'direct') {
                if (!$has_payment) {
                    // The card is entered on this page and sent back to it: it goes to the
                    // gateway in this request and is never stored by the shop
                    // Some pages of the shop do not pass the posted data: it is read from the request then
                    $card_post = (array)$payment_form_data;
                    if (!isset($card_post['payneteasy_card'])) {
                        $card_post = (array)waRequest::post();
                    }
                    // A card sent over http is not used
                    $card = waRequest::isHttps() ? $this->getSubmittedCard($card_post, (int)$order->id) : null;
                    if ($card === null) {
                        return $this->renderCardForm((int)$order->id, isset($card_post['payneteasy_card']));
                    }
                    unset($card_post);

                    // A repeated or parallel submit of the form must not start a second sale
                    $order_lock = $this->lockOrder((int)$order->id);
                    try {
                        if ($this->getStoredPaynetOrderId($order->id) === null) {
                            $response = $this->getPayUrl($order, $card);
                            if (empty($response['paynet-order-id'])) {
                                return $this->renderGatewayError($order->id, $response);
                            }
                        }
                    } finally {
                        unset($card);
                        $this->unlockOrder($order_lock);
                    }
                } elseif (in_array($remote_status, ['declined', 'filtered', 'error'], true)) {
                    return $this->renderMessage($this->_w('The payment was declined. Please contact the store to pay for the order.'));
                } elseif ($remote_status !== 'processing') {
                    // Not a refusal of the sale: the payment may exist
                    $this->addOrderNote((int)$order->id, 'PaynetEasy: the answer of the gateway about the payment of the order is not clear. No new payment is offered to the customer: check the payment in the PaynetEasy merchant interface.');
                    return $this->renderMessage($this->_w('The payment is being checked. Please contact the store.'));
                }

                // The customer opens this address: it carries the return token of the order
                $pay_url = $this->getRelayUrl().'?transaction_result=result&app_id='.$this->app_id.'&merchant_id='.$this->merchant_id.'&order_id='.$order->id
                    . '&rt=' . $this->returnToken((int)$order->id);
                if ($this->three_d_secure) {
                    $status = $this->getPageStatus((int)$order->id);
                    if ($status === null || trim((string)($status['status'] ?? '')) === self::STATUS_UNKNOWN) {
                        return $this->renderMessage($this->_w('The result of the payment is not known yet. Please do not pay for the order again: the store will check the payment and contact you.'));
                    }
                    $view = wa()->getView();
                    $view->assign('html', $status['html'] ?? '');
                }
            } else {
                // Payment form: while the previous attempt is still processing, no new sale
                // is started (the customer could pay both): the form of that attempt is shown
                // again, or the customer is asked to wait for its result.
                $pay_url = ($has_payment && $remote_status === 'processing')
                    ? $this->getOpenFormUrl($order->id, $status)
                    : '';
                if ($pay_url === '' && $has_payment && $remote_status === 'processing') {
                    return $this->renderMessage($this->_w('The previous payment is still being processed. Please try again in a few minutes.'));
                }
                // A new sale only when the order has no attempt or its attempt was refused
                if ($pay_url === '' && $has_payment && !in_array($remote_status, ['declined', 'filtered', 'error'], true)) {
                    $this->addOrderNote((int)$order->id, 'PaynetEasy: the answer of the gateway about the payment of the order is not clear. No new payment is offered to the customer: check the payment in the PaynetEasy merchant interface.');
                    return $this->renderMessage($this->_w('The payment is being checked. Please contact the store.'));
                }
                if ($pay_url === '') {
                    // Two payment pages of the order opened together must not start two sales:
                    // the sale is sent under the lock of the order after its attempts are read again
                    $order_lock = $this->lockOrder((int)$order->id);
                    if ($order_lock === null && $stored_id !== null) {
                        // Without the lock another page could start a sale next to the existing
                        // attempt at the same time; the first sale of the order starts as before
                        $this->logger->error('payment > the order lock was not taken, no sale is started; Order id: ' . $order->id);
                        return $this->renderMessage($this->_w('The result of the payment is not known yet. Please do not pay for the order again: the store will check the payment and contact you.'));
                    }
                    try {
                        if ($this->getStoredPaynetOrderId($order->id) === $stored_id) {
                            $response = $this->getPayUrl($order);
                            // A form without a gateway id could not be tracked: it is not shown
                            $pay_url = ((int)($response['paynet-order-id'] ?? 0) > 0) ? (string)($response['redirect-url'] ?? '') : '';
                        } else {
                            // Another page of the order has just started a sale: its form is shown
                            $parallel = $this->getPageStatus((int)$order->id);
                            if ($parallel === null || trim((string)($parallel['status'] ?? '')) !== 'processing') {
                                return $this->renderMessage($this->_w('The result of the payment is not known yet. Please do not pay for the order again: the store will check the payment and contact you.'));
                            }
                            $pay_url = $this->getOpenFormUrl($order->id, $parallel);
                            if ($pay_url === '') {
                                return $this->renderMessage($this->_w('The previous payment is still being processed. Please try again in a few minutes.'));
                            }
                        }
                    } finally {
                        $this->unlockOrder($order_lock);
                    }
                }
                if ($pay_url === '') {
                    // Without a form URL the page would reload itself forever and resend the request
                    return $this->renderGatewayError($order->id, $response ?? []);
                }
            }

            $view = wa()->getView();
            $view->assign('payment_method', $this->payment_method);
            $view->assign('three_d_secure', $this->three_d_secure);
            $view->assign('form_url', $pay_url);
            $view->assign('auto_submit', $auto_submit);
            $view->assign('form_desc', $this->_w('Redirecting to the bank website for payment...')); 
            $view->assign('form_btn', $this->_w('Go to the payment form, to the bank page'));
            return $view->fetch($this->path . '/templates/payment.html');
            
        } catch (\Throwable $e) {
            // A card sale whose answer was lost keeps its mark: the card may have been charged.
            // The customer is told not to pay again, the merchant gets a note in the order.
            if ($this->hasUnknownMark((int)$order->id)) {
                $this->logger->error(__FUNCTION__ . ' > ' . $e->getMessage() . '; Order id: ' . $order->id);
                $this->addUnknownResultNote((int)$order->id);
                return $this->renderMessage($this->_w('The result of the payment is not known yet. Please do not pay for the order again: the store will check the payment and contact you.'));
            }
            // Handle exception and log error
            $this->executeErrorScenario(
                $e, 
                $order->id, 
                __FUNCTION__
            );
        }
    }


    public function customFields(waOrder $order)
    {
        // The checkout shows this form to every customer: the card data of orders left
        // without payment is removed here too, not only when the next payment starts
        $this->forgetStaleCardDataThrottled();

        // The card is not asked for at checkout: the shop would save the checkout
        // fields with the order. It is entered on the payment page instead.
        return parent::customFields($order);
    }


    /**
     * Shows the card form of a direct payment. The form is sent back to the same page,
     * where the shop passes it to payment().
     *
     * @param int  $order_id
     * @param bool $invalid  TRUE if the card sent before was not accepted
     *
     * @return string
     */
    private function renderCardForm(int $order_id, bool $invalid): string
    {
        // The card is entered only on an https page
        if (!waRequest::isHttps()) {
            return $this->renderMessage($this->_w('Card payment needs a secure (https) connection.'));
        }

        $ts = time();
        $view = wa()->getView();
        $view->assign('card_form', [
            'token'   => $ts . '.' . $this->cardFormToken($order_id, $ts),
            'error'   => $invalid ? $this->_w('Check the card details and try again.') : '',
            'number'  => $this->_w('Card number'),
            'name'    => $this->_w('Name on the card'),
            'month'   => $this->_w('Expiry month'),
            'year'    => $this->_w('Expiry year'),
            'cvv'     => 'CVC/CVV',
            'button'  => $this->_w('Pay'),
        ]);
        $view->assign('payment_method', 'card_form');
        return $view->fetch($this->path . '/templates/payment.html');
    }


    /**
     * Signature of the card form of the order, issued at $ts.
     *
     * @param int $order_id
     * @param int $ts
     *
     * @return string
     */
    private function cardFormToken(int $order_id, int $ts): string
    {
        return hash_hmac('sha256', 'card-form:' . $this->merchant_id . ':' . $order_id . ':' . $ts, (string)$this->control_key);
    }


    /**
     * The card sent with the card form of this order, checked and normalized.
     *
     * @param array $data     Data posted to the payment page
     * @param int   $order_id
     *
     * @return array|null The card for the sale request, NULL if no valid card was sent
     */
    private function getSubmittedCard(array $data, int $order_id): ?array
    {
        $token = $data['payneteasy_card'] ?? null;
        if (!is_string($token) || !preg_match('/^([0-9]{1,12})\.([0-9a-f]{64})$/', $token, $m)) {
            return null;
        }
        $age = time() - (int)$m[1];
        if ($age < 0 || $age > self::CARD_FORM_TTL || !hash_equals($this->cardFormToken($order_id, (int)$m[1]), $m[2])) {
            return null;
        }

        $value = function ($name) use ($data): string {
            return isset($data[$name]) && is_scalar($data[$name]) ? trim((string)$data[$name]) : '';
        };
        $number = preg_replace('/[\s-]+/', '', $value('credit_card_number'));
        $name   = preg_replace('/\s+/', ' ', $value('card_printed_name'));
        $month  = $value('expire_month');
        $year   = $value('expire_year');
        $cvv    = $value('cvv2');

        if (strlen($year) === 2 && ctype_digit($year)) {
            $year = '20' . $year;
        }
        if (!preg_match('/^[0-9]{12,19}$/', $number)
            || !preg_match('/^(0?[1-9]|1[0-2])$/', $month)
            || !preg_match('/^20[0-9]{2}$/', $year)
            || !preg_match('/^[0-9]{3,4}$/', $cvv)
            || $name === '' || mb_strlen($name) > 128) {
            return null;
        }

        return [
            'credit_card_number' => $number,
            'card_printed_name'  => $name,
            'expire_month'       => str_pad($month, 2, '0', STR_PAD_LEFT),
            'expire_year'        => $year,
            'cvv2'               => $cvv,
        ];
    }



    /**
     * Card fields that versions before 1.3.0 collected at checkout; Shop-Script stored them
     * as order params. They are still removed from orders placed before the update.
     */
    private const CARD_PARAM_NAMES = [
        'payment_params_credit_card_number',
        'payment_params_card_printed_name',
        'payment_params_expire_month',
        'payment_params_expire_year',
        'payment_params_cvv2',
    ];


    /**
     * Removes the card data from the order parameters (PCI DSS: CVV must not be stored)
     *
     * @param int $order_id
     *
     * @return void
     */
    private function forgetCardData($order_id): void
    {
        (new shopOrderParamsModel())->deleteByField([
            'order_id' => (int)$order_id,
            'name' => self::CARD_PARAM_NAMES,
        ]);
    }


    /**
     * Removes the card data of orders whose payment page was never opened
     * (the customer left right after placing the order).
     *
     * Only orders of this payment plugin older than CARD_DATA_MAX_AGE minutes.
     *
     * @return void
     */
    private function forgetStaleCardData(): void
    {
        (new waModel())->exec(
            "DELETE p FROM `shop_order_params` p
                JOIN `shop_order` o ON o.id = p.order_id
                JOIN `shop_order_params` pp ON pp.order_id = p.order_id AND pp.name = 'payment_plugin' AND pp.value = s:plugin
              WHERE p.name IN (s:names) AND o.create_datetime < s:before",
            [
                'plugin' => $this->id,
                'names'  => self::CARD_PARAM_NAMES,
                'before' => date('Y-m-d H:i:s', time() - self::CARD_DATA_MAX_AGE * 60),
            ]
        );
    }


    /**
     * Runs forgetStaleCardData() not more often than once a minute.
     *
     * @return void
     */
    private function forgetStaleCardDataThrottled(): void
    {
        try {
            $dir = wa()->getTempPath('payneteasy', 'shop');
            $mark = $dir . '/stale-card-cleanup';
            if (is_file($mark) && time() - (int)@filemtime($mark) < 60) {
                return;
            }
            waFiles::create($dir, true);
            @touch($mark);
            $this->forgetStaleCardData();
        } catch (\Throwable $e) {
            // The cleanup runs again when the next payment starts
        }
    }


    /**
     * Widens payneteasy_payments.paynet_order_id to BIGINT UNSIGNED while the column is still INT.
     *
     * The lib/updates script does not run when the plugin is updated by replacing files without clearing
     * the Webasyst cache, so the schema is checked here. The check runs once:
     * the result is stored in the plugin settings.
     *
     * @return void
     */
    private function ensureSchema(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;

        if (!$this->getGeneralSettings('payments_attempts')) {
            $this->ensureAttemptColumns();
        }
        $this->ensureFormColumns();
        $this->ensureAmountColumns();
    }


    /**
     * Adds the columns that keep the amount and currency sent to the gateway for an attempt.
     * The check runs once: the result is stored in the plugin settings.
     *
     * @return void
     */
    private function ensureAmountColumns(): void
    {
        if ($this->getGeneralSettings('payments_amount')) {
            return;
        }

        try {
            $model = new waModel();
            if (!$model->query("SHOW COLUMNS FROM `payneteasy_payments` LIKE 'redirect_url'")->fetchAssoc()) {
                // The form columns are not there yet: the table is not converted
                return;
            }
            if (!$model->query("SHOW COLUMNS FROM `payneteasy_payments` LIKE 'amount'")->fetchAssoc()) {
                $model->exec("ALTER TABLE `payneteasy_payments` ADD `amount` DECIMAL(15,2) NULL, ADD `currency` CHAR(3) NULL");
            }
            $this->setGeneralSettings('payments_amount', 1);
        } catch (waException $e) {
            self::log($this->id, 'Cannot update payneteasy_payments: '.$e->getMessage());
        }
    }


    /**
     * Widens paynet_order_id and turns the table into one row per payment attempt.
     *
     * @return void
     */
    private function ensureAttemptColumns(): void
    {
        try {
            $model = new waModel();
            $column = $model->query("SHOW COLUMNS FROM `payneteasy_payments` LIKE 'paynet_order_id'")->fetchAssoc();
            if (!$column) {
                return;
            }
            if (stripos((string)$column['Type'], 'bigint') === false) {
                $model->exec('ALTER TABLE `payneteasy_payments` MODIFY `paynet_order_id` BIGINT UNSIGNED NOT NULL');
            }
            // One row per payment attempt, not per order
            if (!$model->query("SHOW COLUMNS FROM `payneteasy_payments` LIKE 'id'")->fetchAssoc()) {
                $model->exec('ALTER TABLE `payneteasy_payments` DROP PRIMARY KEY, ADD `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY FIRST, ADD INDEX `merchant_order_id` (`merchant_order_id`)');
            }
            $this->setGeneralSettings('paynet_order_id_bigint', 1);
            $this->setGeneralSettings('payments_attempts', 1);
        } catch (waException $e) {
            self::log($this->id, 'Cannot update payneteasy_payments: '.$e->getMessage());
        }
    }


    /**
     * Adds the columns that keep the payment form of an attempt (see getOpenFormUrl()).
     * The check runs once: the result is stored in the plugin settings.
     *
     * @return void
     */
    private function ensureFormColumns(): void
    {
        if ($this->getGeneralSettings('payments_form_url')) {
            return;
        }

        try {
            $model = new waModel();
            if (!$model->query("SHOW COLUMNS FROM `payneteasy_payments` LIKE 'id'")->fetchAssoc()) {
                // The table is missing or could not be converted: nothing to add yet
                return;
            }
            if (!$model->query("SHOW COLUMNS FROM `payneteasy_payments` LIKE 'redirect_url'")->fetchAssoc()) {
                $model->exec("ALTER TABLE `payneteasy_payments` ADD `redirect_url` VARCHAR(1024) NULL, ADD `created` INT UNSIGNED NOT NULL DEFAULT 0");
            }
            $this->setGeneralSettings('payments_form_url', 1);
        } catch (waException $e) {
            self::log($this->id, 'Cannot update payneteasy_payments: '.$e->getMessage());
        }
    }


    /**
     * Returns the paynet_order_id of a payment already created for the order, or null
     *
     * @param int $order_id
     *
     * @return int|null
     */
    private function getStoredPaynetOrderId($order_id): ?int
    {
        $this->ensureSchema();
        $model = new waModel();
        $paynet_order_id = $model->query(
            "SELECT paynet_order_id FROM `payneteasy_payments` WHERE merchant_order_id = i:order_id ORDER BY id DESC LIMIT 1",
            ['order_id' => (int)$order_id]
        )->fetchField('paynet_order_id');

        // 0 is a card sale without an answer: it is an attempt too
        return ($paynet_order_id !== false && $paynet_order_id !== null) ? (int)$paynet_order_id : null;
    }


    /**
     * The gateway status of the attempts of the order for the payment page.
     * NULL when it cannot be read: the attempt may be paid, so no new sale is started and
     * the merchant gets a note in the order history (once).
     *
     * @param int $order_id
     *
     * @return array|null
     */
    private function getPageStatus(int $order_id): ?array
    {
        try {
            return $this->getPaymentStatusData($order_id);
        } catch (\Throwable $e) {
            $this->logger->error(__FUNCTION__ . ' > the payment status was not read (' . get_class($e) . ', code ' . $e->getCode() . '); Order id: ' . $order_id);
            $this->addOrderNote($order_id, 'PaynetEasy: the payment page could not check the status of the payment of the order. No new payment was offered to the customer: check the payment in the PaynetEasy merchant interface.');
            return null;
        }
    }


    /**
     * The payment form of the latest attempt, if it can still be used.
     *
     * Only the form of the attempt the gateway reports as processing.
     *
     * @param int   $order_id
     * @param array $status_data Gateway status of the attempt in progress
     *
     * @return string The form URL, or an empty string.
     */
    private function getOpenFormUrl($order_id, array $status_data): string
    {
        try {
            $this->ensureSchema();
            $row = (new waModel())->query(
                "SELECT paynet_order_id, redirect_url, created FROM `payneteasy_payments` WHERE merchant_order_id = i:order_id ORDER BY id DESC LIMIT 1",
                ['order_id' => (int)$order_id]
            )->fetchAssoc();
        } catch (waException $e) {
            return '';
        }

        $url = (string)($row['redirect_url'] ?? '');
        if ($url === '' || strpos($url, 'https://') !== 0
            || (string)$row['paynet_order_id'] !== trim((string)($status_data['paynet-order-id'] ?? ''))) {
            return '';
        }

        return $url;
    }


    /**
     * Marks the order paid when the gateway reports approved and its callback has not reached the shop.
     * The status comes from a request made by this server; a sync error does not stop the page.
     *
     * @param int   $order_id
     * @param array $status_data Gateway response to the status request
     *
     * @return bool TRUE when the order is paid in the shop afterwards
     */
    private function syncApprovedOrder($order_id, array $status_data): bool
    {
        // The server callback may mark the order paid at the same time: the paid state
        // is read and changed under the lock of the order
        $order_lock = $this->lockOrder((int)$order_id);
        try {
            $order_model = new shopOrderModel();
            $order_row = $order_model->getById((int)$order_id);
            if ($order_row && empty($order_row['paid_date'])) {
                $this->changeStatus($status_data, [], waOrder::factory($order_row), false);
                $order_row = $order_model->getById((int)$order_id);
            }
            return !empty($order_row['paid_date']);
        } catch (\Throwable $e) {
            $this->logger->error(sprintf(
                __FUNCTION__ . ' > cannot mark order as paid: %s; Order id: %s;',
                $e->getMessage(),
                $order_id
            ));
            return false;
        } finally {
            $this->unlockOrder($order_lock);
        }
    }


    /**
     * A server callback of the gateway (not a customer return): PaynetEasy always sends orderid and control
     *
     * @param array $request
     *
     * @return bool
     */
    private function isGatewayCallback(array $request): bool
    {
        return isset($request['orderid'], $request['control']);
    }


    /**
     * Removes the mark of a card sale that did not leave or was refused by the gateway.
     */
    private function removeMarker(int $marker_id): void
    {
        try {
            (new waModel())->exec(
                "DELETE FROM `payneteasy_payments` WHERE `id` = i:id AND `paynet_order_id` = 0",
                ['id' => $marker_id]
            );
        } catch (\Throwable $e) {
            $this->logger->error('The mark of the sale was not removed: ' . $e->getMessage());
        }
    }


    /**
     * The gateway did not create the payment: logs the gateway response (always, error level) and
     * shows the customer a message instead of the payment form.
     *
     * @param int   $order_id
     * @param array $response Gateway response to sale / sale-form
     *
     * @return string
     */
    private function renderGatewayError($order_id, array $response): string
    {
        $this->logger->error(sprintf(
            'Gateway did not create the payment. Order id: %s; type: %s; error-code: %s; error-message: %s',
            $order_id,
            $response['type'] ?? '',
            $response['error-code'] ?? '',
            $response['error-message'] ?? ''
        ));

        // An answer that is not a clear refusal keeps the mark of the card sale: it may exist
        if ($this->hasUnknownMark((int)$order_id)) {
            $this->addUnknownResultNote((int)$order_id);
            return $this->renderMessage($this->_w('The result of the payment is not known yet. Please do not pay for the order again: the store will check the payment and contact you.'));
        }

        return $this->renderMessage($this->_w('The payment could not be started. Please try again later or contact the store.'));
    }


    /**
     * TRUE if the order has the mark of a card sale whose answer was lost
     */
    private function hasUnknownMark(int $order_id): bool
    {
        try {
            $this->ensureSchema();
            return (bool)(new waModel())->query(
                "SELECT id FROM `payneteasy_payments` WHERE merchant_order_id = i:order_id AND paynet_order_id = 0 LIMIT 1",
                ['order_id' => $order_id]
            )->fetchField('id');
        } catch (\Throwable $e) {
            $this->logger->error('The mark of the sale could not be read: ' . $e->getMessage() . '; Order id: ' . $order_id);
            return false;
        }
    }


    /**
     * A note in the order history for the merchant: the card sale may have been made
     */
    private function addUnknownResultNote(int $order_id): void
    {
        $this->addOrderNote(
            $order_id,
            'PaynetEasy: no answer to the card payment request. The payment may have been made: check it in the PaynetEasy merchant interface before any action with the order.'
        );
    }


    /**
     * A note in the order history for the merchant, once per text
     */
    private function addOrderNote(int $order_id, string $text): void
    {
        try {
            $log = new shopOrderLogModel();
            // One note per order and text: the customer may open the payment page again
            $exists = $log->query(
                "SELECT id FROM `shop_order_log` WHERE order_id = i:order_id AND text = s:text LIMIT 1",
                ['order_id' => $order_id, 'text' => $text]
            )->fetchField('id');
            if ($exists) {
                return;
            }
            $order = (new shopOrderModel())->getById($order_id);
            $state = (string)($order['state_id'] ?? '');
            $log->add([
                'order_id' => $order_id,
                'action_id' => '',
                'before_state_id' => $state,
                'after_state_id' => $state,
                'text' => $text,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('The note for the merchant was not added: ' . $e->getMessage() . '; Order id: ' . $order_id);
        }
    }


    /**
     * Text message instead of the payment form
     *
     * @param string $message
     *
     * @return string
     */
    private function renderMessage(string $message): string
    {
        return '<p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>';
    }


    private function getCountries(): array
    {
        $countries = [
            ['AF', 'Afghanistan'],
            ['AX', 'Aland Islands'],
            ['AL', 'Albania'],
            ['DZ', 'Algeria'],
            ['AS', 'American Samoa'],
            ['AD', 'Andorra'],
            ['AO', 'Angola'],
            ['AI', 'Anguilla'],
            ['AQ', 'Antarctica'],
            ['AG', 'Antigua And Barbuda'],
            ['AR', 'Argentina'],
            ['AM', 'Armenia'],
            ['AW', 'Aruba'],
            ['AU', 'Australia'],
            ['AT', 'Austria'],
            ['AZ', 'Azerbaijan'],
            ['BS', 'Bahamas'],
            ['BH', 'Bahrain'],
            ['BD', 'Bangladesh'],
            ['BB', 'Barbados'],
            ['BY', 'Belarus'],
            ['BE', 'Belgium'],
            ['BZ', 'Belize'],
            ['BJ', 'Benin'],
            ['BM', 'Bermuda'],
            ['BT', 'Bhutan'],
            ['BO', 'Bolivia'],
            ['BA', 'Bosnia And Herzegovina'],
            ['BW', 'Botswana'],
            ['BV', 'Bouvet Island'],
            ['BR', 'Brazil'],
            ['IO', 'British Indian Ocean Territory'],
            ['BN', 'Brunei Darussalam'],
            ['BG', 'Bulgaria'],
            ['BF', 'Burkina Faso'],
            ['BI', 'Burundi'],
            ['KH', 'Cambodia'],
            ['CM', 'Cameroon'],
            ['CA', 'Canada'],
            ['CV', 'Cape Verde'],
            ['KY', 'Cayman Islands'],
            ['CF', 'Central African Republic'],
            ['TD', 'Chad'],
            ['CL', 'Chile'],
            ['CN', 'China'],
            ['CX', 'Christmas Island'],
            ['CC', 'Cocos (Keeling) Islands'],
            ['CO', 'Colombia'],
            ['KM', 'Comoros'],
            ['CG', 'Congo'],
            ['CD', 'Congo, Democratic Republic'],
            ['CK', 'Cook Islands'],
            ['CR', 'Costa Rica'],
            ['CI', 'Cote DIvoire'],
            ['HR', 'Croatia'],
            ['CU', 'Cuba'],
            ['CY', 'Cyprus'],
            ['CZ', 'Czech Republic'],
            ['DK', 'Denmark'],
            ['DJ', 'Djibouti'],
            ['DM', 'Dominica'],
            ['DO', 'Dominican Republic'],
            ['EC', 'Ecuador'],
            ['EG', 'Egypt'],
            ['SV', 'El Salvador'],
            ['GQ', 'Equatorial Guinea'],
            ['ER', 'Eritrea'],
            ['EE', 'Estonia'],
            ['ET', 'Ethiopia'],
            ['FK', 'Falkland Islands (Malvinas)'],
            ['FO', 'Faroe Islands'],
            ['FJ', 'Fiji'],
            ['FI', 'Finland'],
            ['FR', 'France'],
            ['GF', 'French Guiana'],
            ['PF', 'French Polynesia'],
            ['TF', 'French Southern Territories'],
            ['GA', 'Gabon'],
            ['GM', 'Gambia'],
            ['GE', 'Georgia'],
            ['DE', 'Germany'],
            ['GH', 'Ghana'],
            ['GI', 'Gibraltar'],
            ['GR', 'Greece'],
            ['GL', 'Greenland'],
            ['GD', 'Grenada'],
            ['GP', 'Guadeloupe'],
            ['GU', 'Guam'],
            ['GT', 'Guatemala'],
            ['GG', 'Guernsey'],
            ['GN', 'Guinea'],
            ['GW', 'Guinea-Bissau'],
            ['GY', 'Guyana'],
            ['HT', 'Haiti'],
            ['HM', 'Heard Island & Mcdonald Islands'],
            ['VA', 'Holy See (Vatican City State)'],
            ['HN', 'Honduras'],
            ['HK', 'Hong Kong'],
            ['HU', 'Hungary'],
            ['IS', 'Iceland'],
            ['IN', 'India'],
            ['ID', 'Indonesia'],
            ['IR', 'Iran, Islamic Republic Of'],
            ['IQ', 'Iraq'],
            ['IE', 'Ireland'],
            ['IM', 'Isle Of Man'],
            ['IL', 'Israel'],
            ['IT', 'Italy'],
            ['JM', 'Jamaica'],
            ['JP', 'Japan'],
            ['JE', 'Jersey'],
            ['JO', 'Jordan'],
            ['KZ', 'Kazakhstan'],
            ['KE', 'Kenya'],
            ['KI', 'Kiribati'],
            ['KR', 'Korea'],
            ['KW', 'Kuwait'],
            ['KG', 'Kyrgyzstan'],
            ['LA', 'Lao Peoples Democratic Republic'],
            ['LV', 'Latvia'],
            ['LB', 'Lebanon'],
            ['LS', 'Lesotho'],
            ['LR', 'Liberia'],
            ['LY', 'Libyan Arab Jamahiriya'],
            ['LI', 'Liechtenstein'],
            ['LT', 'Lithuania'],
            ['LU', 'Luxembourg'],
            ['MO', 'Macao'],
            ['MK', 'Macedonia'],
            ['MG', 'Madagascar'],
            ['MW', 'Malawi'],
            ['MY', 'Malaysia'],
            ['MV', 'Maldives'],
            ['ML', 'Mali'],
            ['MT', 'Malta'],
            ['MH', 'Marshall Islands'],
            ['MQ', 'Martinique'],
            ['MR', 'Mauritania'],
            ['MU', 'Mauritius'],
            ['YT', 'Mayotte'],
            ['MX', 'Mexico'],
            ['FM', 'Micronesia, Federated States Of'],
            ['MD', 'Moldova'],
            ['MC', 'Monaco'],
            ['MN', 'Mongolia'],
            ['ME', 'Montenegro'],
            ['MS', 'Montserrat'],
            ['MA', 'Morocco'],
            ['MZ', 'Mozambique'],
            ['MM', 'Myanmar'],
            ['NA', 'Namibia'],
            ['NR', 'Nauru'],
            ['NP', 'Nepal'],
            ['NL', 'Netherlands'],
            ['AN', 'Netherlands Antilles'],
            ['NC', 'New Caledonia'],
            ['NZ', 'New Zealand'],
            ['NI', 'Nicaragua'],
            ['NE', 'Niger'],
            ['NG', 'Nigeria'],
            ['NU', 'Niue'],
            ['NF', 'Norfolk Island'],
            ['MP', 'Northern Mariana Islands'],
            ['NO', 'Norway'],
            ['OM', 'Oman'],
            ['PK', 'Pakistan'],
            ['PW', 'Palau'],
            ['PS', 'Palestinian Territory, Occupied'],
            ['PA', 'Panama'],
            ['PG', 'Papua New Guinea'],
            ['PY', 'Paraguay'],
            ['PE', 'Peru'],
            ['PH', 'Philippines'],
            ['PN', 'Pitcairn'],
            ['PL', 'Poland'],
            ['PT', 'Portugal'],
            ['PR', 'Puerto Rico'],
            ['QA', 'Qatar'],
            ['RE', 'Reunion'],
            ['RO', 'Romania'],
            ['RU', 'Russian Federation'],
            ['RU', 'Russia'],
            ['RU', 'Россия'],
            ['RW', 'Rwanda'],
            ['BL', 'Saint Barthelemy'],
            ['SH', 'Saint Helena'],
            ['KN', 'Saint Kitts And Nevis'],
            ['LC', 'Saint Lucia'],
            ['MF', 'Saint Martin'],
            ['PM', 'Saint Pierre And Miquelon'],
            ['VC', 'Saint Vincent And Grenadines'],
            ['WS', 'Samoa'],
            ['SM', 'San Marino'],
            ['ST', 'Sao Tome And Principe'],
            ['SA', 'Saudi Arabia'],
            ['SN', 'Senegal'],
            ['RS', 'Serbia'],
            ['SC', 'Seychelles'],
            ['SL', 'Sierra Leone'],
            ['SG', 'Singapore'],
            ['SK', 'Slovakia'],
            ['SI', 'Slovenia'],
            ['SB', 'Solomon Islands'],
            ['SO', 'Somalia'],
            ['ZA', 'South Africa'],
            ['GS', 'South Georgia And Sandwich Isl.'],
            ['ES', 'Spain'],
            ['LK', 'Sri Lanka'],
            ['SD', 'Sudan'],
            ['SR', 'Suriname'],
            ['SJ', 'Svalbard And Jan Mayen'],
            ['SZ', 'Swaziland'],
            ['SE', 'Sweden'],
            ['CH', 'Switzerland'],
            ['SY', 'Syrian Arab Republic'],
            ['TW', 'Taiwan'],
            ['TJ', 'Tajikistan'],
            ['TZ', 'Tanzania'],
            ['TH', 'Thailand'],
            ['TL', 'Timor-Leste'],
            ['TG', 'Togo'],
            ['TK', 'Tokelau'],
            ['TO', 'Tonga'],
            ['TT', 'Trinidad And Tobago'],
            ['TN', 'Tunisia'],
            ['TR', 'Turkey'],
            ['TM', 'Turkmenistan'],
            ['TC', 'Turks And Caicos Islands'],
            ['TV', 'Tuvalu'],
            ['UG', 'Uganda'],
            ['UA', 'Ukraine'],
            ['AE', 'United Arab Emirates'],
            ['GB', 'United Kingdom'],
            ['US', 'United States'],
            ['UM', 'United States Outlying Islands'],
            ['UY', 'Uruguay'],
            ['UZ', 'Uzbekistan'],
            ['VU', 'Vanuatu'],
            ['VE', 'Venezuela'],
            ['VN', 'Viet Nam'],
            ['VG', 'Virgin Islands, British'],
            ['VI', 'Virgin Islands, U.S.'],
            ['WF', 'Wallis And Futuna'],
            ['EH', 'Western Sahara'],
            ['YE', 'Yemen'],
            ['ZM', 'Zambia'],
            ['ZW', 'Zimbabwe']
        ];
        return $countries;
    }
    
    
    /**
     * Gets the payment URL for the redirect or the html of the 3-D Secure form.
     *
     * @return array Payment URL or the html of the 3-D Secure form.
     */
    private function getPayUrl($order, array $card = []): array
    {
        $this->setPayneteasyLogger();

        // Return url (with the return token of the order)
        $return_url = $this->getReturnUrl((int)$order->id);

        $email = $order->getContact()->get('email', 'default');
        $phone = $order->getContact()->get('phone', 'default');
        
        // The order total already contains the tax, also when it is added on top of the prices
        $total = $order->total;

        $card_data = [
            'credit_card_number' => (string)($card['credit_card_number'] ?? ''),
            'card_printed_name'  => (string)($card['card_printed_name'] ?? ''),
            'expire_month'       => (string)($card['expire_month'] ?? ''),
            'expire_year'        => (string)($card['expire_year'] ?? ''),
            'cvv2'               => (string)($card['cvv2'] ?? ''),
        ];

        // Card data must not stay in the database: remove it before the request is sent,
        // so it is gone even if the gateway call fails
        if ($this->payment_method == 'direct') {
            $this->forgetCardData($order->id);
        }

        $notify_url = $this->getRelayUrl().'?transaction_result=result&app_id='.$this->app_id.'&merchant_id='.$this->merchant_id.'&order_id='.$order->id;

        $contact = $order->getContact();
        $first_name = trim((string)$contact->get('firstname'));
        $last_name = trim((string)$contact->get('lastname'));
        if ($first_name === '' && $last_name === '') {
            // Fallback for contacts with only a full name: "First Last"
            $name_parts = preg_split('/\s+/', trim((string)$contact->getName()), 2);
            $first_name = $name_parts[0] ?? '';
            $last_name = $name_parts[1] ?? '';
        }
        $shipping_address = (array)($order->shipping_address ?? []);
        $country_name = $shipping_address['country_name'] ?? null;
        $countries = $this->getCountries();

        foreach ($countries as $country) {
            if (isset($country_name) && mb_strtolower($country_name) == mb_strtolower($country[1])) {
                $country_iso = $country[0];
            }
        }

        $city = $shipping_address['city'] ?? '';
        $zip = $shipping_address['zip'] ?? '';
        $address = $shipping_address['address'] ?? '';
        $data = [
            'client_orderid' => (string)$order->id,
            'order_desc' => 'Order # ' . $order->id,
            'amount' => number_format((float)$total, 2, '.', ''),
            'currency' => $order->currency,
            'address1' => $address,
            'city' => $city,
            'zip_code' => $zip,
            'country' => $country_iso??'RU',
            'phone' => $phone,
            'email' => $email,
            'ipaddress' => (string)waRequest::getIp(),
            'cvv2' => $card_data['cvv2'],
            'credit_card_number' => $card_data['credit_card_number'],
            'card_printed_name' => $card_data['card_printed_name'],
            'expire_month' => $card_data['expire_month'],
            'expire_year' => $card_data['expire_year'],
            'first_name' => $first_name,
            'last_name' => $last_name,
            // The customer always comes back through the plugin: it queries the payment
            // status from the gateway (in case the server callback is late or lost),
            // updates the order and then redirects to the shop's success or fail page.
            'redirect_success_url' => $return_url,
            'redirect_fail_url' => $return_url,
            'redirect_url' => $return_url,
            'server_callback_url' => $notify_url,
        ];
        $data['control'] = $this->signPaymentRequest($data, $this->endpoint_id, $this->control_key);

        // Logging input
        $this->logger->debug(
            __FUNCTION__ . ' > getOrderLink - INPUT: ', [
            'arguments' => [
                'order_id' => $order->id, 
                'email' => $email, 
                'time' => time(), 
                'total' => $total, 
                'return_url' => $return_url,
            ]
        ]);

        $action_url = $this->live_url;
        if ($this->sandbox)
            $action_url = $this->sandbox_url;

        $marker_id = 0;
        if ($this->payment_method == 'form') {
            $response = $this->getPaynetApi()->saleForm(
                $data,
                $this->payment_method,
                $this->sandbox,
                $action_url,
                $this->endpoint_id
            );
        } elseif ($this->payment_method == 'direct') {
            // The mark of a card sale without an answer is written BEFORE the request: if
            // the request goes out and no answer comes back, the card may have been charged,
            // and no new sale is sent for the order. It is removed when the request did not
            // leave or the gateway refused it, and it takes the gateway id when the sale is created.
            $this->ensureSchema();
            $mark_model = new waModel();
            $marker_id = (int)$mark_model->query(
                "INSERT INTO `payneteasy_payments` (`paynet_order_id`, `merchant_order_id`, `created`) VALUES (0, i:merchant_order_id, i:created)",
                ['merchant_order_id' => (int)$order->id, 'created' => time()]
            )->lastInsertId();
            if ($marker_id <= 0) {
                throw new waException('The mark of the sale was not stored');
            }

            try {
                $response = $this->getPaynetApi()->saleDirect(
                    $data,
                    $this->payment_method,
                    $this->sandbox,
                    $action_url,
                    $this->endpoint_id
                );
            } catch (\Throwable $e) {
                if ($e instanceof PaynetEasyException && ($e->getContext()['request_sent'] ?? true) === false) {
                    // The request did not reach the gateway: the order can be paid again
                    $this->removeMarker($marker_id);
                } else {
                    // A signed gateway notification can still bring the id of the sale
                    $this->logger->error('The result of the card sale is not known. Order id: ' . $order->id);
                }
                throw $e;
            }

            if (empty($response['paynet-order-id'])) {
                if (in_array((string)($response['type'] ?? ''), ['validation-error', 'error'], true)) {
                    // The gateway refused the request before creating a sale
                    $this->removeMarker($marker_id);
                } else {
                    // An answer that is not a clear refusal: no new sale until it is checked
                    $this->logger->error('The card sale of the order is blocked until it is checked by the store. Order id: ' . $order->id . '; mark id: ' . $marker_id);
                }
            }
        }

        // Logging output
        $this->logger->debug(
            __FUNCTION__ . ' > getOrderLink - OUTPUT: ', [
            'response' => $response
        ]);

        if (isset($response['paynet-order-id']))
            $paynet_order_id = $response['paynet-order-id'];
        if (isset($response['merchant-order-id']))
            $merchant_order_id = $response['merchant-order-id'];

        if (isset($paynet_order_id) && (int)$paynet_order_id > 0) {
            $this->ensureSchema();
            $model = new waModel();
            // Every attempt is kept: the customer may pay in an older tab
            $row = [
                'paynet_order_id' => (int)$paynet_order_id,
                'merchant_order_id' => (int)($merchant_order_id ?? $order->id),
                'redirect_url' => substr(trim((string)($response['redirect-url'] ?? '')), 0, 1024),
                'created' => time(),
            ];
            // The amount and currency of this attempt: an approved status is accepted only for them
            if ($this->getGeneralSettings('payments_amount')) {
                $row['amount'] = $data['amount'];
                $row['currency'] = strtoupper(substr((string)$data['currency'], 0, 3));
            }
            if ($marker_id > 0) {
                // The mark written before the request takes the id of the sale
                $sets = [];
                foreach (array_keys($row) as $column) {
                    $type = in_array($column, ['redirect_url', 'amount', 'currency'], true) ? 's' : 'i';
                    $sets[] = '`' . $column . '` = ' . $type . ':' . $column;
                }
                $row['marker_id'] = $marker_id;
                $sql = 'UPDATE `payneteasy_payments` SET ' . implode(', ', $sets) . ' WHERE `id` = i:marker_id AND `paynet_order_id` IN (0, i:paynet_order_id)';
            } else {
                $columns = [];
                $values = [];
                foreach (array_keys($row) as $column) {
                    $type = in_array($column, ['redirect_url', 'amount', 'currency'], true) ? 's' : 'i';
                    $columns[] = '`' . $column . '`';
                    $values[] = $type . ':' . $column;
                }
                $sql = 'INSERT INTO `payneteasy_payments` (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $values) . ')';
            }
            try {
                $model->exec($sql, $row);
                if ($marker_id > 0 && $model->query(
                    "SELECT `id` FROM `payneteasy_payments` WHERE `id` = i:id AND `paynet_order_id` = i:paynet_order_id",
                    ['id' => $marker_id, 'paynet_order_id' => (int)$paynet_order_id]
                )->fetchField('id') === false) {
                    // The mark is gone (removed by hand): the sale is stored as a new attempt
                    unset($row['marker_id']);
                    $columns = [];
                    $values = [];
                    foreach (array_keys($row) as $column) {
                        $type = in_array($column, ['redirect_url', 'amount', 'currency'], true) ? 's' : 'i';
                        $columns[] = '`' . $column . '`';
                        $values[] = $type . ':' . $column;
                    }
                    $model->exec('INSERT INTO `payneteasy_payments` (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $values) . ')', $row);
                }
            } catch (\Throwable $e) {
                if ($marker_id <= 0) {
                    throw $e;
                }
                // The mark stays: a signed gateway notification brings the id of this sale
                $this->logger->error('The id of the card sale was not stored. Order id: ' . $order->id . '; gateway id: ' . (int)$paynet_order_id);
            }
        }

        return $response;
    }

    
    /**
     * Callback Init Method
     *
     * This method initializes the callback by extracting parameters from the request,
     * and then calls the parent callback method for further processing.
     *
     * @param array $request The request parameters
     *
     * @return array Parent's callback method result
     *
     * @throws waPaymentException If the invoice number is invalid
     */
    protected function callbackInit($request)
    {
        try {
            if (isset($request) && !empty($request)) {

                // redirect_url and the callback URL from the settings carry app_id,
                // merchant_id and type packed into ?params=<base64 json>
                if (isset($request['params']) && is_string($request['params'])) {
                    // the value is not urlencoded, so "+" from base64 arrives as a space
                    $params = json_decode((string)base64_decode(strtr($request['params'], ' ', '+'), true), true);
                    // "type" from our params takes precedence: PaynetEasy callbacks carry their own
                    // "type" field (sale/reversal/chargeback), which must not replace type=webhook.
                    // app_id and merchant_id of the address (used by the payments relay) are kept.
                    if (is_array($params)) {
                        foreach (['app_id', 'merchant_id', 'type'] as $key) {
                            if (!isset($params[$key]) || !is_scalar($params[$key])) {
                                continue;
                            }
                            if ($key === 'type' || !isset($request[$key]) || $request[$key] === '') {
                                $request[$key] = (string)$params[$key];
                            }
                        }
                    }
                }

                $this->app_id = $request['app_id'] ?? '';
                $this->merchant_id = $request['merchant_id'] ?? '';
                $this->request_type = isset($request['type']) && is_scalar($request['type']) ? (string)$request['type'] : '';
                
                $this->setOrderId($request);
            } else {
                throw new waPaymentException($this->_w('Invalid invoice number.'));
            }
            // calling parent's method to continue plugin initialization
            return parent::callbackInit($request);
          
        } catch (\Throwable $e) {
            // Handle exception and log error
            $this->executeErrorScenario(
                $e, 
                null, 
                __FUNCTION__, [
                'Request data' => self::requestLogFields($request)
            ]);
        }
    }
    
    
    /**
     * Sets the order ID for each request type (return/webhook)
     *
     * @param array $request The request parameters
     *
     * @return void
     */
    private function setOrderId(array $request): void
    {
        // PaynetEasy sends the shop order id as client_orderid (merchant_order in some responses).
        // The order status itself is always queried from the gateway, never taken from the request.
        if ($this->request_type === 'return' || $this->request_type === 'webhook') {
            try {
                $this->order_id = self::validateOrderId(
                    $request['client_orderid'] ?? $request['merchant_order'] ?? $request['order_id'] ?? null
                );
            } catch (waPaymentException $e) {
                // An invalid number is answered by callbackHandler() as an unknown order
                $this->order_id = null;
            }
        }
    }


    /**
     * Checks that the order ID has digits only
     *
     * @param mixed $order_id
     *
     * @return string
     *
     * @throws waPaymentException If the order ID is not a positive integer
     */
    private static function validateOrderId($order_id): string
    {
        if (!is_scalar($order_id) || !preg_match('/^[1-9][0-9]{0,18}$/', (string)$order_id)) {
            throw new waPaymentException('Invalid order ID.');
        }
        return (string)$order_id;
    }


    /**
     * Callback Handler Method
     *
     * This method manages the callback process. It retrieves the order data based on the order_id,
     * processes the transaction, and then redirects the customer based on the transaction status.
     *
     * @param array $request The request parameters
     *
     * @throws waPaymentException If the order ID or the order itself is not found
     */
    protected function callbackHandler($request)
    {
        $this->setPayneteasyLogger()
             ->setOption('additionalCommonText', $this->request_type . '-' . rand(1111, 9999));

        // TRUE once the request is known to be a signed gateway notification of the order
        // or a request of its customer
        $classified = false;
        $order_id = 0;
        try {
            // The kind of the request is found before the order is read. A request that is
            // neither a signed gateway notification of the order nor a request of its customer
            // gets the same answer for any order number, without reading or changing anything.
            try {
                $order_id = (int)self::validateOrderId($this->order_id ?? $request['order_id'] ?? null);
            } catch (waPaymentException $e) {
                $order_id = 0;
            }
            $signed = $order_id > 0 && $this->isSignedCallback($request, $order_id);
            if (!$signed && !$this->isOrderOwner($request, $order_id)) {
                return $this->answerOutsider($request);
            }
            $classified = true;

            // The same signed notification is processed at most once in STATUS_WINDOW seconds:
            // a repeat within it is answered so that the gateway sends it again later
            if ($signed && $this->request_type !== 'return'
                && $this->isRepeatedNotification($order_id, (string)$request['control'])) {
                $this->logger->debug(__FUNCTION__ . ' > the same notification within ' . self::STATUS_WINDOW . ' s; Order id: ' . $order_id);
                return $this->answerRetry(self::STATUS_WINDOW);
            }

            $order_model = new shopOrderModel();
            $order_by_id = $order_model->getById($order_id);
            if (empty($order_by_id)) {
                throw new waPaymentException('Order not found.');
            }

            // Only orders placed with this payment plugin may be updated
            $order_params = (new shopOrderParamsModel())->get($order_id);
            if (($order_params['payment_plugin'] ?? null) !== $this->id) {
                throw new waPaymentException('Order is not paid with this payment plugin.');
            }
            // ... and only through the payment method (plugin instance) of the order:
            // its settings and keys are the ones the payment was made with
            if ((string)($order_params['payment_id'] ?? '') !== (string)$this->merchant_id) {
                throw new waPaymentException('Order is not paid with this payment method.');
            }

            $order = waOrder::factory($order_by_id);
            $is_paid = !empty($order_by_id['paid_date']);

            // Customer requests (the customer return signed by the gateway too) make at most one
            // status request per order to the gateway in STATUS_WINDOW seconds: within the window
            // the customer gets the wait page. Signed notifications are not limited by it.
            if ((!$signed || $this->request_type === 'return') && !$this->acquireStatusWindow($order_id)) {
                // A result that is already final in the shop is shown at once, without the gateway
                // (e.g. two returns in the same second): the success or fail page as usual
                $shop_state = $this->isNotificationRequest($request) ? '' : $this->getShopFinalState($order_id, $order_by_id);
                if ($shop_state !== '') {
                    $result = array(
                        'redirect' => $this->getAdapter()->getBackUrl(
                            $shop_state === 'paid' ? waAppPayment::URL_SUCCESS : waAppPayment::URL_FAIL,
                            ['order_id' => $order_id]
                        ),
                    );
                    if ($this->request_type === 'return') {
                        $result['message'] = 'return';
                    }
                    return $result;
                }
                return $this->renderWaitPage(true, $order_id);
            }

            // A signed notification may bring the gateway id of a card sale whose answer was lost;
            // for the customer the gateway is asked for such a sale by the order number
            if ($signed) {
                $this->adoptCallbackAttempt($order_id, $request);
                // A gateway payment that is not an attempt of the order (e.g. the mark of its
                // lost answer was removed meanwhile) is checked with the gateway first
                $late = $this->adoptLateAttempt($order_id, $request);
                if ($late !== null && $this->request_type !== 'return') {
                    if ($late === 'retry') {
                        return $this->answerRetry();
                    }
                    if ($late === 'bad') {
                        return $this->answerBadRequest();
                    }
                    echo 'OK';
                    return array('template' => false);
                }
                if ($late === 'retry') {
                    // The customer waits on a page that asks again
                    return $this->renderWaitPage(true, $order_id);
                }
            } elseif ($this->hasUnknownMark($order_id)) {
                $this->resolveLostSale($order_id);

                // The gateway has no sale of the only attempt of the order: the payment did not happen
                if ($this->getStoredPaynetOrderId($order_id) === null) {
                    return array(
                        'redirect' => $this->getAdapter()->getBackUrl(waAppPayment::URL_FAIL, ['order_id' => $order_id]),
                        'message' => 'return'
                    );
                }
            }

            $status_data = $this->getPaymentStatusData($order_id);

            // The customer is waiting on this request (return from the payment form or a click
            // on the payment page). If the payment is not final yet (3-D Secure, bank processing),
            // ask the gateway again a few times instead of relying on a later server callback.
            $customer_request = $this->request_type === 'return'
                || ($this->request_type !== 'webhook' && !$this->isGatewayCallback($request));
            // Only one request per order may wait for the status at a time (the wait holds a
            // server process), repeated requests get the current status at once.
            if ($customer_request && trim((string)($status_data['status'] ?? '')) === 'processing') {
                $customer_request = $this->acquireStatusWait($order_id);
            }
            for ($attempt = 0;
                 $customer_request && $attempt < self::STATUS_RETRIES
                    && trim((string)($status_data['status'] ?? '')) === 'processing';
                 $attempt++) {
                sleep(self::STATUS_RETRY_DELAY);
                // Each status request of the wait takes the window of the order again
                if (!$this->acquireStatusWindow($order_id)) {
                    break;
                }
                $status_data = $this->getPaymentStatusData($order_id);
            }

            // The customer return and the server callback come almost together: the order
            // is updated by one request at a time, with its paid state read under the lock.
            $order_lock = $this->lockOrder($order_id);
            try {
                $order_by_id = $order_model->getById($order_id);
                $is_paid = !empty($order_by_id['paid_date']);
                $transaction_data = $this->changeStatus($status_data, $request, waOrder::factory($order_by_id), $is_paid);
            } finally {
                $this->unlockOrder($order_lock);
            }

            try {
                $this->forgetStaleCardData();
            } catch (\Exception $e) {
                $this->logger->error(__FUNCTION__ . ' > cannot remove stale card data: ' . $e->getMessage());
            }

            // The payment is not final yet (or cannot be checked now): the customer gets
            // a page that checks again, not the success page of a paid order
            // The customer return carries the gateway fields too: it is never a callback here
            $is_callback = $this->request_type !== 'return'
                && ($this->request_type === 'webhook' || $this->isGatewayCallback($request));
            $mismatch = trim((string)($status_data['status'] ?? '')) === self::STATUS_AMOUNT_MISMATCH;
            // An approved refund instead of a sale is a final answer that leaves the order as it is
            $reversed = trim((string)($status_data['status'] ?? '')) === 'reversed';
            $final = $mismatch || $reversed || in_array($transaction_data['state'] ?? null, [self::STATE_CAPTURED, self::STATE_AUTH, self::STATE_DECLINED, self::STATE_CANCELED, self::STATE_REFUNDED], true);
            // A payment for another amount is not a success: the merchant checks it
            $failed = $mismatch || $reversed || in_array($transaction_data['state'] ?? null, [self::STATE_DECLINED, self::STATE_CANCELED], true);
            if (!$is_callback && !$final && !$is_paid && empty($order_by_id['paid_date'])) {
                // The shop failed to record the approved payment: no automatic refresh, each
                // new attempt may repeat side effects of the shop (e.g. affiliate bonuses);
                // the gateway notification records it again
                return $this->renderWaitPage(empty($transaction_data['payneteasy_not_recorded']), $order_id);
            }

            if ($this->request_type === 'return') {
                if ($failed) {
                    $url = $this->getAdapter()->getBackUrl(waAppPayment::URL_FAIL, $transaction_data);
                } else {
                    $url = $this->getAdapter()->getBackUrl(waAppPayment::URL_SUCCESS, $transaction_data);
                }
                return array(
                    'redirect' => $url,
                    'message' => 'return'
                );
                wa()->getResponse()->redirect($url);
            } elseif ($this->request_type === 'webhook' || $this->isGatewayCallback($request)) {
                // Server-to-server callback from PaynetEasy: answer 200 "OK", not a redirect.
                // The gateway stops sending it only after HTTP 200: a payment without a final
                // status here yet is answered so that the notification comes again.
                // An empty 'template' makes the payments relay exit after the output.
                // The answer depends on the own status of the notified attempt only: other
                // attempts that cannot be checked are left to the merchant with a note
                if ($this->isSignedCallback($request, $order_id)) {
                    // Recording the approval failed, or the notified attempt of a paid order
                    // could not be checked as an extra payment
                    if (!empty($transaction_data['payneteasy_not_recorded']) || !empty($transaction_data['payneteasy_unchecked'])) {
                        return $this->answerRetry();
                    }
                    $paid_now = $is_paid || ($transaction_data['state'] ?? null) === self::STATE_CAPTURED;
                    if (!$paid_now && !in_array($this->getNotifiedStatus($order_id, $request), ['approved', 'declined', 'filtered', 'error', 'reversed'], true)) {
                        return $this->answerRetry();
                    }
                }
                echo 'OK';
                return array('template' => false);
            }
            if ($failed) {
                $url = $this->getAdapter()->getBackUrl(waAppPayment::URL_FAIL, $transaction_data);
            } else {
                $url = $this->getAdapter()->getBackUrl(waAppPayment::URL_SUCCESS, $transaction_data);
            }
            return array(
                'redirect' => $url,
            );
            wa()->getResponse()->redirect($url);
        } catch (waPaymentException $e) {
            // Only after the request is classified (an invalid number is answered above as
            // any other outsider request): an unknown order, an order of another payment
            // method; nothing to update. The request is answered without a server error.
            $this->logger->error(sprintf(
                __FUNCTION__ . ' > %s; Order id: %s',
                $e->getMessage(),
                is_scalar($this->order_id ?? null) ? $this->order_id : ''
            ));
            // The customer return carries the gateway fields too: the customer goes to the shop
            if ($this->request_type !== 'return'
                && ($this->request_type === 'webhook' || $this->isGatewayCallback((array)$request))) {
                wa()->getResponse()->setStatus(404);
                wa()->getResponse()->sendHeaders();
                echo 'Order not found';
                return array('template' => false);
            }
            return array(
                'redirect' => wa()->getRouteUrl('shop/frontend', array(), true),
            );
        } catch (\Throwable $e) {
            if (!$classified) {
                return $this->answerOutsider((array)$request);
            }
            // The customer return carries the gateway fields too: the customer waits for the
            // result on a page that asks again (the result may be a payment)
            if ($this->request_type === 'return') {
                $this->setPayneteasyLogger();
                $this->logger->error(sprintf(
                    __FUNCTION__ . ' > customer return not processed: %s; Order id: %s',
                    $e->getMessage(),
                    is_scalar($this->order_id ?? null) ? $this->order_id : ''
                ));
                return $this->renderWaitPage(true, $order_id);
            }
            // A gateway notification that could not be handled (the gateway or the database
            // failed): answered so that the gateway sends it again, not left to the relay
            // The order id as the handler read it (the relay may not have set it)
            $signed_order = $this->order_id ?? ((array)$request)['order_id'] ?? null;
            if (($this->request_type === 'webhook' || $this->isGatewayCallback((array)$request))
                && is_scalar($signed_order) && ctype_digit((string)$signed_order)
                && $this->isSignedCallback((array)$request, (int)$signed_order)) {
                $this->setPayneteasyLogger();
                $this->logger->error(sprintf(
                    __FUNCTION__ . ' > notification not processed, the gateway repeats it: %s; Order id: %s',
                    $e->getMessage(),
                    is_scalar($this->order_id ?? null) ? $this->order_id : ''
                ));
                return $this->answerRetry();
            }
            // Handle exception and log error
            $this->executeErrorScenario(
                $e, 
                $this->order_id??$request['order_id'],
                __FUNCTION__, [
                'Request data' => self::requestLogFields($request)
            ]);
        }
    }


    /**
     * Answer to a gateway notification that has to come again (HTTP 503)
     *
     * @param int $retry_after Seconds for the Retry-After header
     *
     * @return array
     */
    private function answerRetry(int $retry_after = 60): array
    {
        wa()->getResponse()->setStatus(503);
        wa()->getResponse()->addHeader('Retry-After', (string)$retry_after);
        wa()->getResponse()->sendHeaders();
        echo 'retry';
        return array('template' => false);
    }


    /**
     * Answer to a gateway notification about a payment that is not an attempt of the order (HTTP 400)
     *
     * @return array
     */
    private function answerBadRequest(): array
    {
        wa()->getResponse()->setStatus(400);
        wa()->getResponse()->sendHeaders();
        echo 'Bad request';
        return array('template' => false);
    }
    
    
    /**
     * Takes the exclusive lock of the order, waiting for another request to finish.
     *
     * @param int $order_id Order ID.
     *
     * @return resource|null The lock handle, or null when the lock file cannot be used.
     */
    private function lockOrder(int $order_id)
    {
        try {
            $dir = wa()->getTempPath('payneteasy', 'shop');
            waFiles::create($dir, true);
            $handle = @fopen($dir . '/order-lock-' . $order_id, 'c');
            if ($handle && flock($handle, LOCK_EX)) {
                return $handle;
            }
            if ($handle) {
                fclose($handle);
            }
        } catch (\Throwable $e) {
            // Without the lock the order is updated as before
        }
        return null;
    }


    /**
     * Releases the lock taken by lockOrder().
     *
     * @param resource|null $handle
     *
     * @return void
     */
    private function unlockOrder($handle): void
    {
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }


    /**
     * Allows a request to wait for the final payment status of the order.
     *
     * Waiting means several status requests to the gateway and a server process held
     * for them. One request per order may wait within STATUS_WAIT_INTERVAL seconds; the
     * others answer with the current status. Each status request of the wait also takes
     * the window of acquireStatusWindow().
     *
     * @param int $order_id Order ID.
     *
     * @return bool TRUE if this request may wait.
     */
    private function acquireStatusWait(int $order_id): bool
    {
        try {
            $dir = wa()->getTempPath('payneteasy', 'shop');
            waFiles::create($dir, true);
            $handle = @fopen($dir . '/status-wait-' . $order_id, 'c+');
            if (!$handle) {
                return false;
            }
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                fclose($handle);
                return false;
            }
            $last = (int) stream_get_contents($handle);
            $allowed = time() - $last >= self::STATUS_WAIT_INTERVAL;
            if ($allowed) {
                ftruncate($handle, 0);
                rewind($handle);
                fwrite($handle, (string) time());
                fflush($handle);
            }
            flock($handle, LOCK_UN);
            fclose($handle);
            return $allowed;
        } catch (\Throwable $e) {
            return false;
        }
    }


    /**
     * Gets the payment data and changes the order status
     *
     * @param array $status_data Payment status data.
     * @param bool $is_paid       The order is already paid.
     *
     * @return array
     */
    private function changeStatus(
        array $status_data, 
        array $request, 
        $order,
        bool $is_paid = false
    ): array {
        $transaction_data = $this->formalizeData($status_data);
        $transaction_data['order_id'] = $order->id;

        $available_statuses = [
            'approved' => [
                'method' => self::CALLBACK_PAYMENT,
                'state' => self::STATE_CAPTURED,
                'type' => self::OPERATION_AUTH_CAPTURE
            ],
            'refunded' => [
                'method' => self::CALLBACK_REFUND,
                'state' => self::STATE_REFUNDED,
                'type' => self::OPERATION_REFUND
            ],
            'declined' => [
                'method' => self::CALLBACK_DECLINE,
                'state' => self::STATE_DECLINED,
                'type' => self::OPERATION_CANCEL
            ],
            'error' => [
                'method' => self::CALLBACK_DECLINE,
                'state' => self::STATE_DECLINED,
                'type' => self::OPERATION_CANCEL
            ],
            'filtered' => [
                'method' => self::CALLBACK_DECLINE,
                'state' => self::STATE_DECLINED,
                'type' => self::OPERATION_CANCEL
            ],
        ];
            
        // 'processing' (customer still paying), unknown or absent status: leave the order unchanged
        $payment_status = trim((string)($status_data['status'] ?? ''));
        $order_status = $available_statuses[$payment_status] ?? [];

        // A paid order is never paid again: another approved payment of it gets a merchant note
        if ($is_paid && !$this->noteExtraApproval((int)$order->id, $status_data, $request)) {
            $transaction_data['payneteasy_unchecked'] = true;
        }

        if (empty($order_status)) {
            $this->logger->debug(sprintf(
                __FUNCTION__ . ' > getOrderInfo. Payment not final, order unchanged. Status: %s; Order ID: %s', 
                $payment_status,
                $order->id
            ));
            return $transaction_data;
        }

        // Never downgrade an already paid order (only a refund may follow a payment)
        if ($is_paid && $order_status['state'] !== self::STATE_REFUNDED) {
            $this->logger->debug(sprintf(
                __FUNCTION__ . ' > getOrderInfo. Order already paid, order unchanged. Status: %s; Order ID: %s', 
                $payment_status,
                $order->id
            ));
            return $transaction_data;
        }

        // The order is built from the order row, which has no params: the transaction of the
        // order is read from the order params
        $current_transaction_id = (new shopOrderParamsModel())->getOne((int)$order->id, 'payment_transaction_id');
        $current_order_status = $current_transaction_id ? self::getTransaction($current_transaction_id) : null;
        // An order without a transaction yet has no current state and type
        $current_state = is_array($current_order_status) ? ($current_order_status['state'] ?? null) : null;
        $current_type = is_array($current_order_status) ? ($current_order_status['type'] ?? null) : null;
        $current_native_id = is_array($current_order_status) ? (string)($current_order_status['native_id'] ?? '') : '';
        $app_payment_method = $order_status['method'];
        $transaction_data['state'] = $order_status['state'];
        $transaction_data['type'] = $order_status['type'];

        // The shop stores the transaction in the order together with the paid date: a failed
        // recording leaves no captured transaction, so the next request applies it again.
        // A refund or a deletion in the backend clears the paid date and keeps the transaction:
        // such an order is not paid again. Another sale of the gateway is a new payment.
        if (
            ($current_state !== $transaction_data['state'] &&
            $current_type !== $transaction_data['type'])
            || ($current_native_id !== '' && $current_native_id !== (string)($transaction_data['native_id'] ?? ''))
        ) {
            // A repeated return or callback for the same gateway transaction reuses its record
            $known = self::getTransactionsByFields([
                'plugin'    => $this->id,
                'order_id'  => $order->id,
                'native_id' => $transaction_data['native_id'],
                'state'     => $transaction_data['state'],
                'type'      => $transaction_data['type'],
            ]);
            if ($known) {
                $transaction_data['id'] = (int)key($known);
            } else {
                $transaction_data = $this->saveTransaction($transaction_data, $request);
            }
            $result = $this->execAppCallback($app_payment_method, $transaction_data);

            // The reused record keeps the error of an earlier refusal: clear it once the shop accepts
            if ($known && is_array($result) && empty($result['error']) && !empty(reset($known)['error'])) {
                (new waTransactionModel())->updateById($transaction_data['id'], ['error' => null]);
            }

            // The application refused the payment (e.g. the amount does not match the order):
            // the order is not paid, the customer must not see the success page.
            if ($order_status['state'] === self::STATE_CAPTURED && is_array($result) && array_key_exists('code', $result)) {
                // The shop failed while recording the payment: Webasyst turns an exception of
                // the handler into 'error' with 'code' (the message may be empty), its own
                // refusals have no 'code'.
                // The payment is not refused, it is not recorded yet: not a final state, so
                // a signed notification comes again and the customer waits for the result.
                // Known risk (accepted): the 'pay' action of Shop-Script credits the affiliate
                // bonus before it writes the paid date, so a failure between the two credits
                // the bonus again on every repeated notification.
                $this->logger->error(sprintf(
                    __FUNCTION__ . ' > the shop could not record the approved payment: %s; Order ID: %s',
                    is_scalar($result['error']) ? $result['error'] : 'error',
                    $order->id
                ));
            }
            // A step after the paid date (e.g. a notification) may fail too: the order is paid then
            if ($order_status['state'] === self::STATE_CAPTURED && is_array($result) && array_key_exists('code', $result)
                && !empty(((new shopOrderModel())->getById((int)$order->id))['paid_date'])) {
                // The link to the transaction is written after the paid date and may be missing:
                // without it a refund in the backend could be paid again by this sale
                try {
                    if (!empty($transaction_data['id'])) {
                        (new shopOrderParamsModel())->setOne((int)$order->id, 'payment_transaction_id', (int)$transaction_data['id']);
                    }
                } catch (\Throwable $e) {
                    $this->logger->error(sprintf(
                        __FUNCTION__ . ' > the transaction of the paid order is not linked: %s; Order ID: %s',
                        $e->getMessage(),
                        $order->id
                    ));
                }
                $transaction_data['state'] = self::STATE_CAPTURED;
            } elseif ($order_status['state'] === self::STATE_CAPTURED && is_array($result) && array_key_exists('code', $result)) {
                $this->addOrderNote(
                    (int)$order->id,
                    'PaynetEasy: the payment is approved, but the shop could not record it. The module records it again on the next notification or status check; if the order stays unpaid, check the payment in the PaynetEasy merchant interface.'
                );
                $transaction_data['state'] = null;
                $transaction_data['payneteasy_not_recorded'] = true;
            } elseif ($order_status['state'] === self::STATE_CAPTURED && is_array($result) && !empty($result['error'])) {
                $this->logger->error(sprintf(
                    __FUNCTION__ . ' > the shop did not accept the payment: %s; Order ID: %s',
                    is_scalar($result['error']) ? $result['error'] : 'error',
                    $order->id
                ));
                $transaction_data['state'] = self::STATE_DECLINED;
            }
        }

        // The order has just been paid by this request (possibly with another attempt than the
        // notified one): an approval of the notified attempt is an extra payment
        if (!$is_paid && $order_status['state'] === self::STATE_CAPTURED
            && !empty(((new shopOrderModel())->getById((int)$order->id))['paid_date'])
            && !$this->noteExtraApproval((int)$order->id, $status_data, $request)) {
            $transaction_data['payneteasy_unchecked'] = true;
        }
        
        return $transaction_data;
    }
    
    
    /**
     * Gets the URL of the payment result page
     *
     * @param array $transaction_data Transaction data.
     *
     * @return string
     */
    private function getFinalRedirectUrl(array $transaction_data): string
    {
        switch ($transaction_data['state']) {
          case self::STATE_CAPTURED:
          case self::STATE_AUTH:
              $url = $this->getAdapter()->getBackUrl(waAppPayment::URL_SUCCESS, $transaction_data);
              break;
          default:
              $url = $this->getAdapter()->getBackUrl(waAppPayment::URL_FAIL, $transaction_data);
              break;
        }
        return $url;
    }
    
    
    /**
     * Gets the order status from the Paynet API.
     *
     * @return array Payment status data.
     */
    private function getPaymentStatusData($order_id): array
    {
        $this->setPayneteasyLogger();

        $order_id = (int)$order_id;
        $this->ensureSchema();
        $model = new waModel();
        // All attempts of the order, newest first: an approved attempt wins,
        // then a processing one, otherwise the latest attempt
        $sql = $this->getGeneralSettings('payments_amount')
            ? "SELECT paynet_order_id, amount, currency FROM `payneteasy_payments` WHERE merchant_order_id = i:order_id ORDER BY id DESC LIMIT 20"
            : "SELECT paynet_order_id FROM `payneteasy_payments` WHERE merchant_order_id = i:order_id ORDER BY id DESC LIMIT 20";
        $attempts = $model->query($sql, ['order_id' => $order_id])->fetchAll();
        if (!isset($attempts[0]['paynet_order_id'])) {
            throw new waPaymentException('PaynetEasy payment not found for order.');
        }

        $latest = null;
        $processing = null;
        $reversed = null;
        $unusable = false;
        $this->attempt_statuses = [];

        foreach ($attempts as $row) {
            // A card sale without an answer: there is no gateway id to ask about
            if ((string)$row['paynet_order_id'] === '0') {
                $unusable = true;
                continue;
            }

            $response = $this->readAttempt($order_id, (string)$row['paynet_order_id']);
            $this->attempt_statuses[(string)$row['paynet_order_id']] = $response === null ? null : (string)$response['status'];
            if ($response === null) {
                // This attempt cannot be judged now: the order is left as it is (an older
                // declined attempt must not decide). With several attempts the merchant gets a
                // note; a single attempt is handled as before (no note)
                $unusable = true;
                if (count($attempts) > 1) {
                    $this->addOrderNote($order_id, 'PaynetEasy: the status of the payment ' . (string)$row['paynet_order_id'] . ' of the order could not be checked. The order was not changed by it: check the payment in the PaynetEasy merchant interface.');
                }
                continue;
            }

            $status = (string)$response['status'];
            if ($status === 'approved') {
                if (!$this->isAttemptAmount($row, $response) || !$this->isOrderAmount($order_id, $response)) {
                    // Approved for another amount or currency: the money is taken, so the order
                    // is neither marked paid nor declined by an older attempt, and no new sale
                    // is started. The merchant checks the payment.
                    $this->logger->error(sprintf(
                        __FUNCTION__ . ' > approved amount or currency differs from the attempt; Order id: %s',
                        $order_id
                    ));
                    return ['status' => self::STATUS_AMOUNT_MISMATCH] + $response;
                }
                return $response;
            }
            if ($status === 'reversed' && $reversed === null) {
                $reversed = $response;
            }
            if ($status === 'processing' && $processing === null) {
                $processing = $response;
            }
            if ($latest === null) {
                $latest = $response;
            }
        }

        // A sale still in progress decides (the order waits for it, no new sale starts);
        // otherwise the money returned for an attempt is not hidden by a newer refused attempt
        if ($processing !== null) {
            return $processing;
        }
        if ($reversed !== null) {
            return $reversed;
        }
        if ($unusable || $latest === null) {
            return ['status' => self::STATUS_UNKNOWN];
        }
        return $latest;
    }

    /**
     * The gateway status of one attempt of the order, asked by its gateway id.
     * A refund or chargeback as the last operation of the payment is reported as 'reversed'.
     *
     * @param int    $order_id
     * @param string $paynet_order_id
     *
     * @return array|null The status answer, NULL when it could not be read or does not name
     *                    this order and this attempt
     */
    private function readAttempt(int $order_id, string $paynet_order_id): ?array
    {
        $data = [
            'login' => $this->login,
            'client_orderid' => (string)$order_id,
            'orderid' => $paynet_order_id,
        ];
        $data['control'] = $this->signStatusRequest($data, $this->login, $this->control_key);

        try {
            $response = $this->getPaynetApi()->status(
                $data,
                $this->payment_method,
                $this->sandbox,
                $this->sandbox ? $this->sandbox_url : $this->live_url,
                $this->endpoint_id
            );
        } catch (\Throwable $e) {
            $this->logger->error(__FUNCTION__ . ' > the status was not read (' . get_class($e) . ', code ' . $e->getCode() . '); Order id: ' . $order_id . '; gateway id: ' . $paynet_order_id);
            return null;
        }

        // Logging output
        $this->logger->debug(
            __FUNCTION__ . ' > status - OUTPUT: ', [
            'paynet_order_id' => $paynet_order_id,
            'response' => $response
        ]);

        // The gateway answers for any transaction id: use only answers that name this
        // order and this attempt (an answer without them is not used)
        if (!is_array($response)
            || trim((string)($response['merchant-order-id'] ?? '')) !== (string)$order_id
            || trim((string)($response['paynet-order-id'] ?? '')) !== $paynet_order_id) {
            return null;
        }

        $response['status'] = trim((string)($response['status'] ?? ''));
        // Without a request serial number the gateway answers with the last operation of the
        // payment: a refund or chargeback is not the sale, whatever its own status (an approved
        // one is not a paid sale, a declined one is not a declined sale)
        $type = strtolower(trim((string)($response['transaction-type'] ?? '')));
        if ($type !== '' && $type !== 'sale') {
            $response['status'] = 'reversed';
        }
        return $response;
    }

    /**
     * The own status of the attempt named by a signed notification: the one read by the last
     * getPaymentStatusData() call, otherwise read now. NULL when it cannot be read.
     *
     * @param int   $order_id
     * @param array $request
     *
     * @return string|null
     */
    private function getNotifiedStatus(int $order_id, array $request): ?string
    {
        $paynet_order_id = isset($request['orderid']) && is_scalar($request['orderid']) ? trim((string)$request['orderid']) : '';
        if ($paynet_order_id === '') {
            return null;
        }
        if (array_key_exists($paynet_order_id, $this->attempt_statuses)) {
            return $this->attempt_statuses[$paynet_order_id];
        }
        $response = $this->readAttempt($order_id, $paynet_order_id);
        return $response === null ? null : (string)$response['status'];
    }

    /**
     * TRUE for a gateway notification of the order signed with the merchant key:
     * sha1(status + orderid + client_orderid + key).
     */
    private function isSignedCallback(array $request, int $order_id): bool
    {
        $field = function (string $name) use ($request): string {
            return isset($request[$name]) && is_scalar($request[$name]) ? trim((string)$request[$name]) : '';
        };
        $key = (string)$this->control_key;

        return $key !== '' && $field('status') !== '' && $field('orderid') !== ''
            && $field('client_orderid') === (string)$order_id
            && hash_equals(sha1($field('status') . $field('orderid') . $field('client_orderid') . $key), strtolower($field('control')));
    }

    /**
     * A card sale of the order without an answer (a mark without a gateway id): the gateway is
     * asked for the sale by the order number (a status request without the gateway id).
     * - A sale of this order that the order does not know yet, of the order amount and currency,
     *   created around the time of the mark, gets the mark; its result is applied as usual.
     * - When the gateway has no other sale of the order and the mark is at least 30 minutes old,
     *   the marks are removed: the order may be paid again.
     * - Any other answer (several sales with this number, no answer) leaves the mark.
     * The merchant gets a note in the order history.
     */
    private function resolveLostSale(int $order_id): void
    {
        $lock = $this->lockOrder($order_id);
        try {
            $model = new waModel();
            $mark = $model->query(
                "SELECT id, created FROM `payneteasy_payments` WHERE merchant_order_id = i:order_id AND paynet_order_id = 0 ORDER BY id DESC LIMIT 1",
                ['order_id' => $order_id]
            )->fetchAssoc();
            if (!$mark) {
                return;
            }

            // A mark of an earlier version has no time (0). At its first lookup it gets the time of that
            // lookup, stored minus 10^9 seconds so that it stays known as an old mark: the time of its
            // lost request is not known, so no sale is attached to it, and the 30 minutes run from the
            // first lookup. A real time is always above 10^9 (2001).
            $since = (int)$mark['created'];
            $legacy = $since < 1000000000;
            if ($since <= 0) {
                $since = time();
                $model->exec("UPDATE `payneteasy_payments` SET `created` = i:created WHERE id = i:id", ['created' => $since - 1000000000, 'id' => (int)$mark['id']]);
            } elseif ($legacy) {
                $since += 1000000000;
            }

            $data = ['login' => $this->login, 'client_orderid' => (string)$order_id];
            $data['control'] = sha1($this->login . $order_id . $this->control_key);
            try {
                $response = $this->getPaynetApi()->status(
                    $data,
                    $this->payment_method,
                    $this->sandbox,
                    $this->sandbox ? $this->sandbox_url : $this->live_url,
                    $this->endpoint_id
                );
            } catch (\Throwable $e) {
                $this->logger->error(__FUNCTION__ . ' > the sale was not looked up (' . get_class($e) . '); Order id: ' . $order_id);
                return;
            }

            $field = function (string $name) use ($response): string {
                return isset($response[$name]) && is_scalar($response[$name]) ? trim((string)$response[$name]) : '';
            };
            if ($field('merchant-order-id') !== (string)$order_id) {
                return;
            }

            $paynet_order_id = $field('paynet-order-id');
            $known = preg_match('/^[1-9][0-9]{0,18}$/', $paynet_order_id) && (bool)$model->query(
                "SELECT id FROM `payneteasy_payments` WHERE merchant_order_id = i:order_id AND paynet_order_id = s:paynet_order_id LIMIT 1",
                ['order_id' => $order_id, 'paynet_order_id' => $paynet_order_id]
            )->fetchField('id');

            if (preg_match('/^[1-9][0-9]{0,18}$/', $paynet_order_id) && !$known) {
                // The same order number may belong to another shop on the endpoint or to an old
                // database: only the sale of the amount and currency of this order, created around
                // the time of its mark, is taken (the gateway gives the time with its zone)
                $created = strtotime($field('transaction-date'));
                if ($legacy || strtolower($field('transaction-type')) !== 'sale' || !$this->isOrderAmount($order_id, $response)
                    || !$created || $created < $since - 600 || $created > $since + 3600) {
                    $this->addOrderNote($order_id, 'PaynetEasy: the payment ' . $paynet_order_id . ' with the number of this order was found in the gateway, but it is not the sale of the request of this order (operation, amount, currency or time). It was not attached: check the payments in the PaynetEasy merchant interface.');
                    return;
                }

                $model->exec(
                    "UPDATE `payneteasy_payments` SET `paynet_order_id` = s:paynet_order_id WHERE id = i:id AND paynet_order_id = 0",
                    ['paynet_order_id' => $paynet_order_id, 'id' => (int)$mark['id']]
                );
                $this->addOrderNote($order_id, 'PaynetEasy: the card payment ' . $paynet_order_id . ' of this order, whose request got no answer, was found in the gateway and attached to the order.');
                return;
            }

            // The only sale of this number is an attempt the order knows (several sales are
            // answered without an id), or the gateway has no sale of the order
            $none = $known || ($field('status') === 'error' && $field('error-message') === 'ORDER_NOT_FOUND');
            if (!$none) {
                $this->logger->error(__FUNCTION__ . ' > the sale was not found by the order number: '
                    . preg_replace('/[^A-Za-z0-9_ .:-]/', '', substr($field('status') . ' ' . $field('error-message'), 0, 120)) . '; Order id: ' . $order_id);
                return;
            }
            if (time() - $since < 1800) {
                return;
            }

            // The checked mark and older ones: a mark written meanwhile stays
            $model->exec(
                "DELETE FROM `payneteasy_payments` WHERE merchant_order_id = i:order_id AND paynet_order_id = 0 AND id <= i:id",
                ['order_id' => $order_id, 'id' => (int)$mark['id']]
            );
            $this->addOrderNote($order_id, 'PaynetEasy: the card payment request of this order got no answer, and the gateway has no payment of it. The order can be paid again.');
        } catch (\Throwable $e) {
            $this->logger->error(__FUNCTION__ . ' > ' . get_class($e) . '; Order id: ' . $order_id);
        } finally {
            $this->unlockOrder($lock);
        }
    }

    /**
     * Takes the gateway id from a signed gateway notification for a card sale of the
     * order whose answer was lost, after a status request confirms it belongs to the order.
     */
    private function adoptCallbackAttempt(int $order_id, array $request): void
    {
        $paynet_order_id = isset($request['orderid']) && is_scalar($request['orderid']) ? trim((string)$request['orderid']) : '';
        if (!preg_match('/^[1-9][0-9]{0,18}$/', $paynet_order_id) || !$this->isSignedCallback($request, $order_id)
            || $this->getStoredPaynetOrderId($order_id) !== 0) {
            return;
        }

        $data = ['login' => $this->login, 'client_orderid' => (string)$order_id, 'orderid' => $paynet_order_id];
        $data['control'] = $this->signStatusRequest($data, $this->login, $this->control_key);
        $response = $this->getPaynetApi()->status(
            $data,
            $this->payment_method,
            $this->sandbox,
            $this->sandbox ? $this->sandbox_url : $this->live_url,
            $this->endpoint_id
        );
        if (trim((string)($response['merchant-order-id'] ?? '')) === (string)$order_id
            && trim((string)($response['paynet-order-id'] ?? '')) === $paynet_order_id) {
            (new waModel())->exec(
                "UPDATE `payneteasy_payments` SET `paynet_order_id` = s:paynet_order_id WHERE merchant_order_id = i:merchant_order_id AND paynet_order_id = 0",
                ['paynet_order_id' => $paynet_order_id, 'merchant_order_id' => $order_id]
            );
        }
    }

    /**
     * A signed gateway notification about a payment that is not an attempt of the order (for
     * example a card sale whose mark was removed before its notification came). The gateway is
     * asked for that payment by its id:
     * - a sale of this order that is approved or in progress becomes an attempt of the order and
     *   is handled as usual (an approval for the order amount pays an unpaid order, another
     *   approval of a paid order gets a note);
     * - a refused sale changes nothing;
     * - a refund or chargeback of it is left to the merchant with a note;
     * - a payment of another order is not an attempt of this one.
     * A failed status request is thrown: the notification is answered so that it comes again.
     *
     * @param int   $order_id
     * @param array $request
     *
     * @return string|null NULL to go on with the usual handling, otherwise the answer:
     *                     'ok' (processed), 'bad' (not an attempt of the order), 'retry' (comes again)
     */
    private function adoptLateAttempt(int $order_id, array $request): ?string
    {
        $paynet_order_id = isset($request['orderid']) && is_scalar($request['orderid']) ? trim((string)$request['orderid']) : '';
        if (!preg_match('/^[1-9][0-9]{0,18}$/', $paynet_order_id)) {
            return 'bad';
        }
        if ($this->isOrderAttempt($order_id, $paynet_order_id)) {
            return null;
        }

        $data = ['login' => $this->login, 'client_orderid' => (string)$order_id, 'orderid' => $paynet_order_id];
        $data['control'] = $this->signStatusRequest($data, $this->login, $this->control_key);
        $response = $this->getPaynetApi()->status(
            $data,
            $this->payment_method,
            $this->sandbox,
            $this->sandbox ? $this->sandbox_url : $this->live_url,
            $this->endpoint_id
        );
        $field = function (string $name) use ($response): string {
            return is_array($response) && isset($response[$name]) && is_scalar($response[$name]) ? trim((string)$response[$name]) : '';
        };

        $answer_order = $field('merchant-order-id');
        $answer_id = $field('paynet-order-id');
        if (($answer_order !== '' && $answer_order !== (string)$order_id)
            || ($answer_id !== '' && $answer_id !== $paynet_order_id)
            || ($answer_order === '' && $field('status') === 'error' && $field('error-message') === 'ORDER_NOT_FOUND')) {
            $this->logger->error(__FUNCTION__ . ' > the notified payment is not a payment of the order; Order id: ' . $order_id . '; gateway id: ' . $paynet_order_id);
            return 'bad';
        }
        if ($answer_order === '' || $answer_id === '') {
            // An answer without the ids: the payment could not be checked now
            $this->logger->error(__FUNCTION__ . ' > the notified payment could not be checked; Order id: ' . $order_id . '; gateway id: ' . $paynet_order_id);
            return 'retry';
        }

        $status = $field('status');
        $type = strtolower($field('transaction-type'));

        // The notified payment may have become an attempt meanwhile (its sale request was still
        // being stored): the check and the new attempt are made under the lock of the order
        $lock = $this->lockOrder($order_id);
        if ($lock === null) {
            $this->logger->error(__FUNCTION__ . ' > the order lock was not taken; Order id: ' . $order_id);
            return 'retry';
        }
        try {
            if ($this->isOrderAttempt($order_id, $paynet_order_id)) {
                return null;
            }
            if ($type !== '' && $type !== 'sale') {
                $this->addOrderNote($order_id, 'PaynetEasy: the gateway reported the payment ' . $paynet_order_id . ' of this order, which the order does not know; its last operation is a refund or a chargeback (status: ' . preg_replace('/[^a-z_]/', '', strtolower($status)) . '). The order was not changed: check the payment in the PaynetEasy merchant interface.');
                return 'ok';
            }
            if (in_array($status, ['declined', 'filtered', 'error'], true)) {
                // A refused sale the order does not know: nothing to change
                return 'ok';
            }
            if ($status !== 'approved' && $status !== 'processing') {
                return 'retry';
            }

            $this->ensureSchema();
            (new waModel())->exec(
                "INSERT INTO `payneteasy_payments` (`paynet_order_id`, `merchant_order_id`, `created`) VALUES (s:paynet_order_id, i:merchant_order_id, i:created)",
                ['paynet_order_id' => $paynet_order_id, 'merchant_order_id' => $order_id, 'created' => time()]
            );
            $this->addOrderNote($order_id, 'PaynetEasy: the gateway reported the payment ' . $paynet_order_id . ' of this order, which was not among the payment attempts of the order (its request may have got no answer). It was added to the order and is handled as usual.');
            return null;
        } finally {
            $this->unlockOrder($lock);
        }
    }

    /**
     * TRUE if the gateway payment is a stored attempt of the order.
     */
    private function isOrderAttempt(int $order_id, string $paynet_order_id): bool
    {
        $this->ensureSchema();
        return (bool)(new waModel())->query(
            "SELECT id FROM `payneteasy_payments` WHERE merchant_order_id = i:order_id AND paynet_order_id = s:paynet_order_id LIMIT 1",
            ['order_id' => $order_id, 'paynet_order_id' => $paynet_order_id]
        )->fetchField('id');
    }

    /**
     * A paid order and an approved payment of the gateway that did not pay it: the money of
     * that payment is extra. The order is not changed; the merchant gets one note per payment id.
     * The approval comes from the status of the attempts of the order or, for a signed
     * notification about another attempt that reports an approval, from a status request
     * for that attempt.
     * Orders of old versions kept the shop order number instead of the gateway id in the
     * transaction: when a payment of the order is not a known attempt, the paying payment is
     * not known and no note is written.
     *
     * @param int   $order_id
     * @param array $status_data Status of the attempts of the order (getPaymentStatusData())
     * @param array $request     The request being handled (empty for the payment page)
     *
     * @return bool FALSE when the status of the notified attempt could not be read
     */
    private function noteExtraApproval(int $order_id, array $status_data, array $request): bool
    {
        // The payments that paid the order: its captured transactions of this plugin
        $paid_ids = [];
        try {
            $current_transaction_id = (new shopOrderParamsModel())->getOne($order_id, 'payment_transaction_id');
            $current = $current_transaction_id ? self::getTransaction($current_transaction_id) : null;
            if (is_array($current) && ($current['plugin'] ?? '') === $this->id && (string)($current['native_id'] ?? '') !== '') {
                $paid_ids[] = (string)$current['native_id'];
            }
            $fields = ['plugin' => $this->id, 'order_id' => $order_id, 'state' => self::STATE_CAPTURED];
            if ((string)$this->app_id !== '') {
                $fields['app_id'] = (string)$this->app_id;
            }
            foreach (self::getTransactionsByFields($fields) as $transaction) {
                if ((string)($transaction['native_id'] ?? '') !== '') {
                    $paid_ids[] = (string)$transaction['native_id'];
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error(__FUNCTION__ . ' > the payments of the order were not read (' . get_class($e) . ', code ' . $e->getCode() . '); Order id: ' . $order_id);
            return true;
        }
        $paid_ids = array_values(array_unique($paid_ids));
        if (!$paid_ids) {
            // It is not known which payment paid the order: no note that could be wrong
            return true;
        }
        foreach ($paid_ids as $paid_id) {
            if (!$this->isOrderAttempt($order_id, $paid_id)) {
                // Not a gateway id of an attempt (e.g. the order number kept by an old version)
                return true;
            }
        }

        $checked = true;
        $approved = [];
        $status = trim((string)($status_data['status'] ?? ''));
        if ($status === 'approved' || $status === self::STATUS_AMOUNT_MISMATCH) {
            $approved[] = trim((string)($status_data['paynet-order-id'] ?? ''));
        }

        $notified = $this->isSignedCallback($request, $order_id) && trim((string)$request['status']) === 'approved'
            ? trim((string)$request['orderid']) : '';
        if ($notified !== '' && !in_array($notified, $paid_ids, true) && !in_array($notified, $approved, true)
            && $this->isOrderAttempt($order_id, $notified)) {
            $response = $this->readAttempt($order_id, $notified);
            if ($response === null) {
                $checked = false;
            } elseif ($response['status'] === 'approved') {
                $approved[] = $notified;
            }
        }

        foreach ($approved as $paynet_order_id) {
            if ($paynet_order_id !== '' && !in_array($paynet_order_id, $paid_ids, true)) {
                $this->addOrderNote($order_id, 'PaynetEasy: the order is already paid, and the gateway has one more approved payment ' . $paynet_order_id . ' of this order. Refund the extra payment in the PaynetEasy merchant interface.');
            }
        }
        return $checked;
    }

    /**
     * The fields of a request that go to the error log: the ids and the status,
     * without the signature, the return token or any customer data.
     */
    private static function requestLogFields($request): array
    {
        $fields = ['transaction_result', 'app_id', 'merchant_id', 'order_id', 'status', 'orderid', 'client_orderid', 'merchant_order', 'type'];
        return is_array($request) ? array_intersect_key($request, array_flip($fields)) : [];
    }

    /**
     * Return token of the order for the addresses the customer opens: the first 32 hex
     * digits of HMAC-SHA256("return:" + order id) with the control key. Nothing is stored.
     * Empty without a control key: then no request is recognized by the token.
     *
     * @param int $order_id
     *
     * @return string
     */
    private function returnToken(int $order_id): string
    {
        $key = (string)$this->control_key;
        if ($key === '' || $order_id <= 0) {
            return '';
        }
        return substr(hash_hmac('sha256', 'return:' . $order_id, $key), 0, 32);
    }


    /**
     * The customer return address of the order, with its return token.
     *
     * @param int $order_id
     *
     * @return string
     */
    private function getReturnUrl(int $order_id): string
    {
        $params = base64_encode(json_encode([
            'type' => 'return',
            'app_id' => $this->app_id,
            'merchant_id' => $this->merchant_id
        ]));
        return $this->getRelayUrl() . '?params=' . rawurlencode($params) . '&order_id=' . $order_id
            . '&rt=' . $this->returnToken($order_id);
    }


    /**
     * TRUE for a request of the customer of the order: it carries the return token of the
     * order, or the shop session shows the order (checkout, payment link; this also covers
     * orders started before the return token). Neither the order nor the database is read.
     *
     * @param array $request
     * @param int   $order_id 0 for an invalid order number
     *
     * @return bool
     */
    private function isOrderOwner(array $request, int $order_id): bool
    {
        if ($order_id <= 0) {
            return false;
        }
        $expected = $this->returnToken($order_id);
        $token = $request['rt'] ?? null;
        if ($expected !== '' && is_string($token) && hash_equals($expected, strtolower(trim($token)))) {
            return true;
        }
        try {
            // The session is read only when the browser sent its cookie: no session is started here
            $session_order = wa()->getStorage()->get('shop/order_id');
            return is_scalar($session_order) && (string)$session_order === (string)$order_id;
        } catch (\Throwable $e) {
            return false;
        }
    }


    /**
     * A gateway notification (server to server), not a browser: the callback address from
     * the settings, or a request with the gateway fields that is not the customer return.
     *
     * @param array $request
     *
     * @return bool
     */
    private function isNotificationRequest(array $request): bool
    {
        // The customer return carries the gateway fields too: it is never a notification
        return $this->request_type !== 'return'
            && ($this->request_type === 'webhook' || $this->isGatewayCallback($request));
    }


    /**
     * Answer to a request that is neither a signed gateway notification of the order nor a
     * request of its customer. It is the same for any order number (no such order, another
     * payment method, waiting, paid, declined): the order is not read, the gateway is not
     * asked, nothing is locked or written (the log only with debug logging on).
     *
     * @param array $request
     *
     * @return array
     */
    private function answerOutsider(array $request): array
    {
        $this->setPayneteasyLogger()->debug(
            'callbackHandler > neither a signed notification nor the customer of the order',
            ['Request data' => self::requestLogFields($request)]
        );
        if ($this->isNotificationRequest($request)) {
            return $this->answerBadRequest();
        }
        return array(
            'redirect' => wa()->getRouteUrl('shop/frontend', array(), true),
        );
    }


    /**
     * The result of the payment as the shop has already recorded it, read from the shop only:
     * 'paid' for an order with a paid date; 'declined' when the transaction of the order is a
     * decline of its latest attempt (an earlier declined attempt may be followed by a new one);
     * otherwise '' (not final, or not known without the gateway).
     *
     * @param int   $order_id
     * @param array $order_row Order row
     *
     * @return string
     */
    private function getShopFinalState(int $order_id, array $order_row): string
    {
        if (!empty($order_row['paid_date'])) {
            return 'paid';
        }
        try {
            $transaction_id = (new shopOrderParamsModel())->getOne($order_id, 'payment_transaction_id');
            $transaction = $transaction_id ? self::getTransaction($transaction_id) : null;
            if (!is_array($transaction) || ($transaction['state'] ?? null) !== self::STATE_DECLINED) {
                return '';
            }
            $latest = $this->getStoredPaynetOrderId($order_id);
            return ($latest !== null && $latest > 0 && (string)($transaction['native_id'] ?? '') === (string)$latest) ? 'declined' : '';
        } catch (\Throwable $e) {
            return '';
        }
    }


    /**
     * Customer requests make at most one status request per order to the gateway in
     * STATUS_WINDOW seconds. TRUE (and the window starts now) if this request may make it;
     * FALSE within the window or while another request of the order is taking it.
     * Without the window file or a working file lock the request is allowed: the customer of
     * the order is not stopped.
     *
     * @param int $order_id
     *
     * @return bool
     */
    private function acquireStatusWindow(int $order_id): bool
    {
        try {
            $dir = wa()->getTempPath('payneteasy', 'shop');
            waFiles::create($dir, true);
            $handle = @fopen($dir . '/status-window-' . $order_id, 'c+');
            if (!$handle) {
                return true;
            }
            if (!flock($handle, LOCK_EX | LOCK_NB, $wouldblock)) {
                fclose($handle);
                // Busy: another request of the order holds the window. A failed lock (a file
                // system without locks) does not limit the request.
                return !$wouldblock;
            }
            $last = (float)stream_get_contents($handle);
            $now = microtime(true);
            // A time in the future (the clock was set back) does not close the window for good
            $allowed = $now - $last >= self::STATUS_WINDOW || $last > $now + self::STATUS_WINDOW;
            if ($allowed) {
                ftruncate($handle, 0);
                rewind($handle);
                fwrite($handle, sprintf('%.6F', $now));
                fflush($handle);
            }
            flock($handle, LOCK_UN);
            fclose($handle);
            return $allowed;
        } catch (\Throwable $e) {
            return true;
        }
    }


    /**
     * TRUE when the same signed notification of the order (the same control value) was taken
     * for processing less than STATUS_WINDOW seconds ago. Signed notifications are not
     * limited otherwise. Without the file the notification is processed.
     *
     * @param int    $order_id
     * @param string $control  Control value of the signed notification
     *
     * @return bool
     */
    private function isRepeatedNotification(int $order_id, string $control): bool
    {
        try {
            $dir = wa()->getTempPath('payneteasy', 'shop');
            waFiles::create($dir, true);
            $handle = @fopen($dir . '/notification-' . $order_id, 'c+');
            if (!$handle) {
                return false;
            }
            if (!flock($handle, LOCK_EX)) {
                fclose($handle);
                return false;
            }
            $now = microtime(true);
            $seen = json_decode((string)stream_get_contents($handle), true);
            $seen = is_array($seen) ? $seen : [];
            // Only the notifications of the current window are kept
            foreach ($seen as $hash => $time) {
                if (!is_numeric($time) || $now - (float)$time >= self::STATUS_WINDOW || (float)$time > $now + self::STATUS_WINDOW) {
                    unset($seen[$hash]);
                }
            }
            $hash = hash('sha256', strtolower(trim($control)));
            $repeated = isset($seen[$hash]);
            if (!$repeated) {
                $seen[$hash] = $now;
                ftruncate($handle, 0);
                rewind($handle);
                fwrite($handle, (string)json_encode($seen));
                fflush($handle);
            }
            flock($handle, LOCK_UN);
            fclose($handle);
            return $repeated;
        } catch (\Throwable $e) {
            return false;
        }
    }


    /**
     * Page for a payment that is not final yet: it opens the return address of the order
     * (with its return token) again later, or the same address when the order is not given.
     * Without the refresh it says that the result is not known and the store checks it.
     * Only for a signed request or a request of the customer of the order.
     *
     * @param bool $refresh  Open the address again later
     * @param int  $order_id Order of the request, 0 if not known
     *
     * @return array
     */
    private function renderWaitPage(bool $refresh = true, int $order_id = 0): array
    {
        $refresh_url = ($refresh && $order_id > 0 && $this->returnToken($order_id) !== '') ? $this->getReturnUrl($order_id) : '';
        $text = $refresh
            ? $this->_w('The payment is being processed. This page is updated automatically. Please do not pay again.')
            : $this->_w('The result of the payment is not known yet. Please do not pay for the order again: the store will check the payment and contact you.');
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        echo '<!DOCTYPE html><html><head><meta charset="utf-8">'
            . ($refresh ? '<meta http-equiv="refresh" content="10' . ($refresh_url !== '' ? ';url=' . htmlspecialchars($refresh_url, ENT_QUOTES, 'UTF-8') : '') . '">' : '')
            . '<title>' . htmlspecialchars($this->_w('Payment is being processed'), ENT_QUOTES, 'UTF-8') . '</title></head><body>'
            . '<p>' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</p>'
            . '</body></html>';

        return array('template' => false);
    }
    
    
    /**
     * True when the approved amount and currency are the current total of the order.
     * Also covers attempts started before their amount was stored.
     *
     * @param int   $order_id
     * @param array $response Gateway status answer
     *
     * @return bool
     */
    private function isOrderAmount(int $order_id, array $response): bool
    {
        $order_row = (new shopOrderModel())->getById($order_id);
        if (!$order_row) {
            return false;
        }
        $amount = trim((string)($response['amount'] ?? ''));
        $currency = strtoupper(trim((string)($response['currency'] ?? '')));

        return $amount !== '' && is_numeric($amount)
            && (int)round((float)$amount * 100) === (int)round((float)$order_row['total'] * 100)
            && $currency !== '' && $currency === strtoupper((string)$order_row['currency']);
    }


    /**
     * True when the gateway answer has the amount and currency sent for the attempt.
     * Attempts started before these were stored are checked by the shop only.
     *
     * @param array $row      Attempt row of payneteasy_payments
     * @param array $response Gateway status answer
     *
     * @return bool
     */
    private function isAttemptAmount(array $row, array $response): bool
    {
        if (!isset($row['amount']) || $row['amount'] === null || (string)$row['amount'] === '') {
            return true;
        }
        $amount = trim((string)($response['amount'] ?? ''));
        $currency = strtoupper(trim((string)($response['currency'] ?? '')));
        if ($amount === '' || !is_numeric($amount)
            || (int)round((float)$amount * 100) !== (int)round((float)$row['amount'] * 100)) {
            return false;
        }
        return $currency === '' || (string)($row['currency'] ?? '') === '' || $currency === strtoupper((string)$row['currency']);
    }


    /**
     * Runs after an exception is caught 
     *
     * @param \Throwable $e   Error or exception object.
     * @param int $order_id                   Order ID.
     * @param string $caller_func             Name of the function that calls the exception handler.
     * @param bool $context                   Context data
     *
     * @return void
     */
    private function executeErrorScenario(
        $e, 
        $order_id = null, 
        $caller_func = '', 
        $context = []
    ): void {
        $this->setPayneteasyLogger();
        if (method_exists($e, 'getContext')) $context = $e->getContext();

        $this->logger->error(sprintf(
            $caller_func . ' > ' . __FUNCTION__ . ' > PaynetEasy exception : %s; Order id: %s;',
            $e->getMessage(),
            $order_id ?: ''
        ), $context);

        // The details (e.g. a cURL error with the gateway host) stay in the log
        if ($e instanceof waPaymentException) {
            throw $e;
        }
        throw new waPaymentException($this->_w('The payment could not be processed. Please try again later or contact the store.'));
    }
    
    
    /**
     * Formalize Data Method
     *
     * This method formats the raw transaction data into a more usable format.
     *
     * @param array $transaction_raw_data The raw transaction data
     *
     * @return array The formatted transaction data
     */
    protected function formalizeData($transaction_raw_data): array
    {
        $transaction_data = parent::formalizeData($transaction_raw_data);
        $transaction_data['order_id'] = ifset($transaction_raw_data['merchant-order-id']);
        $transaction_data['amount'] = ifset($transaction_raw_data['amount']);
        $transaction_data['currency_id'] = ifset($transaction_raw_data['currency']);
        $transaction_data['native_id'] = $transaction_raw_data['paynet-order-id'] ?? $this->order_id;
        return $transaction_data;
    }


    /**
     * Allowed Currency Method
     *
     * This method returns the list of allowed currencies for the payment.
     *
     * @return array List of allowed currencies
     */
     public function allowedCurrency()
     {
         return [
             'RUB',
             'EUR',
             'USD',
             'GBP',
             'UAH',
             'BYN',
             'KZT',
             'AZN',
             'CHF',
             'CZK',
             'CAD',
             'PLN',
             'SEK',
             'TRY',
             'CNY',
             'INR',
             'BRL',
             'UZS'
         ];
     }
    
    
    /**
     * Creates and configures the PaynetEasyLogger object.
     *
     * This function sets up the logger the PaynetEasy plugin writes its log with.
     *
     * @return PaynetEasyLogger
     */
    private function setPayneteasyLogger(): PaynetEasyLogger
    {
        $obj_id = $this->id;
        $logging = $this->logging;

        $this->logger = PaynetEasyLogger::getInstance()
                        ->setOption('showCurrentDate', false)
                        ->setCustomRecording(function($message) use ($obj_id) {
                            self::log($obj_id, $message);
                        }, PaynetEasyLogger::LOG_LEVEL_ERROR)
                        ->setCustomRecording(function($message) use ($obj_id, $logging) {
                            if ($logging) self::log($obj_id, $message);
                        }, PaynetEasyLogger::LOG_LEVEL_DEBUG);
                        
        return $this->logger;
    }


    private function signStatusRequest($requestFields, $login, $merchantControl)
    {
        $base = '';
        $base .= $login;
        $base .= $requestFields['client_orderid'];
        $base .= $requestFields['orderid'];

        return $this->signString($base, $merchantControl);
    }


    private function signPaymentRequest($data, $endpointId, $merchantControl)
    {
        $base = '';
        $base .= $endpointId;
        $base .= $data['client_orderid'];
        $base .= (int)round((float)$data['amount'] * 100);
        $base .= $data['email'];

        return $this->signString($base, $merchantControl);
    }


    private function signString($s, $merchantControl)
    {
        return sha1($s . $merchantControl);
    }
}
