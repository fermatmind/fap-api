<?php

declare(strict_types=1);

namespace App\Services\Commerce\Compensation\Gateways;

use App\Services\Commerce\CareerAssessmentPurchase;
use App\Services\Commerce\Checkout\WaffoTestClient;
use App\Services\Commerce\Compensation\Contracts\PaymentLifecycleGatewayInterface;
use App\Services\Commerce\PaymentGateway\WaffoGateway;
use App\Services\Commerce\WaffoReportProducts;

final class WaffoLifecycleGateway implements PaymentLifecycleGatewayInterface
{
    public function provider(): string
    {
        return 'waffo';
    }

    public function queryPaymentStatus(array $context): array
    {
        $result = [
            'ok' => false, 'supported' => true, 'status' => 'unknown',
            'provider_trade_no' => null, 'paid_at' => null, 'queried_at' => now()->toIso8601String(),
            'raw_state' => null, 'is_terminal' => false, 'supports_close' => false,
            'reason' => 'Waffo payment has not been verified.',
        ];
        $reference = trim((string) ($context['order_no'] ?? ''));
        $amount = (int) ($context['amount_expected'] ?? 0);
        $currency = $context['currency'] ?? '';
        $sku = (string) ($context['sku'] ?? '');
        $contract = CareerAssessmentPurchase::contract($sku);
        $attemptId = (string) ($context['target_attempt_id'] ?? '');
        $career = $contract !== null && $attemptId !== '' && (int) ($context['org_id'] ?? -1) === 0
            && $amount === CareerAssessmentPurchase::PRICE && $amount === (int) ($context['order_amount'] ?? 0)
            && $currency === $contract['currency'] && $currency === ($context['order_currency'] ?? null);
        $sandboxMbti = config('payments.waffo.environment') === 'test' && $amount === 199 && $currency === 'USD';
        if ($reference === '' || (! $career && ! $sandboxMbti)) {
            return $result;
        }
        try {
            $order = app(WaffoTestClient::class)->findOrder($reference);
        } catch (\Throwable) {
            return $result;
        }
        if ($order === null) {
            return $result; // No order may mean the buyer has not submitted the cashier yet.
        }
        $meta = $order['metadata'] ?? [];
        $remoteOrderId = $order['id'] ?? null;
        if (! is_string($remoteOrderId) || $remoteOrderId === '' || ! is_array($meta)
            || ($career && ($meta['fap_attempt_id'] ?? null) !== $attemptId)
            || ($order['orderMerchantExternalId'] ?? '') !== $reference
            || ($meta['fap_order_no'] ?? '') !== $reference
            || ($order['currency'] ?? '') !== $currency
            || WaffoGateway::cents($order['priceSnapshot']['total'] ?? null) !== $amount) {
            return $result;
        }
        $product = $meta['fap_product_id'] ?? '';
        $matchesProduct = $career
            ? WaffoReportProducts::matches($sku, $product, (string) ($context['provider_product_id'] ?? ''))
            : $product !== '' && $product === config('payments.waffo.product_id');
        if (! $matchesProduct) {
            return $result;
        }

        $status = match ($order['status'] ?? '') {
            'completed' => 'paid',
            'canceled' => 'canceled',
            'pending' => 'pending',
            default => 'unknown',
        };

        if ($status === 'paid') {
            try {
                $payment = app(WaffoTestClient::class)->findPayment($remoteOrderId);
            } catch (\Throwable) {
                return $result;
            }
            if (! is_string($payment['id'] ?? null) || $payment['id'] === '' || ($payment['orderId'] ?? '') !== $remoteOrderId
                || ($payment['status'] ?? '') !== 'succeeded' || ($payment['refundStatus'] ?? '') !== 'none'
                || ($payment['snapshotAmountDetails']['currency'] ?? '') !== $currency
                || WaffoGateway::cents($payment['snapshotAmountDetails']['total'] ?? null) !== $amount) {
                return $result;
            }
        }

        return array_replace($result, [
            'ok' => $status !== 'unknown', 'status' => $status,
            'provider_trade_no' => $order['id'] ?? null,
            'raw_state' => $order['status'] ?? null,
            'is_terminal' => in_array($status, ['paid', 'canceled'], true),
            'reason' => $status === 'unknown' ? $result['reason'] : null,
        ]);
    }

    public function closePayment(array $context): array
    {
        // Merchant credentials cannot call the customer-token cancellation endpoint.
        // Never turn an abandoned/unknown session into a locally "canceled" payment.
        return ['ok' => false, 'supported' => false, 'status' => 'unsupported', 'supports_close' => false,
            'is_terminal' => false, 'provider_trade_no' => null, 'closed_at' => null,
            'reason' => 'Waffo sessions expire at the platform; merchant close is unavailable.'];
    }
}
