#!/usr/bin/env bash
# Diagnóstico do WhatsApp. Com --recuperar, traz as mensagens de grupo das últimas 24 h que o portal não gravou.
cd "$(dirname "$0")/.."
docker compose -f docker-compose.prod.yml exec -T app php artisan whatsapp:diagnostico "$@"
