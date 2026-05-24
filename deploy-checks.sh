#!/bin/bash
# =============================================================================
# deploy-checks.sh — post-deployment sanity checks for SHbyJM ecosystem sites
# =============================================================================
#
# Usage (from a site's deploy.sh):
#
#   export DEPLOY_SITE_DIR="/path/to/symfony"   # required
#   source /path/to/deploy-tools/deploy-checks.sh
#   run_all_checks
#
# The library is read-only and offline-safe — no network, no state mutation.
# All checks are non-blocking: failures surface as warnings and the script
# always exits 0. The summary line tells you how many warnings fired.
#
# Adding a new check: write a check_xxx() function that returns
#   0 → OK     (✅)
#   1 → WARN   (⚠️ ) — actionable issue, deployment may still be fine
#   2 → INFO   (ℹ️ ) — observed state, not a problem (e.g. capability missing)
# then register it at the bottom of run_all_checks().
# =============================================================================

# ---------------------------------------------------------------------------
# Re-source guard. Useful if a site's deploy.sh accidentally sources us twice.
# ---------------------------------------------------------------------------
if [ -n "${SHBYJM_DEPLOY_CHECKS_LOADED:-}" ]; then
    return 0 2>/dev/null || exit 0
fi
SHBYJM_DEPLOY_CHECKS_LOADED=1

# ---------------------------------------------------------------------------
# Colors. Disabled when stdout is not a TTY (CI/cron-friendly).
# ---------------------------------------------------------------------------
if [ -t 1 ]; then
    _C_GREEN='\033[0;32m'
    _C_YELLOW='\033[1;33m'
    _C_BLUE='\033[0;34m'
    _C_DIM='\033[2m'
    _C_RESET='\033[0m'
else
    _C_GREEN='' _C_YELLOW='' _C_BLUE='' _C_DIM='' _C_RESET=''
fi

# ---------------------------------------------------------------------------
# Configuration (overridable from the caller before run_all_checks).
# ---------------------------------------------------------------------------
DEPLOY_SITE_DIR="${DEPLOY_SITE_DIR:-$(pwd)}"
MESSENGER_BACKLOG_THRESHOLD="${MESSENGER_BACKLOG_THRESHOLD:-100}"

# Internal counters reset on each run_all_checks invocation.
_CHK_TOTAL=0
_CHK_WARN=0

# ---------------------------------------------------------------------------
# Output helpers
# ---------------------------------------------------------------------------
print_check() {
    # $1 = level (ok|warn|info)
    # $2 = short label (≤ 32 chars displayed)
    # $3 = message
    local level="$1" label="$2" message="$3"
    local icon color
    case "$level" in
        ok)   icon='[OK]  ' ; color="$_C_GREEN" ;;
        warn) icon='[WARN]' ; color="$_C_YELLOW" ;;
        info) icon='[INFO]' ; color="$_C_BLUE" ;;
        *)    icon='[??]  ' ; color="$_C_RESET" ;;
    esac
    printf "  ${color}%s${_C_RESET}  %-32s  %s\n" "$icon" "$label" "$message"
}

# ---------------------------------------------------------------------------
# Internal helpers
# ---------------------------------------------------------------------------

# Read a variable from a .env-style file. Strips surrounding quotes.
# Echoes empty string if missing.
_read_env_var() {
    local var_name="$1" file="$2"
    [ -f "$file" ] || return 0
    local line
    line=$(grep -E "^${var_name}=" "$file" 2>/dev/null | tail -n 1)
    [ -z "$line" ] && return 0
    local value="${line#*=}"
    # Strip optional surrounding single or double quotes.
    value="${value%\"}" ; value="${value#\"}"
    value="${value%\'}" ; value="${value#\'}"
    printf '%s' "$value"
}

# Detect a usable PHP binary (cPanel paths first, then PATH).
# Echoes the binary; empty string on failure.
_detect_php_bin() {
    local candidates=(
        "/opt/cpanel/ea-php84/root/usr/bin/php"
        "/opt/cpanel/ea-php83/root/usr/bin/php"
        "/opt/cpanel/ea-php82/root/usr/bin/php"
        "/usr/local/bin/php"
        "php"
    )
    local c
    for c in "${candidates[@]}"; do
        if command -v "$c" >/dev/null 2>&1 || [ -x "$c" ]; then
            printf '%s' "$c"
            return 0
        fi
    done
}

# ---------------------------------------------------------------------------
# Checks (each returns 0 OK / 1 WARN / 2 INFO and prints its own line)
# ---------------------------------------------------------------------------

check_env_local_exists() {
    local f="${DEPLOY_SITE_DIR}/.env.local"
    if [ -f "$f" ]; then
        print_check ok ".env.local" "present"
        return 0
    fi
    print_check warn ".env.local" "missing at ${f} — production secrets won't load"
    return 1
}

check_meta_capi_consistency() {
    local f="${DEPLOY_SITE_DIR}/.env.local"
    if [ ! -f "$f" ]; then
        print_check info "Meta CAPI consistency" ".env.local absent — skipped"
        return 2
    fi
    local enabled token
    enabled=$(_read_env_var META_CAPI_ENABLED "$f")
    token=$(_read_env_var META_CAPI_ACCESS_TOKEN "$f")
    if [ "$enabled" = "1" ] && [ -z "$token" ]; then
        print_check warn "Meta CAPI consistency" "META_CAPI_ENABLED=1 but META_CAPI_ACCESS_TOKEN empty — events will fail silently"
        return 1
    fi
    print_check ok "Meta CAPI consistency" "enabled=${enabled:-0}, token=$([ -n "$token" ] && echo 'set' || echo 'unset')"
    return 0
}

check_meta_pixel_consistency() {
    local f="${DEPLOY_SITE_DIR}/.env.local"
    if [ ! -f "$f" ]; then
        print_check info "Meta Pixel consistency" ".env.local absent — skipped"
        return 2
    fi
    local enabled pixel_id
    enabled=$(_read_env_var META_PIXEL_ENABLED "$f")
    pixel_id=$(_read_env_var META_PIXEL_ID "$f")
    if [ "$enabled" = "1" ] && [ -z "$pixel_id" ]; then
        print_check warn "Meta Pixel consistency" "META_PIXEL_ENABLED=1 but META_PIXEL_ID empty — browser bootstrap will no-op"
        return 1
    fi
    print_check ok "Meta Pixel consistency" "enabled=${enabled:-0}, pixel_id=$([ -n "$pixel_id" ] && echo 'set' || echo 'unset')"
    return 0
}

check_var_log_writable() {
    local d="${DEPLOY_SITE_DIR}/var/log"
    if [ ! -d "$d" ]; then
        print_check warn "var/log writable" "${d} does not exist — Symfony cannot log"
        return 1
    fi
    if [ -w "$d" ]; then
        print_check ok "var/log writable" "$d"
        return 0
    fi
    print_check warn "var/log writable" "${d} exists but is not writable by $(whoami)"
    return 1
}

check_bundles_published() {
    local vendor_dir="${DEPLOY_SITE_DIR}/vendor/shbyjm"
    if [ ! -d "$vendor_dir" ]; then
        print_check info "SHbyJM bundles published" "no vendor/shbyjm — nothing to publish"
        return 2
    fi

    # Two layouts: Symfony default (public/bundles/) or cPanel-style (public_html/bundles/).
    local publish_dir=""
    for candidate in \
        "${DEPLOY_SITE_DIR}/public/bundles" \
        "${DEPLOY_SITE_DIR}/public_html/bundles" \
        "${DEPLOY_SITE_DIR}/../public_html/bundles"
    do
        if [ -d "$candidate" ]; then
            publish_dir="$candidate"
            break
        fi
    done

    if [ -z "$publish_dir" ]; then
        print_check warn "SHbyJM bundles published" "no public[/_html]/bundles/ directory found — assets:install never ran?"
        return 1
    fi

    local missing=() bundle public_resources expected
    for bundle in "$vendor_dir"/*; do
        [ -d "$bundle" ] || continue
        public_resources="${bundle}/Resources/public"
        # Only consider bundles that actually ship public assets.
        if [ -d "$public_resources" ] && [ -n "$(ls -A "$public_resources" 2>/dev/null)" ]; then
            # Symfony convention: published dir is the bundle's short name in lower case,
            # without the "Bundle" suffix. We can't reliably compute it from the vendor
            # directory name alone, so we accept any non-empty subdir whose name STARTS
            # WITH the vendor-dir basename (e.g. conversion-tracking → shbyjmconversiontracking).
            # Looser heuristic: just check the bundles/ dir is not empty when bundles
            # with public assets exist.
            expected=$(basename "$bundle")
            # Compact form: shbyjm<package> (no dashes) — Symfony's default
            # `assets:install` derives the published path from the bundle class name.
            local guess="shbyjm${expected//-/}"
            if [ ! -d "${publish_dir}/${guess}" ] && \
               ! find "$publish_dir" -maxdepth 1 -type d -iname "shbyjm${expected//-/}*" 2>/dev/null | grep -q .
            then
                missing+=("$expected")
            fi
        fi
    done

    if [ ${#missing[@]} -gt 0 ]; then
        print_check warn "SHbyJM bundles published" "${#missing[@]} bundle(s) without published assets: ${missing[*]}"
        return 1
    fi
    print_check ok "SHbyJM bundles published" "all bundles with public/ have entries under $(basename "$(dirname "$publish_dir")")/bundles/"
    return 0
}

check_migrations_up_to_date() {
    local php_bin
    php_bin=$(_detect_php_bin)
    if [ -z "$php_bin" ]; then
        print_check info "Doctrine migrations" "PHP not found — skipped"
        return 2
    fi
    if [ ! -f "${DEPLOY_SITE_DIR}/bin/console" ]; then
        print_check info "Doctrine migrations" "bin/console absent — skipped"
        return 2
    fi
    local output rc
    output=$("$php_bin" "${DEPLOY_SITE_DIR}/bin/console" doctrine:migrations:status --no-interaction --env=prod 2>&1) || rc=$?
    rc="${rc:-0}"
    if [ "$rc" -ne 0 ]; then
        print_check info "Doctrine migrations" "status command failed (rc=$rc) — likely no DB connection"
        return 2
    fi
    # Symfony Migrations 3.x: "New Migrations: N"
    local new_count
    new_count=$(printf '%s\n' "$output" | grep -iE "^\s*(New Migrations|Available Migrations|Pending)" | head -n 1 | grep -oE '[0-9]+' | head -n 1)
    new_count="${new_count:-0}"
    if [ "$new_count" -gt 0 ]; then
        print_check warn "Doctrine migrations" "${new_count} pending migration(s) — run doctrine:migrations:migrate"
        return 1
    fi
    print_check ok "Doctrine migrations" "up to date"
    return 0
}

check_messenger_backlog() {
    local php_bin
    php_bin=$(_detect_php_bin)
    if [ -z "$php_bin" ]; then
        print_check info "Messenger backlog" "PHP not found — skipped"
        return 2
    fi
    if [ ! -f "${DEPLOY_SITE_DIR}/bin/console" ]; then
        print_check info "Messenger backlog" "bin/console absent — skipped"
        return 2
    fi
    local output rc
    output=$("$php_bin" "${DEPLOY_SITE_DIR}/bin/console" \
        doctrine:query:sql 'SELECT COUNT(*) AS c FROM messenger_messages' \
        --no-interaction --env=prod 2>&1) || rc=$?
    rc="${rc:-0}"
    if [ "$rc" -ne 0 ]; then
        # Likely "table doesn't exist" (no async transport configured) or no DB.
        print_check info "Messenger backlog" "table not queryable — async transport probably not used"
        return 2
    fi
    local count
    count=$(printf '%s\n' "$output" | grep -oE '[0-9]+' | tail -n 1)
    count="${count:-0}"
    if [ "$count" -ge "$MESSENGER_BACKLOG_THRESHOLD" ]; then
        print_check warn "Messenger backlog" "${count} message(s) waiting (threshold ${MESSENGER_BACKLOG_THRESHOLD}) — check that messenger:consume workers are running"
        return 1
    fi
    print_check ok "Messenger backlog" "${count} message(s) pending (threshold ${MESSENGER_BACKLOG_THRESHOLD})"
    return 0
}

check_cron_workers() {
    if ! command -v crontab >/dev/null 2>&1; then
        print_check info "Cron workers" "crontab command unavailable — skipped"
        return 2
    fi
    local cron_dump rc
    cron_dump=$(crontab -l 2>&1) || rc=$?
    rc="${rc:-0}"
    if [ "$rc" -ne 0 ]; then
        print_check info "Cron workers" "crontab -l returned rc=$rc — likely no crontab or restricted shell"
        return 2
    fi
    local missing=() transport
    # Transports to check for. Extend here when adding new ones.
    for transport in async conversion_tracking; do
        if ! printf '%s\n' "$cron_dump" | grep -E "messenger:consume[[:space:]].*\b${transport}\b" >/dev/null 2>&1; then
            missing+=("$transport")
        fi
    done
    if [ ${#missing[@]} -gt 0 ]; then
        print_check warn "Cron workers" "no cron entry for messenger:consume ${missing[*]} — messages will pile up"
        return 1
    fi
    print_check ok "Cron workers" "messenger:consume entries found for async + conversion_tracking"
    return 0
}

# ---------------------------------------------------------------------------
# Runner
# ---------------------------------------------------------------------------

# Run all checks, print a summary, and always exit / return 0.
# Tolerates `set -e` in the calling deploy.sh by disabling it locally and
# restoring afterwards — a single failing check must never abort the deploy.
run_all_checks() {
    # Save and disable errexit so a non-zero return from a check is not fatal.
    local _had_errexit=0
    case $- in *e*) _had_errexit=1 ;; esac
    set +e

    _CHK_TOTAL=0
    _CHK_WARN=0

    echo "  Site dir: ${DEPLOY_SITE_DIR}"
    echo ""

    local check
    for check in \
        check_env_local_exists \
        check_meta_capi_consistency \
        check_meta_pixel_consistency \
        check_var_log_writable \
        check_bundles_published \
        check_migrations_up_to_date \
        check_messenger_backlog \
        check_cron_workers
    do
        _CHK_TOTAL=$((_CHK_TOTAL + 1))
        "$check"
        # 1 = warn, 0 = ok, 2 = info — only 1 counts as a warning.
        if [ $? -eq 1 ]; then
            _CHK_WARN=$((_CHK_WARN + 1))
        fi
    done

    echo ""
    if [ "$_CHK_WARN" -eq 0 ]; then
        printf "  ${_C_GREEN}%d/%d checks passed${_C_RESET}  ${_C_DIM}(no warning)${_C_RESET}\n" \
            "$_CHK_TOTAL" "$_CHK_TOTAL"
    else
        printf "  ${_C_YELLOW}%d warning(s)${_C_RESET} over ${_CHK_TOTAL} checks  ${_C_DIM}(deployment did not abort — review above)${_C_RESET}\n" \
            "$_CHK_WARN"
    fi

    # Restore errexit if the caller had it on.
    [ "$_had_errexit" -eq 1 ] && set -e

    return 0
}
