<?php

namespace App\Http\Controllers;

use App\Models\HelpArticle;
use App\Models\HelpQuestion;
use App\Support\Ayuda;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Asistente de ayuda (todas las personas con sesión). Entrega solo las preguntas de su perfil; la búsqueda corre en
 * el navegador. Lo que no tuvo respuesta se guarda sin el nombre de quien preguntó, para que el administrador lo agregue.
 */
class AyudaController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $me = $request->user();
        $perfiles = Ayuda::perfiles($me);

        return response()->json([
            'nombre' => strtok($me->name, ' '),
            'perfiles' => array_values(array_intersect_key(config('ayuda.perfiles'), array_flip($perfiles))),
            'categorias' => config('ayuda.categorias'),
            'articulos' => Ayuda::visibles($me)->map->payload()->values(),
            'admin' => (bool) $me->is_admin,
        ])->header('Cache-Control', 'no-store');
    }

    /** Registra una consulta: la pregunta que se mostró (cuenta) o lo que se escribió sin respuesta. */
    public function consulta(Request $request): JsonResponse
    {
        $me = $request->user();
        $data = $request->validate([
            'articulo' => ['nullable', 'integer'],
            'texto' => ['nullable', 'string', 'max:500'],
            'pagina' => ['nullable', 'string', 'max:200'],
        ]);
        if (! empty($data['articulo'])) {
            $a = $this->visible($me, (int) $data['articulo']);
            $a->timestamps = false;
            $a->increment('consultas');

            return response()->json(['ok' => true]);
        }
        $texto = Ayuda::limpiar((string) ($data['texto'] ?? ''));
        abort_if(mb_strlen($texto) < 3, 422, 'Escribe tu pregunta.');
        $pagina = isset($data['pagina']) ? mb_substr(preg_replace('/[?#].*$/', '', $data['pagina']), 0, 120) : null;
        $q = HelpQuestion::firstOrNew(['huella' => Ayuda::huella($texto)]);
        if ($q->exists) {
            $q->veces++;
            $q->resuelta_at = null;   // se volvió a preguntar: vuelve a pendientes
        } else {
            $q->fill(['texto' => $texto, 'veces' => 1]);
        }
        $q->fill(['perfiles' => implode(', ', array_intersect_key(config('ayuda.perfiles'), array_flip(Ayuda::perfiles($me)))), 'pagina' => $pagina])->save();

        return response()->json(['ok' => true, 'registrada' => true]);
    }

    public function voto(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['util' => ['required', 'boolean']]);
        $a = $this->visible($request->user(), $id);
        $a->timestamps = false;
        $a->increment($data['util'] ? 'util' : 'no_util');

        return response()->json(['ok' => true]);
    }

    private function visible($me, int $id): HelpArticle
    {
        $a = HelpArticle::find($id);
        abort_unless($a && Ayuda::visiblePara($a, Ayuda::perfiles($me), $me->moduleKeys()), 404, 'La pregunta no existe.');

        return $a;
    }
}
