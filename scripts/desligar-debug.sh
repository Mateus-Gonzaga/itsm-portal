#!/usr/bin/env bash
# Desliga o modo de depuração em produção (APP_DEBUG=false): erros deixam de mostrar código na tela.
# Os detalhes continuam em storage/logs. Não mostra nenhum outro valor do .env.
set -e
cd "$(dirname "$0")/.."
COMPOSE="docker compose -f docker-compose.prod.yml"

(umask 077; cp .env ".env.backup-$(date +%Y%m%d%H%M%S)")
if grep -q "^APP_DEBUG=" .env; then
    sed -i 's/^APP_DEBUG=.*/APP_DEBUG=false/' .env
else
    printf '\nAPP_DEBUG=false\n' >> .env
fi
grep "^APP_DEBUG=" .env

# "up -d" recria os contêineres com o .env novo (restart sozinho manteria o valor antigo).
$COMPOSE up -d app scheduler
$COMPOSE exec -T app php artisan config:cache
$COMPOSE restart app
$COMPOSE restart web scheduler
sleep 3
$COMPOSE exec -T app php artisan config:show app.debug
echo "login: HTTP $(curl -s -o /dev/null -w '%{http_code}' http://localhost:8083/login)"
