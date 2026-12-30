#!/usr/bin/env bash
# Run only on an isolated MariaDB lab instance. Each invocation creates a fresh schema and private site.
set -euo pipefail
umask 077
if [[ $# -ne 1 || "$1" != /* || ! -d "$1/install/sql" || ! -f "$1/config-sample.php" ||
      -e "$1/config.php" || -e "$1/modules/Oppricing" || -L "$1/data" ]]; then
    echo 'Supply the absolute path of a pristine upstream release with install/sql.' >&2
    exit 2
fi
if [[ "${OPPRICING_DISPOSABLE:-}" != yes || ! -S "${MYSQL_UNIX_PORT:-}" || ! "${OPPRICING_TEST_USER:-}" =~ ^[A-Za-z0-9_.-]+$ ]]; then
    echo 'A dedicated disposable database socket and test user are required.' >&2
    exit 2
fi
root="$(cd "$(dirname "$0")/.." && pwd -P)"
php_bin="$(command -v "${PHP_CLI:-php}")"
version="$("$php_bin" -r 'echo json_decode(file_get_contents($argv[1]), true, 16, JSON_THROW_ON_ERROR)["version"];' "$root/modules/Oppricing/manifest.json")"
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]
archive="$root/dist/Oppricing-$version.zip"
if [[ ! -f "$archive" || ! -f "$root/dist/SHA256SUMS" ]]; then
    echo 'Build the verified module ZIP first.' >&2
    exit 2
fi
(cd "$root/dist" && sha256sum -c SHA256SUMS)
lab="$(mktemp -d)"
mkdir "$lab/site"
rsync -a --exclude=/install --exclude=/config.php "$1/" "$lab/site/"
cd "$lab/site"
find . -type f -print0 | sort -z | xargs -0 sha256sum > "$lab/core.sha256"
unzip -qn "$archive"
test -f modules/Oppricing/manifest.json
export OPPRICING_TEST_DB
OPPRICING_TEST_DB="oppricing_test_$("$php_bin" -r 'echo bin2hex(random_bytes(8));')"
sql=(mariadb --no-defaults --protocol=SOCKET --socket="$MYSQL_UNIX_PORT" --user="$OPPRICING_TEST_USER")
"${sql[@]}" -e "CREATE DATABASE $OPPRICING_TEST_DB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
for seed in structure content; do
    "${sql[@]}" "$OPPRICING_TEST_DB" < "$1/install/sql/$seed.sql"
done
run=("$php_bin" -d "pdo_mysql.default_socket=$MYSQL_UNIX_PORT" -d zend.exception_ignore_args=1)
"${run[@]}" "$root/tests/prepare.php"
"${run[@]}" "$root/tests/integration.php" | tee "$lab/checks.log"
grep -q '^PASS ' "$lab/checks.log"
sha256sum --quiet -c "$lab/core.sha256"
printf 'PASS verified %s original release files. Disposable site %s and database %s retained.\n' \
    "$(wc -l < "$lab/core.sha256")" "$lab/site" "$OPPRICING_TEST_DB"
