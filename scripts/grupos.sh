#!/usr/bin/env bash
# Grupos do WhatsApp ainda não cadastrados. Com --ativar, ativa todos como grupo de cliente.
cd "$(dirname "$0")/.."
docker compose -f docker-compose.prod.yml exec -T app php artisan whatsapp:grupos "$@"
