<?php

/**
 * OnPay Magento2 module
 *
 * @category  Payment_Method
 * @package   OnPay_Magento2
 * @copyright OnPay
 *
 * @magento-module
 * Plugin Name: OnPay Magento2
 * Plugin URI: https://onpay.io
 * Description: Collect payments using OnPay.io as PSP
 * Author URI: https://onpay.io
 */

namespace OnPay\Magento2\Model;

use Magento\Checkout\Model\Session;
use Magento\Framework\App\ScopeInterface;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order\Payment\Transaction;
use Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface;
use Magento\Sales\Model\OrderFactory;
use OnPay\API\PaymentWindow;
use OnPay\Magento2\Helper\Config;
use OnPay\OnPayAPI;

class ManageOnPay
{
    /** 
     * @var Config $helper
     */
    protected $helper;

    /** 
     * @var OnPayAPI $onPayApi
     */
    protected $onPayApi;

    /** 
     * @var OrderFactory $orderFactory
     */
    protected $orderFactory;

    /** 
     * @var OrderManagementInterface $orderManagement
     */
    protected $orderManagement;

    /** 
     * @var BuilderInterface $transactionBuilder
     */
    protected $transactionBuilder;

    /** 
     * @var Session $checkoutSession
     */
    protected $checkoutSession;

    /**
     * __construct function
     *
     * @param Config                   $helper             Helper
     * @param OrderFactory             $orderFactory       order Factory
     * @param OrderManagementInterface $orderManagement    order Management
     * @param BuilderInterface         $transactionBuilder transaction Builder
     * @param Session                  $checkoutSession    checkout Session
     * @param OnPayAuthStateStorage    $authStateStorage   OAuth2 state and PKCE storage
     */
    public function __construct(
        Config              $helper,
        OrderFactory             $orderFactory,
        OrderManagementInterface $orderManagement,
        BuilderInterface         $transactionBuilder,
        Session                  $checkoutSession,
        OnPayAuthStateStorage    $authStateStorage
    ) {
        $this->helper = $helper;
        $this->orderFactory = $orderFactory;
        $this->orderManagement = $orderManagement;
        $this->transactionBuilder = $transactionBuilder;
        $this->checkoutSession = $checkoutSession;

        $tokenStorage = new OnPayTokenStorage($helper);
        $this->onPayApi = new OnPayAPI(
            $tokenStorage, [
            'client_id' => $helper->getClientId(),
            'redirect_uri' => $helper->getAuthorizeUrl(),
            'platform' => 'Magento 2/' . Config::PLUGIN_VERSION . '/' . $this->helper->getMagentoVersion(),
            ],
            $authStateStorage
        );
    }

    /**
     * @return array
     */
    public function getPaymentWindowDesigns()
    {
        return $this->onPayApi->gateway()->getPaymentWindowDesigns()->paymentWindowDesigns;
    }

    /**
     * Return URL to redirect to OAuth2 authorization flow
     *
     * @return string
     */
    public function getAuthorizeUrl()
    {
        return $this->onPayApi->authorize();
    }

    /**
     * Handle OAuth2 result
     *
     * @param  string      $code
     * @param  string|null $state
     * @return void
     * @throws \OnPay\API\Exception\TokenException
     * @throws \OnPay\API\Exception\ConnectionException
     */
    public function finishAuthorization(string $code, ?string $state)
    {
        $this->onPayApi->finishAuthorize($code, $state);

        $gatewayId = $this->onPayApi->gateway()->getInformation()->gatewayId;
        $this->helper->setGatewayId($gatewayId);

        $window_secret = $this->onPayApi->gateway()->getPaymentWindowIntegrationSettings()->secret;
        $this->helper->setWindowSecret($window_secret);
    }

    /**
     * Validate and store Payment accept
     *
     * @param array $post all post values
     * @param bool $saveTransaction If true, the Transaction Info will be stored
     *
     * @return bool
     */
    public function accept($post, $saveTransaction = true)
    {
        $response = false;

        // Without a secret the HMAC key is "", which anyone can sign with.
        if (!$this->helper->hasWindowSecret()) {
            return $response;
        }

        $paymentWindow = new PaymentWindow();
        $paymentWindow->setGatewayId($this->helper->getGatewayId());
        $paymentWindow->setSecret($this->helper->getWindowSecret());

        if ($paymentWindow->validatePayment($post) 
            && intval($post['onpay_errorcode']) === 0
        ) {
            $response = true;
            $orderId = $post['onpay_reference'];

            $order = $this
                ->orderFactory
                ->create();
            $order->loadByIncrementId($orderId);

            $this->updateTransactionInformation($post, $order);

            // Hydrate checkout session so the success page renders in a different browser than the one that placed the order. Only reached inside the HMAC-verified branch above.
            if ($order->getId()) {
                $this->checkoutSession
                    ->setLastOrderId($order->getId())
                    ->setLastRealOrderId($order->getIncrementId())
                    ->setLastOrderStatus($order->getStatus())
                    ->setLastQuoteId($order->getQuoteId())
                    ->setLastSuccessQuoteId($order->getQuoteId());
            }
        }

        return $response;
    }

    /**
     * Store Payment decline
     *
     * @param array $post all post values
     * @param bool $verifyHmac when true, validate the payload's HMAC signature
     *
     * @return bool
     */
    public function decline($post, $verifyHmac = false)
    {
        $requestedIncrementId = isset($post['onpay_reference'])
            ? (string) $post['onpay_reference']
            : '';

        if ($verifyHmac) {
            // Without a secret the HMAC key is "", which anyone can sign with.
            if (!$this->helper->hasWindowSecret()) {
                return false;
            }

            // Verify the HMAC signature of the callback payload.
            $paymentWindow = new PaymentWindow();
            $paymentWindow->setGatewayId($this->helper->getGatewayId());
            $paymentWindow->setSecret($this->helper->getWindowSecret());

            if (!$paymentWindow->validatePayment($post)) {
                return false;
            }

            if (intval($post['onpay_errorcode']) === 0) {
                return false;
            }
        } else {
            // Match the requested order against the current checkout session.
            $sessionIncrementId = (string) $this->checkoutSession->getLastRealOrderId();

            if ($requestedIncrementId === '' || $sessionIncrementId === '' ||
                $requestedIncrementId !== $sessionIncrementId
            ) {
                // Restore the quote so the customer can retry checkout.
                $this->checkoutSession->restoreQuote();
                return true;
            }
        }

        $order = $this
            ->orderFactory
            ->create();
        $order->loadByIncrementId($requestedIncrementId);

        if (!$order->getId() || !$order->getPayment()) {
            return false;
        }

        if ($verifyHmac) {
            // Set Payment Additional Information
            $this
                ->updatePaymentAdditionalInformation(
                    $post,
                    $order->getPayment()
                );
        } else {
            // The shopper's return from the decline URL is unsigned: only cancel orders that are
            // still unpaid, and store nothing from the request.
            if (!$this->isUnpaidOrder($order)) {
                return false;
            }

            $this->checkoutSession->restoreQuote();
        }

        // Add Comment
        $order
            ->addStatusHistoryComment(
                __("OnPay - Payment declined")
            );
        $order->save();

        $this
            ->orderManagement
            ->cancel($order->getId());

        return true;
    }

    /**
     * Update Payment Additional Information
     *
     * @param array                 $post    all post values
     * @param OrderPaymentInterface $payment payment object
     *
     * @return void
     */
    public function updatePaymentAdditionalInformation($post, OrderPaymentInterface $payment)
    {
        $additionInformation = $payment->getAdditionalInformation();
        $additionInformation = array_merge($additionInformation, $post);
        $payment->setAdditionalInformation($additionInformation);
        $payment->save();
    }

    /**
     * Whether the order can be cancelled without touching an OnPay transaction:
     * it is still cancellable and no authorization has been recorded for it.
     *
     * @param OrderInterface $order order object
     *
     * @return bool
     */
    private function isUnpaidOrder(OrderInterface $order)
    {
        if (!$order->canCancel()) {
            return false;
        }

        $payment = $order->getPayment();
        $additionInformation = (array) $payment->getAdditionalInformation();

        return empty($additionInformation['OnpayUUID'])
            && empty($payment->getLastTransId());
    }

    /**
     * Update Transaction Information
     *
     * @param array          $post  all post values
     * @param OrderInterface $order order abject
     *
     * @return void
     */
    private function updateTransactionInformation($post, OrderInterface $order)
    {
        $payment = $order->getPayment();

        $payment->setLastTransId($post['onpay_uuid']);
        $payment->setTransactionId($post['onpay_uuid']);
        $payment->setIsTransactionClosed(false);

        $transactionComment = __("OnPay - Transaction Authorized.");

        if (array_key_exists('onpay_uuid', $post)) {
            $transactionComment = __(
                "OnPay - Transaction Authorized.
					Authorized Id: %1 -authorized",
                $post['onpay_uuid']
            );

            $payment->setAdditionalInformation("OnpayUUID", $post['onpay_uuid']);
        }

        if (array_key_exists('onpay_3dsecure', $post)) {
            $payment->setCcSecureVerify($post['onpay_3dsecure']);
        }

        if (array_key_exists('onpay_method', $post) 
            && $post['onpay_method'] === 'card' 
            && array_key_exists('onpay_cardtype', $post)
        ) {
            $payment->setCcType($post['onpay_cardtype']);
            if (array_key_exists('onpay_cardmask', $post)) {
                $payment->setCcLast4(substr($post['onpay_cardmask'], -4));
                $payment->setCcNumberEnc($post['onpay_cardmask']);
            }
            if (array_key_exists('onpay_expiry_month', $post)) {
                $payment->setCcExpMonth($post['onpay_expiry_month']);
            }
            if (array_key_exists('onpay_expiry_year', $post)) {
                $payment->setCcExpYear($post['onpay_expiry_year']);
            }
        }

        $transaction = $payment->addTransaction(Transaction::TYPE_AUTH);
        $payment->addTransactionCommentsToOrder($transaction, $transactionComment);

        $payment->setAdditionalInformation(Transaction::RAW_DETAILS, (array)$post);

        try {
            $payment->save();
            $order->save();
        } catch (AlreadyExistsException $e) {
            // We catch already exists exception here, if encountered we're not gonna do anything.
        }
    }
}
