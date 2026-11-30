<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use App\Models\Order;
use Illuminate\Support\Facades\DB;

final class WaffoReportProducts
{
    public static function recorded(mixed $metadata): string
    {
        $meta = is_string($metadata) ? json_decode($metadata, true) : $metadata;

        return self::id($meta['provider_product_id'] ?? null);
    }

    public static function matches(string $sku, mixed $product, string $recorded = ''): bool
    {
        return is_string($product) && $product !== '' && in_array($product, [
            $recorded, self::configured($sku), self::legacy(),
        ], true);
    }

    public static function legacy(): string
    {
        return self::id(config('payments.waffo.career94_product_id'));
    }

    public static function pin(object $order): string
    {
        return DB::transaction(function () use ($order): string {
            $locked = DB::table('orders')->where('id', $order->id)->where('provider', 'waffo')->lockForUpdate()->first();
            if ($locked === null) {
                return '';
            }

            $state = Order::normalizePaymentState($locked->payment_state ?? '', $locked->status ?? '');
            if (! in_array($state, [Order::PAYMENT_STATE_CREATED, Order::PAYMENT_STATE_PENDING], true)) {
                return '';
            }
            $recorded = self::recorded($locked->meta_json ?? null);
            if ($recorded !== '') {
                return $recorded;
            }

            // A pre-mapping pending order may already have an idempotent session on the shared product.
            $product = ($state === Order::PAYMENT_STATE_CREATED ? self::configured((string) $locked->sku) : '') ?: self::legacy();
            if ($product !== '') {
                $meta = json_decode((string) ($locked->meta_json ?? ''), true) ?: [];
                $meta['provider_product_id'] = $product;
                DB::table('orders')->where('id', $locked->id)->update([
                    'meta_json' => json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ]);
            }

            return $product;
        });
    }

    private static function configured(string $sku): string
    {
        return self::id(config('payments.waffo.report_product_ids.'.$sku));
    }

    private static function id(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
