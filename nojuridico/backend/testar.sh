#!/usr/bin/env bash
# Roda a suite de testes.
#
# Prefere o MySQL local em Docker (ver docs/superpowers/TESTING.md). Se o
# daemon do Docker nao estiver de pe, cai na sandbox isolada do VPS, que tem
# banco e usuario proprios e nenhum alcance sobre producao ou staging.
#
# Uso:  ./testar.sh                          # suite inteira
#       ./testar.sh tests/Feature/Financeiro # um diretorio ou arquivo
set -euo pipefail

cd "$(dirname "$0")"

if docker exec nojuridico-test-mysql mysqladmin ping -uroot -proot --silent >/dev/null 2>&1; then
    exec ./vendor/bin/phpunit "$@"
fi

echo ">>> Docker indisponivel — usando a sandbox do VPS (docs/superpowers/TESTING.md)"

# A sandbox e UMA por VPS: rsync --delete do working tree + phpunit num unico
# diretorio. Duas rodadas concorrentes se pisam (o rsync de uma troca o codigo
# que a outra esta testando). Serializa com um lock local — mkdir e atomico e
# existe no macOS, ao contrario de flock. Quem chegar segundo espera, nao quebra.
LOCK=/tmp/nojuridico-testar.lock
adquirir_lock() {
    until mkdir "$LOCK" 2>/dev/null; do
        # Lock orfao: o dono morreu sem rodar o trap (SIGKILL, terminal fechado).
        # O PID fica gravado dentro do lock; se ele nao existe mais, o lock e lixo.
        DONO=$(cat "$LOCK/pid" 2>/dev/null || true)
        if [ -n "$DONO" ] && ! kill -0 "$DONO" 2>/dev/null; then
            echo ">>> lock orfao (pid $DONO morreu) — removendo"
            rm -rf "$LOCK"
            continue
        fi
        # Lock sem pid: criado por versao antiga deste script. Se ninguem esta
        # de fato usando a sandbox (nenhum rsync/ssh nosso vivo) por 60s, e lixo.
        if [ -z "$DONO" ]; then
            SEM_PID=$(( ${SEM_PID:-0} + 5 ))
            if [ "$SEM_PID" -ge 60 ] && ! pgrep -f "rsync.*nojuridico-testes" >/dev/null && ! pgrep -f "ssh.*76.13.175.17" >/dev/null; then
                echo ">>> lock sem dono ha ${SEM_PID}s e sandbox ociosa — removendo"
                rm -rf "$LOCK"
                continue
            fi
        fi
        if [ -z "${AVISADO:-}" ]; then echo ">>> outra rodada esta usando a sandbox — aguardando a vez..."; AVISADO=1; fi
        sleep 5
    done
    echo $$ > "$LOCK/pid"
}
adquirir_lock
trap 'rm -rf "$LOCK" 2>/dev/null' EXIT INT TERM

VPS=root@76.13.175.17
SENHA='#p9Vg(g,awVs8Dzv'

sshpass -p "$SENHA" rsync -az --delete \
    --exclude vendor/ --exclude node_modules/ --exclude .env --exclude phpunit.ci.xml \
    --exclude 'storage/framework/cache/*' --exclude 'storage/framework/views/*' \
    --exclude 'storage/logs/*' --exclude 'bootstrap/cache/*' \
    -e 'ssh -o StrictHostKeyChecking=no' ./ "$VPS:/root/nojuridico-testes/"

sshpass -p "$SENHA" ssh -o StrictHostKeyChecking=no "$VPS" \
    "cd /root/nojuridico-testes && ./vendor/bin/phpunit -c phpunit.ci.xml $*"
