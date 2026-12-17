#!/usr/bin/env bash
# Deploy script VitoDeploy (tanpa Docker): dipanggil Vito setelah webhook push GitHub.
# Satu script untuk dua situs: checkout `staging` = server staging, checkout `main` = production.
# Situs masuk mode maintenance sebelum kode baru ditarik dan baru dibuka di baris terakhir: bila satu langkah
# gagal (set -e), situs tetap maintenance, bukan menjalankan kode baru di atas skema lama.
set -euo pipefail

cd "$(dirname "$0")"
BRANCH=$(git rev-parse --abbrev-ref HEAD)

if [ -f vendor/autoload.php ]; then
    php artisan down --retry=60
fi

git pull --ff-only origin "$BRANCH"

composer install --no-interaction --prefer-dist --optimize-autoloader --no-dev
npm ci --no-audit --no-fund
npm run build

php artisan migrate --force --no-interaction
php artisan optimize
php artisan permissions:sync-super-role --no-interaction
php artisan horizon:terminate
php artisan up
