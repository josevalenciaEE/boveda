<?php

namespace App\Console\Commands;

use App\Support\EnvWriter;
use Illuminate\Console\Command;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\info;
use function Laravel\Prompts\note;
use function Laravel\Prompts\text;
use function Laravel\Prompts\warning;

/**
 * Sitios web que pueden incrustar el formulario del buzón de Ventas (variable BUZON_SITIOS).
 * Sin opciones: lista los sitios con su dirección y el código para pegar en WordPress u otro sitio.
 * --agregar: pide clave, nombre y dominios y actualiza el .env. --quitar=clave: lo saca.
 */
class SitiosBuzon extends Command
{
    protected $signature = 'buzon:sitios {--agregar : Agrega o actualiza un sitio} {--quitar= : Quita el sitio con esa clave}
        {--politica= : Dirección de la política de privacidad que enlaza el formulario}
        {--token= : Crea (o renueva) la llave de conexión de ese sitio para formularios propios por webhook (WPForms)}';

    protected $description = 'Lista, agrega o quita los sitios web que pueden mostrar el formulario del buzón de Ventas';

    public function handle(): int
    {
        $sitios = config('buzon.sitios');
        if ($url = $this->option('politica')) {
            if (! filter_var($url, FILTER_VALIDATE_URL) || ! str_starts_with($url, 'https://')) {
                warning('La política debe ser una dirección https:// completa.');

                return self::FAILURE;
            }
            (new EnvWriter(base_path('.env')))->set(['BUZON_POLITICA_URL' => $url]);
            config(['buzon.politica_url' => $url]);
            info('Política de privacidad del formulario guardada.');
        }

        if ($clave = $this->option('token')) {
            if (! isset($sitios[$clave])) {
                warning("No hay un sitio con la clave «{$clave}». Créalo primero con --agregar.");

                return self::FAILURE;
            }
            $tokens = config('buzon.tokens');
            if (isset($tokens[$clave]) && ! confirm("«{$sitios[$clave]['nombre']}» ya tiene una llave. ¿Crear otra? La anterior deja de funcionar de inmediato.", default: false)) {
                return self::SUCCESS;
            }
            $token = 'bvd_'.bin2hex(random_bytes(24));
            $tokens[$clave] = hash('sha256', $token);
            (new EnvWriter(base_path('.env')))->set(['BUZON_TOKENS' => implode(';', array_map(fn ($k, $h) => "{$k}:{$h}", array_keys($tokens), $tokens))]);
            config(['buzon.tokens' => $tokens]);
            info('Llave de conexión creada. Cópiala ahora en el plugin del sitio: no se vuelve a mostrar (solo se guarda su huella).');
            $this->line('  Dirección:  '.rtrim(config('app.url'), '/')."/api/buzon/{$clave}");
            $this->line("  Llave:      {$token}");
            $this->apply();

            return self::SUCCESS;
        }

        if ($this->option('agregar')) {
            $clave = text('Clave del sitio (minúsculas, sin espacios; va en la dirección del formulario)', placeholder: 'fundacion',
                validate: fn ($v) => preg_match('/^[a-z0-9-]{2,30}$/', $v) ? null : 'Solo minúsculas, números y guiones (2 a 30)');
            $nombre = text('Nombre visible (aparece en Ventas y en los avisos)', default: $sitios[$clave]['nombre'] ?? '', required: true,
                validate: fn ($v) => str_contains($v, '|') || str_contains($v, ';') ? 'Sin los caracteres | ni ;' : null);
            $dominios = text('Dominios desde donde se mostrará (con https://, separados por espacio; incluye la versión con www si se usa)',
                default: implode(' ', $sitios[$clave]['dominios'] ?? []), required: true,
                validate: fn ($v) => collect(preg_split('/\s+/', trim($v)))->every(fn ($d) => preg_match('#^https://[a-z0-9.-]+(:\d+)?$#i', $d)) ? null : 'Cada dominio como https://sitio.cl, sin barra final ni rutas');
            $sitios[$clave] = ['nombre' => $nombre, 'dominios' => preg_split('/\s+/', trim($dominios))];
            $this->save($sitios);
            info("Sitio «{$nombre}» guardado.");
        } elseif ($quitar = $this->option('quitar')) {
            if (! isset($sitios[$quitar])) {
                warning("No hay un sitio con la clave «{$quitar}».");

                return self::FAILURE;
            }
            if (! confirm("¿Quitar «{$sitios[$quitar]['nombre']}»? Su formulario dejará de funcionar de inmediato.", default: false)) {
                return self::SUCCESS;
            }
            unset($sitios[$quitar]);
            $this->save($sitios);
            info('Sitio quitado.');
        }

        if (! $sitios) {
            warning('No hay sitios configurados. Agrega uno con: php artisan buzon:sitios --agregar');

            return self::SUCCESS;
        }
        $this->line('Política de privacidad enlazada: '.config('buzon.politica_url'));
        if ($this->option('agregar') || $this->option('quitar') || $this->option('politica')) {
            $this->apply();
        }

        $base = rtrim(config('app.url'), '/');
        foreach ($sitios as $clave => $s) {
            $url = "{$base}/formulario/{$clave}";
            note("{$s['nombre']} ({$clave}) — se puede mostrar en: ".implode(', ', $s['dominios']));
            $this->line("  Dirección: {$url}");
            $this->line('  Formularios propios (WPForms): '.(isset(config('buzon.tokens')[$clave])
                ? "conectados con llave → {$base}/api/buzon/{$clave}"
                : "sin llave (créala con: php artisan buzon:sitios --token={$clave})"));
            $this->line('  Código para pegar (WordPress: bloque o widget "HTML personalizado"):');
            $this->line('  '.$this->snippet($clave, $url, $base));
            $this->newLine();
        }

        return self::SUCCESS;
    }

    /** iframe + ajuste de altura automático (el formulario avisa su altura con postMessage). */
    public static function snippetFor(string $clave, string $url, string $origin): string
    {
        $id = 'buzon-'.$clave;

        return "<iframe id=\"{$id}\" src=\"{$url}\" title=\"Formulario de contacto\" loading=\"lazy\" style=\"width:100%;min-height:760px;border:0\"></iframe>"
            ."<script>addEventListener('message',function(e){if(e.origin==='{$origin}'&&e.data&&e.data.buzonAltura){document.getElementById('{$id}').style.height=(e.data.buzonAltura+20)+'px'}})</script>";
    }

    private function snippet(string $clave, string $url, string $origin): string
    {
        return self::snippetFor($clave, $url, $origin);
    }

    private function save(array $sitios): void
    {
        $value = implode(';', array_map(fn ($k, $s) => $k.'|'.$s['nombre'].'|'.implode(' ', $s['dominios']), array_keys($sitios), $sitios));
        (new EnvWriter(base_path('.env')))->set(['BUZON_SITIOS' => $value]);
        config(['buzon.sitios' => $sitios]);
    }

    /** Aplica el cambio del .env: si la configuración está en caché (producción), la regenera. */
    private function apply(): void
    {
        if (app()->configurationIsCached()) {
            $this->callSilently('config:cache');
            info('Cambio aplicado (se actualizó la caché de configuración).');
        }
    }
}
