#!/usr/bin/env bash
set -euo pipefail

root=${1:?Missing deployment root}
sha=${2:?Missing revision}
php_bin=${3:?Missing PHP command}
host=${4:?Missing healthcheck host}
resolve=${5:?Missing resolve mode}
[[ "$sha" =~ ^[0-9a-f]{40}$ && "$host" =~ ^[a-zA-Z0-9.-]+$ && "$resolve" =~ ^[01]$ ]]
backend="$(pwd -P)"
[[ "$backend" == "$(readlink -f "$root/releases")/"*/backend ]]
directory_manifest="$backend/content_assets/career/current/manifest.json"
manifest_hash="$(sha256sum "$directory_manifest" | cut -d ' ' -f 1)"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

curl_args=(--silent --show-error --fail --max-time 12)
if [[ "$resolve" = 1 ]]; then curl_args+=(--resolve "$host:443:127.0.0.1"); fi
assert_release() {
    [[ "$(readlink -f "$root/current")/backend" = "$backend" ]] || return 1
    [[ "$(tr -d '\r\n' < "$backend/../REVISION")" = "$sha" ]] || return 1
    [[ "$(sha256sum "$directory_manifest" | cut -d ' ' -f 1)" = "$manifest_hash" ]]
}
assert_http_release() {
    curl "${curl_args[@]}" "https://$host/revision" |
        jq -e --arg sha "$sha" '.revision == $sha' >/dev/null
}
read_page() {
    curl "${curl_args[@]}" "https://$host/api/v0.5/career/directory?locale=$1&per_page=15&page=1"
}
warm() {
    assert_release || return 1
    timeout --signal=TERM --kill-after=10s 300s sudo -n -u www-data -- "$php_bin" artisan \
        career:warm-public-authority-cache --json --no-interaction --no-ansi "$@"
}
paired_versions() {
    jq -er --arg field "$2" '
        [.entries.en[$field], .entries["zh-CN"][$field]] |
        if all(.[]; type == "string" and test("^[0-9A-HJKMNP-TV-Z]{26}$"))
        then join(",") else error("Career directory versions are unavailable") end
    ' "$1"
}
validate_readback() {
    local locale
    assert_http_release || return 1
    for locale in en zh-CN; do
        read_page "$locale" > "$tmp/$locale.after" || return 1
        jq -e -s --arg locale "$locale" '
            .[0] as $before | .[1] as $after | .[2].entries[$locale].titles_zh as $titles |
            ($before.pagination == $after.pagination)
            and ($before.facets == $after.facets)
            and ($before.items | length > 0)
            and (($before.items | map({slug, canonical_path, family}) | sort_by(.slug)) ==
                 ($after.items | map({slug, canonical_path, family}) | sort_by(.slug)))
            and all($after.items[]; . as $item | ($titles[$item.slug] | type == "string")
                and $item.title_zh == $titles[$item.slug]
                and ($locale != "zh-CN" or $item.title == $titles[$item.slug]))
        ' "$tmp/$locale.before" "$tmp/$locale.after" "$tmp/preview" >/dev/null || return 1
    done
    assert_release || return 1
    assert_http_release
}
assert_release
assert_http_release
echo 'career_directory_projection_phase=verify_active'
warm --verify-only > "$tmp/before"
previous="$(paired_versions "$tmp/before" active_version)"
echo 'career_directory_projection_phase=preview_names'
warm --directory-only --directory-names-only --dry-run > "$tmp/preview"
jq -e '.status == "dry-run" and all(.entries[]; .members > 0 and .detail_ready > 0)' "$tmp/preview" >/dev/null
for locale in en zh-CN; do
    read_page "$locale" > "$tmp/$locale.before"
done
echo 'career_directory_projection_phase=activate_names'
warm --directory-only --directory-names-only --expect-directory-active="$previous" > "$tmp/activated"
active="$(jq -er '
    [.entries[] | select(.locale == "en" or .locale == "zh-CN")] | sort_by(.locale) |
    if map(.locale) == ["en","zh-CN"] and all(.[]; .status == "cached" and
        (.version | type == "string" and test("^[0-9A-HJKMNP-TV-Z]{26}$")))
    then map(.version) | join(",") else error("Career directory activation receipt is invalid") end
' "$tmp/activated")"

if warm --verify-only > "$tmp/after" &&
    [[ "$(paired_versions "$tmp/after" active_version)" = "$active" ]] &&
    validate_readback; then
    echo 'career_directory_projection=activated_and_read_back locales=en,zh-CN'
    exit 0
fi

warm --restore-directory-lkg="$active,$previous" > "$tmp/restored"
warm --verify-only > "$tmp/restored_status"
[[ "$(paired_versions "$tmp/restored_status" active_version)" = "$previous" ]]
for locale in en zh-CN; do
    read_page "$locale" > "$tmp/$locale.restored"
    jq -e -s '.[0].pagination == .[1].pagination and .[0].items == .[1].items' \
        "$tmp/$locale.before" "$tmp/$locale.restored" >/dev/null
done
echo 'career_directory_projection=readback_failed_lkg_restored' >&2
exit 1
