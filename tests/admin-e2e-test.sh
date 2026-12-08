#!/bin/bash
# Admin, BTCPay-connect and page-source checks over HTTP, against a THROWAWAY WordPress with this plugin active:
#   BASE=http://localhost:8472 WP=/path/to/wp-cli-wrapper /bin/bash tests/admin-e2e-test.sh
#
# BASE: the site's address, reachable with curl from here. WP: a command that runs wp-cli on that site.
# The site needs an administrator admin / admin-pass-test, a subscriber sub / sub-pass-test, and these
# mu-plugins: a fake Coinsnap API (_shared/fake-coinsnap-mu-plugin.php: store STORE1, key TESTKEY_abcd1234),
# a fake BTCPay Server (https://btcpay.fake.test, store BTCSTORE1, keys in option fake_btcpay_keys) and a request
# guard that records every outgoing request in option e2e_http_log and blocks everything else (the fakes from
# the Invoice-form migration, tests/fixtures/mu/ there; copies in docker-evidence/mu-src/ here).
# It overwrites the plugin's settings (both the 1.2.1 keys provider/btcpay_url and coinsnap-core's
# payment_provider/btcpay_host, so each version reads its own), never a real store.
#
# It drives the plugin only through what a browser does (wp-admin pages, options.php, admin-ajax.php,
# admin-post.php, the BTCPay callback URL, public pages), so it runs unchanged on 1.2.1 and after the move
# to coinsnap-core; form field names and nonces are read from the rendered pages. Each check names its
# row in the parity ledger in brackets. Written for bash 3.2 (macOS): JSON is kept in variables, never
# inline in a quoted $( ... ); the wp-cli wrapper is never used inside a pipe.

BASE=${BASE:?set BASE}
WP=${WP:?set WP}
TMP=$(mktemp -d)
PASS=0
FAIL=0
OPT=coinsnap_bitcoin_crowdfunding_options
t() { # t "name" <0|1> [detail]
	if [ "$2" = "0" ]; then echo "PASS $1"; PASS=$((PASS + 1)); else echo "FAIL $1${3:+ -- $3}"; FAIL=$((FAIL + 1)); fi
}
yes_if() { if "$@"; then echo 0; else echo 1; fi; }
json_get() { # json_get <php expression on $j> < json
	php -r '$j = json_decode(stream_get_contents(STDIN), true); $v = '"$1"'; echo is_scalar($v) || $v === null ? (string) $v : json_encode($v);'
}
setting() { # setting <core key> [1.2.1 key]: the saved value, read under the core key, else the 1.2.1 key
	local v
	v=$($WP option pluck $OPT "$1" 2>/dev/null)
	if [ -z "$v" ] && [ -n "$2" ]; then v=$($WP option pluck $OPT "$2" 2>/dev/null); fi
	printf '%s' "$v"
}
provider_calls() { # requests to the payment providers recorded so far
	local log
	log=$($WP option get e2e_http_log --format=json 2>/dev/null)
	printf '%s' "$log" | json_get 'is_array($j) ? count(array_filter($j, function ($r) { return in_array($r[1], array("app.coinsnap.io", "btcpay.fake.test"), true); })) : 0'
}

PERMS4='["btcpay.store.canviewinvoices:BTCSTORE1","btcpay.store.cancreateinvoice:BTCSTORE1","btcpay.store.canviewstoresettings:BTCSTORE1","btcpay.store.webhooks.canmodifywebhooks:BTCSTORE1"]'
KEYS='{"BTCKEY_fake5678":'$PERMS4',"BTCKEY_good2":'$PERMS4',"BTCKEY_wide":["btcpay.server.canmodifyserversettings","btcpay.store.canviewinvoices:BTCSTORE1"],"BTCKEY_two":["btcpay.store.canviewinvoices:BTCSTORE1","btcpay.store.cancreateinvoice:BTCSTORE1","btcpay.store.canviewstoresettings:BTCSTORE1","btcpay.store.webhooks.canmodifywebhooks:BTCSTORE1","btcpay.store.canviewinvoices:OTHERSTORE"]}'
S0='{"provider":"coinsnap","payment_provider":"coinsnap","coinsnap_store_id":"STORE1","coinsnap_api_key":"TESTKEY_abcd1234","btcpay_url":"https://btcpay.fake.test","btcpay_host":"https://btcpay.fake.test","btcpay_api_key":"BTCKEY_fake5678","btcpay_store_id":"BTCSTORE1","theme":"light","log_level":"error"}'
reset_settings() { $WP option update $OPT "$S0" --format=json >/dev/null; }
$WP option update fake_btcpay_keys "$KEYS" --format=json >/dev/null
$WP option delete e2e_http_throw >/dev/null 2>&1
reset_settings

login() { # login <user> <password> <cookie jar>
	curl -s -c "$3" -b "$3" -o /dev/null "$BASE/wp-login.php"
	curl -s -c "$3" -b "$3" -o /dev/null --data-urlencode "log=$1" --data-urlencode "pwd=$2" -d 'wp-submit=Log+In&testcookie=1' "$BASE/wp-login.php"
}
ADMIN=$TMP/admin.jar
SUB=$TMP/sub.jar
login admin admin-pass-test "$ADMIN"
login sub sub-pass-test "$SUB"

# ------------------------------------------------------------------------------------------- settings page
SETTINGS_URL="$BASE/wp-admin/admin.php?page=coinsnap-bitcoin-crowdfunding"
curl -s -b "$ADMIN" "$SETTINGS_URL" -o "$TMP/settings.html"
t '[3.5b, core 1.1.0 settings page] the settings page (old address ?page=coinsnap-bitcoin-crowdfunding) opens for the administrator' "$(yes_if grep -q "$OPT\[coinsnap_api_key\]" "$TMP/settings.html")"
t '[3.5b, core 1.1.0 API key fields, core 1.1.0 settings page] neither saved API key is printed on the settings page' "$(yes_if sh -c "! grep -q -e TESTKEY_abcd1234 -e BTCKEY_fake5678 '$TMP/settings.html'")"
t '[3.5b] the page shows only the last 4 characters of the saved keys' "$(yes_if sh -c "grep -q 1234 '$TMP/settings.html' && grep -q 5678 '$TMP/settings.html'")"
ONONCE=$(sed -n 's/.*name="_wpnonce" value="\([0-9a-f]*\)".*/\1/p' "$TMP/settings.html" | head -1)
OPAGE=$(sed -n "s/.*name=[\"']option_page[\"'] value=[\"']\([^\"']*\)[\"'].*/\1/p" "$TMP/settings.html" | head -1)
ANONCE=$(tr -d '\n' < "$TMP/settings.html" | grep -o -E '(coinsnap_bitcoin_crowdfunding_ajax|CoinsnapCoreAdmin) = \{[^}]*' | grep -o -E '"nonce":"[0-9a-f]+"' | head -1 | cut -d'"' -f4)
t 'setup: options.php nonce, option page and admin AJAX nonce found on the settings page' "$(yes_if test -n "$ONONCE" -a -n "$OPAGE" -a -n "$ANONCE")" "options=$ONONCE page=$OPAGE ajax=$ANONCE"

save_settings() { # save_settings <btcpay host> <btcpay api key> <coinsnap api key> [btcpay store id]
	# Both key names for the provider and the BTCPay host (1.2.1 and coinsnap-core); each version ignores the other's.
	curl -s -b "$ADMIN" -o /dev/null -w '%{http_code}' "$BASE/wp-admin/options.php" \
		--data-urlencode "option_page=$OPAGE" -d action=update --data-urlencode "_wpnonce=$ONONCE" \
		--data-urlencode "_wp_http_referer=/wp-admin/admin.php?page=coinsnap-bitcoin-crowdfunding" \
		-d "$OPT[provider]=coinsnap" -d "$OPT[payment_provider]=coinsnap" -d "$OPT[theme]=light" -d "$OPT[coinsnap_store_id]=STORE1" \
		--data-urlencode "$OPT[coinsnap_api_key]=$3" --data-urlencode "$OPT[btcpay_url]=$1" --data-urlencode "$OPT[btcpay_host]=$1" \
		--data-urlencode "$OPT[btcpay_api_key]=$2" --data-urlencode "$OPT[btcpay_store_id]=${4:-BTCSTORE1}" -d "$OPT[log_level]=error"
}
code=$(save_settings https://btcpay.fake.test '' '')
t '[3.5b, core 1.1.0 API key fields] saving with empty key fields keeps both stored keys' "$(yes_if test "$code" = 302 -a "$(setting coinsnap_api_key)" = TESTKEY_abcd1234 -a "$(setting btcpay_api_key)" = BTCKEY_fake5678)" "HTTP $code"

# -------------------------------------------------------------------- 6.14: a new server drops the key
$WP option delete e2e_http_log >/dev/null 2>&1
save_settings https://btcpay-other.fake.test '' '' >/dev/null
OLDKEY=$(printf %s BTCKEY_fake5678 | shasum | cut -c1-40)
LOG=$($WP option get e2e_http_log --format=json 2>/dev/null)
t '[3.6g, 6.14, core 1.1.0 API key fields] a new BTCPay server URL saved with an empty key field drops the stored key' "$(yes_if test -z "$(setting btcpay_api_key)")" "key now: $(setting btcpay_api_key)"
t '[3.6g, 6.14] no request carries the old key to the new server' "$(yes_if sh -c "! printf '%s' '$LOG' | grep -q 'btcpay-other.fake.test[^]]*$OLDKEY'")"
reset_settings

# ------------------------------------------------------- pasted BTCPay keys are checked with BTCPay first
save_settings https://btcpay.fake.test BTCKEY_wide '' >/dev/null
t '[3.1g, core 1.1.0 four permissions, core 1.3.0 key check] a pasted key with server-wide rights is refused, the stored key stays' "$(yes_if test "$(setting btcpay_api_key)" = BTCKEY_fake5678)" "key now: $(setting btcpay_api_key)"
save_settings https://btcpay.fake.test BTCKEY_two '' >/dev/null
t '[3.1g, core 1.3.0 key check] a pasted key for two stores is refused, the stored key stays' "$(yes_if test "$(setting btcpay_api_key)" = BTCKEY_fake5678)" "key now: $(setting btcpay_api_key)"
save_settings https://btcpay.fake.test BTCKEY_good2 '' >/dev/null
t '[core 1.3.0 key check] a pasted key limited to this store with the needed rights is saved' "$(yes_if test "$(setting btcpay_api_key)" = BTCKEY_good2 -a "$(setting btcpay_store_id)" = BTCSTORE1)" "key now: $(setting btcpay_api_key)"
reset_settings

# ---------------------------------------------------------------------- 3.7: what the BTCPay wizard asks for
curl -s -b "$ADMIN" "$BASE/wp-admin/admin-ajax.php" -d action=coinsnap_bitcoin_crowdfunding_btcpay_apiurl_handler \
	--data-urlencode host=https://btcpay.fake.test --data-urlencode "apiNonce=$ANONCE" -o "$TMP/wizard.json"
AUTH_URL=$(json_get '$j["data"]["url"] ?? ""' < "$TMP/wizard.json")
printf '%s' "$AUTH_URL" > "$TMP/auth_url.txt"
PERMS=$(php -r '$q = (string) parse_url(file_get_contents($argv[1]), PHP_URL_QUERY); parse_str($q, $a); $p = []; foreach (explode("&", $q) as $kv) { list($k, $v) = array_pad(explode("=", $kv, 2), 2, ""); if ($k === "permissions") { $p[] = urldecode($v); } } sort($p); echo implode(",", $p), "|", $a["strict"] ?? "", "|", $a["selectiveStores"] ?? "";' "$TMP/auth_url.txt")
t '[3.7, core 1.1.0 four permissions] the wizard sends the admin to BTCPay asking for exactly the four store permissions, strict, one store' \
	"$(yes_if test "$PERMS" = 'btcpay.store.cancreateinvoice,btcpay.store.canviewinvoices,btcpay.store.canviewstoresettings,btcpay.store.webhooks.canmodifywebhooks|true|true')" "$PERMS"
CALLBACK=$(php -r 'parse_str((string) parse_url(file_get_contents($argv[1]), PHP_URL_QUERY), $q); echo $q["redirect"] ?? "";' "$TMP/auth_url.txt")
STATE=$(php -r 'parse_str((string) parse_url($argv[1], PHP_URL_QUERY), $q); echo $q["state"] ?? "";' "$CALLBACK")
t 'setup: the redirect back to the site carries a one-time state' "$(yes_if test -n "$STATE")" "$CALLBACK"
t '[Fix 1] the callback address is this site, not one taken from the request' "$(yes_if sh -c "printf '%s' '$CALLBACK' | grep -q '^$BASE/'")" "$CALLBACK"

# ------------------------------------------------------ 3.1f / 3.1g: the BTCPay callback (logged out, like BTCPay)
CB_PATH=$(php -r '$u = parse_url($argv[1]); parse_str($u["query"] ?? "", $q); unset($q["state"]); echo ($u["path"] ?? "/") . "?" . http_build_query($q);' "$CALLBACK")
cb() { # cb <state or ''> <apiKey>
	local url="$BASE$CB_PATH"
	if [ -n "$1" ]; then url="$url&state=$1"; fi
	curl -s -o /dev/null -w '%{http_code}' "$url" --data-urlencode "apiKey=$2" \
		-d 'permissions[]=btcpay.server.canmodifyserversettings' -d 'storeId=EVILSTORE'
}
cb '' BTCKEY_good2 >/dev/null
t '[3.1f, core 1.1.0 BTCPay callback] callback without a state: the saved key and store do not change' "$(yes_if test "$(setting btcpay_api_key)" = BTCKEY_fake5678 -a "$(setting btcpay_store_id)" = BTCSTORE1)"
cb deadbeefdeadbeef BTCKEY_good2 >/dev/null
t '[3.1f, core 1.1.0 BTCPay callback] callback with a made-up state: nothing changes' "$(yes_if test "$(setting btcpay_api_key)" = BTCKEY_fake5678)"
new_state() { # a fresh one-time state from the wizard
	curl -s -b "$ADMIN" "$BASE/wp-admin/admin-ajax.php" -d action=coinsnap_bitcoin_crowdfunding_btcpay_apiurl_handler \
		--data-urlencode host=https://btcpay.fake.test --data-urlencode "apiNonce=$ANONCE" -o "$TMP/wizard2.json"
	json_get '$j["data"]["url"] ?? ""' < "$TMP/wizard2.json" > "$TMP/auth_url2.txt"
	php -r 'parse_str((string) parse_url(file_get_contents($argv[1]), PHP_URL_QUERY), $q); parse_str((string) parse_url($q["redirect"] ?? "", PHP_URL_QUERY), $r); echo $r["state"] ?? "";' "$TMP/auth_url2.txt"
}
STATE=$(new_state)
cb "$STATE" BTCKEY_wide >/dev/null
t '[3.1g, core 1.1.0 four permissions] callback with a valid state but a key with server-wide rights: nothing is saved' "$(yes_if test "$(setting btcpay_api_key)" = BTCKEY_fake5678)" "key now: $(setting btcpay_api_key)"
STATE=$(new_state)
cb "$STATE" BTCKEY_good2 >/dev/null
t '[3.1f, 3.1g, core 1.1.0 BTCPay callback] callback with the one-time state: the key is saved with the store BTCPay names, the posted permissions and store ID are ignored' \
	"$(yes_if test "$(setting btcpay_api_key)" = BTCKEY_good2 -a "$(setting btcpay_store_id)" = BTCSTORE1 -a "$(setting payment_provider provider)" = btcpay)" "key=$(setting btcpay_api_key) store=$(setting btcpay_store_id)"
reset_settings
cb "$STATE" BTCKEY_good2 >/dev/null
t '[3.1f] the same state used a second time: nothing changes' "$(yes_if test "$(setting btcpay_api_key)" = BTCKEY_fake5678)"
reset_settings

# --------------------------------------------- 3.6c / 6.5: capability and nonce before any side effect
before=$(provider_calls)
code=$(curl -s -b "$SUB" -o /dev/null -w '%{http_code}' "$BASE/wp-admin/admin-ajax.php" -d action=coinsnap_bitcoin_crowdfunding_connection_handler --data-urlencode "apiNonce=$ANONCE")
t '[3.6c, 6.5, core 1.1.0 connection check] connection check as a subscriber: refused, no API call' "$(yes_if test "$code" != 200 -a "$(provider_calls)" = "$before")" "HTTP $code"
code=$(curl -s -b "$SUB" -o "$TMP/subwiz.txt" -w '%{http_code}' "$BASE/wp-admin/admin-ajax.php" -d action=coinsnap_bitcoin_crowdfunding_btcpay_apiurl_handler --data-urlencode host=https://btcpay.fake.test --data-urlencode "apiNonce=$ANONCE")
t '[3.6c, 6.5] BTCPay wizard as a subscriber: refused, no authorize URL handed out' "$(yes_if sh -c "! grep -q api-keys/authorize '$TMP/subwiz.txt'")" "HTTP $code"
REG=$(sed -n 's/.*\(admin-post\.php?action=coinsnap_bitcoin_crowdfunding_register_webhook[^"]*\)".*/\1/p' "$TMP/settings.html" | head -1 | sed 's/&#038;/\&/g; s/&amp;/\&/g')
t 'setup: the settings page links the "connect webhook" admin action with a nonce' "$(yes_if sh -c "printf '%s' '$REG' | grep -q _wpnonce=")" "$REG"
before=$(provider_calls)
code=$(curl -s -b "$SUB" -o /dev/null -w '%{http_code}' "$BASE/wp-admin/$REG")
t '[3.6c, 6.5] "connect webhook" as a subscriber: refused, no API call' "$(yes_if test "$code" != 302 -a "$(provider_calls)" = "$before")" "HTTP $code"
code=$(curl -s -b "$ADMIN" -o /dev/null -w '%{http_code}' "$BASE/wp-admin/admin-post.php?action=coinsnap_bitcoin_crowdfunding_register_webhook")
t '[3.6c, 6.5] "connect webhook" as the administrator without the nonce: refused, no API call' "$(yes_if test "$code" != 302 -a "$(provider_calls)" = "$before")" "HTTP $code"
code=$(curl -s -o /dev/null -w '%{http_code}' "$BASE/wp-admin/$REG")
t '[3.6c, 6.5] "connect webhook" logged out: refused, no API call' "$(yes_if test "$(provider_calls)" = "$before")" "HTTP $code"

# ----------------------------------------- 6.6: the connection check survives a failing provider call
$WP option update e2e_http_throw 1 >/dev/null
code=$(curl -s -b "$ADMIN" -o "$TMP/conn.txt" -w '%{http_code}' "$BASE/wp-admin/admin-ajax.php" -d action=coinsnap_bitcoin_crowdfunding_connection_handler --data-urlencode "apiNonce=$ANONCE")
$WP option delete e2e_http_throw >/dev/null
CONN=$(cat "$TMP/conn.txt")
t '[6.6] connection check while every provider call throws: a JSON answer (result false), no PHP fatal' "$(yes_if test "$code" = 200 -a "$(printf '%s' "$CONN" | json_get 'isset($j["result"]) && false === $j["result"] ? "ok" : "no"')" = ok)" "HTTP $code $(head -c 200 "$TMP/conn.txt")"

# ------------------------------------- 3.8 / 6.3: "connect webhook" notice; the URL comes from the site's address
$WP option delete coinsnap_bitcoin_crowdfunding_webhook_secrets coinsnap_bitcoin_crowdfunding_webhook fake_webhooks >/dev/null 2>&1
$WP transient delete --all >/dev/null 2>&1
curl -s -b "$ADMIN" "$BASE/wp-admin/index.php" -o "$TMP/dash1.html"
t '[3.8] without a webhook the administrator sees the "Connect webhook" notice' "$(yes_if grep -q 'action=coinsnap_bitcoin_crowdfunding_register_webhook' "$TMP/dash1.html")"
# curl matches cookies against a custom Host header, so the admin's cookies are sent by hand.
ADMIN_COOKIES=$(awk -F'\t' 'NF >= 7 && $1 !~ /^# / { sub(/^#HttpOnly_/, "", $1); printf "%s=%s; ", $6, $7 }' "$ADMIN")
code=$(curl -s -H "Cookie: $ADMIN_COOKIES" -H 'Host: evil.example' -o /dev/null -w '%{http_code}' "$BASE/wp-admin/$REG")
HOOKS=$($WP option get fake_webhooks --format=json 2>/dev/null)
URLS=$(printf '%s' "$HOOKS" | json_get 'implode(" ", array_map(function ($w) { return $w["url"]; }, is_array($j) ? $j : array()))')
t '[3.1e, 6.3] "connect webhook" sent with Host: evil.example registers exactly one webhook, at the site address' "$(yes_if sh -c "printf '%s' '$URLS' | grep -q '^$BASE/wp-json/coinsnap-bitcoin-crowdfunding/v1/webhook' && ! printf '%s' '$URLS' | grep -q evil && test \$(printf '%s' '$URLS' | wc -w) -eq 1")" "HTTP $code urls: $URLS"
curl -s -b "$ADMIN" "$BASE/wp-admin/index.php" -o "$TMP/dash2.html"
t '[3.8] once connected, the notice is gone' "$(yes_if sh -c "! grep -q 'action=coinsnap_bitcoin_crowdfunding_register_webhook' '$TMP/dash2.html'")"

# --------------------------------------------- 3.1a: page source logged out; 5.8: translatable texts; 6.1: cookies
CF=$($WP post create --post_type=coinsnap-cfs --post_status=publish --post_title='E2E campaign' --porcelain)
$WP post meta update "$CF" _coinsnap_bitcoin_crowdfunding_active 1 >/dev/null
$WP post meta update "$CF" _coinsnap_bitcoin_crowdfunding_amount 100000 >/dev/null
PAGE=$($WP post create --post_type=page --post_status=publish --post_title='Give' --post_content="[coinsnap_bitcoin_crowdfunding id=\"$CF\"] [coinsnap_bitcoin_crowdfunding_shoutout id=\"$CF\"]" --porcelain)
code=$(curl -s -L -o "$TMP/page.html" -w '%{http_code}' -b 'wp_coinsnap=O%3A8%3A%22stdClass%22%3A0%3A%7B%7D' "$BASE/?page_id=$PAGE")
t 'setup: the campaign page renders for a logged-out visitor' "$(yes_if test "$code" = 200 -a -s "$TMP/page.html")" "HTTP $code"
t '[3.1a, Fix 1] the page source has no API key, store ID, webhook secret or BTCPay address' "$(yes_if sh -c "! grep -q -e TESTKEY_abcd1234 -e BTCKEY_fake5678 -e STORE1 -e BTCSTORE1 -e btcpay.fake.test '$TMP/page.html'")"
t '[3.1a] the page gets the invoice and status routes of this site' "$(yes_if grep -qE 'coinsnap-bitcoin-crowdfunding\\?/v1\\?/invoice' "$TMP/page.html")"
t '[3.1a] ... and the status route' "$(yes_if grep -qF 'check-payment-status' "$TMP/page.html")"
t '[5.8] the popup text "Amount: %s sats" comes from the translatable strings' "$(yes_if grep -q '"amountLabel":"Amount: %s sats"' "$TMP/page.html")"
t '[6.1] a serialized object in a cookie is ignored: the page renders normally' "$(yes_if grep -q 'coinsnap-bitcoin-crowdfunding-form' "$TMP/page.html")"
$WP post delete "$PAGE" "$CF" --force >/dev/null

reset_settings
rm -rf "$TMP"
echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" = 0 ]
