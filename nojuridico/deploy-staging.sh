#!/bin/bash
# Deploy Script para NoJuridico (staging)
# VPS: 76.13.175.17 (mesmo servidor da produção, pasta separada)

echo "=== Deploy NoJuridico [STAGING] ==="

# 1. Atualizar código via git
echo ">>> Atualizando código..."
cd /var/www/nojuridico-staging
git pull origin worktree-dashboards-migration

# 2. Backend - Instalar dependências e migrar
echo ">>> Atualizando backend..."
cd /var/www/nojuridico-staging/backend
composer install --no-dev --optimize-autoloader
php artisan migrate --force
# NUNCA rodar config:cache aqui -- ver "Armadilhas conhecidas" em docs/DEPLOY.md:
# com a config cacheada, env() fora de config/*.php para de ler o .env, e
# ONLYOFFICE_JWT_ENABLED=false vira true de novo, quebrando a visualizacao
# de documentos no OnlyOffice pra todo mundo.
php artisan config:clear
php artisan route:cache
php artisan view:cache

# 3. Frontend - build gerado direto no servidor
echo ">>> Atualizando frontend..."
cd /var/www/nojuridico-staging/frontend
npm install
npm run build

# 4. Recarregar serviços -- reload (não restart) porque o php8.2-fpm/nginx
# são compartilhados com a produção no mesmo servidor; reload não derruba
# conexões em andamento nem interrompe o outro ambiente.
echo ">>> Recarregando serviços..."
sudo systemctl reload php8.2-fpm
sudo systemctl reload nginx

echo "=== Deploy [STAGING] Concluído! ==="
