<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use App\DTO\Commerce\PurchaseActor;
use App\Models\Attempt;
use App\Models\Order;
use App\Services\Payments\PaymentProviderRegistry;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class CareerAssessmentPurchase
{
    public const SCALE = 'CAREER94';

    public const BENEFIT = 'CAREER94_REPORT';

    public const PRICE = 299;

    public const SKUS = ['CNY' => 'CAREER94_REPORT_CNY_299', 'USD' => 'CAREER94_REPORT_USD_299'];

    public const RIASEC_SKUS = ['CNY' => 'RIASEC60_REPORT_CNY_299', 'USD' => 'RIASEC60_REPORT_USD_299'];

    public static function allSkus(): array
    {
        return [...array_values(self::SKUS), ...array_values(self::RIASEC_SKUS), ...MainstreamReportPurchase::skus()];
    }

    public static function contract(string $sku): ?array
    {
        foreach ([self::SCALE => self::SKUS, 'RIASEC' => self::RIASEC_SKUS, ...MainstreamReportPurchase::skuMap()] as $scale => $skus) {
            $currency = array_search($sku, $skus, true);
            if (is_string($currency)) {
                return ['scale' => $scale, 'currency' => $currency, 'benefit' => $scale === 'RIASEC' ? 'RIASEC60_REPORT' : ($scale === self::SCALE ? self::BENEFIT : $scale.'_WEB_REPORT')];
            }
        }

        return null;
    }

    public static function purchaseAnonId(?PurchaseActor $actor, string $sku): ?string
    {
        if ($actor === null || $actor->orgId !== 0) {
            return null;
        }

        if (in_array($sku, [...self::RIASEC_SKUS, ...MainstreamReportPurchase::skus()], true)) {
            return $actor->anonId !== '' ? $actor->anonId : null;
        }

        return $actor->guestAnonId;
    }

    public static function ownerKey(PurchaseActor $actor): ?string
    {
        if ($actor->orgId !== 0) {
            return null;
        }
        if ($actor->userId !== null && $actor->userId !== '') {
            return $actor->userId;
        }

        return $actor->guestAnonId !== null ? 'guest:'.$actor->guestAnonId : null;
    }

    public static function ownerKeyForOrder(PurchaseActor $actor, object $order): ?string
    {
        if ($actor->orgId !== 0) {
            return null;
        }
        if (in_array($order->sku, MainstreamReportPurchase::skus(), true)) {
            $attempt = Attempt::withoutGlobalScopes()->where('org_id', 0)->whereKey($order->target_attempt_id)->firstOrFail();

            return app(MainstreamReportPurchase::class)->ownerForActor($actor, $attempt);
        }
        if (in_array($order->sku, self::RIASEC_SKUS, true)) {
            $attempt = Attempt::withoutGlobalScopes()->where('org_id', 0)->whereKey($order->target_attempt_id)->firstOrFail();

            return app(RiasecReportPurchase::class)->ownerForActor($actor, $attempt);
        }
        $anon = self::purchaseAnonId($actor, (string) $order->sku);

        return $order->user_id === null && $anon !== null ? 'guest:'.$anon : self::ownerKey($actor);
    }

    public static function scopeOwner($query, string $owner, string $userColumn = 'user_id', string $anonColumn = 'anon_id')
    {
        return str_starts_with($owner, 'guest:')
            ? $query->whereNull($userColumn)->where($anonColumn, substr($owner, 6))
            : $query->where($userColumn, $owner);
    }

    public static function owns(object $record, string $owner): bool
    {
        return str_starts_with($owner, 'guest:')
            ? $record->user_id === null && (string) $record->anon_id === substr($owner, 6)
            : (string) $record->user_id === $owner;
    }

    public function hasAccess(string $attemptId, string $userId): bool
    {
        return $this->activeReportGrantQuery($attemptId, $userId)->exists();
    }

    public function hasReportAccess(Attempt $attempt, string $owner, ?string $authenticatedUser): bool
    {
        return $this->hasAccess((string) $attempt->id, $owner)
            || $this->hasComplimentaryReportAccess($attempt, $owner, $authenticatedUser);
    }

    public function hasComplimentaryReportAccess(Attempt $attempt, string $owner, ?string $authenticatedUser): bool
    {
        return $owner === $authenticatedUser
            && app(ComplimentaryReportAccess::class)->allowsReport($attempt, $authenticatedUser);
    }

    public function hasAccessThroughOrder(Attempt $attempt, string $orderNo): bool
    {
        $skus = match ($attempt->scale_code) {
            self::SCALE => self::SKUS,
            'RIASEC' => self::RIASEC_SKUS,
            default => MainstreamReportPurchase::skuMap()[$attempt->scale_code] ?? [],
        };
        $owner = $attempt->user_id !== null ? (string) $attempt->user_id : 'guest:'.$attempt->anon_id;
        if ((int) $attempt->org_id !== 0 || $orderNo === '' || $skus === [] || $owner === '' || $owner === 'guest:') {
            return false;
        }

        return $this->activeReportGrantQuery((string) $attempt->id, $owner)
            ->useWritePdo()
            ->where('orders.order_no', $orderNo)
            ->whereIn('orders.sku', $skus)
            ->exists();
    }

    private function activeReportGrantQuery(string $attemptId, string $userId): Builder
    {
        $query = DB::table('benefit_grants as grants')->join('orders', 'orders.order_no', '=', 'grants.order_no')
            ->where('grants.org_id', 0)->where('grants.attempt_id', $attemptId)
            ->where(function ($query) {
                $query->where(fn ($q) => $q->where('grants.benefit_code', self::BENEFIT)->whereIn('orders.sku', self::SKUS))
                    ->orWhere(fn ($q) => $q->where('grants.benefit_code', 'RIASEC60_REPORT')->whereIn('orders.sku', self::RIASEC_SKUS));
                foreach (MainstreamReportPurchase::skuMap() as $scale => $skus) {
                    $query->orWhere(fn ($q) => $q->where('grants.benefit_code', $scale.'_WEB_REPORT')->whereIn('orders.sku', $skus));
                }
            })->where('grants.scope', 'attempt')
            ->where('grants.status', 'active')
            ->where(fn ($query) => $query->whereNull('grants.expires_at')->orWhere('grants.expires_at', '>', now()))
            ->where('orders.org_id', 0)->where('orders.target_attempt_id', $attemptId)
            ->whereIn('orders.sku', self::allSkus())->where('orders.payment_state', 'paid');
        self::scopeOwner($query, $userId, 'orders.user_id', 'orders.anon_id');
        if (str_starts_with($userId, 'guest:')) {
            $query->where('grants.user_id', substr($userId, 6))->where('grants.benefit_ref', substr($userId, 6));
        } else {
            $query->where('grants.user_id', $userId);
        }

        return $query;
    }

    public function offers(string $market, string $scale = self::SCALE): array
    {
        if (! config('payments.career94.enabled')) {
            return [];
        }

        if ($scale !== self::SCALE) {
            $skus = $scale === 'RIASEC' ? self::RIASEC_SKUS : (MainstreamReportPurchase::skuMap()[$scale] ?? []);
            if ($skus === []) {
                return [];
            }

            return array_map(static fn (array $offer): array => array_replace($offer, ['sku' => $skus[$offer['currency']]]),
                [...$this->offers('CN_MAINLAND'), ...$this->offers('INTERNATIONAL')]);
        }

        $currency = $market === 'CN_MAINLAND' ? 'CNY' : 'USD';
        $registry = app(PaymentProviderRegistry::class);
        $providers = [];
        if ($registry->isEnabled('waffo') && config('payments.waffo.career94_product_id')) {
            $providers[] = 'waffo';
        }
        if ($currency === 'CNY' && $registry->isEnabled('alipay')
            && filled(config('pay.alipay.default.app_id')) && filled(config('pay.alipay.default.seller_id'))) {
            $providers[] = 'alipay';
        }

        return array_map(static fn (string $provider): array => [
            'provider' => $provider,
            'sku' => ($scale === 'RIASEC' ? self::RIASEC_SKUS : self::SKUS)[$currency],
            'currency' => $currency,
            'amount_cents' => self::PRICE,
        ], $providers);
    }

    public function latestOrder(string $attemptId): ?object
    {
        return DB::table('orders')->where('org_id', 0)->where('target_attempt_id', $attemptId)
            ->whereIn('sku', self::allSkus())->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    public function createOrder(
        ?string $attemptId,
        int $orgId,
        ?string $userId,
        string $sku,
        string $provider,
        int $quantity,
        callable $createRow,
        ?PurchaseActor $purchaseActor = null,
    ): array {
        $contract = self::contract($sku);
        $purchaseActor ??= new PurchaseActor($orgId);
        $anonId = $userId === null ? self::purchaseAnonId($purchaseActor, $sku) : null;

        return DB::transaction(function () use ($attemptId, $orgId, $userId, $sku, $provider, $quantity, $createRow, $anonId, $contract, $purchaseActor) {
            $owner = $userId ?? ($anonId ? 'guest:'.$anonId : null);
            $attempt = $owner !== null && $orgId === 0
                ? self::scopeOwner(Attempt::withoutGlobalScopes()->whereKey($attemptId)->where('org_id', 0), $owner)
                    ->where('scale_code', $contract['scale'] ?? '')->whereNotNull('submitted_at')->lockForUpdate()->first()
                : null;
            if (! $attempt || (MainstreamReportPurchase::supports($contract['scale'] ?? '')
                ? ! app(MainstreamReportPurchase::class)->eligible($attempt)
                : ($contract['scale'] === 'RIASEC'
                ? ! app(RiasecReportPurchase::class)->eligible($attempt)
                : ($attempt->question_count !== 94 || $attempt->scale_version !== 'career_v1')))) {
                return ['ok' => false, 'error_code' => 'ATTEMPT_NOT_FOUND', 'message' => 'Career assessment result not found.'];
            }

            if (MainstreamReportPurchase::supports($contract['scale'])) {
                app(MainstreamReportPurchase::class)->ownerForActor($purchaseActor, $attempt);
            }
            if ($contract['scale'] === 'RIASEC') {
                app(RiasecReportPurchase::class)->ownerForActor($purchaseActor, $attempt);
            }

            $offer = collect($this->offers($attempt->region, $contract['scale']))->first(static fn (array $row): bool => $row['provider'] === $provider && $row['sku'] === $sku);
            if ($quantity !== 1 || $offer === null || $offer['sku'] !== $sku
                || ($contract['scale'] === self::SCALE && data_get($attempt->result_json, 'interest_shape.state') !== 'differentiated')) {
                return ['ok' => false, 'error_code' => 'PAYMENT_PROVIDER_UNAVAILABLE', 'message' => 'Career report purchase is unavailable.'];
            }

            $existing = $this->latestOrder($attempt->id);
            if ($existing !== null) {
                $state = Order::normalizePaymentState($existing->payment_state, $existing->status);
                if (in_array($state, ['created', 'pending'], true)
                    && $existing->provider === $provider && $existing->sku === $sku
                    && self::owns($existing, $owner)) {
                    return ['ok' => true, 'order_no' => $existing->order_no, 'order' => $existing, 'idempotent' => true];
                }
                // A timeout or local failure is not proof that the provider stopped collecting this order.
                if ($state !== 'canceled') {
                    return ['ok' => false, 'error_code' => 'PAYMENT_PROVIDER_UNAVAILABLE', 'message' => 'A career report order already exists for this result.'];
                }
            }

            $row = $createRow();
            unset($row['idempotency_key']);
            $row['anon_id'] = $userId !== null ? null : $anonId;
            DB::table('orders')->insert($row);

            return [
                'ok' => true,
                'order_no' => $row['order_no'],
                'order' => DB::table('orders')->where('order_no', $row['order_no'])->first(),
                'idempotent' => false,
            ];
        }, 3);
    }
}
