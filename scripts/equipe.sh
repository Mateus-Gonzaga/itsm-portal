#!/usr/bin/env bash
# Números da equipe no WhatsApp. Ex.: bash scripts/equipe.sh 61999990000 joao fourline   (sem argumentos: lista)
cd "$(dirname "$0")/.."
docker compose -f docker-compose.prod.yml exec -T app php artisan whatsapp:equipe "$@"
docker compose -f docker-compose.prod.yml exec -T app php artisan whatsapp:grupos
