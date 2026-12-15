#!/usr/bin/env bash
# Corrige os fabricantes no GLPI (INLTEBRASS/INLTELBRASS → INTELBRAS; RACK-CX-ADAL sem fabricante).
cd "$(dirname "$0")/.."
docker compose -f docker-compose.prod.yml exec -T app php artisan glpi:corrigir-fabricantes "$@"
