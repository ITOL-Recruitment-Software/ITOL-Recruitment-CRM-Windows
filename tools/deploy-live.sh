#!/usr/bin/env bash
# Deploy the CRM (PHP) to the live cPanel server through the cPanel API
# (HTTPS, port 2083), over SSH (SFTP), or over FTP.
#
# Uploads only what changed since the commit that is live now (kept on the
# server in .deploy-sha), and deletes files that were deleted in git. Run by
# .github/workflows/deploy-live.yml; see docs/deployment.md.
#
# Never touches the server-only files: config/.env, config/data/settings.local.json, config/data/ivy_learned.json,
# actions/uploads/ (candidate files), error_log files. Only files tracked in
# git, and not in EXCLUDE, are ever uploaded or deleted. Before changing
# anything it checks the target folder is the CRM (has pages/ and includes/).
#
# Environment, cPanel API (used when CPANEL_API_TOKEN or CPANEL_PASSWORD is set):
#   CPANEL_HOST       host name (required)
#   CPANEL_USERNAME   cPanel user name (required)
#   CPANEL_API_TOKEN  an API token from cPanel → Security → Manage API Tokens (preferred)
#   CPANEL_PASSWORD   or the cPanel password, if API tokens aren't available
#   CPANEL_PORT       default 2083
#   CPANEL_SSL_VERIFY yes (default) or no: check the server's certificate
#   DEPLOY_DIR        the CRM's folder, from the home folder, e.g. public_html (required)
# Environment, SSH (used when SSH_KEY_FILE is set):
#   SSH_HOST          host name (required)
#   SSH_USERNAME      cPanel user name (required)
#   SSH_KEY_FILE      path to the private key file (required)
#   SSH_PASSPHRASE    the key's passphrase, if it has one
#   SSH_PORT          default 22
#   SSH_KNOWN_HOSTS   optional: the server's host key lines (ssh-keyscan); without
#                     it the key is fetched on each run and its fingerprint printed
#   DEPLOY_DIR        the CRM's folder, from the home folder, e.g. public_html (required)
# Environment, FTP (otherwise):
#   FTP_SERVER        host name, e.g. ftp.example.com (required)
#   FTP_USERNAME      FTP account (required)
#   LFTP_PASSWORD     FTP password (required; read by lftp --env-password, never on the command line)
#   FTP_REMOTE_DIR    the CRM's folder on the server as the FTP account sees it (default /)
#   FTP_PROTOCOL      ftps (default: explicit FTP over TLS, as cPanel offers) or ftp (only if the host has no TLS)
#   FTP_SSL_VERIFY    yes (default) or no: check the server's TLS certificate
# Both:
#   NEW_SHA           commit to deploy (default HEAD)
#   FIRST_DEPLOY      yes: allowed to upload everything when the server has no .deploy-sha yet
#   MIGRATIONS_DONE   yes: new database migrations in this update have been run already
#   DRY_RUN           yes: work out and print the plan, change nothing
#   PLAN_FILE         optional path to write the plan to (for the job summary)
set -euo pipefail

# What never goes to the server: everything else tracked in git is uploaded,
# like a `git pull` on the server would bring it. The desktop app, website,
# tests, docs, tools, GitHub files and database/ SQL stay out, and so do the
# server-only files.
EXCLUDE=(
  '.github/*' 'desktop/*' 'website/*' 'tests/*' 'tools/*' 'docs/*' 'database/*' 'design/*'
  '.gitignore' 'README.md' 'LICENSE' 'package.json' 'package-lock.json'
  'config/.env' 'config/.env.*' 'config/data/settings.json' 'config/data/settings.local.json' 'config/data/ivy_learned.json'
  'actions/uploads/*'
)
# Allowed even though a pattern above matches: the uploads folder's protection rules.
ALWAYS=('actions/uploads/.htaccess')

die() { echo "::error::$*" >&2; exit 1; }
note() { echo "$*"; [ -n "${PLAN_FILE:-}" ] && echo "$*" >> "$PLAN_FILE"; return 0; }

METHOD=ftp
[ -n "${SSH_KEY_FILE:-}" ] && METHOD=ssh
[ -n "${CPANEL_API_TOKEN:-}${CPANEL_PASSWORD:-}" ] && METHOD=cpanel

# The host must be a bare name (optionally :port). Accept the usual ways it
# gets pasted (with ftp://, a folder, spaces or a new line) and say what was
# fixed, without printing the value.
clean_host() { # $1 = value, $2 = secret name
  local v="$1" label="$2" s
  if [ "$METHOD" = ftp ]; then
    case "$v" in [Ss][Ff][Tt][Pp]://*) die "$label starts with sftp://. For SSH, use the SSH_ secrets instead (docs/deployment.md); for FTP put only the FTP host name, for example ftp.example.com." ;; esac
  fi
  s="$(printf '%s' "$v" | tr -d '[:space:]')"
  [ "$s" != "$v" ] && echo "Note: $label had spaces or a new line; they were removed." >&2
  case "$s" in *://*) s="${s#*://}"; echo "Note: $label had ftp:// (or similar) in front; only the host name is used." >&2 ;; esac
  case "$s" in *@*) s="${s##*@}"; echo "Note: $label had a user name in it (user@host); only the host name is used." >&2 ;; esac
  case "$s" in */*) s="${s%%/*}"; echo "Note: $label had a folder after the host name; it was dropped." >&2 ;; esac
  [ -n "$s" ] || die "$label is empty once spaces and ftp:// are removed. Set it to the server's host name."
  printf '%s' "$s"
}

need_deploy_dir() {
  [ -n "${DEPLOY_DIR:-}" ] || die "Set the DEPLOY_DIR variable to the CRM's folder, as seen from the cPanel home folder (for example public_html, or crm.itonlinelearning.com). cPanel → Domains shows it as the Document Root. Nothing was changed."
  REMOTE_DIR="${DEPLOY_DIR%/}"
  case "$REMOTE_DIR" in ""|/|/home|/home/|.|./|~|~/) die "DEPLOY_DIR must be the CRM's own folder, not the top of the server or the home folder. Nothing was changed." ;; esac
}
if [ "$METHOD" = cpanel ]; then
  : "${CPANEL_HOST:?CPANEL_HOST is not set}"
  : "${CPANEL_USERNAME:?CPANEL_USERNAME is not set}"
  SERVER="$(clean_host "$CPANEL_HOST" CPANEL_HOST)"; SERVER_LABEL=CPANEL_HOST
  SERVER="${SERVER%%:*}"
  # cPanel user names are lower case; pasted secrets often carry spaces or a newline.
  USERNAME="$(printf '%s' "$CPANEL_USERNAME" | tr -d '[:space:]' | tr '[:upper:]' '[:lower:]')"
  case "$USERNAME" in *@*) die "CPANEL_USERNAME looks like an FTP or email account (${USERNAME}). Use the cPanel user name itself: cPanel → General Information → Current User. Nothing was changed." ;; esac
  PORT="$(printf '%s' "${CPANEL_PORT:-2083}" | tr -d '[:space:]')"
  need_deploy_dir
elif [ "$METHOD" = ssh ]; then
  : "${SSH_HOST:?SSH_HOST is not set}"
  : "${SSH_USERNAME:?SSH_USERNAME is not set}"
  SERVER="$(clean_host "$SSH_HOST" SSH_HOST)"; SERVER_LABEL=SSH_HOST
  USERNAME="$(printf '%s' "$SSH_USERNAME" | tr -d '[:space:]')"
  PORT="${SSH_PORT:-22}"; SERVER="${SERVER%%:*}"
  need_deploy_dir
else
  : "${FTP_SERVER:?FTP_SERVER is not set}"
  SERVER="$(clean_host "$FTP_SERVER" FTP_SERVER)"; SERVER_LABEL=FTP_SERVER
  : "${FTP_USERNAME:?FTP_USERNAME is not set}"
  : "${LFTP_PASSWORD:?FTP password is not set}"
  USERNAME="$FTP_USERNAME"
  REMOTE_DIR="${FTP_REMOTE_DIR:-/}"
fi
host="${SERVER%:*}"
if ! getent hosts "$host" >/dev/null 2>&1; then
  die "The host name in $SERVER_LABEL can't be found on the internet (DNS lookup failed), so nothing was tried. Use the server's own name, for example the hostname under cPanel → Server Information. Nothing was changed."
fi
NEW_SHA="$(git rev-parse "${NEW_SHA:-HEAD}")"
[ -n "${PLAN_FILE:-}" ] && : > "$PLAN_FILE"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

# Fail in seconds, not minutes: a timeout here is almost never cured by waiting.
LFTP_SETTINGS="set cmd:fail-exit yes; set net:max-retries 2; set net:timeout 10; set net:reconnect-interval-base 2; set net:reconnect-interval-max 3;"
if [ "$METHOD" = cpanel ]; then
  # The sign-in goes in a header file, never on a command line.
  umask 077
  if [ -n "${CPANEL_API_TOKEN:-}" ]; then
    token="$(printf '%s' "$CPANEL_API_TOKEN" | tr -d '[:space:]')"
    printf 'Authorization: cpanel %s:%s\n' "$USERNAME" "$token" > "$TMP/auth"
    AUTH_KIND="API token"
  else
    # A password pasted into a secret often ends with a newline: drop trailing line breaks only.
    pw="$CPANEL_PASSWORD"
    while [ -n "$pw" ] && { [ "${pw%$'\n'}" != "$pw" ] || [ "${pw%$'\r'}" != "$pw" ]; }; do pw="${pw%?}"; done
    printf '%s' "$pw" > "$TMP/pass"
    printf 'Authorization: Basic %s\n' "$(printf '%s:%s' "$USERNAME" "$pw" | base64 -w0)" > "$TMP/auth"
    unset pw
    AUTH_KIND="password"
  fi
  umask 022
  API="https://${host}:${PORT}"
  CURL_OPTS=(-sS --connect-timeout 15 --max-time 120 --retry 2 --retry-delay 3 -H @"$TMP/auth")
  [ "${CPANEL_SSL_VERIFY:-yes}" = "no" ] && CURL_OPTS+=(-k)
elif [ "$METHOD" = ssh ]; then
  [ -s "$SSH_KEY_FILE" ] || die "The SSH_PRIVATE_KEY secret is empty."
  grep -q -- "-----BEGIN .*PRIVATE KEY-----" "$SSH_KEY_FILE" || die "SSH_PRIVATE_KEY doesn't look like a private key. Paste the whole private key (from cPanel → SSH Access → Manage SSH Keys → Private Keys → View/Download), including the -----BEGIN … PRIVATE KEY----- and -----END … PRIVATE KEY----- lines, not the public key. Nothing was changed."
  KEY="$TMP/key"; install -m 600 "$SSH_KEY_FILE" "$KEY"
  if ! ssh-keygen -y -P "" -f "$KEY" >/dev/null 2>&1; then
    [ -n "${SSH_PASSPHRASE:-}" ] || die "The SSH key has a passphrase. Add it as the SSH_PASSPHRASE secret (the password you gave when the key was made in cPanel). Nothing was changed."
    # Remove the passphrase from this temporary copy only.
    ssh-keygen -p -P "$SSH_PASSPHRASE" -N "" -f "$KEY" >/dev/null 2>&1 || die "SSH_PASSPHRASE doesn't unlock the SSH key. Check the passphrase, or make a new key in cPanel. Nothing was changed."
  fi
  KNOWN="$TMP/known_hosts"
  if [ -n "${SSH_KNOWN_HOSTS:-}" ]; then
    printf '%s\n' "$SSH_KNOWN_HOSTS" > "$KNOWN"
  else
    timeout 20 ssh-keyscan -p "$PORT" -T 10 "$host" 2>/dev/null > "$KNOWN" || true
    [ -s "$KNOWN" ] || die "Can't reach SSH on ${SERVER_LABEL} port ${PORT}: nothing answered. Check SSH is on for the account and the port (some hosts use another port than 22; set the SSH_PORT variable). Nothing was changed."
    echo "Server's SSH host key (to pin it, save these lines as the SSH_KNOWN_HOSTS variable):"
    sed 's/^/  /' "$KNOWN"
    ssh-keygen -lf "$KNOWN" | sed 's/^/  fingerprint: /'
  fi
  SSH_CMD="ssh -a -x -i $KEY -o IdentitiesOnly=yes -o BatchMode=yes -o UserKnownHostsFile=$KNOWN -o StrictHostKeyChecking=yes -o ConnectTimeout=15 -o ServerAliveInterval=15"
  LFTP_SETTINGS="${LFTP_SETTINGS} set sftp:connect-program \"${SSH_CMD}\";"
  URL="sftp://${host}:${PORT}"
  LOGIN="${USERNAME},"   # no password: the key signs in
else
  PROTOCOL="${FTP_PROTOCOL:-ftps}"
  case "$PROTOCOL" in
    ftps) TLS="set ftp:ssl-force true; set ftp:ssl-protect-data true;" ;;
    ftp)  TLS="set ftp:ssl-allow false;" ;;
    *)    die "FTP_PROTOCOL must be ftps or ftp" ;;
  esac
  VERIFY="yes"; [ "${FTP_SSL_VERIFY:-yes}" = "no" ] && VERIFY="no"
  LFTP_SETTINGS="${LFTP_SETTINGS} set ftp:passive-mode true; ${TLS} set ssl:verify-certificate ${VERIFY};"
  # Explicit TLS (AUTH TLS on port 21, what cPanel offers): an ftp:// address
  # with ftp:ssl-force on. lftp's ftps:// would be implicit TLS on port 990.
  URL="ftp://${SERVER}"
  LOGIN=""
fi
# Used when the server sends a wrong address for the FTP data connection
# (common behind NAT or a firewall): connect data to the same address as the sign-in.
PASV_FIX="set ftp:ignore-pasv-address true; set ftp:prefer-epsv false;"

lftp_cmd() { # lftp with the sign-in, reading any FTP password from LFTP_PASSWORD
  if [ "$METHOD" = ssh ]; then
    lftp -u "$LOGIN" "$@"
  else
    lftp --env-password -u "$USERNAME" "$@"
  fi
}

ftp_run() { # $1 = lftp commands
  lftp_cmd -e "${LFTP_SETTINGS} $1; bye" "$URL" < /dev/null
}

# --- cPanel API -------------------------------------------------------------
# UAPI: GET/POST https://host:2083/execute/Module/function. Replies are JSON
# with status (1 = ok), errors and data. API 2 (/json-api/cpanel) is used for
# making folders and deleting files, which UAPI doesn't offer.
cpanel_unreachable() { # $1 = what was being done
  sed 's/^/  /' "$TMP/curl.err" >&2
  if grep -qi "certificate\|SSL" "$TMP/curl.err"; then
    die "The cPanel server's certificate doesn't match ${SERVER_LABEL}. Use the server's own name (the hostname under cPanel → Server Information). Nothing was changed."
  fi
  die "Can't reach the cPanel API at ${SERVER_LABEL} port ${PORT} ($1). Check the host name, and that GitHub can reach port ${PORT}. Nothing was changed."
}

# With a password, sign in the way the cPanel page does (/login/?login_only=1):
# it works where the API refuses passwords sent directly, and says why a
# sign-in failed. The session then carries the other calls. If the server
# doesn't offer it, the password is sent with each call instead.
cpanel_login() {
  local code msg token
  local opts=(-sS --connect-timeout 15 --max-time 60)
  [ "${CPANEL_SSL_VERIFY:-yes}" = "no" ] && opts+=(-k)
  code="$(curl "${opts[@]}" -c "$TMP/cookies" -o "$TMP/login.json" -w '%{http_code}' \
    --data-urlencode "user=$USERNAME" --data-urlencode "pass@$TMP/pass" \
    "$API/login/?login_only=1" 2>"$TMP/curl.err")" || cpanel_unreachable "sign-in"
  if ! jq -e 'type == "object" and has("status")' "$TMP/login.json" >/dev/null 2>&1; then
    echo "  The cPanel sign-in page didn't answer (HTTP ${code}); sending the password with each call instead."
    return 0
  fi
  token="$(jq -r 'if .status == 1 then (.security_token // "") else "" end' "$TMP/login.json")"
  if [ -n "$token" ] && [ "${token#/cpsess}" != "$token" ]; then
    API="${API}${token}"
    CURL_OPTS=(-sS --connect-timeout 15 --max-time 120 --retry 2 --retry-delay 3 -b "$TMP/cookies")
    [ "${CPANEL_SSL_VERIFY:-yes}" = "no" ] && CURL_OPTS+=(-k)
    AUTH_KIND="password, cPanel sign-in"
    echo "  Signed in to cPanel as ${USERNAME}."
    return 0
  fi
  msg="$(jq -r '.message // .reason // .error // empty' "$TMP/login.json" | head -c 200)"
  case "$(printf '%s' "$msg" | tr '[:upper:]' '[:lower:]')" in
    *brute*|*hulk*|*excessive*|*locked*|*blocked*|*too_many*|*too\ many*)
      die "cPanel is blocking sign-ins for ${USERNAME} after too many failed tries (cPHulk brute-force protection: \"${msg}\"). Wait for the block to end, often 15 minutes or more, or ask your host to lift it, then run the deploy again with the right password. Nothing was changed." ;;
    *tfa*|*two*factor*|*2fa*)
      die "${USERNAME} has two-factor sign-in on, so a password alone can't sign in. Use an API token (CPANEL_API_TOKEN) or the FTP or SSH method instead. Nothing was changed." ;;
    *invalid*|*incorrect*|*wrong*|*denied*|"")
      die "cPanel says the user name or password is wrong (CPANEL_USERNAME is \"${USERNAME}\"${msg:+; cPanel said \"${msg}\"}). Sign in at https://${host}:${PORT} with exactly the same details to check: the user name is cPanel → General Information → Current User, and the password is the cPanel one (not an FTP account's). Paste the password into CPANEL_PASSWORD again. Nothing was changed." ;;
    *)
      die "cPanel refused the sign-in for ${USERNAME}: \"${msg}\" (HTTP ${code}). Nothing was changed." ;;
  esac
}

uapi() { # $1 = Module/function, then curl arguments; prints the JSON reply
  local fn="$1"; shift
  local code
  code="$(curl "${CURL_OPTS[@]}" -o "$TMP/reply.json" -w '%{http_code}' "$@" "$API/execute/$fn" 2>"$TMP/curl.err")" || cpanel_unreachable "$fn"
  case "$code" in
    401|403) die "cPanel refused the sign-in (${AUTH_KIND}, HTTP ${code}). Check CPANEL_USERNAME is the cPanel user name (cPanel → General Information → Current User) and the ${AUTH_KIND%%,*} is right and not expired or revoked. Some hosts turn off API sign-in with a password: then use the FTP or SSH method. Nothing was changed." ;;
    200) ;;
    *) die "The cPanel API answered HTTP ${code} for ${fn}. Nothing was changed." ;;
  esac
  jq -e . "$TMP/reply.json" >/dev/null 2>&1 || {
    head -c 300 "$TMP/reply.json" | sed 's/^/  /' >&2; echo >&2
    die "The cPanel API didn't answer with JSON for ${fn} (a sign-in page instead usually means the ${AUTH_KIND} isn't accepted, for example because two-factor sign-in is on). Nothing was changed."
  }
  # /execute replies are flat; some versions wrap them in "result".
  jq '.result // .' "$TMP/reply.json"
}
uapi_ok() { # $1 = reply JSON; true when status is 1
  [ "$(printf '%s' "$1" | jq -r '.status // 0')" = "1" ]
}
uapi_errors() { # the API's error text, without a trailing full stop (or "no details")
  local e; e="$(printf '%s' "$1" | jq -r '[.errors // [] | .[]?] | join("; ")')"; e="${e%.}"
  printf '%s' "${e:-no details}"
}
api2() { # $1 = Module, $2 = function, then --data-urlencode arguments; prints cpanelresult
  local module="$1" fn="$2"; shift 2
  local code
  code="$(curl "${CURL_OPTS[@]}" -o "$TMP/reply.json" -w '%{http_code}' -G \
    --data-urlencode "cpanel_jsonapi_user=$USERNAME" --data-urlencode "cpanel_jsonapi_apiversion=2" \
    --data-urlencode "cpanel_jsonapi_module=$module" --data-urlencode "cpanel_jsonapi_func=$fn" \
    "$@" "$API/json-api/cpanel" 2>"$TMP/curl.err")" || { sed 's/^/  /' "$TMP/curl.err" >&2; return 1; }
  [ "$code" = 200 ] || { echo "  HTTP $code" >&2; return 1; }
  jq '.cpanelresult // {}' "$TMP/reply.json"
}

in_scope() { # is this repository path deployed?
  local f="$1" p
  for p in "${ALWAYS[@]}"; do [[ "$f" == "$p" ]] && return 0; done
  for p in "${EXCLUDE[@]}"; do
    # shellcheck disable=SC2053
    [[ "$f" == $p ]] && return 1
  done
  return 0
}

quote() { # lftp needs double quotes; refuse names that would need more
  case "$1" in *'"'*|*$'\n'*|*'\'*) die "Unsafe file name: $1" ;; esac
  printf '"%s"' "$1"
}

# 1. Which commit is live now?
if [ "$METHOD" = cpanel ]; then
  echo "Signing in to the cPanel API (${AUTH_KIND})."
  [ "$AUTH_KIND" = password ] && cpanel_login
  reply="$(uapi Fileman/list_files -G --data-urlencode "dir=$REMOTE_DIR" --data-urlencode "show_hidden=1" --data-urlencode "include_mime=0")"
  if ! uapi_ok "$reply"; then
    die "Signed in, but cPanel couldn't open the folder ${REMOTE_DIR}: $(uapi_errors "$reply"). Use the CRM's Document Root from cPanel → Domains, as seen from the home folder (for example public_html). Nothing was changed."
  fi
  printf '%s' "$reply" | jq -r '.data[]? | .file' > "$TMP/listing"
  ROOT_ABS="$(printf '%s' "$reply" | jq -r '[.data[]? | select(.file=="pages") | .fullpath][0] // empty')"
  ROOT_ABS="${ROOT_ABS%/pages}"
fi
if [ "$METHOD" != cpanel ]; then
# Sign in and open the folder first, so a wrong password or folder is reported
# as that. Each try is capped at 30 seconds and logs the conversation with the
# server (-d), so a failure can be explained without connecting again.
connect_try() {
  local cmds="${LFTP_SETTINGS} cd $(quote "$REMOTE_DIR"); cls -1 > $(quote "$TMP/listing"); bye"
  if [ "$METHOD" = ssh ]; then
    timeout 30 lftp -u "$LOGIN" -d -e "$cmds" "$URL" </dev/null >"$TMP/connect.log" 2>&1
  else
    timeout 30 lftp --env-password -u "$USERNAME" -d -e "$cmds" "$URL" </dev/null >"$TMP/connect.log" 2>&1
  fi
}
connect_ok=no
if connect_try; then
  connect_ok=yes
elif [ "$METHOD" = ftp ] && grep -q '<--- 230' "$TMP/connect.log" && ! grep -qi "certificate\|Access failed\|No such file" "$TMP/connect.log"; then
  # Signed in, but the data connection failed: try once more with the data
  # connection on the sign-in address (fixes servers that send a wrong one).
  echo "Signed in, but the data connection failed; trying again with the data connection on the server's own address."
  LFTP_SETTINGS="${LFTP_SETTINGS} ${PASV_FIX}"
  if connect_try; then
    connect_ok=yes
    note "Note: the server sends a wrong address for FTP data connections; the deploy uses the server's own address instead."
  fi
fi
if [ "$connect_ok" != yes ]; then
  # What went wrong, and the last lines of the conversation (password hidden).
  grep -v -- '--->\|<---\|^----\|^\*\*\*\*' "$TMP/connect.log" | grep -v '^\s*$' | tail -n 5 | sed 's/^/  /' >&2 || true
  echo "Conversation with the server (last lines):" >&2
  { grep -E -- '--->|<---|Connecting|timed out|refused|reset|denied|Host key|closed' "$TMP/connect.log" || true; } \
    | sed -E 's/(---> PASS ).*/\1(hidden)/' | tail -n 15 | sed 's/^/  /' >&2
  if [ "$METHOD" = ssh ]; then
    if grep -qi "Permission denied" "$TMP/connect.log"; then
      die "The server refused the SSH key. In cPanel → SSH Access → Manage SSH Keys, make sure the key is Authorized, and that SSH_USERNAME is the cPanel user name (not an email address). Nothing was changed."
    elif grep -qi "Host key verification failed\|REMOTE HOST IDENTIFICATION HAS CHANGED" "$TMP/connect.log"; then
      die "The server's SSH host key doesn't match SSH_KNOWN_HOSTS. If the host changed servers, update or remove the SSH_KNOWN_HOSTS variable; otherwise ask the host. Nothing was changed."
    elif grep -qi "No such file\|Access failed" "$TMP/connect.log"; then
      die "Signed in, but the folder in DEPLOY_DIR doesn't exist. Use the CRM's Document Root from cPanel → Domains, as seen from the home folder (for example public_html). Nothing was changed."
    fi
    die "Could not open an SSH (SFTP) connection to ${SERVER_LABEL} port ${PORT} as ${USERNAME}. Check SSH is enabled for the account and the port is right (SSH_PORT). Nothing was changed."
  fi
  if grep -q '<--- 230' "$TMP/connect.log" && ! grep -qi "certificate\|Access failed\|No such file" "$TMP/connect.log"; then
    die "Signing in works, but the FTP data connection (used to list and upload files) can't be opened: it timed out or was refused. The hosting firewall probably blocks FTP passive ports for GitHub's servers. Use SSH instead (docs/deployment.md), or ask the host to allow passive FTP. Nothing was changed."
  fi
  if grep -qi "certificate" "$TMP/connect.log" && command -v openssl >/dev/null; then
    # Show who the certificate was issued to, so FTP_SERVER can be set to that name.
    port="21"; [[ "$SERVER" == *:* ]] && port="${SERVER##*:}"
    cert="$(timeout 20 openssl s_client -starttls ftp -connect "${host}:${port}" -servername "$host" </dev/null 2>/dev/null \
      | openssl x509 -noout -subject -ext subjectAltName 2>/dev/null || true)"
    names="$( { printf '%s\n' "$cert" | sed -n 's/.*CN *= *\([^,/]*\).*/\1/p'; printf '%s\n' "$cert" | { grep -o 'DNS:[^,[:space:]]*' || true; } | sed 's/^DNS://'; } | sort -u | tr '\n' ' ')"
    if [ -n "${names// /}" ]; then
      note "The server's certificate is issued to: ${names}"
      die "The certificate doesn't match the name in FTP_SERVER. Set the FTP_SERVER secret to one of these names: ${names}(a name starting with * means any name in that place). Nothing was changed."
    fi
  fi
  die "Could not sign in to ${SERVER} as ${USERNAME}, or open the folder ${REMOTE_DIR}. Check the FTP secrets (and FTP_PROTOCOL / FTP_SSL_VERIFY). Nothing was changed."
fi
fi
# Safety: only ever deploy into the CRM's own folder.
if ! grep -qE '^(\./)?pages/?$' "$TMP/listing" || ! grep -qE '^(\./)?includes/?$' "$TMP/listing"; then
  die "The folder ${REMOTE_DIR} on the server doesn't look like the CRM (no pages/ and includes/ folders), so nothing was changed. Point the deploy at the CRM's Document Root (cPanel → Domains)."
fi
OLD_SHA=""
if [ "$METHOD" = cpanel ]; then
  [ -n "$ROOT_ABS" ] || die "cPanel didn't say where ${REMOTE_DIR} is on the server. Nothing was changed."
  if grep -qx '.deploy-sha' "$TMP/listing"; then
    reply="$(uapi Fileman/get_file_content -G --data-urlencode "dir=$ROOT_ABS" --data-urlencode "file=.deploy-sha")"
    uapi_ok "$reply" || die "Couldn't read .deploy-sha on the server: $(uapi_errors "$reply"). Nothing was changed."
    OLD_SHA="$(printf '%s' "$reply" | jq -r '.data.content // ""' | tr -dc '0-9a-f' | head -c 40)"
  fi
elif ftp_run "cd $(quote "$REMOTE_DIR"); get -O $(quote "$TMP") .deploy-sha" >/dev/null 2>&1 && [ -s "$TMP/.deploy-sha" ]; then
  OLD_SHA="$(tr -dc '0-9a-f' < "$TMP/.deploy-sha" | head -c 40)"
fi

if [ -n "$OLD_SHA" ] && ! git cat-file -e "${OLD_SHA}^{commit}" 2>/dev/null; then
  die "The server says commit ${OLD_SHA} is live, but it isn't in this repository's history. Deploy by hand, or delete .deploy-sha on the server and run with 'first deploy'."
fi

if [ "$OLD_SHA" = "$NEW_SHA" ]; then
  note "The live server already has ${NEW_SHA:0:7}. Nothing to do."
  exit 0
fi

# 2. What changed?
UPLOAD=(); DELETE=(); MIGRATIONS=()
if [ -z "$OLD_SHA" ]; then
  [ "${FIRST_DEPLOY:-}" = "yes" ] || die "The server has no .deploy-sha yet, so this would be the first automatic deploy and would upload every file. Check the server matches main (or is older), then run the 'Deploy to live' workflow by hand with 'first deploy' ticked."
  note "First deploy: uploading every file (server had no .deploy-sha)."
  while IFS= read -r f; do in_scope "$f" && UPLOAD+=("$f"); done < <(git ls-tree -r --name-only "$NEW_SHA")
else
  if git merge-base --is-ancestor "$NEW_SHA" "$OLD_SHA"; then
    note "The live server already has ${OLD_SHA:0:7}, which is newer than ${NEW_SHA:0:7}. Nothing to do."
    exit 0
  fi
  git merge-base --is-ancestor "$OLD_SHA" "$NEW_SHA" || die "Commit ${NEW_SHA:0:7} doesn't come after the live ${OLD_SHA:0:7} (was main rewritten, or is this an old run?). Nothing was changed."
  while IFS=$'\t' read -r status f; do
    case "$status" in
      D) in_scope "$f" && DELETE+=("$f") ;;
      *) in_scope "$f" && UPLOAD+=("$f") ;;
    esac
    if [[ "$status" != D && "$f" == database/migrations/*.sql ]]; then MIGRATIONS+=("$f"); fi
  done < <(git diff --no-renames --name-status "$OLD_SHA" "$NEW_SHA")
fi

note "Deploying ${NEW_SHA:0:7}${OLD_SHA:+ (live: ${OLD_SHA:0:7})}: ${#UPLOAD[@]} to upload, ${#DELETE[@]} to delete."

# 3. New database migrations must be run first.
if [ "${#MIGRATIONS[@]}" -gt 0 ] && [ "${MIGRATIONS_DONE:-}" != "yes" ]; then
  note ""
  note "This update has database migrations. Nothing was uploaded."
  note "Back up the database, run these in phpMyAdmin (in this order), then run 'Deploy to live' by hand with 'migrations done' ticked:"
  for m in "${MIGRATIONS[@]}"; do note "- $m"; done
  die "Database migrations to run first: ${MIGRATIONS[*]}"
fi

for f in "${UPLOAD[@]}"; do note "+ $f"; done
for f in "${DELETE[@]}"; do note "- $f"; done

if [ "${DRY_RUN:-}" = "yes" ]; then
  note "Dry run: nothing changed."
  exit 0
fi

# 4. Upload (includes/ and assets/ first, so pages never meet a missing helper),
#    then delete, then record the new live commit.
{
  echo "cd $(quote "$REMOTE_DIR")"
  for pass in first rest; do
    for f in "${UPLOAD[@]}"; do
      case "$f" in includes/*|assets/*|middleware/*|config/*) [ "$pass" = first ] || continue ;; *) [ "$pass" = rest ] || continue ;; esac
      dir="$(dirname "$f")"
      if [ "$dir" = "." ]; then
        echo "put $(quote "$f") -o $(quote "$f")"
      else
        echo "mkdir -p -f $(quote "$dir")"
        echo "put $(quote "$f") -o $(quote "$f")"
      fi
    done
  done
  for f in "${DELETE[@]}"; do echo "rm -f $(quote "$f")"; done
} > "$TMP/script.lftp"

# Upload the files exactly as they are in the commit being deployed.
git archive "$NEW_SHA" | tar -x -C "$TMP" --one-top-level=tree
cd "$TMP/tree"
echo "$NEW_SHA" > .deploy-sha
echo "put .deploy-sha -o .deploy-sha" >> "$TMP/script.lftp"

if [ "$METHOD" != cpanel ]; then
  ftp_run "source $(quote "$TMP/script.lftp")"
  note "Done: ${NEW_SHA:0:7} is live."
  exit 0
fi

# cPanel API: make folders (parents first), upload each folder's files
# (includes/, assets/, middleware/, config/ first), delete, then .deploy-sha.
declare -A MADE=()
make_dir() { # $1 = repository folder, e.g. pages/new
  local d="$1" parent name reply
  [ "$d" = "." ] && return 0
  [ -n "${MADE[$d]:-}" ] && return 0
  make_dir "$(dirname "$d")"
  parent="$(dirname "$d")"; name="$(basename "$d")"
  if [ "$parent" = "." ]; then parent="$ROOT_ABS"; else parent="$ROOT_ABS/$parent"; fi
  # An error here usually means the folder exists already; a real problem
  # shows up as a failed upload into it.
  api2 Fileman mkdir --data-urlencode "path=$parent" --data-urlencode "name=$name" >/dev/null 2>&1 || true
  MADE[$d]=1
}
upload_batch() { # $1 = repository folder, then files (paths in the repository)
  local d="$1"; shift
  local target args=() i=1 f reply ok
  if [ "$d" = "." ]; then target="$ROOT_ABS"; else target="$ROOT_ABS/$d"; fi
  for f in "$@"; do
    case "$f" in *'"'*) die "Unsafe file name: $f" ;; esac
    args+=(-F "file-$i=@\"$f\";filename=\"$(basename "$f")\"")
    i=$((i + 1))
  done
  reply="$(uapi Fileman/upload_files -F "dir=$target" -F "overwrite=1" "${args[@]}")"
  ok="$(printf '%s' "$reply" | jq -r '.data.succeeded // 0')"
  if ! uapi_ok "$reply" || [ "$ok" != "$#" ]; then
    printf '%s' "$reply" | jq -r '.data.uploads[]? | select((.status // 0) != 1) | "  \(.file): \(.reason)"' >&2 || true
    die "Upload into ${d} failed ($ok of $# files): $(uapi_errors "$reply"). .deploy-sha was not changed, so the next run sends these files again."
  fi
}
declare -A BYDIR=()
ORDER=()
for pass in first rest; do
  for f in "${UPLOAD[@]}"; do
    case "$f" in includes/*|assets/*|middleware/*|config/*) [ "$pass" = first ] || continue ;; *) [ "$pass" = rest ] || continue ;; esac
    d="$(dirname "$f")"
    if [ -z "${BYDIR[$d]+x}" ]; then ORDER+=("$d"); BYDIR[$d]=""; fi
    BYDIR[$d]+="$f"$'\n'
  done
done
for d in "${ORDER[@]}"; do
  make_dir "$d"
  mapfile -t files < <(printf '%s' "${BYDIR[$d]}")
  # At most 20 files per request.
  for ((i = 0; i < ${#files[@]}; i += 20)); do
    upload_batch "$d" "${files[@]:i:20}"
  done
  echo "Uploaded ${#files[@]} file(s) to ${d}."
done
for f in "${DELETE[@]}"; do
  reply="$(api2 Fileman fileop --data-urlencode "op=unlink" --data-urlencode "sourcefiles=$ROOT_ABS/$f" --data-urlencode "doubledecode=0")" \
    || die "Couldn't delete ${f}. .deploy-sha was not changed, so the next run tries again."
  if [ "$(printf '%s' "$reply" | jq -r '.event.result // 0')" != "1" ] || printf '%s' "$reply" | jq -e '.error // empty' >/dev/null; then
    # Already gone is fine.
    printf '%s' "$reply" | jq -r '.error // ""' | grep -qi "no such file\|does not exist\|not exist" \
      || die "Couldn't delete ${f}: $(printf '%s' "$reply" | jq -r '.error // "unknown error"'). .deploy-sha was not changed."
  fi
done
reply="$(uapi Fileman/save_file_content --data-urlencode "dir=$ROOT_ABS" --data-urlencode "file=.deploy-sha" --data-urlencode "content=$NEW_SHA")"
uapi_ok "$reply" || die "Files are uploaded, but .deploy-sha couldn't be saved: $(uapi_errors "$reply"). Run again to finish."
note "Done: ${NEW_SHA:0:7} is live."
