<?php

declare(strict_types=1);

namespace Tests\Feature\Commerce;

use App\Services\Commerce\Compensation\Gateways\AlipayLifecycleGateway;
use App\Services\Commerce\PaymentGateway\AlipayGateway;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class AlipayPaymentTimeTest extends TestCase
{
    #[DataProvider('paymentTimes')]
    public function test_webhook_and_trade_query_normalize_payment_time(array $fields, ?string $expected): void
    {
        config(['pay.alipay.default.app_id' => 'alipay_payment_time_test']);

        $payload = $fields + ['trade_status' => 'TRADE_SUCCESS', 'out_trade_no' => 'alipay_payment_time'];
        $webhook = (new AlipayGateway)->normalizePayload($payload);

        $gateway = new class($payload) extends AlipayLifecycleGateway
        {
            public function __construct(private readonly array $payload) {}

            protected function dispatchQuery(array $order): array
            {
                return $this->payload;
            }
        };
        $query = $gateway->queryPaymentStatus(['order_no' => 'alipay_payment_time']);

        $this->assertSame('payment_succeeded', $webhook['event_type']);
        $this->assertSame($expected, $webhook['paid_at']);
        $this->assertSame('paid', $query['status']);
        $this->assertSame($expected, $query['paid_at']);
    }

    public static function paymentTimes(): array
    {
        return [
            'Beijing wall time' => [['gmt_payment' => '2026-12-04 13:34:00'], '2026-12-04 05:34:00'],
            'Beijing midnight crosses into prior UTC day' => [['gmt_payment' => '2026-12-04 00:00:00'], '2026-12-03 16:00:00'],
            'UTC midnight boundary' => [['gmt_payment' => '2026-12-04 08:00:00'], '2026-12-04 00:00:00'],
            'explicit non-Beijing offset' => [['gmt_payment' => '2026-12-04T23:50:00.125-05:30'], '2026-12-05 05:20:00'],
            'explicit UTC' => [['gmt_payment' => '2026-12-04T13:34:00Z'], '2026-12-04 13:34:00'],
            'legacy paid_at already in UTC' => [['gmt_payment' => ' ', 'paid_at' => '2026-12-04 05:34:00'], '2026-12-04 05:34:00'],
            'missing' => [[], null],
            'empty' => [['gmt_payment' => ''], null],
            'non-string' => [['gmt_payment' => ['2026-12-04']], null],
            'relative date' => [['gmt_payment' => 'tomorrow'], null],
            'invalid calendar date' => [['gmt_payment' => '2026-02-30 10:00:00'], null],
            'invalid month' => [['gmt_payment' => '2026-13-01 10:00:00'], null],
            'invalid offset' => [['gmt_payment' => '2026-12-04T13:34:00+08:60'], null],
        ];
    }
}
