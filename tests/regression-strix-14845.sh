#!/usr/bin/env bash
#
# Regression test for STRIX-14845 (CWE-79, stored XSS).
#
# Asserts two things about the order-creation handler:
#   1. The front-end `?page_id=` URL no longer emits the order-creation JSON
#      payload at all (the handler is scoped to the AJAX endpoint).
#   2. The JSON endpoint itself delivers application/json + nosniff and
#      hex-escapes HTML-significant characters from post meta.
#
# Usage: tests/regression-strix-14845.sh [base_url] [wp_cli_phar] [wp_root]
#
set -u

BASE_URL="${1:-http://localhost:8888/woo}"
WP_CLI="${2:-/Applications/MAMP/htdocs/woo/wp-cli.phar}"
WP_ROOT="${3:-/Applications/MAMP/htdocs/woo}"

PAYLOAD='<img src=x onerror=document.body.innerHTML="XSS_PROOF">'
FAILURES=0

fail() { echo "FAIL: $*"; FAILURES=$((FAILURES + 1)); }
pass() { echo "PASS: $*"; }

wp() { php "$WP_CLI" --path="$WP_ROOT" --allow-root "$@" 2>/dev/null; }

# --- fixture: a non-public post with a markup payload in post meta ----------
POST_ID=$(wp post create --post_type=post --post_status=draft --post_title='xss-regression' --porcelain | tail -1)
[ -n "$POST_ID" ] || { echo "FATAL: could not create fixture post"; exit 2; }
wp post meta add "$POST_ID" amount 100       >/dev/null
wp post meta add "$POST_ID" name "$PAYLOAD"  >/dev/null
wp post meta add "$POST_ID" description 'xss-regression' >/dev/null

cleanup() { wp post delete "$POST_ID" --force >/dev/null; }
trap cleanup EXIT

echo "fixture post: $POST_ID"
echo

# --- 1. front-end ?page_id= must not leak the order-creation JSON -----------
FRONT_BODY=$(curl -s "$BASE_URL/?page_id=$POST_ID")

if printf '%s' "$FRONT_BODY" | grep -q '"order_id"'; then
    fail "front-end ?page_id= still emits the order-creation JSON body"
else
    pass "front-end ?page_id= does not emit the order-creation JSON body"
fi

if printf '%s' "$FRONT_BODY" | grep -q 'onerror='; then
    fail "front-end ?page_id= response contains the raw XSS payload"
else
    pass "front-end ?page_id= response contains no raw XSS payload"
fi

# --- 2. the JSON endpoint must be JSON, nosniff, and hex-encoded -----------
JSON_URL="$BASE_URL/wp-admin/admin-post.php?action=create_order&page_id=$POST_ID"
JSON_HDR=$(curl -s -D - -o /tmp/rzp_regression_body.txt "$JSON_URL")
JSON_BODY=$(cat /tmp/rzp_regression_body.txt)

if printf '%s' "$JSON_HDR" | grep -qi '^content-type: *application/json'; then
    pass "order-creation response is application/json"
else
    fail "order-creation response is not application/json"
fi

if printf '%s' "$JSON_HDR" | grep -qi '^x-content-type-options: *nosniff'; then
    pass "order-creation response sends X-Content-Type-Options: nosniff"
else
    fail "order-creation response is missing X-Content-Type-Options: nosniff"
fi

if printf '%s' "$JSON_BODY" | grep -q '<img'; then
    fail "order-creation body contains a raw <img tag (not HTML-escaped)"
else
    pass "order-creation body has no raw <img tag"
fi

if printf '%s' "$JSON_BODY" | grep -qi '\\u003cimg'; then
    pass "order-creation body hex-escapes HTML-significant characters"
else
    fail "order-creation body does not hex-escape HTML-significant characters"
fi

# --- 3. the JSON endpoint must not depend on the request's script shape ------
# Scoping is done by the admin_post_* hooks, which WordPress fires only for
# admin-post.php. A guard keyed on SCRIPT_NAME breaks behind proxies that
# rewrite the path, so prove a path-suffixed request still reaches the handler.
PROXIED_URL="$BASE_URL/wp-admin/admin-post.php/create_order?action=create_order&page_id=$POST_ID"
PROXIED_BODY=$(curl -s "$PROXIED_URL")

if printf '%s' "$PROXIED_BODY" | grep -q '"order_id"'; then
    pass "order creation works for a path-suffixed admin-post request (proxy-safe)"
else
    fail "order creation breaks when the request path is rewritten (not proxy-safe)"
fi

echo
if [ "$FAILURES" -eq 0 ]; then
    echo "ALL CHECKS PASSED"
    exit 0
fi
echo "$FAILURES CHECK(S) FAILED"
exit 1
