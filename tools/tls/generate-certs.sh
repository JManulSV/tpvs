#!/bin/sh
# Creates the internal CA (only the first time) and issues the HTTPS certificate
# for the production PC. Run it on the production PC.
#
#   tools/tls/generate-certs.sh [IPv4]
#
# The IP is the first argument, or TPVS_HOST from the root .env when no argument is given.
# Everything is written to tls/, which is ignored by git:
#   tls/ca/tpvs-ca.key  CA private key. Keep it off the server after the first setup.
#   tls/ca/tpvs-ca.crt  CA certificate. Install it on every office computer. Never changes once created.
#   tls/server.key      HTTPS private key, mounted read-only into tpvs-web.
#   tls/server.crt      HTTPS certificate for the IP. Re-issued on every run.
set -eu

ROOT=$(cd "$(dirname "$0")/../.." && pwd)
TLS_DIR="$ROOT/tls"
CA_DIR="$TLS_DIR/ca"
CA_KEY="$CA_DIR/tpvs-ca.key"
CA_CRT="$CA_DIR/tpvs-ca.crt"
SERVER_KEY="$TLS_DIR/server.key"
SERVER_CRT="$TLS_DIR/server.crt"
CSR="$TLS_DIR/.server.csr"
EXT="$TLS_DIR/.server.ext"

die() {
    echo "error: $*" >&2
    exit 1
}

is_ipv4() {
    printf '%s\n' "$1" | awk -F. '
        NF == 4 {
            for (i = 1; i <= 4; i++) {
                if ($i !~ /^[0-9]+$/ || $i > 255) exit 1
            }
            ok = 1
        }
        END { exit !ok }
    '
}

HOST=${1:-}
if [ -z "$HOST" ] && [ -f "$ROOT/.env" ]; then
    HOST=$(sed -n 's/^TPVS_HOST=//p' "$ROOT/.env" | tail -n 1 | tr -d '"\015')
fi
[ -n "$HOST" ] || die "TPVS_HOST is not set in .env and no IP was given (usage: $0 [IPv4])"
is_ipv4 "$HOST" || die "'$HOST' is not an IPv4 address"
command -v openssl >/dev/null 2>&1 || die "openssl is not installed"

mkdir -p "$CA_DIR"
umask 077
trap 'rm -f "$CSR" "$EXT"' EXIT

if [ -f "$CA_KEY" ] && [ -f "$CA_CRT" ]; then
    echo "Reusing the existing CA in tls/ca/ (it is not regenerated)."
elif [ -e "$CA_KEY" ] || [ -e "$CA_CRT" ]; then
    die "only one of tls/ca/tpvs-ca.key and tls/ca/tpvs-ca.crt exists. Restore the missing file, or remove both to create a new CA."
else
    echo "Creating the internal CA (valid 10 years)..."
    openssl req -x509 -new -nodes -newkey rsa:2048 -sha256 -days 3650 \
        -keyout "$CA_KEY" -out "$CA_CRT" \
        -subj "/CN=TPVS Internal CA" \
        -addext "basicConstraints=critical,CA:TRUE,pathlen:0" \
        -addext "keyUsage=critical,keyCertSign,cRLSign"
fi

echo "Issuing the HTTPS certificate for $HOST (valid 825 days)..."
openssl req -new -nodes -newkey rsa:2048 \
    -keyout "$SERVER_KEY" -out "$CSR" \
    -subj "/CN=$HOST"
printf 'subjectAltName=IP:%s\nbasicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\n' "$HOST" > "$EXT"
openssl x509 -req -in "$CSR" \
    -CA "$CA_CRT" -CAkey "$CA_KEY" -CAcreateserial \
    -out "$SERVER_CRT" -days 825 -sha256 -extfile "$EXT"

chmod 600 "$CA_KEY" "$SERVER_KEY"
chmod 644 "$CA_CRT" "$SERVER_CRT"

echo ""
echo "CA SHA-256 fingerprint: $(openssl x509 -in "$CA_CRT" -noout -fingerprint -sha256 | cut -d= -f2)"
echo "Server certificate for $HOST expires: $(openssl x509 -in "$SERVER_CRT" -noout -enddate | cut -d= -f2)"
echo "Install tls/ca/tpvs-ca.crt on each office computer that opens TPVS."
