# Crea un proyecto Laravel limpio y le aplica la capa de la Bóveda (Windows / PowerShell).
# Uso, desde la carpeta de la capa:
#   powershell -ExecutionPolicy Bypass -File scripts\instalar-local.ps1 ..\misaccesos
param([string]$Destino = "..\boveda-app")

$ErrorActionPreference = "Stop"
$Capa = (Resolve-Path (Join-Path $PSScriptRoot "..")).Path

function Paso($texto) { Write-Host "`n-> $texto" -ForegroundColor Cyan }
function Revisar($que) {
    if ($LASTEXITCODE -ne 0) { Write-Host "`nFallo: $que (código $LASTEXITCODE). Copia lo que aparece arriba y envíalo." -ForegroundColor Red; exit 1 }
}

Paso "Verificando requisitos"
foreach ($cmd in "php", "composer", "node", "npm") {
    if (-not (Get-Command $cmd -ErrorAction SilentlyContinue)) {
        Write-Host "Falta '$cmd'. Instálalo y vuelve a abrir PowerShell (ver README, sección Windows)." -ForegroundColor Red; exit 1
    }
}
php -r "exit(version_compare(PHP_VERSION, '8.3.0', '>=') ? 0 : 1);"
if ($LASTEXITCODE -ne 0) { Write-Host "Se necesita PHP 8.3 o superior. Tienes:" -ForegroundColor Red; php -v; exit 1 }
php -v | Select-Object -First 1

if (Test-Path $Destino) { Write-Host "La carpeta $Destino ya existe. Bórrala o elige otro nombre." -ForegroundColor Red; exit 1 }

Paso "Creando proyecto Laravel en $Destino"
composer create-project laravel/laravel $Destino --no-interaction
Revisar "composer create-project"
$Destino = (Resolve-Path $Destino).Path

Paso "Aplicando la capa de la Bóveda"
robocopy $Capa $Destino /E /NFL /NDL /NJH /NJS /NP /XD .git node_modules | Out-Null
if ($LASTEXITCODE -ge 8) { Write-Host "Fallo al copiar archivos (robocopy $LASTEXITCODE)" -ForegroundColor Red; exit 1 }
Set-Location $Destino

Paso "Dependencias PHP (TOTP, QR, Excel y PDF)"
# Fija la plataforma en PHP 8.3 (la de Hostinger) aunque el computador tenga una versión más nueva
composer config platform.php 8.3.0
Revisar "composer config platform"
composer require pragmarx/google2fa bacon/bacon-qr-code maatwebsite/excel:^4.0 barryvdh/laravel-dompdf:^3.1 --no-interaction
Revisar "composer require"

Paso "Entorno limpio con las variables de la Bóveda"
Copy-Item .env.example .env -Force
php artisan key:generate --force
Revisar "key:generate"
if (Test-Path database\database.sqlite) { Remove-Item database\database.sqlite }
New-Item database\database.sqlite -ItemType File | Out-Null

Paso "Frontend"
npm install
Revisar "npm install"
npm install -D jsdom fake-indexeddb
Revisar "npm install jsdom"
npm install @fontsource/atkinson-hyperlegible-next @fontsource/atkinson-hyperlegible-mono
Revisar "npm install fuentes"
npm install fflate
Revisar "npm install fflate"
npm run build
Revisar "npm run build"

Paso "Tests de cifrado y páginas"
node --test (Get-ChildItem tests/js/*.test.mjs | ForEach-Object FullName)
Revisar "tests JS"

Paso "Tests de Laravel"
php artisan test
Revisar "php artisan test"

Write-Host "`nListo. Ahora configura la empresa y el primer administrador:" -ForegroundColor Green
Write-Host "   cd $Destino"
Write-Host "   php artisan empresa:configurar"
Write-Host "   php artisan serve"
