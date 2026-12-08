#!/bin/bash
# The admin screens after the move to coinsnap-core, over HTTP, against a THROWAWAY WordPress with this plugin active:
#   BASE=http://localhost:8472 WP=/path/to/wp-cli-wrapper /bin/bash tests/admin-screens-test.sh
#
#   (optional) DEBUG_CAT='docker exec <container> cat /var/www/html/wp-content/debug.log'
# Same site set-up as tests/admin-e2e-test.sh (admin / admin-pass-test, sub / sub-pass-test, the fake providers and
# the request guard as mu-plugins). Replaces tests/donation-list-test.php: the Donations page is now coinsnap-core's
# transactions page over the plugin's rows in {prefix}coinsnap_crowdfunding_payments (no API call), at the address
# of 1.2.1. Each of the 10 checks of donation-list-test.php is restated (marked "1.2.1:" where core's page differs),
# plus the settings and logs pages. Written for bash 3.2; the wp-cli wrapper is never used inside a pipe.

BASE=${BASE:?set BASE}
WP=${WP:?set WP}
TMP=$(mktemp -d)
PASS=0
FAIL=0
t() { if [ "$2" = "0" ]; then echo "PASS $1"; PASS=$((PASS + 1)); else echo "FAIL $1${3:+ -- $3}"; FAIL=$((FAIL + 1)); fi; }
yes_if() { if "$@"; then echo 0; else echo 1; fi; }
login() {
	curl -s -c "$3" -b "$3" -o /dev/null "$BASE/wp-login.php"
	curl -s -c "$3" -b "$3" -o /dev/null --data-urlencode "log=$1" --data-urlencode "pwd=$2" -d 'wp-submit=Log+In&testcookie=1' "$BASE/wp-login.php"
}
provider_calls() {
	local log
	log=$($WP option get e2e_http_log --format=json 2>/dev/null)
	printf '%s' "$log" | php -r '$j = json_decode(stream_get_contents(STDIN), true); echo is_array($j) ? count(array_filter($j, function ($r) { return in_array($r[1], array("app.coinsnap.io", "btcpay.fake.test"), true); })) : 0;'
}
ADMIN=$TMP/admin.jar
SUB=$TMP/sub.jar
login admin admin-pass-test "$ADMIN"
login sub sub-pass-test "$SUB"
S0='{"payment_provider":"btcpay","coinsnap_store_id":"STORE1","coinsnap_api_key":"TESTKEY_abcd1234","btcpay_host":"https://btcpay.fake.test","btcpay_api_key":"BTCKEY_fake5678","btcpay_store_id":"BTCSTORE1","theme":"light","log_level":"info"}'
$WP option update coinsnap_bitcoin_crowdfunding_options "$S0" --format=json >/dev/null
CORE=wp_coinsnap_crowdfunding_payments

# Rows as the plugin writes them (one campaign, three donations), and a row in another Coinsnap plugin's table.
CF=$($WP post create --post_type=coinsnap-cfs --post_status=publish --post_title='Save the bees' --porcelain)
$WP db query "DELETE FROM $CORE WHERE payment_invoice_id LIKE 'ASinv%'" >/dev/null
$WP db query "INSERT INTO $CORE (source_id, transaction_id, customer_name, customer_email, amount, currency, payment_provider, payment_invoice_id, payment_status, payment_url, created_at) VALUES
 ($CF, 'ASinvPaidOLD', 'Ana', 'ana@example.test', 1500, 'SATS', 'btcpay', 'ASinvPaidOLD', 'paid', 'https://btcpay.fake.test/invoices/ASinvPaidOLD', '2026-11-01 10:00:00'),
 ($CF, 'ASinvPaidNEW', 'Bo', 'bo@example.test', 2500, 'SATS', 'btcpay', 'ASinvPaidNEW', 'paid', 'https://btcpay.fake.test/invoices/ASinvPaidNEW', '2026-11-02 10:00:00'),
 ($CF, 'ASinvUnpaid', '', '', 700, 'SATS', 'btcpay', 'ASinvUnpaid', 'unpaid', 'https://btcpay.fake.test/invoices/ASinvUnpaid', '2026-11-03 10:00:00')" >/dev/null
$WP db query "CREATE TABLE IF NOT EXISTS wp_coinsnap_other_payments (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, payment_invoice_id VARCHAR(190), payment_status VARCHAR(20))" >/dev/null
$WP db query "INSERT INTO wp_coinsnap_other_payments (payment_invoice_id, payment_status) VALUES ('ASinvOtherPlugin', 'paid')" >/dev/null

page() { curl -s -b "$1" -o "$TMP/$3.html" -w '%{http_code}' "$BASE/wp-admin/admin.php?page=$2"; }

# ------------------------------------------------------------------------------------------ Donations
# One admin page first: the plugin's once-only webhook check after an update/install may ask the provider then.
curl -s -b "$ADMIN" -o /dev/null "$BASE/wp-admin/"
before=$(provider_calls)
code=$(page "$ADMIN" coinsnap-bitcoin-crowdfunding-donation-list don)
t '[6.2] an administrator opens Donations at the address of 1.2.1 (coinsnap-core transactions page)' "$(yes_if test "$code" = 200 -a -n "$(grep -o 'All Statuses' "$TMP/don.html")")" "HTTP $code"
t '[6.2] the donations are listed' "$(yes_if sh -c "grep -q ASinvPaidNEW '$TMP/don.html' && grep -q ASinvPaidOLD '$TMP/don.html'")"
NEW=$(grep -n ASinvPaidNEW "$TMP/don.html" | head -1 | cut -d: -f1)
OLD=$(grep -n ASinvPaidOLD "$TMP/don.html" | head -1 | cut -d: -f1)
t '[6.2] newest first' "$(yes_if test -n "$NEW" -a -n "$OLD" -a "${NEW:-0}" -lt "${OLD:-0}")" "lines $NEW / $OLD"
t '[6.2] the row shows the amount and the campaign name' "$(yes_if sh -c "grep -q '1500 SATS' '$TMP/don.html' && grep -q 'Save the bees' '$TMP/don.html'")"
t "[6.2] the page asks the payment provider nothing (rows come from the plugin's table)" "$(yes_if test "$(provider_calls)" = "$before")"
# 1.2.1: unpaid invoices were not listed. Core's page lists every donation with its status; the Paid filter hides the rest.
t '[6.2] 1.2.1 hid unpaid invoices: now they are listed as Unpaid' "$(yes_if grep -q 'csc-status-unpaid' "$TMP/don.html")"
FNONCE=$(sed -n 's/.*name="_wpnonce" value="\([0-9a-f]*\)".*/\1/p' "$TMP/don.html" | head -1)
curl -s -b "$ADMIN" -o "$TMP/paid.html" "$BASE/wp-admin/admin.php?page=coinsnap-bitcoin-crowdfunding-donation-list&_wpnonce=$FNONCE&payment_status=paid&source_id=$CF"
t '[6.2] the Paid filter for this campaign lists the paid donations only' "$(yes_if sh -c "grep -q ASinvPaidNEW '$TMP/paid.html' && ! grep -q ASinvUnpaid '$TMP/paid.html'")"
t '[6.2] campaigns are the sources of the filter' "$(yes_if grep -q "value=\"$CF\"" "$TMP/don.html")"
t "[6.2] another plugin's donations are not listed" "$(yes_if sh -c "! grep -q ASinvOtherPlugin '$TMP/don.html'")"
t "[6.5] btcpay: the invoice link goes to the merchant's BTCPay Server" "$(yes_if grep -q 'href="https://btcpay.fake.test/invoices/ASinvPaidNEW"' "$TMP/don.html")"
t '[6.5] btcpay: no link to another BTCPay Server' "$(yes_if sh -c "! grep -q 'btcpay.coincharge.io' '$TMP/don.html'")"
curl -s -b "$ADMIN" -o "$TMP/none.html" "$BASE/wp-admin/admin.php?page=coinsnap-bitcoin-crowdfunding-donation-list&_wpnonce=$FNONCE&payment_status=refunded"
t '[6.2] nothing to show: "No transactions found." (1.2.1: "No donations found.")' "$(yes_if grep -q 'No transactions found.' "$TMP/none.html")"
code=$(page "$SUB" coinsnap-bitcoin-crowdfunding-donation-list subdon)
t '[3.6c] a subscriber does not get the Donations page' "$(yes_if sh -c "test '$code' != 200 || ! grep -q ASinvPaidNEW '$TMP/subdon.html'")" "HTTP $code"

# ------------------------------------------------------------------------------------------ Settings
LOC=$(curl -s -b "$ADMIN" -o /dev/null -w '%{http_code} %{redirect_url}' "$BASE/wp-admin/admin.php?page=coinsnap-bitcoin-crowdfunding-settings")
t "[B4] core's settings address ?page=coinsnap-bitcoin-crowdfunding-settings forwards to the settings page ($LOC)" "$(yes_if test "$LOC" = "302 $BASE/wp-admin/admin.php?page=coinsnap-bitcoin-crowdfunding")"
code=$(page "$ADMIN" coinsnap-bitcoin-crowdfunding set)
t "[B4] the settings page opens at ?page=coinsnap-bitcoin-crowdfunding (core's page)" "$(yes_if sh -c "test '$code' = 200 && grep -q 'coinsnap_bitcoin_crowdfunding_options\[payment_provider\]' '$TMP/set.html'")" "HTTP $code"
t "[3.5b, core 1.1.0 settings page] ... and prints neither saved key" "$(yes_if sh -c "! grep -q -e TESTKEY_abcd1234 -e BTCKEY_fake5678 '$TMP/set.html'")"
ACTIVE=$($WP eval 'echo coinsnap_core_active()["url"];')
t "[plan 2 Review Focus 3] core's admin script and style come from the running core copy" "$(yes_if sh -c "grep -q '${ACTIVE}assets/js/admin.js' '$TMP/set.html' && grep -q '${ACTIVE}assets/css/admin.css' '$TMP/set.html'")" "$ACTIVE"
t '[B4] the settings page offers "Check and connect webhook" (as 1.2.1)' "$(yes_if grep -q 'action=coinsnap_bitcoin_crowdfunding_register_webhook' "$TMP/set.html")"
t '[B4] the theme setting of the campaigns is on the page' "$(yes_if grep -q 'coinsnap_bitcoin_crowdfunding_options\[theme\]' "$TMP/set.html")"
# core 1.3.0 Fix: the same BTCPay server written differently (case, trailing slash) with an empty key field keeps the key.
ON=$(sed -n 's/.*name="_wpnonce" value="\([0-9a-f]*\)".*/\1/p' "$TMP/set.html" | head -1)
OP=$(sed -n "s/.*name=[\"']option_page[\"'] value=[\"']\([^\"']*\)[\"'].*/\1/p" "$TMP/set.html" | head -1)
O=coinsnap_bitcoin_crowdfunding_options
curl -s -b "$ADMIN" -o /dev/null "$BASE/wp-admin/options.php" --data-urlencode "option_page=$OP" -d action=update --data-urlencode "_wpnonce=$ON" \
	-d "$O[payment_provider]=btcpay" -d "$O[btcpay_host]=https://BTCPay.Fake.Test/" -d "$O[btcpay_api_key]=" -d "$O[btcpay_store_id]=BTCSTORE1" -d "$O[coinsnap_api_key]="
KEY=$($WP option pluck $O btcpay_api_key 2>/dev/null)
t '[core 1.3.0 Fix] the BTCPay host saved with other case and a trailing slash, key field empty: the key is kept' "$(yes_if test "$KEY" = BTCKEY_fake5678)" "key now: $KEY"
$WP option update $O "$S0" --format=json >/dev/null
code=$(page "$SUB" coinsnap-bitcoin-crowdfunding subset)
t '[3.6c] a subscriber does not get the settings page' "$(yes_if sh -c "test '$code' != 200 || ! grep -q 'payment_provider' '$TMP/subset.html'")" "HTTP $code"

# M8: a 1.2.1 webhook whose move the provider refused is shown as such, with the reason, not as "connected".
MOVE='{"coinsnap":{"id":"77","store":"STORE1"}}'
$WP option update coinsnap_bitcoin_crowdfunding_webhook_move "$MOVE" --format=json >/dev/null
$WP option update coinsnap_bitcoin_crowdfunding_webhook_move_error 'Too many webhook URL changes today.' >/dev/null
$WP transient set coinsnap_bitcoin_crowdfunding_webhook_move_wait 1 3600 >/dev/null
$WP option patch update coinsnap_bitcoin_crowdfunding_options payment_provider coinsnap >/dev/null
code=$(page "$ADMIN" coinsnap-bitcoin-crowdfunding pend)
t '[M8] a refused move: the settings page says the webhook is still at the old address and gives the reason' "$(yes_if sh -c "grep -q 'still at the address of the previous version' '$TMP/pend.html' && grep -q 'Too many webhook URL changes today.' '$TMP/pend.html' && ! grep -q 'Webhook: connected' '$TMP/pend.html'")" "HTTP $code"
$WP option delete coinsnap_bitcoin_crowdfunding_webhook_move coinsnap_bitcoin_crowdfunding_webhook_move_error >/dev/null
$WP transient delete coinsnap_bitcoin_crowdfunding_webhook_move_wait >/dev/null
$WP option update coinsnap_bitcoin_crowdfunding_options "$S0" --format=json >/dev/null

# M5: the test files do nothing when requested over HTTP.
for f in core-bundle-test.php static-checks-test.php security-rows-test.php; do
	BODY=$(curl -s "$BASE/wp-content/plugins/coinsnap-bitcoin-crowdfunding/tests/$f?x+--verify")
	t "[M5] GET tests/$f over HTTP runs nothing (empty answer)" "$(yes_if test -z "$BODY")" "$(printf '%s' "$BODY" | head -c 120)"
done

# ------------------------------------------------------------------------------------------ Logs
$WP eval 'coinsnap_bitcoin_crowdfunding_log("security", "bad signature", "ASlogInvoice1");' >/dev/null
code=$(page "$ADMIN" coinsnap-bitcoin-crowdfunding-logs logs)
t "[core 1.1.0 log files] the Logs page opens for the administrator and shows the plugin's lines" "$(yes_if sh -c "test '$code' = 200 && grep -q 'reason=bad signature' '$TMP/logs.html' && grep -q 'crowdfunding-logs/crowdfunding-' '$TMP/logs.html'")" "HTTP $code"
t '[core 1.1.0 log files] the log file has a per-site random name' "$(yes_if sh -c "! grep -q 'crowdfunding-logs/crowdfunding.log<' '$TMP/logs.html'")"
code=$(page "$SUB" coinsnap-bitcoin-crowdfunding-logs sublogs)
t '[core 1.1.0 logs page manage_options] a subscriber does not get the Logs page' "$(yes_if sh -c "test '$code' != 200 || ! grep -q 'bad signature' '$TMP/sublogs.html'")" "HTTP $code"
DIRFILES=$($WP eval '$d = wp_upload_dir()["basedir"] . "/crowdfunding-logs/"; echo implode(",", array_filter(array(".htaccess", "index.php"), function ($f) use ($d) { return is_file($d . $f); }));')
t '[core 1.1.0 log files] the log folder has .htaccess and index.php' "$(yes_if test "$DIRFILES" = '.htaccess,index.php')" "$DIRFILES"

# ------------------------------------------------------------------------------------------ Removed code
GONE=$($WP eval 'echo (class_exists("Coinsnap_Bitcoin_Crowdfunding_Security") || class_exists("Coinsnap_Bitcoin_Crowdfunding_Donation_List")) ? "present" : "gone";')
t "[B4] the plugin's own security class and API-based donation list are gone" "$(yes_if test "$GONE" = gone)"
# DEBUG_CAT (optional): a command printing the site's wp-content/debug.log (WP_DEBUG_LOG on).
if [ -n "$DEBUG_CAT" ]; then
	# WordPress's own update checks (wp_version_check, wp_update_*) fail on a test site without internet: not counted.
	NOTICES=$($DEBUG_CAT 2>/dev/null | grep -i -E 'PHP (Warning|Notice|Deprecated|Fatal)' | grep -c -v -e wp_version_check -e wp_update_)
	t '[B4] no PHP warning, notice or deprecation on these pages (from any file)' "$(yes_if test "${NOTICES:-0}" = 0)" "$NOTICES lines in debug.log"
fi

$WP db query "DELETE FROM $CORE WHERE payment_invoice_id LIKE 'ASinv%'" >/dev/null
$WP db query "DROP TABLE wp_coinsnap_other_payments" >/dev/null
$WP post delete "$CF" --force >/dev/null
rm -rf "$TMP"
echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" = 0 ]
