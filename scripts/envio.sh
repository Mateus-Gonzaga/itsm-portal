#!/usr/bin/env bash
# Mostra o envio programado de arte (Configurações > WhatsApp: equipe e grupos): hora, arquivo, grupos e o que já foi. Não envia nada.
cd "$(dirname "$0")/.."
docker compose -f docker-compose.prod.yml exec -T app php artisan whatsapp:envio --simular "$@"
