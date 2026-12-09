#!/usr/bin/env bash
# Crea un proyecto Laravel limpio y le aplica la capa de la Bóveda.
# Uso (desde la carpeta de la capa):  bash scripts/instalar-local.sh ../boveda-app
# En Windows: ejecutar desde Git Bash, o seguir los pasos manuales de README.md.
set -euo pipefail

CAPA="$(cd "$(dirname "$0")/.." && pwd)"
DESTINO="${1:-../boveda-app}"

echo "→ Creando proyecto Laravel en $DESTINO"
composer create-project laravel/laravel "$DESTINO" --no-interaction
cd "$DESTINO"

echo "→ Aplicando la capa de la Bóveda"
cp -R "$CAPA"/. .
rm -rf .git 2>/dev/null || true

echo "→ Dependencias PHP (TOTP, QR, Excel y PDF)"
# Fija la plataforma en PHP 8.3 (la de Hostinger) aunque el computador tenga una versión más nueva
composer config platform.php 8.3.0
composer require pragmarx/google2fa bacon/bacon-qr-code maatwebsite/excel:^4.0 barryvdh/laravel-dompdf:^3.1 --no-interaction

echo "→ Entorno limpio con las variables de la Bóveda"
cp .env.example .env
php artisan key:generate --force
rm -f database/database.sqlite && touch database/database.sqlite

echo "→ Frontend"
npm install
npm install -D jsdom fake-indexeddb   # solo para las pruebas de extremo a extremo de las páginas
npm install @fontsource/atkinson-hyperlegible-next @fontsource/atkinson-hyperlegible-mono   # tipografía local
npm install fflate   # lectura de archivos Excel en el navegador
npm run build

echo "→ Tests"
node --test tests/js/*.test.mjs
php artisan test

echo
echo "Listo. Ahora configura la empresa y el primer administrador:"
echo "   cd $DESTINO && php artisan empresa:configurar"
echo "   php artisan serve"
