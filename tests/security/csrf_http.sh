#!/bin/zsh

set -euo pipefail

repo_dir=${0:A:h:h:h}
test_db="meanma_security_http_test_$(openssl rand -hex 6)"
test_tmp=$(mktemp -d /tmp/meanma-security-csrf.XXXXXX)
server_pid=''
port=18766
checks=0
typeset -a database_env
[[ -n "${MEANMA_TEST_DB_HOST:-}" ]] && database_env+=("MEANMA_DB_HOST=$MEANMA_TEST_DB_HOST")
[[ -n "${MEANMA_TEST_DB_USER:-}" ]] && database_env+=("MEANMA_DB_USER=$MEANMA_TEST_DB_USER")
[[ -n "${MEANMA_TEST_DB_PASSWORD+x}" ]] && database_env+=("MEANMA_DB_PASSWORD=$MEANMA_TEST_DB_PASSWORD")

cleanup() {
  local exit_status=$?
  if [[ -n "$server_pid" ]]; then
    kill "$server_pid" 2>/dev/null || true
    wait "$server_pid" 2>/dev/null || true
  fi
  php "$repo_dir/tests/security/http_fixture.php" drop "$test_db" || true
  rm -rf "$test_tmp"
  return $exit_status
}
trap cleanup EXIT

assert_status() {
  local expected=$1
  local actual=$2
  local label=$3
  checks=$((checks + 1))
  if [[ "$actual" != "$expected" ]]; then
    print -u2 "FAIL: $label returned $actual, expected $expected"
    tail -n 50 "$test_tmp/server.log" >&2
    exit 1
  fi
}

assert_equal() {
  local expected=$1
  local actual=$2
  local label=$3
  checks=$((checks + 1))
  if [[ "$actual" != "$expected" ]]; then
    print -u2 "FAIL: $label was $actual, expected $expected"
    exit 1
  fi
}

login_session() {
  local cookie_file=$1
  local prefix=$2
  local email=$3
  curl -sS -b "$cookie_file" -c "$cookie_file" "http://127.0.0.1:$port/index.php?loginAction=loginPage" -o "$test_tmp/$prefix-login.html"
  local login_csrf
  login_csrf=$(perl -0777 -ne 'print $1 if /name="loginAction" value="login".*?name="_csrf" value="([^"]+)"/s' "$test_tmp/$prefix-login.html")
  [[ -n "$login_csrf" ]]
  local login_status
  login_status=$(curl -sS -b "$cookie_file" -c "$cookie_file" -o /dev/null -w '%{http_code}' \
    --data-urlencode 'loginAction=login' \
    --data-urlencode "email=$email" \
    --data-urlencode 'password=test-password' \
    --data-urlencode "_csrf=$login_csrf" \
    "http://127.0.0.1:$port/index.php")
  [[ "$login_status" == '303' ]]
  curl -sS -b "$cookie_file" "http://127.0.0.1:$port/index.php" -o "$test_tmp/$prefix-home.html"
}

php "$repo_dir/tests/security/http_fixture.php" create "$test_db" corpus
corpus_before=$(php "$repo_dir/tests/security/http_fixture.php" corpus-state "$test_db")
mkdir -p "$test_tmp/xml"
php "$repo_dir/tests/security/http_fixture.php" child-xml "$test_db" > "$test_tmp/xml/268-2.xml"
sed 's/ref="_268-2"/ref="_268"/' "$test_tmp/xml/268-2.xml" > "$test_tmp/xml/268.xml"

env "${database_env[@]}" MEANMA_DB_NAME="$test_db" \
MEANMA_CORPUS_XML_ROOT="$test_tmp/xml/" MEANMA_EXACT_TEXT_SEARCH=0 \
MEANMA_APP_ORIGIN="http://127.0.0.1:$port" \
MEANMA_ALLOW_INSECURE_ORIGIN=1 \
MEANMA_COOKIE_SECURE=0 \
MEANMA_DISABLE_EMAIL=1 \
MEANMA_RATE_LIMIT_DIR="$test_tmp/rates" \
php -S "127.0.0.1:$port" -t "$repo_dir" >"$test_tmp/server.log" 2>&1 &
server_pid=$!

for attempt in {1..20}; do
  if curl -sS "http://127.0.0.1:$port/index.php?loginAction=loginPage" -o "$test_tmp/anonymous.html" 2>/dev/null; then
    break
  fi
  sleep 0.1
done

login_csrf=$(perl -0777 -ne 'print $1 if /name="loginAction" value="login".*?name="_csrf" value="([^"]+)"/s' "$test_tmp/anonymous.html")
[[ -n "$login_csrf" ]]

http_status=$(curl -sS -o "$test_tmp/login-get.html" -w '%{http_code}' \
  "http://127.0.0.1:$port/index.php?loginAction=login")
assert_status 405 "$http_status" 'GET login mutation'

http_status=$(curl -sS -o "$test_tmp/recovery-write-get.html" -w '%{http_code}' \
  "http://127.0.0.1:$port/index.php?loginAction=savePassword")
assert_status 405 "$http_status" 'GET password replacement'

http_status=$(curl -sS -X POST -o "$test_tmp/recovery-form-post.html" -w '%{http_code}' \
  --data-urlencode 'loginAction=forgotPassword' "http://127.0.0.1:$port/index.php")
assert_status 405 "$http_status" 'POST recovery form display'

http_status=$(curl -sS -o "$test_tmp/recovery-request-get.html" -w '%{http_code}' \
  "http://127.0.0.1:$port/index.php?loginAction=sendEmail")
assert_status 405 "$http_status" 'GET recovery email request'

http_status=$(curl -sS -b "$test_tmp/anonymous.cookies" -c "$test_tmp/anonymous.cookies" \
  -o "$test_tmp/login-missing.html" -w '%{http_code}' \
  --data-urlencode 'loginAction=login' \
  --data-urlencode 'email=active@example.test' \
  --data-urlencode 'password=test-password' \
  "http://127.0.0.1:$port/index.php")
assert_status 403 "$http_status" 'Login without CSRF token'

curl -sS -c "$test_tmp/first.cookies" "http://127.0.0.1:$port/index.php?loginAction=loginPage" -o "$test_tmp/first-login.html"
session_before=$(awk 'NF == 7 {print $7}' "$test_tmp/first.cookies" | tail -n 1)
first_pre_login_csrf=$(perl -0777 -ne 'print $1 if /name="loginAction" value="login".*?name="_csrf" value="([^"]+)"/s' "$test_tmp/first-login.html")
login_session "$test_tmp/first.cookies" first active@example.test
session_after=$(awk 'NF == 7 {print $7}' "$test_tmp/first.cookies" | tail -n 1)
post_login_csrf=$(perl -ne 'print $1 if /name="csrf-token" content="([^"]+)"/' "$test_tmp/first-home.html")
[[ -n "$post_login_csrf" ]]
checks=$((checks + 1))
[[ "$session_before" != "$session_after" ]] || { print -u2 'FAIL: Login did not regenerate the session ID'; exit 1; }
checks=$((checks + 1))
[[ "$first_pre_login_csrf" != "$post_login_csrf" ]] || { print -u2 'FAIL: Login did not rotate the application CSRF token'; exit 1; }

http_status=$(curl -sS -b "$test_tmp/first.cookies" -o "$test_tmp/read.html" -w '%{http_code}' \
  "http://127.0.0.1:$port/index.php")
assert_status 200 "$http_status" 'Authenticated read-only request'

http_status=$(curl -sS -b "$test_tmp/first.cookies" -o "$test_tmp/get-write.json" -w '%{http_code}' \
  -H 'Accept: application/json' "http://127.0.0.1:$port/ajax.php?action=raiseIssue&description=get&userEmail=active@example.test&status=new")
assert_status 405 "$http_status" 'GET mutation'

http_status=$(curl -sS -I -b "$test_tmp/first.cookies" -o "$test_tmp/head-write.headers" -w '%{http_code}' \
  -H 'Accept: application/json' "http://127.0.0.1:$port/ajax.php?action=raiseIssue")
assert_status 405 "$http_status" 'HEAD mutation'

http_status=$(curl -sS -X POST -b "$test_tmp/first.cookies" -o "$test_tmp/missing.json" -w '%{http_code}' \
  -H 'Accept: application/json' "http://127.0.0.1:$port/ajax.php?action=raiseIssue&description=missing&userEmail=active@example.test&status=new")
assert_status 403 "$http_status" 'AJAX mutation without CSRF token'

http_status=$(curl -sS -X POST -b "$test_tmp/first.cookies" -o "$test_tmp/invalid.json" -w '%{http_code}' \
  -H 'Accept: application/json' --data-urlencode '_csrf=invalid' \
  "http://127.0.0.1:$port/ajax.php?action=raiseIssue&description=invalid&userEmail=active@example.test&status=new")
assert_status 403 "$http_status" 'AJAX mutation with invalid CSRF token'

http_status=$(curl -sS -X POST -b "$test_tmp/first.cookies" -o "$test_tmp/array-token.json" -w '%{http_code}' \
  -H 'Accept: application/json' --data-urlencode '_csrf[]=invalid' \
  "http://127.0.0.1:$port/ajax.php?action=raiseIssue&description=array&userEmail=active@example.test&status=new")
assert_status 403 "$http_status" 'AJAX mutation with non-scalar CSRF token'
assert_equal 0 "$(php "$repo_dir/tests/security/http_fixture.php" issue-count "$test_db")" 'Rejected requests database row count'

login_session "$test_tmp/second.cookies" second active@example.test
http_status=$(curl -sS -X POST -b "$test_tmp/second.cookies" -o "$test_tmp/cross-session.json" -w '%{http_code}' \
  -H 'Accept: application/json' --data-urlencode "_csrf=$post_login_csrf" \
  "http://127.0.0.1:$port/ajax.php?action=raiseIssue&description=cross&userEmail=active@example.test&status=new")
assert_status 403 "$http_status" 'Cross-session CSRF token'
assert_equal 0 "$(php "$repo_dir/tests/security/http_fixture.php" issue-count "$test_db")" 'Cross-session rejection database row count'

http_status=$(curl -sS -X POST -b "$test_tmp/first.cookies" -o "$test_tmp/valid.json" -w '%{http_code}' \
  -H 'Accept: application/json' --data-urlencode "_csrf=$post_login_csrf" \
  "http://127.0.0.1:$port/ajax.php?action=raiseIssue&description=valid&userEmail=active@example.test&status=new")
assert_status 200 "$http_status" 'AJAX mutation with valid CSRF token'
assert_equal 1 "$(php "$repo_dir/tests/security/http_fixture.php" issue-count "$test_db")" 'Valid AJAX mutation database row count'

http_status=$(curl -sS -b "$test_tmp/first.cookies" -o "$test_tmp/get-controller.html" -w '%{http_code}' \
  "http://127.0.0.1:$port/index.php?m=writers&a=save&id=1")
assert_status 405 "$http_status" 'GET controller mutation'

http_status=$(curl -sS -X POST -b "$test_tmp/first.cookies" -o "$test_tmp/controller-missing.html" -w '%{http_code}' \
  "http://127.0.0.1:$port/index.php?m=writers&a=save&id=1")
assert_status 403 "$http_status" 'Controller mutation without CSRF token'

base="http://127.0.0.1:$port"
corpus_save="$base/index.php?m=corpus&a=save"
first_cookie="$test_tmp/first.cookies"
corpus_response="$test_tmp/corpus-response"

http_status=$(curl -sS -o "$corpus_response" -w '%{http_code}' --data 'textTitle=Blocked' "$corpus_save&id=268")
assert_status 302 "$http_status" 'Anonymous corpus metadata write'
http_status=$(curl -sS -b "$first_cookie" -o "$corpus_response" -w '%{http_code}' "$corpus_save&id=268")
assert_status 405 "$http_status" 'GET corpus metadata write'
http_status=$(curl -sS -b "$first_cookie" -o "$corpus_response" -w '%{http_code}' --data '_csrf=invalid' "$corpus_save&id=268")
assert_status 403 "$http_status" 'Corpus metadata write with invalid CSRF'
http_status=$(curl -sS -b "$first_cookie" -o "$corpus_response" -w '%{http_code}' \
  --data-urlencode "_csrf=$post_login_csrf" --data 'textTitle=Blocked' "$corpus_save&id=268")
assert_status 403 "$http_status" 'Non-editor corpus metadata write with valid CSRF'
assert_equal 'Access denied' "$(cat "$corpus_response")" 'Corpus metadata role denial'

for role in editor admin; do
  role_cookie="$test_tmp/$role.cookies"
  login_session "$role_cookie" "$role" "$role@example.test"
  role_csrf=$(perl -ne 'print $1 if /name="csrf-token" content="([^"]+)"/' "$test_tmp/$role-home.html")
  http_status=$(curl -sS -b "$role_cookie" -o "$corpus_response" -w '%{http_code}' \
    --data-urlencode "_csrf=$role_csrf" --data 'textTitle=Blocked' "$corpus_save&id=268-2")
  assert_status 409 "$http_status" "Child metadata write with valid $role role and CSRF"
done

editor_csrf=$(perl -ne 'print $1 if /name="csrf-token" content="([^"]+)"/' "$test_tmp/editor-home.html")
http_status=$(curl -sS -b "$test_tmp/editor.cookies" -o "$corpus_response" -w '%{http_code}' \
  --data-urlencode "_csrf=$editor_csrf" --data 'subTextId=2&subTextTitle=Blocked' "$corpus_save&id=268")
assert_status 409 "$http_status" 'Child metadata creation from numeric parent'

http_status=$(curl -sS -b "$test_tmp/admin.cookies" -o "$corpus_response" -w '%{http_code}' \
  --data-urlencode "_csrf=$role_csrf" "$base/populateDates.php")
assert_status 409 "$http_status" 'Automatic date inheritance cannot run'
assert_equal "$corpus_before" "$(php "$repo_dir/tests/security/http_fixture.php" corpus-state "$test_db")" 'Corpus metadata rows after blocked writes'

http_status=$(curl -sS -b "$first_cookie" -o "$corpus_response" -w '%{http_code}' "$base/index.php?m=corpus&a=browse&id=268-2")
assert_status 409 "$http_status" 'Read child metadata on integer schema'
http_status=$(curl -sS -b "$first_cookie" -o "$corpus_response" -w '%{http_code}' "$base/index.php?m=corpus&a=browse&id=999")
assert_status 404 "$http_status" 'Missing numeric metadata'

http_status=$(curl -sS -b "$first_cookie" -o "$corpus_response" -w '%{http_code}' -H 'Content-Type: application/json' \
  --data '{"tids":["268","268-2","999"]}' "$base/ajax.php?action=getCombinedMetadata")
assert_status 200 "$http_status" 'Mixed metadata request'
metadata_result=$(php -r '$row=json_decode(file_get_contents($argv[1]),true); echo json_encode([array_column($row["textMeta"],"tid"),$row["unavailableTextIds"]]);' "$corpus_response")
assert_equal '[["268"],["268-2"]]' "$metadata_result" 'Exact metadata records and unavailable child IDs'

http_status=$(curl -sS -b "$first_cookie" -o "$corpus_response" -w '%{http_code}' -H 'Content-Type: application/json' \
  --data '{"tids":[["268"]]}' "$base/ajax.php?action=getCombinedMetadata")
assert_status 400 "$http_status" 'Malformed metadata identifier array'

http_status=$(curl -sS -b "$first_cookie" -o "$corpus_response" -w '%{http_code}' \
  --data 'q=fixture&mode=head-form&text=_268-02' "$base/ajax.php?action=xsearch")
assert_status 200 "$http_status" 'POST search validates the supplied scope'
assert_equal '{"error":"Invalid corpus text identifier."}' "$(cat "$corpus_response")" 'Malformed POST search does not reach Elemental'

for view in corpus dictionary; do
  http_status=$(curl -sS -b "$first_cookie" -o "$corpus_response" -w '%{http_code}' \
    "$base/index.php?m=corpus&a=xsearch&id=268-2&q=fixture&mode=head-form&selectedDates=1800-1900&view=$view")
  assert_status 200 "$http_status" "Empty child-date intersection in $view view"
  assert_equal 'No results' "$(rg -o 'No results' "$corpus_response")" "Explicit empty state in $view view"
done

http_status=$(curl -sS -b "$first_cookie" -o "$corpus_response" -w '%{http_code}' \
  "$base/index.php?m=corpus&a=xsearch&id=804&q=fixture&mode=head-form&selectedDates=1700-1800&view=corpus")
assert_status 200 "$http_status" 'Existing numeric parent combined search'
assert_equal 'const text = "_80401"' "$(rg -o 'const text = "[^"]*"' "$corpus_response")" 'Combined legacy scope sent to pagination'

http_status=$(curl -sS -b "$first_cookie" -o "$corpus_response" -w '%{http_code}' \
  "$base/ajax.php?action=getResultContext&filename=..%2f268.xml&wid=_268_d1")
assert_status 400 "$http_status" 'Traversal rejected before XML read'
http_status=$(curl -sS -b "$first_cookie" -o "$corpus_response" -w '%{http_code}' \
  "$base/ajax.php?action=search&id=268%27")
assert_status 400 "$http_status" 'Legacy search rejects an invalid text ID before querying'

http_status=$(curl -sS -b "$first_cookie" -o "$corpus_response" -w '%{http_code}' \
  --data-urlencode "_csrf=$post_login_csrf" \
  "$base/index.php?m=collection&a=add&filename=268-2.xml&wid=_268-2_d1&pos=n&wordform=fixture&headword=fixture")
assert_status 409 "$http_status" 'Child-only search cannot create a slip without child metadata'

http_status=$(curl -sS -b "$test_tmp/editor.cookies" -o "$corpus_response" -w '%{http_code}' \
  --data-urlencode "_csrf=$editor_csrf" --data 'textTitle=Editor fixture title&textDate=&textLevel=0' "$corpus_save&id=80402")
assert_status 200 "$http_status" 'Editor can update existing numeric legacy metadata'
corpus_after=$(php "$repo_dir/tests/security/http_fixture.php" corpus-state "$test_db")
expected_corpus_after=$(php -r '$rows=json_decode($argv[1],true); $rows[3][1]="Editor fixture title"; echo json_encode($rows);' "$corpus_before")
assert_equal "$expected_corpus_after" "$corpus_after" 'Numeric legacy edit keeps the child date NULL and other metadata rows intact'

editor_slip_id() {
  php -r '
    $page = new DOMDocument();
    $page->loadHTMLFile($argv[1], LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $id = $page->getElementById("slipEditId")?->getAttribute("value");
    echo ctype_digit($id ?? "") ? $id : "";
  ' "$corpus_response"
}
numeric_slip="$base/index.php?m=collection&a=add&filename=268.xml&wid=_268_d2&pos=ns&wordform=childword&headword=numeric"
assert_status 200 "$(curl -sS -b "$first_cookie" -o "$corpus_response" -w '%{http_code}' \
  --data-urlencode "_csrf=$post_login_csrf" "$numeric_slip")" 'Create a corpus slip for a numeric text'
numeric_slip_id=$(editor_slip_id)
assert_equal 1 "$(( ${#numeric_slip_id} > 0 ))" 'Numeric slip ID is a separate DOM field'
save_slip="$base/ajax.php?action=saveSlip"
assert_status 200 "$(curl -sS -b "$first_cookie" -o "$corpus_response" -w '%{http_code}' \
  --data-urlencode "_csrf=$post_login_csrf" --data "slipType=corpus&auto_id=$numeric_slip_id&text_id=268&notes=numeric+updated" "$save_slip")" 'Save a numeric slip on the integer metadata schema'
assert_equal 'success' "$(cat "$corpus_response")" 'Numeric slip save confirmation'
assert_status 200 "$(curl -sS -b "$first_cookie" -o "$corpus_response" -w '%{http_code}' \
  --data-urlencode "_csrf=$post_login_csrf" --data "auto_id=$numeric_slip_id" "$base/ajax.php?action=loadSlip")" 'Reload saved numeric slip and citation'
assert_equal '268:numeric updated:1' "$(php -r '
    $result=json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
    echo implode(":", [$result["textId"], $result["notes"], count($result["citation"] ?? [])]);
  ' "$corpus_response")" 'Numeric record has the saved notes and one draft citation'

php "$repo_dir/tests/security/http_fixture.php" migrate-corpus "$test_db"
child_browse="$base/index.php?m=corpus&a=browse"
child_editor="$test_tmp/editor.cookies"
child_admin="$test_tmp/admin.cookies"
child_token=$(perl -ne 'print $1 if /name="csrf-token" content="([^"]+)"/' "$test_tmp/editor-home.html")
admin_token=$(perl -ne 'print $1 if /name="csrf-token" content="([^"]+)"/' "$test_tmp/admin-home.html")
child_request() {
  curl -sS -o "$corpus_response" -w '%{http_code}' "$@"
}
child_assert_body() {
  local expected=$1
  local label=$2
  checks=$((checks + 1))
  if ! rg -Fq -- "$expected" "$corpus_response"; then
    print -u2 "FAIL: $label"
    tail -n 50 "$test_tmp/server.log" >&2
    exit 1
  fi
}
lemma_edit="$base/ajax.php?action=editLemma"
lemma_data='textId=268&id=_268_d2&pos=n&lemma=fixture'
lemma_before=$(shasum -a 256 "$test_tmp/xml/268.xml")
assert_status 401 "$(child_request --data "$lemma_data" "$lemma_edit")" 'Anonymous lemma edit'
assert_status 405 "$(child_request -b "$child_editor" "$lemma_edit&$lemma_data")" 'GET lemma edit'
assert_status 403 "$(child_request -b "$child_editor" --data "_csrf=wrong&$lemma_data" "$lemma_edit")" 'Lemma edit requires valid CSRF'
assert_status 403 "$(child_request -b "$first_cookie" --data-urlencode "_csrf=$post_login_csrf" --data "$lemma_data" "$lemma_edit")" 'Non-editor cannot change a lemma'
assert_status 400 "$(child_request -b "$child_editor" --data-urlencode "_csrf=$child_token" --data-urlencode "id=x' or @wid='" --data 'textId=268' "$lemma_edit")" 'Invalid WID rejected for editor'
assert_status 400 "$(child_request -b "$child_editor" --data-urlencode "_csrf=$child_token" --data-urlencode 'textId=../268' --data 'id=_268_d2' "$lemma_edit")" 'Lemma edit rejects traversal'
assert_equal "$lemma_before" "$(shasum -a 256 "$test_tmp/xml/268.xml")" 'Rejected lemma requests left XML unchanged'
assert_status 200 "$(child_request -b "$child_editor" --data-urlencode "_csrf=$child_token" --data "$lemma_data" "$lemma_edit")" 'Editor can change a lemma'
child_assert_body '"saved":true' 'Editor XML write succeeded'
assert_status 200 "$(child_request -b "$child_admin" --data-urlencode "_csrf=$admin_token" --data 'textId=268&id=_268_d2&pos=n&lemma=admin-fixture' "$lemma_edit")" 'Superuser can change a lemma'
child_assert_body '"saved":true' 'Superuser XML write succeeded'
assert_equal 'admin-fixture' "$(php -r '$x=simplexml_load_file($argv[1]); $x->registerXPathNamespace("c","https://dasg.ac.uk/corpus/"); echo $x->xpath("//c:w[@wid=\"_268_d2\"]/@lemma")[0];' "$test_tmp/xml/268.xml")" 'Only the disposable XML was edited'

assert_status 302 "$(child_request "$child_browse&id=268-2")" 'Anonymous child browse'
assert_status 404 "$(child_request -b "$first_cookie" "$child_browse&id=268-2")" 'Missing child after migration'
child_assert_body 'Text metadata not found.' 'Missing child response identifies missing metadata'
assert_status 405 "$(child_request -b "$child_editor" "$corpus_save&id=268")" 'GET child creation after migration'
assert_status 403 "$(child_request -b "$child_editor" --data '_csrf=wrong&subTextId=2' "$corpus_save&id=268")" 'Invalid child-write CSRF'
assert_status 403 "$(child_request -b "$first_cookie" --data-urlencode "_csrf=$post_login_csrf" --data 'subTextId=2' "$corpus_save&id=268")" 'Regular user cannot create child'
assert_status 200 "$(child_request -b "$child_editor" "$base/index.php?m=corpus&a=edit&id=268")" 'Parent editor offers child creation'
child_assert_body 'Child ID suffix' 'Parent editor shows the suffix workflow'
child_title='Child <script>fixture</script>'
assert_status 200 "$(child_request -b "$child_editor" --data-urlencode "_csrf=$child_token" \
  --data-urlencode "subTextTitle=$child_title" --data 'subTextId=2&subTextShortTitle=Child%20short&subTextAuthor=Child%20author&subTextDate=&subTextWriterId=2&subTextPublicationDate=1901' \
  --data-urlencode 'subTextDisplayDate=<em>a</em>1844' \
  --data-urlencode 'subTextReferenceTemplate=<em>Child reference</em> %p' "$corpus_save&id=268")" 'Editor creates child from suffix'
child_assert_body 'Child &lt;script&gt;fixture&lt;/script&gt;' 'Child title is safely escaped in HTML'
child_assert_body '<td>author</td><td>Child author</td>' 'Child has independent author'
child_assert_body '<td>internal date</td><td>Undated</td>' 'Child has no inherited date'
child_assert_body '<td>display date</td><td><em>a</em>1844</td>' 'Child metadata renders approved emphasis'
child_assert_body 'href="?m=corpus&a=browse&id=268">Fixture parent</a>' 'Child links to its parent'
child_assert_body 'Chris Childwriter' 'Assigned writer appears with child metadata'
assert_status 200 "$(child_request -b "$first_cookie" "$child_browse&id=268")" 'Parent contents after migration'
child_assert_body 'href="?m=corpus&a=browse&id=268-2"' 'Parent contents link to exact child'
child_assert_body '(<em>a</em>1844)' 'Parent contents render child date emphasis'
assert_status 200 "$(child_request -b "$first_cookie" "$child_browse&id=268-2&wid=_268_d2")" 'Blank child filepath keeps metadata accessible'
child_assert_body 'No corpus XML file is configured for this text.' 'Blank child filepath has a meaningful message'
assert_status 200 "$(child_request -b "$first_cookie" "$child_browse&id=0")" 'Read corpus contents'
child_assert_body '<td><em>a</em>1844</td>' 'Corpus list renders date emphasis'
assert_status 200 "$(child_request -b "$child_editor" "$base/index.php?m=corpus&a=edit&id=268-2")" 'Read child date editor'
child_assert_body 'id="textDisplayDate" value="&lt;em&gt;a&lt;/em&gt;1844"' 'Edit form preserves the stored date source'
assert_status 200 "$(child_request -b "$child_admin" --data-urlencode "_csrf=$admin_token" --data 'textTitle=Updated%20child&textDate=' \
  "$corpus_save&id=268-2")" 'Superuser edits existing child'
child_assert_body 'Updated child' 'Child edit renders the saved title'
child_assert_body 'Chris Childwriter' 'Child edit preserves the writer'
assert_status 409 "$(child_request -b "$child_editor" --data-urlencode "_csrf=$child_token" --data 'subTextId=268-2&subTextTitle=Duplicate' "$corpus_save&id=268")" 'Duplicate child ID rejected'
assert_status 400 "$(child_request -b "$child_editor" --data-urlencode "_csrf=$child_token" --data 'subTextId=804-2&subTextTitle=Wrong' "$corpus_save&id=268")" 'Child ID must match parent'
assert_status 400 "$(child_request -b "$child_editor" --data-urlencode "_csrf=$child_token" --data 'partOf=268-2&textTitle=Cycle' "$corpus_save&id=268-2")" 'Cyclic relationship rejected'
assert_status 404 "$(child_request -b "$child_editor" --data-urlencode "_csrf=$child_token" --data 'subTextId=1&subTextTitle=Orphan' "$corpus_save&id=999")" 'Missing parent rejected'
assert_status 400 "$(child_request -b "$child_editor" --data-urlencode "_csrf=$child_token" --data 'subTextId=1&subTextTitle=Nested' "$corpus_save&id=80401")" 'Nesting under a legacy child rejected'
assert_status 400 "$(child_request -b "$child_editor" "$child_browse&id=268-2%27%20OR%201%3D1")" 'SQL-like child ID rejected'

child_slip="$base/index.php?m=collection&a=add&wid=_268_d2&pos=ns&wordform=childword&headword=childword"
assert_status 405 "$(child_request -b "$first_cookie" "$child_slip&filename=268-2.xml")" 'GET child slip creation'
assert_status 403 "$(child_request -b "$first_cookie" --data '_csrf=wrong' "$child_slip&filename=268-2.xml")" 'Child slip requires valid CSRF'
assert_status 404 "$(child_request -b "$first_cookie" --data-urlencode "_csrf=$post_login_csrf" "$child_slip&filename=268-3.xml")" 'Child slip rejects missing metadata'
assert_status 400 "$(child_request -b "$first_cookie" --data-urlencode "_csrf=$post_login_csrf" "$child_slip&filename=..%2F268-2.xml")" 'Child slip rejects path traversal'
assert_status 400 "$(child_request -b "$first_cookie" --data-urlencode "_csrf=$post_login_csrf" \
  "$base/index.php?m=collection&a=add&filename=268-2.xml&wid=x%27%20or%20%40wid%3D%27")" 'Child slip rejects XPath injection'
assert_status 200 "$(child_request -b "$first_cookie" --data-urlencode "_csrf=$post_login_csrf" "$child_slip&filename=268-2.xml")" 'Child slip created through application route'
child_assert_body 'name="textId" value="268-2"' 'Slip editor displays its exact child ID'
child_assert_body 'id="slipSaveStatus"' 'Slip editor renders a status region'
script_version=$(php -r 'echo filemtime($argv[1]);' "$repo_dir/js/main.js")
child_assert_body "src=\"js/main.js?v=$script_version\"" 'Slip editor requests the matching JavaScript version'
slip_id=$(editor_slip_id)
assert_equal 1 "$(( ${#slip_id} > 0 ))" 'Child slip ID is a separate DOM field'
assert_status 401 "$(child_request --data "slipType=corpus&auto_id=$slip_id&text_id=268-2" "$save_slip")" 'Anonymous slip save is rejected'
assert_status 405 "$(child_request -b "$first_cookie" "$save_slip&auto_id=$slip_id")" 'GET slip save is rejected'
assert_status 403 "$(child_request -b "$first_cookie" --data "slipType=corpus&auto_id=$slip_id&text_id=268-2" "$save_slip")" 'Slip save requires CSRF'
assert_status 403 "$(child_request -b "$first_cookie" --data "_csrf=wrong&slipType=corpus&auto_id=$slip_id&text_id=268-2" "$save_slip")" 'Slip save rejects invalid CSRF'
assert_status 400 "$(child_request -b "$first_cookie" --data-urlencode "_csrf=$post_login_csrf" \
  --data "slipType=corpus&auto_id=$slip_id&text_id=268-02" "$save_slip")" 'Slip save rejects malformed child ID'
assert_equal '{"error":"Invalid corpus text identifier."}' "$(cat "$corpus_response")" 'Malformed child ID yields actionable server feedback'
assert_status 400 "$(child_request -b "$first_cookie" --data-urlencode "_csrf=$post_login_csrf" \
  --data "slipType=corpus&auto_id=$slip_id&text_id=268-2&entryId=2" "$save_slip")" 'Save rejects an entry in another workspace'
assert_status 400 "$(child_request -b "$first_cookie" --data-urlencode "_csrf=$post_login_csrf" \
  --data "slipType=corpus&auto_id=$slip_id&text_id=268" "$base/ajax.php?action=saveSlip")" 'Existing child slip cannot be saved against its parent'
assert_status 200 "$(child_request -b "$first_cookie" --data-urlencode "_csrf=$post_login_csrf" \
  --data "slipType=corpus&auto_id=$slip_id&text_id=268-2&notes=updated&number=plural" "$base/ajax.php?action=saveSlip")" 'Child corpus slip saved through AJAX'
assert_equal 'success' "$(cat "$corpus_response")" 'Child slip save response'
assert_status 405 "$(child_request -b "$first_cookie" "$base/ajax.php?action=loadSlip&auto_id=$slip_id")" 'Slip modal retains its POST requirement'
assert_status 200 "$(child_request -b "$first_cookie" --data-urlencode "_csrf=$post_login_csrf" --data "auto_id=$slip_id" \
  "$base/ajax.php?action=loadSlip")" 'Saved child slip loads without a filename supplied by the client'
assert_equal '268-2:updated:1901 <em>Child reference</em> p.17' "$(php -r '
    $result = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
    echo implode(":", [$result["textId"], $result["notes"], $result["referenceTemplate"]]);' "$corpus_response")" 'Exact child citation and saved notes returned'
assert_equal 'draft' "$(php -r '
    $result=json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
    foreach ($result["citation"] ?? [] as $citation) {
        if ($citation["type"] === "draft" && str_contains($citation["context"], "childword</mark>")) {
            echo "draft";
        }
    }
  ' "$corpus_response")" 'The draft citation retains its child context'
assert_status 200 "$(child_request -b "$first_cookie" "$base/index.php?m=collection&a=edit&id=3")" 'Open existing paper slip editor'
assert_equal 3 "$(editor_slip_id)" 'Paper editor renders its existing slip ID'
assert_status 200 "$(child_request -b "$first_cookie" --data-urlencode "_csrf=$post_login_csrf" \
  --data 'slipType=paper&auto_id=3&entryId=1&text_id=268&notes=paper+updated' "$save_slip")" 'Save existing paper slip'
assert_equal 'success' "$(cat "$corpus_response")" 'Paper slip save confirmation'
assert_status 200 "$(child_request -b "$first_cookie" --data-urlencode "_csrf=$post_login_csrf" --data 'auto_id=3' \
  "$base/ajax.php?action=loadSlip")" 'Reload saved paper slip'
assert_equal '3:paper updated' "$(php -r '
    $result=json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
    echo implode(":", [$result["auto_id"], $result["notes"]]);
  ' "$corpus_response")" 'Paper changes reached the original record'
php "$repo_dir/tests/security/http_fixture.php" lock-slips "$test_db" "$slip_id"
locked_state=$(php "$repo_dir/tests/security/http_fixture.php" slip-security-state "$test_db")
unassign="$base/ajax.php?action=unassignSense"
assert_status 401 "$(child_request --data "id=$slip_id" "$unassign")" 'Anonymous unassignment'
assert_status 405 "$(child_request -b "$first_cookie" "$unassign&id=$slip_id")" 'GET unassignment'
assert_status 403 "$(child_request -b "$first_cookie" --data "id=$slip_id" "$unassign")" 'Unassignment without CSRF'
for target in '2:404' '999:404' 'invalid:400' '2147483648:400' '1 OR 1=1:400'; do
  assert_status "${target##*:}" "$(child_request -b "$first_cookie" --data-urlencode "_csrf=$post_login_csrf" \
    --data-urlencode "id=${target%:*}" "$unassign")" 'Unassignment rejects unscoped or invalid ID'
done
assert_status 403 "$(child_request -b "$first_cookie" --data-urlencode "_csrf=$post_login_csrf" --data "id=$slip_id" "$unassign")" 'Locked corpus slip cannot be unassigned'
assert_status 403 "$(child_request -b "$first_cookie" --data-urlencode "_csrf=$post_login_csrf" --data "slipType=corpus&auto_id=$slip_id&locked=0&notes=blocked" "$save_slip")" 'Cannot forge unlocked state on corpus save'
assert_status 403 "$(child_request -b "$child_editor" --data-urlencode "_csrf=$child_token" --data 'slipType=paper&auto_id=3&locked=0&notes=blocked' "$save_slip")" 'Corpus editor cannot override paper slip lock'
assert_status 403 "$(child_request -b "$first_cookie" --data-urlencode "_csrf=$post_login_csrf" --data 'slipId=3&textId=268-2' "$base/ajax.php?action=addTextIdToSlip")" 'Locked paper slip cannot be reassigned'
assert_status 403 "$(child_request -b "$first_cookie" --data-urlencode "_csrf=$post_login_csrf" "$base/ajax.php?action=getPileCategoriesForNewWordclass&auto_id=$slip_id")" 'Cannot change the wordclass of a locked slip'
assert_status 403 "$(child_request -b "$first_cookie" --data-urlencode "_csrf=$post_login_csrf" --data "slipId=$slip_id&pileId=1" "$base/ajax.php?action=saveSlipPile")" 'Cannot change pile membership of a locked slip'
assert_equal "$locked_state" "$(php "$repo_dir/tests/security/http_fixture.php" slip-security-state "$test_db")" 'Rejected slip writes preserved slip rows'
assert_status 200 "$(child_request -b "$child_admin" --data-urlencode "_csrf=$admin_token" --data "id=$slip_id" "$unassign")" 'Superuser can unassign a locked slip'
assert_status 200 "$(child_request -b "$child_admin" --data-urlencode "_csrf=$admin_token" --data 'slipType=paper&auto_id=3&locked=0&notes=paper+updated' "$save_slip")" 'Superuser can save a locked paper slip'
assert_status 200 "$(child_request -b "$first_cookie" --data-urlencode "_csrf=$post_login_csrf" --data 'id=3' "$unassign")" 'Member can unassign an unlocked slip in their workspace'
assert_equal '0' "$(php -r '$r=json_decode($argv[1],true); echo count(array_filter($r,fn($s)=>$s["subsense_id"]!==null));' "$(php "$repo_dir/tests/security/http_fixture.php" slip-security-state "$test_db")")" 'Authorized unassignment cleared stored senses'

assert_status 200 "$(child_request -b "$first_cookie" -H 'Content-Type: application/json' \
  --data '{"tids":["268-2","268-3"],"wids":["_268_d2"]}' "$base/ajax.php?action=getCombinedMetadata")" 'Child result enrichment without exact Elemental wire setting'
assert_equal '268-2::Child short:268-2:0' "$(php -r '
    $result = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
    $text = $result["textMeta"][0];
    $slips = array_column($result["slipMeta"], "text_id", "auto_id");
    echo implode(":", [$text["tid"], $text["date"], $text["short_title"], $slips[$argv[2]] ?? "", count($result["unavailableTextIds"])]);
    ' "$corpus_response" "$slip_id")" 'Enrichment returns the child date, text ID and slip with no parent fallback'
assert_equal '["<em>a</em>1844","<em>a</em>1844"]' "$(php -r '
    $meta=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR)["textMeta"][0];
    echo json_encode([$meta["date_display"],$meta["date_display_html"]], JSON_UNESCAPED_SLASHES);
    ' "$corpus_response")" 'Enrichment returns the raw date alongside its formatted display'
assert_status 200 "$(child_request -b "$child_editor" --data-urlencode "_csrf=$child_token" \
  --data-urlencode 'textDisplayDate=<em onclick=x>1850' "$corpus_save&id=268-2")" 'Save unsafe display date in the disposable fixture'
child_assert_body '<td>display date</td><td>&lt;em onclick=x&gt;1850</td>' 'Emphasis attributes show as text in browse output'
assert_status 200 "$(child_request -b "$first_cookie" -H 'Content-Type: application/json' \
  --data '{"tids":["268-2"]}' "$base/ajax.php?action=getCombinedMetadata")" 'Fetch unsafe display date enrichment'
assert_equal '["<em onclick=x>1850","&lt;em onclick=x&gt;1850"]' "$(php -r '
    $meta=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR)["textMeta"][0];
    echo json_encode([$meta["date_display"],$meta["date_display_html"]]);
    ' "$corpus_response")" 'Enrichment escapes attributes without rewriting the stored date'
assign_slip="$base/ajax.php?action=addTextIdToSlip"
assert_status 401 "$(child_request --data 'slipId=3&textId=268-2' "$assign_slip")" 'Anonymous slip assignment'
assert_status 405 "$(child_request -b "$first_cookie" "$assign_slip&slipId=3&textId=268-2")" 'GET slip assignment'
assert_status 403 "$(child_request -b "$first_cookie" --data '_csrf=wrong&slipId=3&textId=268-2' "$assign_slip")" 'Slip assignment with invalid CSRF'
assert_status 404 "$(child_request -b "$first_cookie" --data-urlencode "_csrf=$post_login_csrf" --data 'slipId=2&textId=268-2' "$assign_slip")" 'Slip assignment cannot target another workspace'
assert_status 200 "$(child_request -b "$first_cookie" --data-urlencode "_csrf=$post_login_csrf" --data 'slipId=3&textId=268-2' "$assign_slip")" 'Paper slip can be assigned to child'

cat > "$test_tmp/xml/268-1.xml" <<'XML'
<text xmlns="https://dasg.ac.uk/corpus/" ref="_268-1">
  <pb n="11"/><p><w wid="_268_d2">Gàidhlig</w><lb/><w wid="_268-1_d3">&lt;img src=x onerror=bad()&gt;</w></p>
</text>
XML
assert_status 403 "$(child_request -b "$first_cookie" --data-urlencode "_csrf=$post_login_csrf" \
  --data 'filepath=268-2.xml' "$corpus_save&id=268-2")" 'Regular user cannot set the child browse path'
assert_status 400 "$(child_request -b "$child_editor" --data-urlencode "_csrf=$child_token" \
  --data-urlencode 'filepath=../268-2.xml' "$corpus_save&id=268-2")" 'Metadata path traversal rejected'
assert_status 200 "$(child_request -b "$child_editor" --data-urlencode "_csrf=$child_token" \
  --data 'subTextId=1&subTextTitle=First+child&subTextFilepath=268-1.xml' "$corpus_save&id=268")" 'First child has an exact browse path'
assert_status 200 "$(child_request -b "$child_editor" --data-urlencode "_csrf=$child_token" \
  --data 'filepath=268-2.xml' "$corpus_save&id=268-2")" 'Second child has an exact browse path'
assert_status 200 "$(child_request -b "$first_cookie" "$child_browse&id=268-1&wid=_268_d2")" 'First child browse with a legacy-shaped WID'
child_assert_body 'data-highlight-word="_268_d2"' 'Selected WID is passed to the child renderer verbatim'
child_assert_body 'Gàidhlig</span><br>' 'First child preserves Unicode and its line break'
child_assert_body '[11]' 'First child displays its page marker'
child_assert_body '&lt;img src=x onerror=bad()&gt;' 'XML markup in a word is escaped'
assert_status 200 "$(child_request -b "$first_cookie" "$child_browse&id=268-2&wid=_268_d2")" 'Second child browse with the same WID'
child_assert_body 'childword</span>' 'Second child displays its own XML'
child_assert_body '[17]' 'Second child displays its own page marker'
assert_status 200 "$(child_request -b "$first_cookie" "$child_browse&id=268&wid=_268_d2")" 'Numeric text browse with the same WID'
child_assert_body 'href="?m=corpus&a=browse&id=268-1"' 'Parent navigation lists the first child'
child_assert_body 'href="?m=corpus&a=browse&id=268-2"' 'Parent navigation lists the second child'
assert_status 400 "$(child_request -b "$first_cookie" "$child_browse&id=268-2&wid=%2e%2e%2f268.xml")" 'Invalid highlight WID is rejected'
mv "$test_tmp/xml/268-2.xml" "$test_tmp/xml/second.xml"
assert_status 404 "$(child_request -b "$first_cookie" "$child_browse&id=268-2")" 'Missing configured XML returns 404'
child_assert_body 'Corpus XML file not found.' 'Missing configured XML has a meaningful message'
cp "$test_tmp/xml/268-1.xml" "$test_tmp/xml/268-2.xml"
assert_status 409 "$(child_request -b "$first_cookie" "$child_browse&id=268-2")" 'Browse rejects an XML source that identifies as its sibling'
child_assert_body 'The corpus XML source does not match this child text.' 'Source mismatch has a meaningful message'
mv "$test_tmp/xml/second.xml" "$test_tmp/xml/268-2.xml"

# Verify citation workflow permissions against disposable paper and nested corpus slips.
php "$repo_dir/tests/security/http_fixture.php" citation-seed "$test_db"
php "$repo_dir/tests/security/http_fixture.php" citation-xml "$test_db" > "$test_tmp/xml/citation-nested.xml"
citation_collaborator="$test_tmp/collaborator.cookies"
login_session "$citation_collaborator" citation-collaborator collaborator@example.test
citation_token=$(perl -ne 'print $1 if /name="csrf-token" content="([^"]+)"/' "$test_tmp/citation-collaborator-home.html")
citation_admin_token=$(perl -ne 'print $1 if /name="csrf-token" content="([^"]+)"/' "$test_tmp/admin-home.html")
[[ -n "$citation_token" && -n "$citation_admin_token" ]]
citation_endpoint="$base/ajax.php"

citation_state() {
  php "$repo_dir/tests/security/http_fixture.php" citation-state "$test_db"
}

citation_call() {
  local cookie=$1 token=$2 action=$3
  shift 3
  child_request -b "$cookie" --data-urlencode "_csrf=$token" "$@" "$citation_endpoint?action=$action"
}

citation_field() {
  php -r '$reply=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR); echo $reply[$argv[2]];' "$corpus_response" "$1"
}

before_citations=$(citation_state)
for action in getContext loadCitation createCitation saveCitation attachCitation deleteCitation createTranslation saveTranslation deleteTranslation createEmendation updateEmendation deleteEmendation createDeletion updateDeletion deleteDeletion deleteSlips deleteEntries; do
  assert_status 401 "$(child_request --data 'id=40' "$citation_endpoint?action=$action")" "Anonymous $action is blocked"
  assert_status 405 "$(child_request -b "$first_cookie" "$citation_endpoint?action=$action&id=40")" "GET $action is blocked"
  assert_status 403 "$(citation_call "$first_cookie" 'invalid' "$action" --data 'id=40')" "Invalid CSRF for $action is blocked"
done
assert_status 200 "$(citation_call "$citation_collaborator" "$citation_token" loadCitation --data 'id=-1&slipId=40')" 'Paper citation preview is available to collaborators'
assert_equal -1 "$(citation_field id)" 'New citation preview returns a draft sentinel'
assert_status 200 "$(citation_call "$first_cookie" "$post_login_csrf" getContext --data 'slipId=41&preScope=0&postScope=0&type=draft')" 'Locked paper slip can still be previewed'
assert_status 404 "$(citation_call "$first_cookie" "$post_login_csrf" getContext --data 'citationId=42&slipId=40&preScope=0&postScope=0&type=draft')" 'Preview cannot attach an unrelated citation'
assert_status 404 "$(citation_call "$first_cookie" "$post_login_csrf" loadCitation --data 'id=40&slipId=42')" 'Preview cannot access another workspace'
assert_equal "$before_citations" "$(citation_state)" 'Preview and denied protocol requests produce no writes'

assert_status 200 "$(citation_call "$first_cookie" "$post_login_csrf" loadCitation --data 'id=40&slipId=40')" 'Previously stored unsafe citation can be read'
assert_equal '<em>safe</em>' "$(citation_field preContextString)" 'Citation AJAX removes executable markup from existing records'
assert_equal '<br><strong>format</strong>' "$(citation_field postContextString)" 'Citation AJAX preserves line breaks and strong formatting'
assert_equal '<strong>kept</strong>link' "$(citation_field firstTranslationContent)" 'Citation AJAX sanitizes stored translation HTML'
assert_status 200 "$(child_request -b "$first_cookie" "$citation_endpoint?action=loadTranslation&id=40")" 'Translation AJAX renders existing content'
assert_equal '<strong>kept</strong>link' "$(citation_field content)" 'Translation editor receives sanitized HTML'
assert_status 200 "$(child_request -b "$first_cookie" "$base/index.php?m=collection&a=edit&id=40")" 'Paper slip page renders previously stored unsafe content'
child_assert_body '<em>safe</em> <mark class="hi">paper</mark> <br><strong>format</strong>' 'Paper slip HTML preserves allowed formatting'
child_assert_body '<strong>kept</strong>link' 'Translation slip HTML preserves allowed formatting'
checks=$((checks + 1))
if rg -q 'onclick="fixture\(\)"|javascript:fixture\(\)|<script>fixture\(\)</script>' "$corpus_response"; then
  print -u2 'FAIL: Executable stored content rendered on the paper slip'
  exit 1
fi

assert_status 200 "$(citation_call "$first_cookie" "$post_login_csrf" loadCitation --data 'id=43&slipId=43&edit=1&context=false')" 'Corpus annotation can be rendered'
child_assert_body 'data-content=\"&quot; onmouseover=&quot;fixture()\"' 'Stored annotation breakout is encoded inside the attribute'

assert_status 403 "$(citation_call "$first_cookie" "$post_login_csrf" deleteCitation --data 'id=40')" 'Slip owner cannot delete a citation'
assert_status 403 "$(citation_call "$citation_collaborator" "$citation_token" deleteCitation --data 'id=40')" 'Collaborator cannot delete a citation'
assert_status 403 "$(citation_call "$first_cookie" "$post_login_csrf" deleteTranslation --data 'id=40')" 'Slip owner cannot delete a translation'
assert_status 403 "$(citation_call "$citation_collaborator" "$citation_token" deleteTranslation --data 'id=40')" 'Collaborator cannot delete a translation'
assert_status 404 "$(citation_call "$child_admin" "$citation_admin_token" deleteCitation --data 'id=42')" 'Superuser cannot delete a citation across workspaces'
assert_status 404 "$(citation_call "$child_admin" "$citation_admin_token" deleteTranslation --data 'id=42')" 'Superuser cannot delete a translation across workspaces'
assert_status 404 "$(citation_call "$child_admin" "$citation_admin_token" deleteCitation --data 'id=99999')" 'Missing citation is rejected'
for invalid in 'id=' 'id=0' 'id=-1' 'id=040' 'id=4294967296' 'id[]=40'; do
  assert_status 400 "$(citation_call "$child_admin" "$citation_admin_token" deleteCitation --data "$invalid")" 'Malformed citation ID is rejected'
done
assert_status 404 "$(citation_call "$citation_collaborator" "$citation_token" saveTranslation --data 'translationId=42&citationId=40&type=working')" 'Forged parent cannot authorize a cross-workspace update'
assert_status 404 "$(citation_call "$citation_collaborator" "$citation_token" saveTranslation --data 'translationId=40&citationId=41&type=working')" 'Translation parent mismatch is rejected'
assert_status 404 "$(citation_call "$citation_collaborator" "$citation_token" saveTranslation --data 'translationId=99999&citationId=40&type=working')" 'Missing translation cannot be created by update'
assert_status 403 "$(citation_call "$citation_collaborator" "$citation_token" saveTranslation --data 'translationId=41&citationId=41&type=working')" 'Locked translation update is denied'
assert_status 403 "$(citation_call "$first_cookie" "$post_login_csrf" createTranslation --data 'citationId=41')" 'Locked translation creation is denied to slip owner'
assert_status 404 "$(citation_call "$first_cookie" "$post_login_csrf" createTranslation --data 'citationId=99999')" 'Translation creation rejects missing citation'
assert_status 400 "$(citation_call "$first_cookie" "$post_login_csrf" createTranslation --data 'citationId=0')" 'Translation creation never opens implicit citation creation'
assert_status 400 "$(citation_call "$first_cookie" "$post_login_csrf" createTranslation --data 'citationId=40&id=40')" 'Ambiguous translation operation is rejected'
assert_status 400 "$(citation_call "$first_cookie" "$post_login_csrf" saveTranslation --data 'translationId=40&citationId=40&type[]=working')" 'Array-valued translation type is rejected'
assert_status 403 "$(citation_call "$first_cookie" "$post_login_csrf" createCitation --data 'slipId=41&type=draft&preScope=0&postScope=0')" 'Locked slip owner cannot create citation'
assert_status 404 "$(citation_call "$first_cookie" "$post_login_csrf" createCitation --data 'slipId=99999&type=draft&preScope=0&postScope=0')" 'Missing slip prevents citation insertion'
assert_status 404 "$(citation_call "$first_cookie" "$post_login_csrf" saveCitation --data 'id=40&slipId=41&type=draft&preScope=0&postScope=0')" 'Forged citation slip relationship is rejected'
assert_status 403 "$(citation_call "$first_cookie" "$post_login_csrf" saveCitation --data 'id=41&slipId=41&type=draft&preScope=0&postScope=0')" 'Locked citation cannot be edited by the slip owner'
assert_status 403 "$(citation_call "$child_admin" "$citation_admin_token" deleteCitation --data 'id=40&groupId[]=1')" 'Malformed workspace request is rejected'
for link in 'id=45&sourceSlipId=45&destinationSlipId=43' 'id=43&sourceSlipId=43&destinationSlipId=45' 'id=43&sourceSlipId=43&destinationSlipId=99999'; do
  assert_status 404 "$(citation_call "$child_admin" "$citation_admin_token" attachCitation --data "$link")" 'Invalid or cross-workspace citation attachments are rejected'
done
for link in 'id=44&sourceSlipId=44&destinationSlipId=43' 'id=43&sourceSlipId=43&destinationSlipId=44'; do
  assert_status 403 "$(citation_call "$citation_collaborator" "$citation_token" attachCitation --data "$link")" 'Citation attachment enforces source and destination locks'
done
for action in Emendation Deletion; do
  assert_status 404 "$(citation_call "$first_cookie" "$post_login_csrf" "create$action" --data 'cid=99999&tid=pre_1&type=sic&pos=before')" 'Annotation creation rejects missing citation'
  assert_status 403 "$(citation_call "$first_cookie" "$post_login_csrf" "create$action" --data 'cid=44&tid=pre_1&type=sic&pos=before')" 'Annotation creation enforces locked slip'
  for selected in 'sibling' 'pre_2' 'pre_01'; do
    assert_status 400 "$(citation_call "$first_cookie" "$post_login_csrf" "create$action" --data "cid=43&tid=$selected&type=sic&pos=before")" 'Annotation rejects malformed and sibling tokens'
  done
  for operation in update delete; do
    assert_status 404 "$(citation_call "$first_cookie" "$post_login_csrf" "$operation$action" --data 'id=45&tid=pre_1')" 'Annotation mutation enforces workspace'
    assert_status 403 "$(citation_call "$citation_collaborator" "$citation_token" "$operation$action" --data 'id=44&tid=pre_1')" 'Annotation mutation enforces stored lock'
    assert_status 400 "$(citation_call "$first_cookie" "$post_login_csrf" "$operation$action" --data 'id[]=43')" 'Annotation mutation validates its identifier'
  done
done
for action in deleteSlips deleteEntries; do
  field=slipIds
  [[ "$action" == 'deleteEntries' ]] && field=entryIds
  assert_status 403 "$(citation_call "$first_cookie" "$post_login_csrf" "$action" --data "${field}[]=40")" 'Ordinary user cannot bulk delete'
  assert_status 404 "$(citation_call "$child_admin" "$citation_admin_token" "$action" --data "${field}[]=40&${field}[]=42")" 'Mixed workspaces are rejected as a batch'
  assert_status 404 "$(citation_call "$child_admin" "$citation_admin_token" "$action" --data "${field}[]=40&${field}[]=99999")" 'Missing batch member is rejected'
  assert_status 400 "$(citation_call "$child_admin" "$citation_admin_token" "$action" --data "${field}[]=40&${field}[]=040")" 'Malformed batch member is rejected'
  assert_status 400 "$(citation_call "$child_admin" "$citation_admin_token" "$action" --data "${field}[]=40&${field}[]=40")" 'Duplicate batch member is rejected'
done
assert_equal "$before_citations" "$(citation_state)" 'All denied requests leave every seeded record unchanged'
php "$repo_dir/tests/security/http_fixture.php" citation-delete-failure "$test_db"
assert_status 500 "$(citation_call "$child_admin" "$citation_admin_token" deleteCitation --data 'id=40')" 'Dependent deletion failure returns an HTTP error'
assert_equal 'The database operation could not be completed.' "$(citation_field error)" 'SQL diagnostics stay out of the HTTP response'
assert_equal "$before_citations" "$(citation_state)" 'Failed deletion restores citation, translation and relations'
php "$repo_dir/tests/security/http_fixture.php" citation-clear-failure "$test_db"


assert_status 200 "$(citation_call "$citation_collaborator" "$citation_token" createCitation --data 'slipId=40&type=draft&preScope=0&postScope=0' --data-urlencode 'preContextString=<em onclick="test()">context</em>')" 'Collaborator creates paper citation explicitly'
new_citation=$(citation_field id)
assert_status 200 "$(citation_call "$first_cookie" "$post_login_csrf" saveCitation --data "id=$new_citation&slipId=40&type=sense&preScope=0&postScope=0")" 'Owner can edit paper citation'
assert_status 200 "$(citation_call "$citation_collaborator" "$citation_token" createCitation --data 'slipId=43&type=draft&preScope=1&postScope=1')" 'Collaborator creates an exact-source corpus citation'
new_corpus_citation=$(citation_field id)
assert_status 200 "$(citation_call "$citation_collaborator" "$citation_token" saveCitation --data 'id=43&slipId=43&type=sense&preScope=2&postScope=1')" 'Collaborator edits corpus citation'
assert_status 200 "$(citation_call "$child_admin" "$citation_admin_token" saveCitation --data 'id=41&slipId=41&type=sense&preScope=0&postScope=0')" 'Superuser can edit a locked citation'

assert_status 200 "$(child_request -b "$citation_collaborator" --data-urlencode "_csrf=$citation_token" "$citation_endpoint?action=createTranslation&citationId=40")" 'Collaborator creates translation'
new_translation=$(citation_field id)
translation_token=$(openssl rand -hex 16)
create_from_editor="$citation_endpoint?action=createTranslation&citationId=43"
assert_status 200 "$(child_request -b "$first_cookie" --data-urlencode "_csrf=$post_login_csrf" --data-urlencode "creationToken=$translation_token" "$create_from_editor")" 'Slip owner adds a corpus translation using the browser request'
corpus_translation=$(citation_field id)
assert_equal '' "$(citation_field content)" 'A new translation starts with explicit empty content'
after_translation_create=$(citation_state)
assert_status 200 "$(child_request -b "$first_cookie" --data-urlencode "_csrf=$post_login_csrf" --data-urlencode "creationToken=$translation_token" "$create_from_editor")" 'Replay of the browser creation request succeeds'
assert_equal "$corpus_translation" "$(citation_field id)" 'Replay returns the original translation ID'
assert_equal "$after_translation_create" "$(citation_state)" 'Replay creates neither a duplicate translation nor a citation'
assert_status 409 "$(citation_call "$first_cookie" "$post_login_csrf" createTranslation --data "citationId=40&creationToken=$translation_token")" 'Creation token cannot be reused on another citation'
assert_status 400 "$(citation_call "$first_cookie" "$post_login_csrf" createTranslation --data 'citationId=43&creationToken[]=invalid')" 'Malformed creation token is rejected'
assert_status 404 "$(citation_call "$first_cookie" "$post_login_csrf" createTranslation --data "citationId=42&creationToken=$(openssl rand -hex 16)")" 'Translation creation cannot target another workspace'
assert_status 200 "$(citation_call "$child_admin" "$citation_admin_token" createTranslation --data "citationId=41&creationToken=$(openssl rand -hex 16)")" 'Superuser can add a translation on a locked slip'

assert_status 200 "$(citation_call "$first_cookie" "$post_login_csrf" saveTranslation --data "translationId=$new_translation&citationId=40&type=working" --data-urlencode 'content=<em onclick="fixture()">test</em><br><strong>safe</strong>')" 'Slip owner can edit translation'
assert_equal '<em>test</em><br><strong>safe</strong>' "$(citation_field content)" 'Translation save responds with safe formatted HTML'
assert_status 200 "$(citation_call "$citation_collaborator" "$citation_token" saveTranslation --data "translationId=$new_translation&citationId=40&type=working&content=collaborative")" 'Collaborator can edit translation'
assert_status 200 "$(citation_call "$child_admin" "$citation_admin_token" saveTranslation --data 'translationId=41&citationId=41&type=working&content=override')" 'Superuser overrides translation lock'
assert_status 200 "$(citation_call "$child_admin" "$citation_admin_token" deleteTranslation --data 'id=41')" 'Superuser deletes locked slip translation'
assert_status 200 "$(citation_call "$child_admin" "$citation_admin_token" deleteTranslation --data "id=$new_translation")" 'Superuser deletes unlocked slip translation'

for annotation in Emendation Deletion; do
  assert_status 200 "$(citation_call "$citation_collaborator" "$citation_token" "create$annotation" --data "cid=$new_corpus_citation&tid=pre_1&type=sic&pos=before")" 'Collaborator creates annotation'
  annotation_id=$(citation_field id)
  assert_status 200 "$(citation_call "$citation_collaborator" "$citation_token" "update$annotation" --data "id=$annotation_id&tid=post_1&content=updated")" 'Collaborator updates annotation'
  assert_status 200 "$(citation_call "$citation_collaborator" "$citation_token" "delete$annotation" --data "id=$annotation_id")" 'Collaborator removes annotation'
  assert_status 200 "$(citation_call "$child_admin" "$citation_admin_token" "update$annotation" --data 'id=44&tid=post_1&content=override')" 'Superuser overrides annotation lock'
done
assert_status 200 "$(citation_call "$child_admin" "$citation_admin_token" attachCitation --data 'id=43&sourceSlipId=43&destinationSlipId=44')" 'Superuser can attach to a locked same-source slip'
attached=$(citation_state)
assert_status 200 "$(citation_call "$child_admin" "$citation_admin_token" attachCitation --data 'id=43&sourceSlipId=43&destinationSlipId=44')" 'Duplicate citation attachment succeeds idempotently'
assert_equal "$attached" "$(citation_state)" 'Duplicate attachment adds no rows'

php "$repo_dir/tests/security/http_fixture.php" citation-revoke-member "$test_db"
revoked_state=$(citation_state)
assert_status 403 "$(citation_call "$citation_collaborator" "$citation_token" createTranslation --data 'citationId=40')" 'Stale session cannot mutate a workspace after membership revocation'
assert_status 403 "$(citation_call "$citation_collaborator" "$citation_token" loadCitation --data 'id=40&slipId=40')" 'Stale session cannot preview after membership revocation'
assert_equal "$revoked_state" "$(citation_state)" 'Revoked session causes no corpus or slip writes'
assert_status 200 "$(citation_call "$child_admin" "$citation_admin_token" deleteCitation --data 'id=41')" 'Superuser deletes citation on locked slip'
assert_status 200 "$(citation_call "$child_admin" "$citation_admin_token" deleteCitation --data 'id=40')" 'Superuser deletes unlocked citation and its dependents'
assert_status 200 "$(citation_call "$child_admin" "$citation_admin_token" deleteSlips --data 'slipIds[]=40&slipIds[]=41')" 'Superuser deletes unlocked and locked slips in one workspace'
assert_status 200 "$(citation_call "$child_admin" "$citation_admin_token" deleteEntries --data 'entryIds[]=43')" 'Superuser bulk deletes entry with shared citations'


logout_csrf=$(perl -0777 -ne 'print $1 if /name="loginAction" value="logout".*?name="_csrf" value="([^"]+)"/s' "$test_tmp/first-home.html")
[[ -n "$logout_csrf" ]]
http_status=$(curl -sS -b "$test_tmp/first.cookies" -o "$test_tmp/logout-get.html" -w '%{http_code}' \
  "http://127.0.0.1:$port/index.php?loginAction=logout")
assert_status 405 "$http_status" 'GET logout'

http_status=$(curl -sS -X POST -b "$test_tmp/first.cookies" -o "$test_tmp/logout-missing.html" -w '%{http_code}' \
  --data-urlencode 'loginAction=logout' "http://127.0.0.1:$port/index.php")
assert_status 403 "$http_status" 'Logout without CSRF token'

http_status=$(curl -sS -b "$test_tmp/first.cookies" -c "$test_tmp/first.cookies" -o /dev/null -w '%{http_code}' \
  --data-urlencode 'loginAction=logout' --data-urlencode "_csrf=$logout_csrf" \
  "http://127.0.0.1:$port/index.php")
assert_status 303 "$http_status" 'Logout with valid CSRF token'

http_status=$(curl -sS -b "$test_tmp/first.cookies" -o /dev/null -w '%{http_code}' \
  "http://127.0.0.1:$port/index.php?m=frequency")
assert_status 302 "$http_status" 'Anonymous access after logout'

print "CSRF, method and corpus workflow checks: $checks"
print 'All CSRF, method and corpus workflow checks passed.'
