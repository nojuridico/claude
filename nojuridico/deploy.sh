#!/bin/bash
# Deploy Script para NoJuridico (produção)
# VPS: 76.13.175.17

echo "=== Deploy NoJuridico ==="

# 1. Atualizar código via git
echo ">>> Atualizando código..."
cd /var/www/nojuridico
git pull origin main

# 2. Backend - Instalar dependências e migrar
echo ">>> Atualizando backend..."
cd /var/www/nojuridico/backend
composer install --no-dev --optimize-autoloader
php artisan migrate --force
# NUNCA rodar config:cache aqui -- ver "Armadilhas conhecidas" em docs/DEPLOY.md:
# com a config cacheada, env() fora de config/*.php para de ler o .env, e
# ONLYOFFICE_JWT_ENABLED=false vira true de novo, quebrando a visualizacao
# de documentos no OnlyOffice pra todo mundo.
php artisan config:clear
php artisan route:cache
php artisan view:cache

# 3. Frontend - build gerado direto no servidor (frontend/dist não é commitado, está no .gitignore)
echo ">>> Atualizando frontend..."
cd /var/www/nojuridico/frontend
npm install
npm run build

# 4. Reiniciar serviços
echo ">>> Reiniciando serviços..."
sudo systemctl restart php8.2-fpm
sudo systemctl reload nginx

echo "=== Deploy Concluído! ==="
