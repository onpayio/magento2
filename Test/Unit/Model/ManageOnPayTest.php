<?php
declare(strict_types=1);

namespace OnPay\Magento2\Test\Unit\Model;

use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use OnPay\Magento2\Helper\Config;
use OnPay\Magento2\Model\ManageOnPay;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Verifies that the unsigned decline page stores nothing from the request
 * and only cancels unpaid orders, and that callbacks are rejected while the
 * store is not connected to OnPay.
 */
class ManageOnPayTest extends TestCase
{
    private const INCREMENT_ID = '100000001';
    private const ORDER_ID = 42;
    private const STORED_UUID = '1c3e4567-e89b-12d3-a456-426614174000';
    private const INJECTED_UUID = '9f3e4567-e89b-12d3-a456-426614174999';
    private const WINDOW_SECRET = 'hmacsecret';

    /**
     * Precomputed onpay_hmac_sha1 values for the fields from signedCallbackFields().
     * HMAC-SHA1 of the lowercased, key-sorted query string of the onpay_ fields.
     */
    private const ACCEPT_HMAC_EMPTY_KEY = '771963915814458fcd0ec6dd63cbd5c7181e600e';
    private const DECLINE_HMAC_EMPTY_KEY = '5f2ed6201f44ba90969f27c317b5f83c9906b825';
    private const DECLINE_HMAC_WINDOW_SECRET = '58bc326bad11edefccbc6abf39270e894be6d681';

    /** @var CheckoutSessionDouble */
    private $session;

    /** @var OrderManagementInterface|\PHPUnit\Framework\MockObject\MockObject|null */
    private $orderManagement;

    protected function setUp(): void
    {
        $this->session = new CheckoutSessionDouble(self::INCREMENT_ID);
        $this->orderManagement = null;
    }

    /**
     * The order management mock, for tests that check whether the order is cancelled.
     *
     * @return OrderManagementInterface|\PHPUnit\Framework\MockObject\MockObject
     */
    private function orderManagement(): OrderManagementInterface
    {
        return $this->orderManagement ??= $this->createMock(OrderManagementInterface::class);
    }

    public function testStorefrontDeclineDoesNotTouchAnAuthorizedOrder(): void
    {
        $payment = $this->newPayment(['OnpayUUID' => self::STORED_UUID], self::STORED_UUID);
        $payment->expects($this->never())->method('setAdditionalInformation');
        $payment->expects($this->never())->method('save');

        $order = $this->newOrder($payment, true);
        $order->expects($this->never())->method('save');

        $this->orderManagement()->expects($this->never())->method('cancel');

        $result = $this->newManageOnPay($order)->decline([
            'onpay_reference' => self::INCREMENT_ID,
            'onpay_errorcode' => '1',
            'OnpayUUID' => self::INJECTED_UUID,
        ]);

        $this->assertFalse($result);
        $this->assertSame(0, $this->session->restoreQuoteCalls);
    }

    public function testStorefrontDeclineCancelsUnpaidOrderWithoutStoringRequestData(): void
    {
        $payment = $this->newPayment([], null);
        $payment->expects($this->never())->method('setAdditionalInformation');

        $order = $this->newOrder($payment, true);
        $order->expects($this->once())->method('save');

        $this->orderManagement()->expects($this->once())->method('cancel')->with(self::ORDER_ID);

        $result = $this->newManageOnPay($order)->decline([
            'onpay_reference' => self::INCREMENT_ID,
            'onpay_errorcode' => '1',
            'OnpayUUID' => self::INJECTED_UUID,
            'raw_details_info' => ['forged' => '1'],
        ]);

        $this->assertTrue($result);
        $this->assertSame(1, $this->session->restoreQuoteCalls);
    }

    public function testStorefrontDeclineDoesNotCancelAnOrderThatCannotBeCancelled(): void
    {
        $payment = $this->newPayment([], null);
        $payment->expects($this->never())->method('setAdditionalInformation');

        $order = $this->newOrder($payment, false);
        $order->expects($this->never())->method('save');

        $this->orderManagement()->expects($this->never())->method('cancel');

        $result = $this->newManageOnPay($order)->decline([
            'onpay_reference' => self::INCREMENT_ID,
            'onpay_errorcode' => '1',
        ]);

        $this->assertFalse($result);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function callbackFieldsProvider(): array
    {
        return [
            'accept' => ['accept', self::ACCEPT_HMAC_EMPTY_KEY],
            'decline' => ['decline', self::DECLINE_HMAC_EMPTY_KEY],
        ];
    }

    #[DataProvider('callbackFieldsProvider')]
    public function testCallbackSignedWithEmptyKeyIsRejectedWhenStoreIsNotConnected(string $type, string $hmac): void
    {
        $order = $this->newOrder($this->newPayment([], null), true);
        $order->expects($this->never())->method('loadByIncrementId');
        $order->expects($this->never())->method('save');

        $this->orderManagement()->expects($this->never())->method('cancel');

        $manageOnPay = $this->newManageOnPay($order, '');
        $fields = self::signedCallbackFields($type, $hmac);

        $result = 'accept' === $type
            ? $manageOnPay->accept($fields)
            : $manageOnPay->decline($fields, true);

        $this->assertFalse($result);
    }

    public function testSignedDeclineCallbackCancelsOrderWhenStoreIsConnected(): void
    {
        $order = $this->newOrder($this->newPayment([], null), true);
        $order->expects($this->once())->method('save');

        $this->orderManagement()->expects($this->once())->method('cancel')->with(self::ORDER_ID);

        $result = $this->newManageOnPay($order, self::WINDOW_SECRET)
            ->decline(self::signedCallbackFields('decline', self::DECLINE_HMAC_WINDOW_SECRET), true);

        $this->assertTrue($result);
    }

    /**
     * Callback fields as OnPay sends them, with the given onpay_hmac_sha1.
     */
    private static function signedCallbackFields(string $type, string $hmac): array
    {
        $fields = [
            'onpay_amount' => '100',
            'onpay_currency' => '208',
            'onpay_errorcode' => 'accept' === $type ? '0' : '1',
            'onpay_reference' => self::INCREMENT_ID,
        ];
        if ('accept' === $type) {
            $fields['onpay_uuid'] = self::INJECTED_UUID;
        }
        $fields['onpay_hmac_sha1'] = $hmac;

        return $fields;
    }

    private function newManageOnPay(Order $order, string $windowSecret = self::WINDOW_SECRET): ManageOnPay
    {
        $manageOnPay = (new \ReflectionClass(ManageOnPay::class))->newInstanceWithoutConstructor();

        $helper = $this->createStub(Config::class);
        $helper->method('getGatewayId')->willReturn('1234567');
        $helper->method('getWindowSecret')->willReturn($windowSecret);
        $helper->method('hasWindowSecret')->willReturn('' !== $windowSecret);

        $properties = [
            'helper' => $helper,
            'orderFactory' => new class ($order) {
                private $order;

                public function __construct($order)
                {
                    $this->order = $order;
                }

                public function create()
                {
                    return $this->order;
                }
            },
            'orderManagement' => $this->orderManagement ?? $this->createStub(OrderManagementInterface::class),
            'checkoutSession' => $this->session,
        ];

        foreach ($properties as $name => $value) {
            (new \ReflectionProperty(ManageOnPay::class, $name))->setValue($manageOnPay, $value);
        }

        return $manageOnPay;
    }

    /**
     * @return Payment|\PHPUnit\Framework\MockObject\MockObject
     */
    private function newPayment(array $additionalInformation, ?string $lastTransId): Payment
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getAdditionalInformation')->willReturn($additionalInformation);
        $payment->method('getLastTransId')->willReturn($lastTransId);

        return $payment;
    }

    /**
     * @return Order|\PHPUnit\Framework\MockObject\MockObject
     */
    private function newOrder(Payment $payment, bool $canCancel): Order
    {
        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(self::ORDER_ID);
        $order->method('getIncrementId')->willReturn(self::INCREMENT_ID);
        $order->method('getPayment')->willReturn($payment);
        $order->method('canCancel')->willReturn($canCancel);

        return $order;
    }
}

/**
 * Minimal stand-in for the checkout session, which resolves most getters magically.
 */
class CheckoutSessionDouble
{
    /** @var int */
    public $restoreQuoteCalls = 0;

    /** @var string */
    private $lastRealOrderId;

    public function __construct(string $lastRealOrderId)
    {
        $this->lastRealOrderId = $lastRealOrderId;
    }

    public function getLastRealOrderId()
    {
        return $this->lastRealOrderId;
    }

    public function restoreQuote()
    {
        $this->restoreQuoteCalls++;
        return true;
    }

    public function __call($name, $arguments)
    {
        return $this;
    }
}
