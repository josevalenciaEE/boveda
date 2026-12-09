#!/usr/bin/env bash
# ─────────────────────────────────────────────────────────────────────────────────────────────────────────────
# Instalador de la Bóveda para un servidor Hostinger (por SSH). No necesita Node ni un computador de desarrollo:
# crea el proyecto Laravel, aplica la Bóveda (con la interfaz ya compilada), instala las dependencias PHP, prepara la
# carpeta pública del dominio y abre el asistente de configuración de la empresa.
#
# Uso (en el servidor, después de descomprimir el paquete en tu carpeta personal):
#     bash ~/boveda-instalador/boveda/scripts/instalar-servidor.sh
#
# Se puede volver a ejecutar si algo falla: no borra nada que ya exista sin preguntar.
# ─────────────────────────────────────────────────────────────────────────────────────────────────────────────
set -euo pipefail

CAPA="$(cd "$(dirname "$0")/.." && pwd)"
B=$'\033[1m'; G=$'\033[32m'; Y=$'\033[33m'; R=$'\033[31m'; N=$'\033[0m'
paso() { printf "\n${B}▶ %s${N}\n" "$1"; }
ok()   { printf "  ${G}✓${N} %s\n" "$1"; }
ojo()  { printf "  ${Y}!${N} %s\n" "$1"; }
falla() { printf "\n${R}✗ %s${N}\n\n" "$1" >&2; exit 1; }
pregunta() { local p="$1" d="${2:-}" r; if [[ -n "$d" ]]; then read -r -p "  $p [$d]: " r; echo "${r:-$d}"; else read -r -p "  $p: " r; echo "$r"; fi; }
sino() { local r; read -r -p "  $1 (s/n): " r; [[ "$r" =~ ^[sSyY] ]]; }

printf "${B}Instalador de la Bóveda · versión %s${N}\n" "$(cat "$CAPA/VERSION" 2>/dev/null || echo '?')"

# ── 1. Comprobaciones ─────────────────────────────────────────────────────────────────────────────────────────
paso "1/7 · Comprobando el servidor"
PHP="php"
version_ok() { "$1" -r 'exit(version_compare(PHP_VERSION, "8.3.0", ">=") ? 0 : 1);' 2>/dev/null; }
if ! version_ok "$PHP"; then
    if [[ -x /opt/alt/php83/usr/bin/php ]] && version_ok /opt/alt/php83/usr/bin/php; then
        PHP=/opt/alt/php83/usr/bin/php
        ojo "El comando 'php' no es 8.3; se usará $PHP"
    else
        falla "Se necesita PHP 8.3 o superior. En hPanel → Avanzado → Configuración de PHP, elige 8.3 (en el dominio principal) y vuelve a ejecutar."
    fi
fi
ok "PHP $("$PHP" -r 'echo PHP_VERSION;') ($PHP)"

COMPOSER="$(command -v composer || true)"
[[ -n "$COMPOSER" ]] || falla "No se encontró Composer. En Hostinger viene instalado; si no, revisa que estés conectado por SSH al plan correcto."
composer_run() { COMPOSER_MEMORY_LIMIT=-1 "$PHP" "$COMPOSER" "$@"; }
ok "Composer $(composer_run --version 2>/dev/null | awk '{print $3}')"

FALTAN=()
for e in bcmath ctype curl dom fileinfo gd intl mbstring openssl pdo_mysql sodium tokenizer xml zip; do
    "$PHP" -m 2>/dev/null | grep -qi "^$e$" || FALTAN+=("$e")
done
if ((${#FALTAN[@]})); then
    falla "Faltan extensiones PHP: ${FALTAN[*]}. Actívalas en hPanel → Avanzado → Configuración de PHP → Extensiones PHP y vuelve a ejecutar."
fi
ok "Extensiones PHP completas"
[[ -f "$CAPA/public/build/manifest.json" ]] || falla "El paquete no trae la interfaz compilada (public/build). Descarga el paquete completo otra vez."
ok "Interfaz compilada incluida"

# ── 2. Rutas ──────────────────────────────────────────────────────────────────────────────────────────────────
paso "2/7 · Dónde se instala"
echo "  El código va FUERA de public_html (nadie puede descargarlo desde internet)."
DEST="$(pregunta 'Carpeta del proyecto' "$HOME/boveda-app")"
DEST="${DEST/#\~/$HOME}"
if [[ -e "$DEST/artisan" ]]; then
    falla "En $DEST ya hay una instalación. Para actualizarla sigue 'Actualizar a una versión nueva' de la guía; para una empresa nueva elige otra carpeta."
fi
if [[ -e "$DEST" && -n "$(ls -A "$DEST" 2>/dev/null)" ]]; then
    falla "La carpeta $DEST existe y no está vacía. Elige otra o vacíala."
fi

DOM="$(pregunta 'Dominio o subdominio de la bóveda, sin https (ej. boveda.empresa.cl)')"
DOM="${DOM#http://}"; DOM="${DOM#https://}"; DOM="${DOM%%/*}"
[[ "$DOM" =~ ^[a-z0-9.-]+\.[a-z]{2,}$ ]] || falla "El dominio '$DOM' no parece válido."

# carpeta pública: dominio propio → ~/domains/DOM/public_html ; subdominio → ~/domains/PADRE/public_html/SUB
SUGERIDA=""
if [[ -d "$HOME/domains/$DOM/public_html" ]]; then
    SUGERIDA="$HOME/domains/$DOM/public_html"
else
    SUB="${DOM%%.*}"; PADRE="${DOM#*.}"
    [[ -d "$HOME/domains/$PADRE/public_html/$SUB" ]] && SUGERIDA="$HOME/domains/$PADRE/public_html/$SUB"
fi
[[ -n "$SUGERIDA" ]] || ojo "No encontré la carpeta pública de $DOM. Revisa en hPanel que el dominio o subdominio exista (paso 2 de la guía)."
PUB="$(pregunta 'Carpeta pública del dominio (donde Hostinger sirve la web)' "$SUGERIDA")"
PUB="${PUB/#\~/$HOME}"
[[ -d "$PUB" ]] || falla "La carpeta pública $PUB no existe. Crea primero el dominio o subdominio en hPanel."
OTROS="$(ls -A "$PUB" | grep -v -E '^(default\.php|\.htaccess|cgi-bin|\.well-known)$' || true)"
if [[ -n "$OTROS" ]]; then
    ojo "La carpeta pública ya tiene archivos:"
    echo "$OTROS" | head -15 | sed 's/^/      /'
    sino "¿Seguro que esta carpeta es SOLO para la bóveda? Se reemplazarán index.php y .htaccess" || falla "Instalación cancelada. Usa un subdominio propio para la bóveda."
fi
ok "Proyecto: $DEST"
ok "Carpeta pública: $PUB"

# ── 3. Proyecto Laravel + Bóveda ──────────────────────────────────────────────────────────────────────────────
paso "3/7 · Creando el proyecto (Laravel 13). Puede tardar 2 a 5 minutos…"
mkdir -p "$(dirname "$DEST")"
composer_run create-project "laravel/laravel:^13.0" "$DEST" --no-interaction --prefer-dist --no-scripts --no-progress
cd "$DEST"
ok "Proyecto Laravel creado"

echo "  Aplicando la Bóveda…"
cp -R "$CAPA"/. .
rm -rf .git node_modules package-lock.json database/database.sqlite 2>/dev/null || true
ok "Bóveda aplicada (incluye la interfaz compilada)"

paso "4/7 · Instalando dependencias PHP (TOTP, QR, Excel y PDF)…"
composer_run config platform.php 8.3.0
composer_run require pragmarx/google2fa bacon/bacon-qr-code "maatwebsite/excel:^4.0" "barryvdh/laravel-dompdf:^3.1" --no-interaction --no-progress --update-with-dependencies
composer_run install --no-dev --optimize-autoloader --no-interaction --no-progress
ok "Dependencias instaladas"

mkdir -p storage/app/private storage/app/public storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
[[ -f .env ]] || cp .env.example .env
"$PHP" artisan key:generate --force >/dev/null
chmod 600 .env
ok "Archivo .env creado con una APP_KEY nueva"

# ── 4. Carpeta pública ────────────────────────────────────────────────────────────────────────────────────────
paso "5/7 · Preparando la carpeta pública"
cp -r public/. "$PUB"/
cp deploy/public_html/index.php "$PUB/index.php"
cp deploy/public_html/.htaccess "$PUB/.htaccess"
sed -i "s#RUTA_PROYECTO#$DEST#" "$PUB/index.php"
sed -i "s/DOMINIO_BOVEDA/$DOM/g" "$PUB/.htaccess"
rm -f "$PUB/default.php" "$PUB/hot"
find "$DEST" -type d -exec chmod 755 {} + ; find "$DEST" -type f -exec chmod 644 {} + ; chmod 600 .env
find "$PUB" -type d -exec chmod 755 {} + ; find "$PUB" -type f -exec chmod 644 {} +
grep -q "$DEST" "$PUB/index.php" || falla "No se pudo escribir la ruta del proyecto en $PUB/index.php"
ok "index.php apunta a $DEST y .htaccess fuerza https://$DOM"

# ── 5. Configuración de la empresa ────────────────────────────────────────────────────────────────────────────
paso "6/7 · Configuración de la empresa"
cat <<TXT
  Ten a mano (guía, paso 7): datos legales de la empresa, nombre y contraseña de la base de datos, y los datos del
  correo de envío. Respuestas clave:
    · Entorno:            Producción (Hostinger)
    · URL completa:       https://$DOM
    · Ruta de public_html: $PUB
    · Motor / Host:       MySQL / localhost (puerto 3306)
  Las contraseñas no se ven al escribirlas: es normal.
TXT
read -r -p "  Presiona Enter para comenzar… " _
"$PHP" artisan empresa:configurar --mostrar-enlace
chmod 600 .env
"$PHP" artisan queue:work --stop-when-empty >/dev/null 2>&1 || ojo "La cola de correos tuvo un problema: revisa 'php artisan queue:failed' después."
"$PHP" artisan config:cache >/dev/null && "$PHP" artisan route:cache >/dev/null && "$PHP" artisan view:cache >/dev/null
ok "Configuración guardada y en caché"

# ── 6. Resumen ────────────────────────────────────────────────────────────────────────────────────────────────
paso "7/7 · Listo. Ahora, en hPanel → Avanzado → Cron Jobs (tipo Personalizado), crea estas tareas:"
PHPBIN="/opt/alt/php83/usr/bin/php"; [[ -x "$PHPBIN" ]] || PHPBIN="$(command -v "$PHP")"
cat <<TXT

  Hora del servidor ahora: $(date -u '+%H:%M') UTC  (horas de la tabla: Chile en horario de verano, UTC−3)

  Minuto  Hora  Comando
  *       *     $PHPBIN $DEST/artisan queue:work --stop-when-empty --max-time=50
  15      6     $PHPBIN $DEST/artisan boveda:podar
  30      10    $PHPBIN $DEST/artisan boveda:resumen-calendario
  */30    *     $PHPBIN $DEST/artisan ventas:seguimientos
  (Mercado Público, solo si se usa: ver la guía, paso 9)

  Siguientes pasos (guía):
    1. Abre https://$DOM y activa la cuenta del administrador con el correo que acaba de llegar (paso 10).
    2. Respalda la APP_KEY FUERA del servidor:  grep APP_KEY $DEST/.env
    3. Verificación de seguridad (paso 11) e invitación de usuarios (paso 12).
    4. Borra el instalador cuando termines:  rm -rf ~/boveda-instalador ~/boveda-instalador-*.zip
TXT
