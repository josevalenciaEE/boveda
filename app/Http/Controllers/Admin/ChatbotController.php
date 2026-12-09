<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\HelpArticle;
use App\Models\HelpQuestion;
use App\Support\Audit;
use App\Support\Modules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Administración → ChatBot: banco de preguntas del asistente, preguntas sin respuesta, estadísticas e intercambio. */
class ChatbotController extends Controller
{
    public function page(): View
    {
        return view('admin.chatbot.index', ['config' => [
            'perfiles' => config('ayuda.perfiles'),
            'modulos' => collect(Modules::all())->map(fn ($m) => $m['nombre'])->all(),
            'categorias' => array_keys(config('ayuda.categorias')),
            'categorias_rutas' => config('ayuda.categorias'),
            'conservar_dias' => config('ayuda.conservar_dias'),
        ]]);
    }

    public function state(): JsonResponse
    {
        return response()->json([
            'articulos' => HelpArticle::orderBy('categoria')->orderBy('orden')->orderBy('id')->get()->map->adminPayload()->values(),
            'pendientes' => HelpQuestion::whereNull('resuelta_at')->orderByDesc('veces')->orderByDesc('updated_at')->limit(500)->get()->map->payload()->values(),
        ])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $a = new HelpArticle(['activo' => true]);
        $this->fillArticle($a, $request);
        Audit::log('ayuda.pregunta_creada', $request->user(), ['titulo' => Str::limit($a->titulo, 80)]);
        if ($pend = $request->integer('pendiente')) {
            HelpQuestion::where('id', $pend)->update(['help_article_id' => $a->id, 'resuelta_at' => now()]);
        }

        return response()->json(['articulo' => $a->adminPayload()], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $a = HelpArticle::findOrFail($id);
        $this->fillArticle($a, $request);
        Audit::log('ayuda.pregunta_editada', $request->user(), ['titulo' => Str::limit($a->titulo, 80)]);

        return response()->json(['articulo' => $a->adminPayload()]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $a = HelpArticle::findOrFail($id);
        $a->delete();
        Audit::log('ayuda.pregunta_eliminada', $request->user(), ['titulo' => Str::limit($a->titulo, 80)]);

        return response()->json(['ok' => true]);
    }

    /** Pregunta sin respuesta: se marca resuelta (con la pregunta que la responde) o se descarta. */
    public function resolve(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['articulo' => ['nullable', 'integer', 'exists:help_articles,id']]);
        HelpQuestion::findOrFail($id)->forceFill(['resuelta_at' => now(), 'help_article_id' => $data['articulo'] ?? null])->save();

        return response()->json(['ok' => true]);
    }

    public function discard(int $id): JsonResponse
    {
        HelpQuestion::findOrFail($id)->delete();

        return response()->json(['ok' => true]);
    }

    /** Banco en JSON (sin estadísticas), para respaldarlo o llevarlo a otra empresa. */
    public function export(Request $request): StreamedResponse
    {
        $rows = HelpArticle::orderBy('categoria')->orderBy('orden')->get()->map(fn (HelpArticle $a) => [
            'clave' => $a->clave, 'categoria' => $a->categoria, 'titulo' => $a->titulo,
            'variantes' => array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $a->variantes)))),
            'respuesta' => $a->respuesta, 'perfiles' => $a->perfiles, 'modulo' => $a->modulo, 'activo' => $a->activo, 'orden' => $a->orden,
        ]);
        Audit::log('ayuda.exportada', $request->user(), ['cantidad' => $rows->count()]);

        return response()->streamDownload(fn () => print(json_encode(['version' => 1, 'articulos' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            'chatbot-'.now()->format('Y-m-d').'.json', ['Content-Type' => 'application/json']);
    }

    /** Importa un banco exportado: actualiza por clave o título y agrega lo nuevo. */
    public function import(Request $request): JsonResponse
    {
        $data = $request->validate([
            'articulos' => ['required', 'array', 'min:1', 'max:1000'],
            'articulos.*.clave' => ['nullable', 'string', 'max:80'],
            'articulos.*.titulo' => ['required', 'string', 'max:200'],
            ...$this->rules('articulos.*.'),
        ]);
        $res = ['nuevas' => 0, 'actualizadas' => 0];
        foreach ($data['articulos'] as $row) {
            $a = (! empty($row['clave']) ? HelpArticle::where('clave', $row['clave'])->first() : null)
                ?? HelpArticle::where('titulo', $row['titulo'])->first() ?? new HelpArticle(['clave' => $row['clave'] ?? null]);
            $res[$a->exists ? 'actualizadas' : 'nuevas']++;
            $a->fill($this->clean($row) + ['activo' => $row['activo'] ?? true])->forceFill(['editado_at' => now(), 'editado_por' => $request->user()->id])->save();
        }
        Audit::log('ayuda.importada', $request->user(), ['nuevos' => $res['nuevas'], 'actualizados' => $res['actualizadas']]);

        return response()->json($res);
    }

    private function rules(string $p = ''): array
    {
        return [
            $p.'categoria' => ['required', 'string', 'max:60'],
            $p.'titulo' => ['required', 'string', 'max:200'],
            $p.'variantes' => ['nullable'],
            $p.'respuesta' => ['required', 'string', 'max:8000'],
            $p.'perfiles' => ['required', 'array', 'min:1'],
            $p.'perfiles.*' => [Rule::in(array_keys(config('ayuda.perfiles')))],
            $p.'modulo' => ['nullable', Rule::in(array_keys(Modules::all()))],
            $p.'activo' => ['nullable', 'boolean'],
            $p.'orden' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ];
    }

    private function clean(array $d): array
    {
        $variantes = is_array($d['variantes'] ?? null) ? $d['variantes'] : preg_split('/\R/', (string) ($d['variantes'] ?? ''));
        $variantes = array_slice(array_values(array_filter(array_map(fn ($v) => mb_substr(trim((string) $v), 0, 200), $variantes))), 0, 30);

        return [
            'categoria' => trim($d['categoria']), 'titulo' => trim($d['titulo']), 'variantes' => implode("\n", $variantes),
            'respuesta' => trim(str_replace("\r", '', $d['respuesta'])), 'perfiles' => array_values(array_unique($d['perfiles'])),
            'modulo' => $d['modulo'] ?? null, 'orden' => $d['orden'] ?? 100,
        ];
    }

    private function fillArticle(HelpArticle $a, Request $request): void
    {
        $data = $request->validate($this->rules() + ['pendiente' => ['nullable', 'integer']]);
        $a->fill($this->clean($data));
        if (array_key_exists('activo', $data) && $data['activo'] !== null) {
            $a->activo = (bool) $data['activo'];
        }
        $a->forceFill(['editado_at' => now(), 'editado_por' => $request->user()->id])->save();
    }
}
