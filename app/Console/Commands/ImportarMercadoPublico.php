<?php

namespace App\Console\Commands;

use App\Services\MercadoPublico\MercadoPublicoService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Importa licitaciones ya sincronizadas en otra instalación (p. ej. DidaxiaHub) sin gastar cuota de la API.
 *
 * Los datos se cargan primero en tablas temporales con prefijo (por defecto imp_chilecompra_*), con el mismo
 * formato de database/schema.sql. Este comando las copia a las tablas reales:
 *  - salta las licitaciones cuyo código ya existe (se queda con lo que la bóveda ya sincronizó);
 *  - asigna ids nuevos y reasocia los ítems a ellos;
 *  - convierte las fechas de hora de Chile (como las entrega la API) a UTC, que es como guarda la bóveda;
 *  - recalcula tipo_comprador y proveedor_rut_normalizado (en el original no se guardaban por $fillable).
 * No toca usuarios, alertas ni ningún otro dato. Se puede volver a ejecutar: lo ya importado se salta.
 */
class ImportarMercadoPublico extends Command
{
    protected $signature = 'mercado:importar
        {--prefijo=imp_ : Prefijo de las tablas temporales}
        {--lote=500 : Licitaciones por lote}
        {--borrar-temporales : Elimina las tablas temporales al terminar}';

    protected $description = 'Copia licitaciones de tablas temporales (exportadas de otra instalación) a Mercado Público';

    public function handle(): int
    {
        $p = (string) $this->option('prefijo');
        $tLic = $p.'chilecompra_licitaciones';
        $tItem = $p.'chilecompra_licitacion_items';
        $tCob = $p.'chilecompra_cobertura_diaria';

        foreach ([$tLic, $tItem] as $t) {
            if (! Schema::hasTable($t)) {
                $this->error("No existe la tabla temporal {$t}. Primero carga el respaldo con los nombres renombrados (ver instrucciones).");

                return self::FAILURE;
            }
        }

        $zona = config('mercado_publico.zona_horaria');
        $utc = fn ($v) => $v ? Carbon::parse($v, $zona)->utc()->format('Y-m-d H:i:s') : null;
        $ahora = now()->format('Y-m-d H:i:s');
        $lote = max(50, (int) $this->option('lote'));

        $total = DB::table($tLic)->count();
        $this->info("Licitaciones en las tablas temporales: {$total}");
        $bar = $this->output->createProgressBar($total);

        $nuevas = 0;
        $saltadas = 0;
        $items = 0;

        DB::table($tLic)->orderBy('id')->chunkById($lote, function ($filas) use (&$nuevas, &$saltadas, &$items, $tItem, $utc, $ahora, $bar) {
            $existentes = DB::table('chilecompra_licitaciones')
                ->whereIn('codigo_externo', $filas->pluck('codigo_externo'))
                ->pluck('codigo_externo')->flip();

            DB::transaction(function () use ($filas, $existentes, &$nuevas, &$saltadas, &$items, $tItem, $utc, $ahora) {
                $nuevasFilas = [];
                $codigoDeId = []; // id original => código
                foreach ($filas as $f) {
                    if ($existentes->has($f->codigo_externo)) {
                        $saltadas++;
                        continue;
                    }
                    $codigoDeId[$f->id] = $f->codigo_externo;
                    $nuevasFilas[] = [
                        'codigo_externo' => $f->codigo_externo,
                        'nombre' => $f->nombre,
                        'descripcion' => $f->descripcion,
                        'codigo_estado' => $f->codigo_estado,
                        'estado' => $f->estado,
                        'tipo' => $f->tipo,
                        'organismo_codigo' => $f->organismo_codigo,
                        'organismo_nombre' => $f->organismo_nombre,
                        'tipo_comprador' => $f->tipo_comprador ?: MercadoPublicoService::clasificarTipoComprador($f->organismo_nombre),
                        'region' => $f->region !== null ? trim($f->region) : null,
                        'comuna' => $f->comuna !== null ? trim($f->comuna) : null,
                        'moneda' => $f->moneda,
                        'monto_estimado' => $f->monto_estimado,
                        'fecha_publicacion' => $utc($f->fecha_publicacion),
                        'fecha_cierre' => $utc($f->fecha_cierre),
                        'fecha_adjudicacion' => $utc($f->fecha_adjudicacion),
                        'fecha_sincronizada' => substr((string) $f->fecha_sincronizada, 0, 10),
                        'created_at' => $f->created_at ?? $ahora,
                        'updated_at' => $ahora,
                    ];
                }
                if ($nuevasFilas) {
                    DB::table('chilecompra_licitaciones')->insert($nuevasFilas);
                    $nuevas += count($nuevasFilas);
                }
                // id original => id nuevo (por el código, que es único)
                $idNuevo = DB::table('chilecompra_licitaciones')->whereIn('codigo_externo', array_values($codigoDeId))->pluck('id', 'codigo_externo');
                $mapa = [];
                foreach ($codigoDeId as $idOriginal => $codigo) {
                    $mapa[$idOriginal] = $idNuevo[$codigo];
                }

                if (! $mapa) {
                    return;
                }
                $filasItems = [];
                foreach (DB::table($tItem)->whereIn('licitacion_id', array_keys($mapa))->orderBy('id')->get() as $i) {
                    $filasItems[] = [
                        'licitacion_id' => $mapa[$i->licitacion_id],
                        'correlativo' => $i->correlativo,
                        'codigo_producto' => $i->codigo_producto,
                        'codigo_categoria' => $i->codigo_categoria,
                        'categoria' => $i->categoria,
                        'nombre_producto' => $i->nombre_producto,
                        'descripcion' => $i->descripcion,
                        'unidad_medida' => $i->unidad_medida,
                        'cantidad' => $i->cantidad,
                        'proveedor_rut' => $i->proveedor_rut,
                        'proveedor_rut_normalizado' => $i->proveedor_rut_normalizado ?: MercadoPublicoService::normalizarRut($i->proveedor_rut),
                        'proveedor_nombre' => $i->proveedor_nombre,
                        'cantidad_adjudicada' => $i->cantidad_adjudicada,
                        'monto_unitario' => $i->monto_unitario,
                        'created_at' => $i->created_at ?? $ahora,
                        'updated_at' => $ahora,
                    ];
                }
                foreach (array_chunk($filasItems, 500) as $parte) {
                    DB::table('chilecompra_licitacion_items')->insert($parte);
                }
                $items += count($filasItems);
            });
            $bar->advance($filas->count());
        });
        $bar->finish();
        $this->newLine();

        // Cobertura: días completos de la otra instalación (salvo hoy, que se completa con la sincronización propia)
        $dias = 0;
        if (Schema::hasTable($tCob)) {
            $hoy = now($zona)->format('Y-m-d');
            $tenemos = DB::table('chilecompra_cobertura_diaria')->pluck('fecha')->map(fn ($f) => substr((string) $f, 0, 10))->flip();
            foreach (DB::table($tCob)->orderBy('fecha')->get() as $c) {
                $fecha = substr((string) $c->fecha, 0, 10);
                if ($fecha >= $hoy || $tenemos->has($fecha)) {
                    continue;
                }
                DB::table('chilecompra_cobertura_diaria')->insert([
                    'fecha' => $fecha, 'cantidad_licitaciones' => $c->cantidad_licitaciones,
                    'sincronizado_at' => $c->sincronizado_at ?? $ahora, 'created_at' => $ahora, 'updated_at' => $ahora,
                ]);
                $dias++;
            }
        }

        $this->info("Listo. Licitaciones nuevas: {$nuevas} · ya existentes (saltadas): {$saltadas} · ítems: {$items} · días de cobertura: {$dias}");

        if ($this->option('borrar-temporales')) {
            Schema::disableForeignKeyConstraints();
            foreach ([$tItem, $tLic, $tCob, $p.'chilecompra_busquedas', $p.'chilecompra_notificaciones_enviadas'] as $t) {
                Schema::dropIfExists($t);
            }
            Schema::enableForeignKeyConstraints();
            $this->info('Tablas temporales eliminadas.');
        }

        return self::SUCCESS;
    }
}
