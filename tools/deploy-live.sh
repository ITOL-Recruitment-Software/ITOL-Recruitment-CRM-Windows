#!/usr/bin/env bash
# Deploy the CRM (PHP) to the live cPanel server over FTP.
#
# Uploads only what changed since the commit that is live now (kept on the
# server in .deploy-sha), and deletes files that were deleted in git. Run by
# .github/workflows/deploy-live.yml; see docs/deployment.md.
#
# Never touches the server-only files: config/.env, config/data/settings.local.json,
# actions/uploads/ (candidate files), error_log files. Only files tracked in
# git, and not in EXCLUDE, are ever uploaded or deleted.
#
# Environment:
#   FTP_SERVER        host name, e.g. ftp.example.com (required)
#   FTP_USERNAME      FTP account (required)
#   LFTP_PASSWORD     FTP password (required; read by lftp --env-password, never on the command line)
#   FTP_REMOTE_DIR    the CRM's folder on the server as the FTP account sees it (default /)
#   FTP_PROTOCOL      ftps (default: explicit FTP over TLS, as cPanel offers) or ftp (only if the host has no TLS)
#   FTP_SSL_VERIFY    yes (default) or no: check the server's TLS certificate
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
  'config/.env' 'config/.env.*' 'config/data/settings.json' 'config/data/settings.local.json'
  'actions/uploads/*'
)
# Allowed even though a pattern above matches: the uploads folder's protection rules.
ALWAYS=('actions/uploads/.htaccess')

die() { echo "::error::$*" >&2; exit 1; }
note() { echo "$*"; [ -n "${PLAN_FILE:-}" ] && echo "$*" >> "$PLAN_FILE"; return 0; }

: "${FTP_SERVER:?FTP_SERVER is not set}"

# FTP_SERVER must be a host name (optionally :port). Accept the usual ways it
# gets pasted (with ftp://, a folder, spaces or a new line) and say what was
# fixed, without printing the value. SFTP (ssh) is a different protocol.
case "$FTP_SERVER" in
  [Ss][Ff][Tt][Pp]://*) die "FTP_SERVER starts with sftp://. This deploy uses FTP (port 21), not SFTP: put only the FTP host name, for example ftp.example.com." ;;
esac
server="$(printf '%s' "$FTP_SERVER" | tr -d '[:space:]')"
[ "$server" != "$FTP_SERVER" ] && echo "Note: FTP_SERVER had spaces or a new line; they were removed."
case "$server" in *://*) server="${server#*://}"; echo "Note: FTP_SERVER had ftp:// (or similar) in front; only the host name is used." ;; esac
case "$server" in *@*) server="${server##*@}"; echo "Note: FTP_SERVER had a user name in it (user@host); only the host name is used. The user name comes from FTP_USERNAME." ;; esac
case "$server" in */*) server="${server%%/*}"; echo "Note: FTP_SERVER had a folder after the host name; it was dropped. Put the folder in the FTP_REMOTE_DIR variable if it is needed." ;; esac
FTP_SERVER="$server"
[ -n "$FTP_SERVER" ] || die "FTP_SERVER is empty once spaces and ftp:// are removed. Set it to the FTP host name, for example ftp.example.com."
host="${FTP_SERVER%:*}"
if ! getent hosts "$host" >/dev/null 2>&1; then
  die "The host name in FTP_SERVER can't be found on the internet (DNS lookup failed), so nothing was tried. Use the exact FTP host from cPanel → FTP Accounts → Configure FTP Client (FTP Server), for example ftp.example.com or the server's own name. Nothing was changed."
fi
: "${FTP_USERNAME:?FTP_USERNAME is not set}"
: "${LFTP_PASSWORD:?FTP password is not set}"
REMOTE_DIR="${FTP_REMOTE_DIR:-/}"
PROTOCOL="${FTP_PROTOCOL:-ftps}"
NEW_SHA="$(git rev-parse "${NEW_SHA:-HEAD}")"
[ -n "${PLAN_FILE:-}" ] && : > "$PLAN_FILE"

case "$PROTOCOL" in
  ftps) TLS="set ftp:ssl-force true; set ftp:ssl-protect-data true;" ;;
  ftp)  TLS="set ftp:ssl-allow false;" ;;
  *)    die "FTP_PROTOCOL must be ftps or ftp" ;;
esac
VERIFY="yes"; [ "${FTP_SSL_VERIFY:-yes}" = "no" ] && VERIFY="no"
# Fail in seconds, not minutes: a timeout here is almost never cured by waiting.
LFTP_SETTINGS="set cmd:fail-exit yes; set net:max-retries 2; set net:timeout 10; set net:reconnect-interval-base 2; set net:reconnect-interval-max 3; set ftp:passive-mode true; ${TLS} set ssl:verify-certificate ${VERIFY};"
# Used when the server sends a wrong address for the data connection (common
# behind NAT or a firewall): connect data to the same address as the sign-in.
PASV_FIX="set ftp:ignore-pasv-address true; set ftp:prefer-epsv false;"

ftp_run() { # $1 = lftp commands
  # Explicit TLS (AUTH TLS on port 21, what cPanel offers): an ftp:// address
  # with ftp:ssl-force on. lftp's ftps:// would be implicit TLS on port 990.
  lftp --env-password -u "$FTP_USERNAME" -e "${LFTP_SETTINGS} $1; bye" "ftp://$FTP_SERVER" < /dev/null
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
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
# Sign in and open the folder first, so a wrong password or folder is reported
# as that. Each try is capped at 30 seconds and logs the conversation with the
# server (-d), so a failure can be explained without connecting again.
connect_try() {
  timeout 30 lftp --env-password -u "$FTP_USERNAME" -d \
    -e "${LFTP_SETTINGS} cd $(quote "$REMOTE_DIR"); cls -1 > /dev/null; bye" "ftp://$FTP_SERVER" \
    </dev/null >"$TMP/connect.log" 2>&1
}
connect_ok=no
if connect_try; then
  connect_ok=yes
elif grep -q '<--- 230' "$TMP/connect.log" && ! grep -qi "certificate\|Access failed\|No such file" "$TMP/connect.log"; then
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
  { grep -E -- '--->|<---|Connecting|timed out|refused|reset' "$TMP/connect.log" || true; } \
    | sed -E 's/(---> PASS ).*/\1(hidden)/' | tail -n 15 | sed 's/^/  /' >&2
  if grep -q '<--- 230' "$TMP/connect.log" && ! grep -qi "certificate\|Access failed\|No such file" "$TMP/connect.log"; then
    die "Signing in works, but the FTP data connection (used to list and upload files) can't be opened: it timed out or was refused. The hosting firewall probably blocks FTP passive ports for GitHub's servers. Ask the host to allow passive FTP (the port range in their Pure-FTPd/ProFTPD settings) from any address, or for GitHub Actions. Nothing was changed."
  fi
  if grep -qi "certificate" "$TMP/connect.log" && command -v openssl >/dev/null; then
    # Show who the certificate was issued to, so FTP_SERVER can be set to that name.
    port="21"; [[ "$FTP_SERVER" == *:* ]] && port="${FTP_SERVER##*:}"
    cert="$(timeout 20 openssl s_client -starttls ftp -connect "${host}:${port}" -servername "$host" </dev/null 2>/dev/null \
      | openssl x509 -noout -subject -ext subjectAltName 2>/dev/null || true)"
    names="$( { printf '%s\n' "$cert" | sed -n 's/.*CN *= *\([^,/]*\).*/\1/p'; printf '%s\n' "$cert" | { grep -o 'DNS:[^,[:space:]]*' || true; } | sed 's/^DNS://'; } | sort -u | tr '\n' ' ')"
    if [ -n "${names// /}" ]; then
      note "The server's certificate is issued to: ${names}"
      die "The certificate doesn't match the name in FTP_SERVER. Set the FTP_SERVER secret to one of these names: ${names}(a name starting with * means any name in that place). Nothing was changed."
    fi
  fi
  die "Could not sign in to ${FTP_SERVER} as ${FTP_USERNAME}, or open the folder ${REMOTE_DIR}. Check the FTP secrets (and FTP_PROTOCOL / FTP_SSL_VERIFY). Nothing was changed."
fi
OLD_SHA=""
if ftp_run "cd $(quote "$REMOTE_DIR"); get -O $(quote "$TMP") .deploy-sha" >/dev/null 2>&1 && [ -s "$TMP/.deploy-sha" ]; then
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

ftp_run "source $(quote "$TMP/script.lftp")"
note "Done: ${NEW_SHA:0:7} is live."
