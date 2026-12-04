#!/usr/bin/env bash
# Liga o WhatsApp (Evolution) na produção sem precisar digitar senhas:
# gera EVOLUTION_API_KEY e WHATSAPP_WEBHOOK_TOKEN aleatórias no .env (só se faltarem)
# e roda o deploy. A chave da Anthropic é colada depois pela tela
# Configurações > Assistente do WhatsApp.
set -e
cd "$(dirname "$0")/.."
[ -f .env ] || { echo "Não achei o .env nesta pasta."; exit 1; }

poe() { # poe NOME VALOR  (acrescenta só se a variável não existir com valor)
    if grep -qE "^$1=.+" .env; then echo "   $1 já existe, mantido."
    else sed -i "/^$1=/d" .env; echo "$1=$2" >> .env; echo "   $1 criado."; fi
}

echo ">> Configurando o WhatsApp no .env..."
if grep -qE "^COMPOSE_PROFILES=" .env; then
    grep -qE "^COMPOSE_PROFILES=.*whatsapp" .env || sed -i 's/^COMPOSE_PROFILES=\(.*\)/COMPOSE_PROFILES=\1,whatsapp/; s/=,whatsapp/=whatsapp/' .env
else
    echo "COMPOSE_PROFILES=whatsapp" >> .env
fi
poe EVOLUTION_API_KEY "$(openssl rand -hex 24)"
poe WHATSAPP_WEBHOOK_TOKEN "$(openssl rand -hex 24)"
poe EVOLUTION_URL "http://evolution:8080"
poe EVOLUTION_INSTANCE "fourline"
poe WHATSAPP_WEBHOOK_BASE "http://web"
sed -i "/^WHATSAPP_CONNECTED=/d" .env; echo "WHATSAPP_CONNECTED=true" >> .env; echo "   WHATSAPP_CONNECTED=true"

bash deploy.sh
echo ""
echo ">> Pronto. No portal: WhatsApp > Conexão (ler o QR) e"
echo "   Configurações > Assistente do WhatsApp (colar a chave da Anthropic)."
