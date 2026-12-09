<?php

namespace App\Http\Controllers;

use App\Models\DataList;
use App\Models\SalesLead;
use App\Models\SalesProduct;
use App\Models\SalesQuote;
use App\Models\User;
use App\Notifications\CotizacionPorAprobar;
use App\Notifications\CotizacionRevisada;
use App\Support\Audit;
use App\Support\CryptoRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Catálogo y cotizaciones de Ventas. El servidor recalcula los totales a partir de los ítems (legibles) y decide si
 * la cotización requiere aprobación; los datos del cliente viajan cifrados con la llave de la base Leads.
 */
class SalesQuoteController extends SalesController
{
    private const MAX_QUOTE = 30000;

    /* ───────── catálogo ───────── */

    public function catalog(Request $request): JsonResponse
    {
        $all = $request->user()->isSalesSupervisor();
        $products = SalesProduct::when(! $all, fn ($q) => $q->where('activo', true))->orderBy('codigo')->get();

        return response()->json(['productos' => $products->map->payload()->values()]);
    }

    /** Crea o actualiza productos por código (sirve para pegar el catálogo desde Excel). Solo supervisores. */
    public function saveCatalog(Request $request): JsonResponse
    {
        $me = $request->user();
        abort_unless($me->isSalesSupervisor(), 403, 'Solo los supervisores editan el catálogo.');
        $data = $request->validate([
            'productos' => ['required', 'array', 'min:1', 'max:1000'],
            'productos.*.codigo' => ['required', 'string', 'max:40', 'distinct'],
            'productos.*.nombre' => ['required', 'string', 'max:160'],
            'productos.*.descripcion' => ['nullable', 'string', 'max:2000'],
            'productos.*.unidad' => ['nullable', 'string', 'max:40'],
            // ficha técnica: URL https pública (p. ej. un PDF en S3); sin la columna al pegar, se conserva la que había
            'productos.*.ficha_url' => ['nullable', 'string', 'max:500', 'url:https'],
            'productos.*.precios' => ['present', 'array'],
            'productos.*.precios.*' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'productos.*.activo' => ['nullable', 'boolean'],
        ]);
        $monedas = config('ventas.monedas');
        $created = 0;
        foreach ($data['productos'] as $p) {
            $precios = collect($p['precios'])->filter(fn ($v, $k) => in_array($k, $monedas, true) && $v !== null && $v !== '')->map(fn ($v) => (float) $v)->all();
            $prod = SalesProduct::firstOrNew(['codigo' => trim($p['codigo'])]);
            $created += (int) ! $prod->exists;
            $prod->fill([
                'nombre' => trim($p['nombre']), 'descripcion' => $p['descripcion'] ?? null, 'unidad' => $p['unidad'] ?? null,
                'precios' => $precios, 'activo' => $p['activo'] ?? true,
            ]);
            if (array_key_exists('ficha_url', $p)) {
                $prod->ficha_url = $p['ficha_url'] ? trim($p['ficha_url']) : null;
            }
            $prod->save();
        }
        Audit::log('catalogo.editado', $me, ['cantidad' => count($data['productos']), 'nuevos' => $created]);

        return response()->json(['productos' => SalesProduct::orderBy('codigo')->get()->map->payload()->values()]);
    }

    public function deleteProduct(Request $request, int $id): JsonResponse
    {
        $me = $request->user();
        abort_unless($me->isSalesSupervisor(), 403, 'Solo los supervisores editan el catálogo.');
        $p = SalesProduct::findOrFail($id);
        $p->delete();   // las cotizaciones guardan copia de cada ítem: no se alteran
        Audit::log('catalogo.editado', $me, ['eliminado' => $p->codigo]);

        return response()->json(['ok' => true]);
    }

    /* ───────── cotizaciones ───────── */

    /** Cotizaciones de los prospectos que esta persona puede ver (todas, si es supervisor). */
    public function index(Request $request): JsonResponse
    {
        $lists = $this->visibleLists($request->user())->pluck('id');
        $quotes = SalesQuote::whereHas('lead', fn ($q) => $q->whereIn('data_list_id', $lists))
            ->with(['lead.list:id,uuid,owner_id', 'creador:id,name', 'aprobador:id,name'])->orderByDesc('id')->get();

        return response()->json([
            'cotizaciones' => $quotes->map->payload()->values(),
            'umbral' => (float) config('ventas.cotizacion.aprobacion_sobre_pct'),
        ])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $me = $request->user();
        $data = $request->validate($this->rules() + [
            'uuid' => ['required', 'uuid', 'unique:sales_quotes,uuid'],
            'prospecto' => ['required', 'uuid'],
        ]);
        $lead = $this->editableLead($me, $data['prospecto']);
        $quote = new SalesQuote(['uuid' => $data['uuid'], 'sales_lead_id' => $lead->id, 'creado_por' => $me->id, 'estado' => 'borrador']);
        $this->fillQuote($quote, $lead, $data);
        $quote->folio = SalesQuote::nuevoFolio();
        $quote->save();
        Audit::log('cotizacion.creada', $me, ['folio' => $quote->folio, 'prospecto' => $lead->uuid]);

        return response()->json(['cotizacion' => $this->fresh($quote)], 201);
    }

    public function update(Request $request, string $uuid): JsonResponse
    {
        $me = $request->user();
        $quote = $this->quote($me, $uuid);
        abort_unless($quote->estado === 'borrador', 422, 'Solo se edita una cotización en borrador. Usa "Volver a editar".');
        $data = $request->validate($this->rules() + ['revision' => ['required', 'integer']]);
        if ($data['revision'] !== $quote->revision) {
            return response()->json(['message' => 'Otra persona modificó esta cotización. Se recargó la versión más reciente.', 'conflict' => true], 409);
        }
        $this->fillQuote($quote, $quote->lead, $data);
        $quote->revision++;
        $quote->save();
        Audit::log('cotizacion.editada', $me, ['folio' => $quote->folio]);

        return response()->json(['cotizacion' => $this->fresh($quote)]);
    }

    /** Emitir: si el descuento supera el umbral y no la emite un supervisor, queda por aprobar. */
    public function emit(Request $request, string $uuid): JsonResponse
    {
        $me = $request->user();
        $quote = $this->quote($me, $uuid);
        abort_unless($quote->estado === 'borrador', 422, 'Esta cotización ya fue emitida.');
        abort_if(empty($quote->items), 422, 'Agrega al menos un producto.');
        abort_if($quote->valida_hasta->lt(today()), 422, 'La fecha de validez ya pasó.');

        if ($quote->requiereAprobacion() && ! $me->isSalesSupervisor()) {
            $quote->forceFill(['estado' => 'por_aprobar', 'comentario' => null, 'emitida_at' => now()])->save();
            Audit::log('cotizacion.por_aprobar', $me, ['folio' => $quote->folio, 'descuento' => $quote->descuento_pct]);
            foreach (User::active()->get()->filter(fn (User $u) => $u->isSalesSupervisor()) as $sup) {
                $sup->notify(new CotizacionPorAprobar($quote->folio, $me->name, $this->money($quote->total, $quote->moneda), $quote->descuento_pct, $quote->uuid));
            }
        } else {
            $quote->forceFill(['estado' => 'lista', 'comentario' => null, 'emitida_at' => now(), 'aprobado_por' => $quote->requiereAprobacion() ? $me->id : null])->save();
            Audit::log('cotizacion.emitida', $me, ['folio' => $quote->folio]);
        }

        return response()->json(['cotizacion' => $this->fresh($quote)]);
    }

    public function approve(Request $request, string $uuid): JsonResponse
    {
        $me = $request->user();
        abort_unless($me->isSalesSupervisor(), 403, 'Solo un supervisor aprueba cotizaciones.');
        $quote = $this->quote($me, $uuid);
        abort_unless($quote->estado === 'por_aprobar', 422, 'Esta cotización no está esperando aprobación.');
        $quote->forceFill(['estado' => 'lista', 'aprobado_por' => $me->id, 'comentario' => null])->save();
        Audit::log('cotizacion.aprobada', $me, ['folio' => $quote->folio]);
        $this->notifyCreator($quote, $me, true);

        return response()->json(['cotizacion' => $this->fresh($quote)]);
    }

    /** Devolver al vendedor con un comentario (sin datos personales: va en claro y por correo). */
    public function sendBack(Request $request, string $uuid): JsonResponse
    {
        $me = $request->user();
        abort_unless($me->isSalesSupervisor(), 403, 'Solo un supervisor devuelve cotizaciones.');
        $quote = $this->quote($me, $uuid);
        abort_unless($quote->estado === 'por_aprobar', 422, 'Esta cotización no está esperando aprobación.');
        $data = $request->validate(['comentario' => ['required', 'string', 'min:3', 'max:500']]);
        $quote->forceFill(['estado' => 'borrador', 'comentario' => $data['comentario'], 'emitida_at' => null, 'revision' => $quote->revision + 1])->save();
        Audit::log('cotizacion.devuelta', $me, ['folio' => $quote->folio]);
        $this->notifyCreator($quote, $me, false);

        return response()->json(['cotizacion' => $this->fresh($quote)]);
    }

    /** Volver a borrador una cotización lista (antes de enviarla), para corregirla. Pierde la aprobación. */
    public function reopen(Request $request, string $uuid): JsonResponse
    {
        $me = $request->user();
        $quote = $this->quote($me, $uuid);
        abort_unless(in_array($quote->estado, ['lista', 'por_aprobar'], true), 422, 'Solo se reabre una cotización que aún no se envía.');
        $quote->forceFill(['estado' => 'borrador', 'aprobado_por' => null, 'emitida_at' => null, 'revision' => $quote->revision + 1])->save();
        Audit::log('cotizacion.reabierta', $me, ['folio' => $quote->folio]);

        return response()->json(['cotizacion' => $this->fresh($quote)]);
    }

    /** El vendedor la envió por su cuenta (correo o WhatsApp): el prospecto pasa a "Cotizado". */
    public function markSent(Request $request, string $uuid): JsonResponse
    {
        $me = $request->user();
        $quote = $this->quote($me, $uuid);
        abort_unless($quote->estado === 'lista', 422, 'Solo se marca como enviada una cotización lista.');
        $quote->forceFill(['estado' => 'enviada', 'enviada_at' => now()])->save();
        $lead = $quote->lead;
        $before = $lead->etapa;
        if (in_array($lead->etapa, ['nuevo', 'contactado'], true) && config('ventas.etapas.cotizado')) {
            $lead->etapa = 'cotizado';
        }
        $lead->ultimo_contacto_at = now();
        $lead->primer_contacto_at ??= now();
        if ($lead->monto_estimado === null) {
            $lead->forceFill(['monto_estimado' => $quote->total, 'moneda' => $quote->moneda]);
        }
        $lead->save();
        Audit::log('cotizacion.enviada', $me, ['folio' => $quote->folio]);
        if ($lead->etapa !== $before) {
            Audit::log('ventas.etapa', $me, ['prospecto' => $lead->uuid, 'etapa_de' => $before, 'etapa_a' => $lead->etapa]);
            $this->stageAlerts($me, $lead->load('list'));
        }

        return response()->json(['cotizacion' => $this->fresh($quote), 'lead' => $lead->fresh('list')->payload()]);
    }

    /** Aceptada por el cliente: el prospecto pasa a Ganado con el monto de la cotización. */
    public function accept(Request $request, string $uuid): JsonResponse
    {
        $me = $request->user();
        $quote = $this->quote($me, $uuid);
        abort_unless(in_array($quote->estado, ['lista', 'enviada'], true), 422, 'Esta cotización no se puede marcar como aceptada.');
        $quote->forceFill(['estado' => 'aceptada', 'cerrada_at' => now(), 'enviada_at' => $quote->enviada_at ?? now()])->save();
        $lead = $quote->lead;
        $before = $lead->etapa;
        $ganado = collect(config('ventas.etapas'))->filter(fn ($e) => ! empty($e['ganado']))->keys()->first() ?? 'ganado';
        $lead->forceFill(['etapa' => $ganado, 'monto_estimado' => $quote->total, 'moneda' => $quote->moneda, 'motivo_perdida' => null, 'cerrado_at' => $lead->cerrado_at ?? now()]);
        $lead->primer_contacto_at ??= now();
        $lead->save();
        Audit::log('cotizacion.aceptada', $me, ['folio' => $quote->folio]);
        if ($before !== $lead->etapa) {
            Audit::log('ventas.etapa', $me, ['prospecto' => $lead->uuid, 'etapa_de' => $before, 'etapa_a' => $lead->etapa]);
            $this->stageAlerts($me, $lead->load('list'));
        }

        return response()->json(['cotizacion' => $this->fresh($quote), 'lead' => $lead->fresh('list')->payload()]);
    }

    public function reject(Request $request, string $uuid): JsonResponse
    {
        $me = $request->user();
        $quote = $this->quote($me, $uuid);
        abort_unless(in_array($quote->estado, ['lista', 'enviada'], true), 422, 'Esta cotización no se puede marcar como rechazada.');
        $data = $request->validate(['comentario' => ['nullable', 'string', 'max:500']]);
        $quote->forceFill(['estado' => 'rechazada', 'cerrada_at' => now(), 'comentario' => $data['comentario'] ?? null])->save();
        Audit::log('cotizacion.rechazada', $me, ['folio' => $quote->folio]);

        return response()->json(['cotizacion' => $this->fresh($quote)]);
    }

    /** El PDF se arma en el navegador; aquí solo queda constancia de quién lo descargó. */
    public function downloaded(Request $request, string $uuid): JsonResponse
    {
        $quote = $this->quote($request->user(), $uuid);
        Audit::log('cotizacion.descargada', $request->user(), ['folio' => $quote->folio]);

        return response()->json(['ok' => true]);
    }

    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $me = $request->user();
        $quote = $this->quote($me, $uuid);
        abort_unless(in_array($quote->estado, ['borrador', 'por_aprobar'], true), 422, 'Una cotización emitida no se elimina: márcala como rechazada.');
        $quote->delete();
        Audit::log('cotizacion.eliminada', $me, ['folio' => $quote->folio]);

        return response()->json(['ok' => true]);
    }

    /* ───────── apoyo ───────── */

    private function rules(): array
    {
        return [
            'moneda' => ['required', Rule::in(config('ventas.monedas'))],
            'items' => ['present', 'array', 'max:100'],
            'items.*.producto_id' => ['nullable', 'integer'],
            'items.*.codigo' => ['nullable', 'string', 'max:40'],
            'items.*.descripcion' => ['required', 'string', 'max:500'],
            'items.*.unidad' => ['nullable', 'string', 'max:40'],
            'items.*.cantidad' => ['required', 'numeric', 'gt:0', 'max:1000000'],
            'items.*.precio' => ['required', 'numeric', 'min:0', 'max:9999999999'],
            'items.*.descuento' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'descuento_general' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'exento' => ['nullable', 'boolean'],
            'valida_hasta' => ['nullable', 'date'],
            // datos del cliente (atención, facturación, despacho, observaciones) cifrados con la llave de la base
            'ciphertext' => ['nullable', ...array_slice(CryptoRules::envelope(self::MAX_QUOTE), 1)],
        ];
    }

    private function fillQuote(SalesQuote $quote, SalesLead $lead, array $data): void
    {
        // el precio de lista sale del catálogo (no del navegador): así un precio rebajado cuenta como descuento
        $catalog = SalesProduct::whereIn('id', collect($data['items'])->pluck('producto_id')->filter())->get()->keyBy('id');
        $items = collect($data['items'])->map(function ($it) use ($catalog, $data) {
            $p = isset($it['producto_id']) ? $catalog->get($it['producto_id']) : null;
            $it['precio_lista'] = $p ? ($p->precios[$data['moneda']] ?? null) : null;
            if ($p) {
                $it['codigo'] = $p->codigo;
            }
            // la ficha técnica sale del catálogo (no del navegador); se fija al emitir, porque los ítems ya no cambian
            $it['ficha_url'] = $p?->ficha_url;

            return $it;
        })->all();

        $tax = ! empty($data['exento']) ? null : (config('ventas.impuestos.'.($lead->pais ?? '')) ?? null);
        $totals = SalesQuote::totals($items, (float) ($data['descuento_general'] ?? 0), (float) ($tax['pct'] ?? 0), $data['moneda']);
        $quote->fill([
            'moneda' => $data['moneda'],
            'items' => $totals['items'],
            'descuento_general' => (float) ($data['descuento_general'] ?? 0),
            'impuesto_nombre' => $tax['nombre'] ?? null,
            'impuesto_pct' => (float) ($tax['pct'] ?? 0),
            'bruto' => $totals['bruto'],
            'neto' => $totals['neto'],
            'impuesto' => $totals['impuesto'],
            'total' => $totals['total'],
            'descuento_pct' => $totals['descuento_pct'],
            'valida_hasta' => isset($data['valida_hasta']) ? Carbon::parse($data['valida_hasta'])->toDateString()
                : ($quote->valida_hasta?->toDateString() ?? now(config('boveda.zona_horaria'))->addDays(config('ventas.cotizacion.validez_dias'))->toDateString()),
            'ciphertext' => $data['ciphertext'] ?? $quote->ciphertext,
        ]);
    }

    private function editableLead(User $me, string $uuid): SalesLead
    {
        $lead = SalesLead::where('uuid', $uuid)->with('list')->first();
        abort_unless($lead && $lead->list->kind === 'leads' && $this->canEdit($me, $lead->list), 404, 'El prospecto no existe.');

        return $lead;
    }

    private function quote(User $me, string $uuid): SalesQuote
    {
        $quote = SalesQuote::where('uuid', $uuid)->with('lead.list')->first();
        abort_unless($quote && $this->canEdit($me, $quote->lead->list), 404, 'La cotización no existe.');

        return $quote;
    }

    private function fresh(SalesQuote $quote): array
    {
        return $quote->fresh(['lead.list:id,uuid,owner_id', 'creador:id,name', 'aprobador:id,name'])->payload();
    }

    private function notifyCreator(SalesQuote $quote, User $actor, bool $aprobada): void
    {
        $creator = User::find($quote->creado_por);
        if ($creator && $creator->id !== $actor->id && $creator->isActive()) {
            $creator->notify(new CotizacionRevisada($quote->folio, $aprobada, $actor->name, $quote->comentario, $quote->uuid));
        }
    }

    private function money(float $n, string $moneda): string
    {
        return match ($moneda) {
            'CLP' => '$'.number_format($n, 0, ',', '.'),
            'USD' => 'US$'.number_format($n, 2, ',', '.'),
            default => $moneda.' '.number_format($n, 2, ',', '.'),
        };
    }
}
