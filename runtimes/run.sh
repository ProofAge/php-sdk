#!/usr/bin/env bash
# Runs runtimes/smoke.php against the packed SDK on each target, the way a customer project
# installs it, with runtimes/stand-in.mjs re-checking every signature with its own code.
#
#   runtimes/run.sh php81 php85 alpine i386 bref no-curl   (any subset; composer, node and docker are needed)
#
# php81, php85  the official php:<version>-cli-alpine images (the floor and the newest PHP)
# alpine        alpine:3.22 + php84 + php84-curl only: no ext-ctype, the way a minimal image ships PHP
# i386          php:8.3-cli-alpine under --platform linux/386: 32-bit integers (QEMU on an amd64 host)
# bref          bref/php-84, as on AWS Lambda: a read-only file system with only /tmp writable
# no-curl       PHP with curl_exec disabled: a clear configuration error, and Psr18HttpClient instead
# native        the php on PATH, no Docker: what CI runs on windows-latest (HTTPS to the real API included)
#
# Environment: BASE_HOST (default 127.0.0.1 on Linux, host.docker.internal on macOS).
set -euo pipefail

runtimes="$(cd "$(dirname "$0")" && pwd)"
root="$(dirname "$runtimes")"
work="$(mktemp -d)"
pids=()
cleanup() {
  for pid in "${pids[@]:-}"; do kill "$pid" 2>/dev/null || true; done
  # vendor/ is written by composer inside the project dir; it is ours to remove.
  rm -rf "$work"
}
trap cleanup EXIT

if [[ "$(uname -s)" == "Linux" || " $* " == *" native "* ]]; then
  net=(--network host)
  host="${BASE_HOST:-127.0.0.1}"
  listen=127.0.0.1
else
  net=()
  host="${BASE_HOST:-host.docker.internal}"
  listen=0.0.0.0
fi

# The dist: what `composer archive` ships (honours .gitattributes), unpacked as a path repository.
# A tar, not a zip: bsdtar and GNU tar both read it, and Git Bash on Windows has no unzip.
(cd "$root" && composer archive --format=tar --dir="$work" --file=dist --no-interaction >/dev/null)
mkdir "$work/pkg"
tar -xf "$work/dist.tar" -C "$work/pkg"

# Composer on Windows reads the repository path from the JSON, so it must be a path it understands.
pkg="$work/pkg"
if command -v cygpath >/dev/null 2>&1; then pkg="$(cygpath -m "$pkg")"; fi

install_project() { # <name> [extra require, e.g. '"guzzlehttp/guzzle": "^7.0"']: a fresh project that requires the dist
  local dir="$work/$1" extra="${2:+, $2}"
  mkdir "$dir"
  cp "$runtimes/smoke.php" "$dir/smoke.php"
  cat >"$dir/composer.json" <<JSON
{
  "name": "acme/runtime-smoke",
  "require": { "proofage/php-sdk": "*"$extra },
  "repositories": [
    { "type": "path", "url": "$pkg", "options": { "symlink": false, "versions": { "proofage/php-sdk": "999.0.0" } } }
  ],
  "minimum-stability": "stable",
  "config": { "allow-plugins": false }
}
JSON
  (cd "$dir" && composer update --no-interaction --no-progress --ignore-platform-reqs --quiet)
}

STAND_IN_HOST="$listen" node "$runtimes/stand-in.mjs" >"$work/stand-in.log" 2>&1 &
pids+=($!)
for _ in $(seq 1 50); do grep -q '^listening' "$work/stand-in.log" && break; sleep 0.1; done
base="http://$host:$(awk '/^listening/ {print $2}' "$work/stand-in.log" | tail -n 1)"

report() { node "$runtimes/check-report.mjs" "$1" "$2"; }

for target in "$@"; do
  echo "── $target"
  case "$target" in
    php81 | php85)
      version="${target#php}"; image="php:${version:0:1}.${version:1}-cli-alpine"
      install_project "$target"
      docker run --rm "${net[@]}" -v "$work/$target:/app:ro" -w /app "$image" \
        php smoke.php "$base" --tls | report "$target" "PHP ${version:0:1}.${version:1}."
      ;;
    alpine)
      install_project alpine
      docker run --rm "${net[@]}" -v "$work/alpine:/app:ro" -w /app alpine:3.22 \
        sh -c 'apk add --no-cache -q php84 php84-curl ca-certificates >/dev/null && ! php84 -m | grep -qi ctype && php84 smoke.php "$0" --tls' "$base" | report alpine "PHP 8.4."
      ;;
    i386)
      install_project i386
      docker run --rm --platform linux/386 "${net[@]}" -v "$work/i386:/app:ro" -w /app php:8.3-cli-alpine \
        php smoke.php "$base" --tls | report i386 "32-bit"
      ;;
    bref)
      install_project bref
      docker run --rm --read-only --tmpfs /tmp --entrypoint /opt/bin/php "${net[@]}" -v "$work/bref:/app:ro" -w /app bref/php-84 \
        smoke.php "$base" | report bref "PHP 8.4."
      ;;
    no-curl)
      install_project no-curl '"guzzlehttp/guzzle": "^7.0"'
      docker run --rm "${net[@]}" -v "$work/no-curl:/app:ro" -w /app php:8.4-cli-alpine \
        php -d disable_functions=curl_exec smoke.php "$base" --no-curl | report no-curl "PHP 8.4."
      ;;
    native)
      install_project native
      (cd "$work/native" && php ${PHP_FLAGS:-} smoke.php "$base" --tls) | report native "PHP "
      ;;
    *) echo "unknown target $target" >&2; exit 2 ;;
  esac
done
