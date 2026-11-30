<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use App\Models\Order;
use RuntimeException;

final class PaymentRecoveryToken
{
    public const RESUME_PURPOSE = 'checkout_resume';

    public const WAFFO_BROWSER_PURPOSE = 'waffo_browser';

    public const WAFFO_REPORT_PURPOSE = 'waffo_browser_report';

    public const WAFFO_BROWSER_COOKIE = '__Secure-fm_waffo_checkout';

    /**
     * @return array{ok:bool,payload?:array{order_no:string,purpose:string,exp:int,owner_binding?:string},error?:string,message?:string}
     */
    public function verify(string $token, ?string $expectedOrderNo): array
    {
        $normalizedToken = trim($token);
        $normalizedOrderNo = $expectedOrderNo === null ? null : trim($expectedOrderNo);
        if ($normalizedToken === '' || $normalizedOrderNo === '') {
            return [
                'ok' => false,
                'error' => 'PAYMENT_RECOVERY_TOKEN_INVALID',
                'message' => 'payment recovery token invalid.',
            ];
        }

        $segments = explode('.', $normalizedToken);
        if (count($segments) !== 2) {
            return [
                'ok' => false,
                'error' => 'PAYMENT_RECOVERY_TOKEN_INVALID',
                'message' => 'payment recovery token invalid.',
            ];
        }

        [$payloadSegment, $signatureSegment] = $segments;

        $payloadJson = $this->base64UrlDecode($payloadSegment);
        $signature = $this->base64UrlDecode($signatureSegment);
        if ($payloadJson === null || $signature === null) {
            return [
                'ok' => false,
                'error' => 'PAYMENT_RECOVERY_TOKEN_INVALID',
                'message' => 'payment recovery token invalid.',
            ];
        }

        $expectedSignature = hash_hmac('sha256', $payloadSegment, $this->signingKey(), true);
        if (! hash_equals($expectedSignature, $signature)) {
            return [
                'ok' => false,
                'error' => 'PAYMENT_RECOVERY_TOKEN_INVALID',
                'message' => 'payment recovery token invalid.',
            ];
        }

        $payload = json_decode($payloadJson, true);
        if (! is_array($payload)) {
            return [
                'ok' => false,
                'error' => 'PAYMENT_RECOVERY_TOKEN_INVALID',
                'message' => 'payment recovery token invalid.',
            ];
        }

        $orderNo = trim((string) ($payload['order_no'] ?? ''));
        $purpose = trim((string) ($payload['purpose'] ?? ''));
        $exp = (int) ($payload['exp'] ?? 0);
        $ownerBinding = (string) ($payload['owner_binding'] ?? '');

        if (
            $orderNo === ''
            || ! in_array($purpose, [Order::PAYMENT_RECOVERY_PURPOSE, self::RESUME_PURPOSE, self::WAFFO_BROWSER_PURPOSE, self::WAFFO_REPORT_PURPOSE], true)
            || (in_array($purpose, [self::WAFFO_BROWSER_PURPOSE, self::WAFFO_REPORT_PURPOSE], true)
                && preg_match('/^[a-f0-9]{64}$/D', $ownerBinding) !== 1)
            || $exp <= 0
            || ($normalizedOrderNo !== null && ! hash_equals($normalizedOrderNo, $orderNo))
        ) {
            return [
                'ok' => false,
                'error' => 'PAYMENT_RECOVERY_TOKEN_INVALID',
                'message' => 'payment recovery token invalid.',
            ];
        }

        if ($exp <= now()->timestamp) {
            return [
                'ok' => false,
                'error' => 'PAYMENT_RECOVERY_TOKEN_EXPIRED',
                'message' => 'payment recovery token expired.',
            ];
        }

        return [
            'ok' => true,
            'payload' => [
                'order_no' => $orderNo,
                'purpose' => $purpose,
                'exp' => $exp,
                ...($ownerBinding !== '' ? ['owner_binding' => $ownerBinding] : []),
            ],
        ];
    }

    public function issue(string $orderNo, ?int $ttlSeconds = null, string $purpose = Order::PAYMENT_RECOVERY_PURPOSE): string
    {
        $ttl = max(60, (int) ($ttlSeconds ?? Order::PAYMENT_RECOVERY_TOKEN_TTL_SECONDS));

        return $this->sign($orderNo, now()->timestamp + $ttl, $purpose);
    }

    public function issueWaffoResume(object $order): string
    {
        return $this->sign($order->order_no, now()->timestamp + 1800, self::RESUME_PURPOSE, self::ownerBinding($order));
    }

    public static function matchesWaffoOwner(array $claims, object $record): bool
    {
        // Existing short-lived guest links lack an owner binding.
        return isset($claims['owner_binding'])
            ? hash_equals(self::ownerBinding($record), $claims['owner_binding'])
            : $record->user_id === null;
    }

    public function issueWaffoBrowser(object $order): string
    {
        return $this->sign($order->order_no, now()->timestamp + 2400, self::WAFFO_BROWSER_PURPOSE, self::ownerBinding($order));
    }

    public function issueWaffoReport(object $order, int $browserExpiry): string
    {
        return $this->sign($order->order_no, min(now()->timestamp + 600, $browserExpiry), self::WAFFO_REPORT_PURPOSE, self::ownerBinding($order));
    }

    public static function ownerBinding(object $record): string
    {
        $owner = $record->user_id !== null ? 'user:'.$record->user_id : 'guest:'.$record->anon_id;

        return hash('sha256', $owner);
    }

    private function sign(string $orderNo, int $expiresAt, string $purpose, ?string $ownerBinding = null): string
    {
        $normalizedOrderNo = trim($orderNo);
        if ($normalizedOrderNo === '') {
            throw new RuntimeException('payment recovery token requires order_no.');
        }

        $payload = [
            'order_no' => $normalizedOrderNo,
            'purpose' => $purpose,
            'exp' => $expiresAt,
            ...($ownerBinding !== null ? ['owner_binding' => $ownerBinding] : []),
        ];

        $payloadSegment = $this->base64UrlEncode((string) json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ));
        $signature = hash_hmac('sha256', $payloadSegment, $this->signingKey(), true);

        return $payloadSegment.'.'.$this->base64UrlEncode($signature);
    }

    private function signingKey(): string
    {
        $key = trim((string) config('app.key', ''));
        if ($key === '') {
            throw new RuntimeException('app.key is required for payment recovery token signing.');
        }

        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);
            if (is_string($decoded) && $decoded !== '') {
                return $decoded;
            }

            throw new RuntimeException('app.key base64 decode failed for payment recovery token signing.');
        }

        return $key;
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): ?string
    {
        $normalized = strtr($value, '-_', '+/');
        $remainder = strlen($normalized) % 4;
        if ($remainder > 0) {
            $normalized .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode($normalized, true);

        return is_string($decoded) ? $decoded : null;
    }
}
