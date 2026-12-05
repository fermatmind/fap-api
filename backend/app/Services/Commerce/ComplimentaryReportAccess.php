<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use App\Models\Attempt;
use App\Services\Report\ReportAccess;
use Illuminate\Support\Facades\DB;

final class ComplimentaryReportAccess
{
    public function allowsAccount(int $orgId, int|string|null $userId): bool
    {
        $accounts = config('complimentary_reports.account_email_hashes', []);
        if ($orgId !== 0 || $userId === null || ! ctype_digit((string) $userId) || $accounts === []) {
            return false;
        }

        $email = DB::table('users')->where('id', $userId)->whereNotNull('email_verified_at')->value('email');

        return is_string($email) && in_array(hash('sha256', strtolower(trim($email))), $accounts, true);
    }

    public function allowsReport(Attempt $attempt, ?string $userId): bool
    {
        return $userId !== null
            && (string) $attempt->user_id === $userId
            && $attempt->submitted_at !== null
            && self::supportsScale((string) $attempt->scale_code)
            && $this->allowsAccount((int) $attempt->org_id, $userId);
    }

    public static function supportsScale(string $scale): bool
    {
        $scale = strtoupper($scale);

        return ReportAccess::isIqScale($scale) || in_array($scale, [
            'MBTI', 'BIG5_OCEAN', 'RIASEC', 'ENNEAGRAM', 'EQ_60', 'JUNG_ARCHETYPES', 'DISC_BEHAVIOR',
            CareerAssessmentPurchase::SCALE,
        ], true);
    }
}
