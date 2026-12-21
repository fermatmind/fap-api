#!/usr/bin/env bash
set -euo pipefail

export CI="${CI:-true}"
export FAP_NONINTERACTIVE="${FAP_NONINTERACTIVE:-1}"
export COMPOSER_NO_INTERACTION=1
export GIT_TERMINAL_PROMPT=0
export NO_COLOR=1

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
BACKEND_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"
ARTIFACT_ROOT="${ARTIFACT_ROOT:-${BACKEND_DIR}/artifacts/pr78}"

RUN_TS="$(date -u '+%Y%m%dT%H%M%SZ')"
WEEK_TAG="$(date -u '+%G-W%V')"
RUN_DIR="${ARTIFACT_ROOT}/runs/${RUN_TS}"
WEEKLY_DIR="${ARTIFACT_ROOT}/weekly/${WEEK_TAG}"
LATEST_DIR="${ARTIFACT_ROOT}/latest"

AUDIT_JSON="${RUN_DIR}/composer_audit.json"
AUDIT_STDERR="${RUN_DIR}/composer_audit.stderr.log"
NORMALIZED_JSON="${RUN_DIR}/advisories_normalized.json"
SUMMARY_JSON="${RUN_DIR}/summary.json"
SUMMARY_TXT="${RUN_DIR}/summary.txt"
DIFF_JSON="${RUN_DIR}/diff.json"
DIFF_TXT="${RUN_DIR}/diff.txt"
PREV_SUMMARY_JSON="${LATEST_DIR}/summary.json"
IGNORE_JSON="${SCRIPT_DIR}/pr78_audit_ignores.json"

mkdir -p "${RUN_DIR}" "${WEEKLY_DIR}" "${LATEST_DIR}"
cd "${BACKEND_DIR}"

fail() {
  echo "[PR78][VERIFY][FAIL] $*"
  exit 1
}

# Report locked and installed findings separately. Either can block verification,
# as can drift between the lock and the installed inventory.
run_audit() {
  local scope="$1" output="$2" stderr="$3" rc=0
  shift 3
  composer audit --no-interaction --no-ansi --format=json "$@" >"$output" 2>"$stderr" || rc=$?
  # Composer can return a nonzero status for valid advisory reports.
  if ! php -r '
    $report = json_decode(file_get_contents($argv[1]), true);
    if (!is_array($report["advisories"] ?? null) || !empty($report["errors"])) {
        exit(1);
    }
    foreach ($report["advisories"] as $group) {
        if (!is_array($group) || !$group) {
            exit(1);
        }
        foreach (array_is_list($report["advisories"]) ? [$group] : $group as $item) {
            if (!is_array($item) || empty($item["advisoryId"])) {
                exit(1);
            }
        }
    }
    $rc = (int) $argv[2];
    $findings = $report["advisories"] || !empty($report["abandoned"]);
    exit($rc === 0 || ($rc <= 3 && $findings) ? 0 : 1);
  ' "$output" "$rc"; then
    fail "$scope audit incomplete (exit $rc); inspect $stderr"
  fi
  AUDIT_EXIT=$rc
}

echo "[PR78][VERIFY] run_ts=${RUN_TS} week=${WEEK_TAG}"
INSTALLED_JSON="${RUN_DIR}/installed_audit.json"
run_audit locked "$AUDIT_JSON" "$AUDIT_STDERR" --locked
LOCK_EXIT=$AUDIT_EXIT
run_audit installed "$INSTALLED_JSON" "${RUN_DIR}/installed_audit.stderr.log"
AUDIT_EXIT=$LOCK_EXIT

INVENTORY_STATUS=$(INSTALLED_AUDIT="$INSTALLED_JSON" php <<'PHP'
<?php
declare(strict_types=1);
function inventory(array $packages): array
{
    $versions = [];
    foreach ($packages as $package) {
        $versions[$package['name']] = [$package['version'], $package['source']['reference'] ?? $package['dist']['reference'] ?? null];
    }
    ksort($versions);
    return $versions;
}
$lock = json_decode(file_get_contents('composer.lock'), true, 512, JSON_THROW_ON_ERROR);
$installed = json_decode(file_get_contents('vendor/composer/installed.json'), true, 512, JSON_THROW_ON_ERROR);
$expected = inventory(array_merge($lock['packages'], $installed['dev'] ? $lock['packages-dev'] : []));
$actual = inventory($installed['packages']);
$drift = 0;
foreach (array_unique(array_merge(array_keys($expected), array_keys($actual))) as $name) {
    if (($expected[$name] ?? null) !== ($actual[$name] ?? null)) {
        $drift++;
        fprintf(STDERR, "[PR78][DRIFT] %s locked=%s installed=%s\n", $name, $expected[$name][0] ?? 'absent', $actual[$name][0] ?? 'absent');
    }
}
$report = json_decode(file_get_contents(getenv('INSTALLED_AUDIT')), true, 512, JSON_THROW_ON_ERROR);
$high = 0;
foreach ($report['advisories'] as $rows) {
    foreach (isset($rows['advisoryId']) ? [$rows] : $rows as $row) {
        if (in_array(strtolower($row['severity'] ?? ''), ['high', 'critical'], true)) {
            $high++;
        }
    }
}
fprintf(STDERR, "[PR78][INSTALLED] high_or_critical=%d drift=%d\n", $high, $drift);
echo $drift || $high ? 'blocked' : 'pass';
PHP
)

AUDIT_JSON_PATH="${AUDIT_JSON}" NORMALIZED_JSON_PATH="${NORMALIZED_JSON}" SUMMARY_JSON_PATH="${SUMMARY_JSON}" IGNORE_JSON_PATH="${IGNORE_JSON}" LOCK_PATH="${BACKEND_DIR}/composer.lock" php <<'PHP'
<?php
declare(strict_types=1);

$auditJsonPath = (string) getenv('AUDIT_JSON_PATH');
$normalizedPath = (string) getenv('NORMALIZED_JSON_PATH');
$summaryPath = (string) getenv('SUMMARY_JSON_PATH');
$ignoreJsonPath = (string) getenv('IGNORE_JSON_PATH');
$lockPath = (string) getenv('LOCK_PATH');
$payload = json_decode((string) file_get_contents($auditJsonPath), true);
if (!is_array($payload)) {
    fwrite(STDERR, "[PR78][VERIFY][FAIL] invalid composer audit JSON payload\n");
    exit(2);
}

$ignorePayload = json_decode((string) file_get_contents($ignoreJsonPath), true);
if (!is_array($ignorePayload)) {
    fwrite(STDERR, "[PR78][VERIFY][FAIL] invalid pr78 audit ignore list\n");
    exit(2);
}

$lockPayload = json_decode((string) file_get_contents($lockPath), true);
if (!is_array($lockPayload)) {
    fwrite(STDERR, "[PR78][VERIFY][FAIL] invalid composer.lock payload\n");
    exit(2);
}

$lockedVersions = [];
foreach ($lockPayload['packages'] ?? [] as $package) {
    if (!is_array($package)) {
        continue;
    }

    $name = trim((string) ($package['name'] ?? ''));
    if ($name === '') {
        continue;
    }

    $lockedVersions[$name] = trim((string) ($package['version'] ?? ''));
}

$ignoreIndex = [];
foreach ($ignorePayload as $row) {
    if (!is_array($row)) {
        continue;
    }

    $package = trim((string) ($row['package'] ?? ''));
    $advisoryId = trim((string) ($row['advisory_id'] ?? ''));
    $lockedVersion = trim((string) ($row['locked_version'] ?? ''));
    if ($package === '' || $advisoryId === '' || $lockedVersion === '') {
        continue;
    }

    $ignoreIndex[$package.'|'.$advisoryId] = [
        'package' => $package,
        'advisory_id' => $advisoryId,
        'locked_version' => $lockedVersion,
        'reason' => trim((string) ($row['reason'] ?? '')),
        'reviewed_at' => trim((string) ($row['reviewed_at'] ?? '')),
        'expires_at' => trim((string) ($row['expires_at'] ?? '')),
    ];
}

$rawAdvisories = $payload['advisories'] ?? [];
$normalized = [];
$ignored = [];

$appendRow = static function (array $row, string $defaultPackage) use (&$normalized): void {
    $severity = strtolower(trim((string) ($row['severity'] ?? 'unknown')));
    if ($severity === '') {
        $severity = 'unknown';
    }

    $normalized[] = [
        'package' => (string) ($row['packageName'] ?? $row['package'] ?? $defaultPackage),
        'advisory_id' => (string) ($row['advisoryId'] ?? $row['advisory_id'] ?? ''),
        'cve' => (string) ($row['cve'] ?? ''),
        'title' => (string) ($row['title'] ?? ''),
        'link' => (string) ($row['link'] ?? ''),
        'severity' => $severity,
        'affected_versions' => (string) ($row['affectedVersions'] ?? $row['affected_versions'] ?? ''),
        'reported_at' => (string) ($row['reportedAt'] ?? $row['reported_at'] ?? ''),
    ];
};

$appendIgnored = static function (array $normalizedRow, array $ignoreRule, string $lockedVersion) use (&$ignored): void {
    $ignored[] = $normalizedRow + [
        'ignored' => true,
        'ignore_reason' => $ignoreRule['reason'],
        'ignore_reviewed_at' => $ignoreRule['reviewed_at'],
        'ignore_expires_at' => $ignoreRule['expires_at'],
        'locked_version' => $lockedVersion,
    ];
};

$normalizeRow = static function (array $row, string $defaultPackage): array {
    $severity = strtolower(trim((string) ($row['severity'] ?? 'unknown')));
    if ($severity === '') {
        $severity = 'unknown';
    }

    return [
        'package' => (string) ($row['packageName'] ?? $row['package'] ?? $defaultPackage),
        'advisory_id' => (string) ($row['advisoryId'] ?? $row['advisory_id'] ?? ''),
        'cve' => (string) ($row['cve'] ?? ''),
        'title' => (string) ($row['title'] ?? ''),
        'link' => (string) ($row['link'] ?? ''),
        'severity' => $severity,
        'affected_versions' => (string) ($row['affectedVersions'] ?? $row['affected_versions'] ?? ''),
        'reported_at' => (string) ($row['reportedAt'] ?? $row['reported_at'] ?? ''),
    ];
};

$shouldIgnore = static function (array $normalizedRow) use ($ignoreIndex, $lockedVersions): ?array {
    $package = trim((string) ($normalizedRow['package'] ?? ''));
    $advisoryId = trim((string) ($normalizedRow['advisory_id'] ?? ''));
    if ($package === '' || $advisoryId === '') {
        return null;
    }

    $rule = $ignoreIndex[$package.'|'.$advisoryId] ?? null;
    if (!is_array($rule)) {
        return null;
    }

    $lockedVersion = trim((string) ($lockedVersions[$package] ?? ''));
    if ($lockedVersion === '' || $lockedVersion !== $rule['locked_version']) {
        return null;
    }

    $expiresAt = trim((string) ($rule['expires_at'] ?? ''));
    if ($expiresAt !== '') {
        try {
            $expiresDate = new DateTimeImmutable($expiresAt.' 23:59:59', new DateTimeZone('UTC'));
            if ($expiresDate < new DateTimeImmutable('now', new DateTimeZone('UTC'))) {
                return null;
            }
        } catch (Throwable) {
            return null;
        }
    }

    return $rule + ['locked_version' => $lockedVersion];
};

if (is_array($rawAdvisories)) {
    if (array_is_list($rawAdvisories)) {
        foreach ($rawAdvisories as $row) {
            if (is_array($row)) {
                $normalizedRow = $normalizeRow($row, 'unknown-package');
                $ignoreRule = $shouldIgnore($normalizedRow);
                if ($ignoreRule !== null) {
                    $appendIgnored($normalizedRow, $ignoreRule, (string) $ignoreRule['locked_version']);
                    continue;
                }

                $appendRow($row, 'unknown-package');
            }
        }
    } else {
        foreach ($rawAdvisories as $package => $rows) {
            if (!is_array($rows)) {
                continue;
            }
            foreach ($rows as $row) {
                if (is_array($row)) {
                    $normalizedRow = $normalizeRow($row, (string) $package);
                    $ignoreRule = $shouldIgnore($normalizedRow);
                    if ($ignoreRule !== null) {
                        $appendIgnored($normalizedRow, $ignoreRule, (string) $ignoreRule['locked_version']);
                        continue;
                    }

                    $appendRow($row, (string) $package);
                }
            }
        }
    }
}

usort(
    $normalized,
    static function (array $a, array $b): int {
        return [$a['package'], $a['severity'], $a['advisory_id'], $a['cve'], $a['title']]
            <=> [$b['package'], $b['severity'], $b['advisory_id'], $b['cve'], $b['title']];
    }
);

usort(
    $ignored,
    static function (array $a, array $b): int {
        return [$a['package'], $a['severity'], $a['advisory_id'], $a['cve'], $a['title']]
            <=> [$b['package'], $b['severity'], $b['advisory_id'], $b['cve'], $b['title']];
    }
);

$severityCounts = [
    'critical' => 0,
    'high' => 0,
    'medium' => 0,
    'low' => 0,
    'unknown' => 0,
];

foreach ($normalized as $item) {
    $sev = $item['severity'];
    if (!array_key_exists($sev, $severityCounts)) {
        $sev = 'unknown';
    }
    $severityCounts[$sev]++;
}

$abandoned = $payload['abandoned'] ?? [];
$abandonedCount = is_array($abandoned) ? count($abandoned) : 0;

$summary = [
    'generated_at_utc' => gmdate('c'),
    'raw_total' => count($normalized) + count($ignored),
    'total' => count($normalized),
    'high_or_critical' => $severityCounts['critical'] + $severityCounts['high'],
    'by_severity' => $severityCounts,
    'abandoned_count' => $abandonedCount,
    'ignored_count' => count($ignored),
    'ignored' => $ignored,
    'advisories' => $normalized,
];

file_put_contents(
    $normalizedPath,
    json_encode($normalized, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
);
file_put_contents(
    $summaryPath,
    json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
);
PHP

if [[ -f "${PREV_SUMMARY_JSON}" ]]; then
  PREV_SUMMARY_PATH="${PREV_SUMMARY_JSON}" CURR_SUMMARY_PATH="${SUMMARY_JSON}" DIFF_JSON_PATH="${DIFF_JSON}" DIFF_TXT_PATH="${DIFF_TXT}" php <<'PHP'
<?php
declare(strict_types=1);

$prevPath = (string) getenv('PREV_SUMMARY_PATH');
$currPath = (string) getenv('CURR_SUMMARY_PATH');
$diffJsonPath = (string) getenv('DIFF_JSON_PATH');
$diffTxtPath = (string) getenv('DIFF_TXT_PATH');
$prev = json_decode((string) file_get_contents($prevPath), true);
$curr = json_decode((string) file_get_contents($currPath), true);

if (!is_array($prev)) {
    $prev = ['advisories' => []];
}
if (!is_array($curr)) {
    fwrite(STDERR, "[PR78][VERIFY][FAIL] current summary parse failed\n");
    exit(2);
}

$prevList = is_array($prev['advisories'] ?? null) ? $prev['advisories'] : [];
$currList = is_array($curr['advisories'] ?? null) ? $curr['advisories'] : [];

$toMap = static function (array $rows): array {
    $map = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $key = implode('|', [
            (string) ($row['package'] ?? ''),
            (string) ($row['advisory_id'] ?? ''),
            (string) ($row['cve'] ?? ''),
            (string) ($row['title'] ?? ''),
        ]);
        $map[$key] = $row;
    }
    return $map;
};

$prevMap = $toMap($prevList);
$currMap = $toMap($currList);

$new = [];
$resolved = [];
$severityChanged = [];

foreach ($currMap as $k => $row) {
    if (!array_key_exists($k, $prevMap)) {
        $new[] = $row;
        continue;
    }
    $prevSeverity = (string) ($prevMap[$k]['severity'] ?? 'unknown');
    $currSeverity = (string) ($row['severity'] ?? 'unknown');
    if ($prevSeverity !== $currSeverity) {
        $severityChanged[] = [
            'key' => $k,
            'from' => $prevSeverity,
            'to' => $currSeverity,
            'package' => (string) ($row['package'] ?? ''),
            'advisory_id' => (string) ($row['advisory_id'] ?? ''),
            'cve' => (string) ($row['cve'] ?? ''),
            'title' => (string) ($row['title'] ?? ''),
        ];
    }
}

foreach ($prevMap as $k => $row) {
    if (!array_key_exists($k, $currMap)) {
        $resolved[] = $row;
    }
}

$diff = [
    'generated_at_utc' => gmdate('c'),
    'current_total' => (int) ($curr['total'] ?? count($currList)),
    'previous_total' => (int) ($prev['total'] ?? count($prevList)),
    'new_count' => count($new),
    'resolved_count' => count($resolved),
    'severity_changed_count' => count($severityChanged),
    'new' => $new,
    'resolved' => $resolved,
    'severity_changed' => $severityChanged,
];

file_put_contents(
    $diffJsonPath,
    json_encode($diff, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
);

$lines = [];
$lines[] = 'current_total=' . $diff['current_total'];
$lines[] = 'previous_total=' . $diff['previous_total'];
$lines[] = 'new=' . $diff['new_count'];
$lines[] = 'resolved=' . $diff['resolved_count'];
$lines[] = 'severity_changed=' . $diff['severity_changed_count'];
if ($diff['new_count'] > 0) {
    foreach ($new as $row) {
        $lines[] = 'NEW ' . (string) ($row['package'] ?? '') . '|' . (string) ($row['severity'] ?? '') . '|' . (string) ($row['advisory_id'] ?? '') . '|' . (string) ($row['cve'] ?? '');
    }
}
if ($diff['resolved_count'] > 0) {
    foreach ($resolved as $row) {
        $lines[] = 'RESOLVED ' . (string) ($row['package'] ?? '') . '|' . (string) ($row['severity'] ?? '') . '|' . (string) ($row['advisory_id'] ?? '') . '|' . (string) ($row['cve'] ?? '');
    }
}
if ($diff['severity_changed_count'] > 0) {
    foreach ($severityChanged as $row) {
        $lines[] = 'CHANGED ' . (string) ($row['package'] ?? '') . '|' . (string) ($row['advisory_id'] ?? '') . '|' . (string) ($row['from'] ?? '') . '->' . (string) ($row['to'] ?? '');
    }
}

file_put_contents($diffTxtPath, implode(PHP_EOL, $lines) . PHP_EOL);
PHP
else
  cat > "${DIFF_JSON}" <<'EOF'
{
  "generated_at_utc": null,
  "baseline_initialized": true,
  "current_total": 0,
  "previous_total": 0,
  "new_count": 0,
  "resolved_count": 0,
  "severity_changed_count": 0,
  "new": [],
  "resolved": [],
  "severity_changed": []
}
EOF
  cat > "${DIFF_TXT}" <<'EOF'
baseline_initialized=true
new=0
resolved=0
severity_changed=0
EOF
fi

cp "${AUDIT_JSON}" "${WEEKLY_DIR}/composer_audit_${RUN_TS}.json"
cp "${SUMMARY_JSON}" "${WEEKLY_DIR}/summary_${RUN_TS}.json"
cp "${DIFF_TXT}" "${WEEKLY_DIR}/diff_${RUN_TS}.txt"

cp "${AUDIT_JSON}" "${LATEST_DIR}/composer_audit.json"
cp "${SUMMARY_JSON}" "${LATEST_DIR}/summary.json"
cp "${DIFF_TXT}" "${LATEST_DIR}/diff.txt"

TOTAL_ADVISORIES="$(php -r '$j=json_decode(file_get_contents($argv[1]), true); echo (string) ((int)($j["total"] ?? 0));' "${SUMMARY_JSON}")"
HIGH_OR_CRITICAL="$(php -r '$j=json_decode(file_get_contents($argv[1]), true); echo (string) ((int)($j["high_or_critical"] ?? 0));' "${SUMMARY_JSON}")"
ABANDONED_COUNT="$(php -r '$j=json_decode(file_get_contents($argv[1]), true); echo (string) ((int)($j["abandoned_count"] ?? 0));' "${SUMMARY_JSON}")"
IGNORED_COUNT="$(php -r '$j=json_decode(file_get_contents($argv[1]), true); echo (string) ((int)($j["ignored_count"] ?? 0));' "${SUMMARY_JSON}")"
RAW_TOTAL_ADVISORIES="$(php -r '$j=json_decode(file_get_contents($argv[1]), true); echo (string) ((int)($j["raw_total"] ?? 0));' "${SUMMARY_JSON}")"

{
  echo "run_ts=${RUN_TS}"
  echo "week=${WEEK_TAG}"
  echo "audit_exit_code=${AUDIT_EXIT}"
  echo "raw_total_advisories=${RAW_TOTAL_ADVISORIES}"
  echo "total_advisories=${TOTAL_ADVISORIES}"
  echo "high_or_critical=${HIGH_OR_CRITICAL}"
  echo "abandoned_count=${ABANDONED_COUNT}"
  echo "ignored_count=${IGNORED_COUNT}"
  echo "artifact_run_dir=${RUN_DIR}"
  echo "artifact_weekly_dir=${WEEKLY_DIR}"
  echo "artifact_latest_dir=${LATEST_DIR}"
} > "${SUMMARY_TXT}"

echo "[PR78][VERIFY] scope=locked total_advisories=${TOTAL_ADVISORIES} high_or_critical=${HIGH_OR_CRITICAL} abandoned=${ABANDONED_COUNT} ignored=${IGNORED_COUNT}"
echo "[PR78][VERIFY] artifacts=${RUN_DIR}"

if [[ "${HIGH_OR_CRITICAL}" -gt 0 ]]; then
  fail "high/critical advisories detected; release is blocked"
fi

if [[ "$INVENTORY_STATUS" != pass ]]; then
  fail "installed dependencies are stale or vulnerable; sync with composer install and recheck"
fi

echo "[PR78][VERIFY] pass"
