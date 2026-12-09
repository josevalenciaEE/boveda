<?php

namespace App\Console\Commands;

use App\Models\AccountRecovery;
use App\Models\AuditLog;
use App\Models\Invitation;
use App\Models\SyncOperation;
use App\Models\TaskAttachment;
use App\Models\TrustedDevice;
use Illuminate\Support\Facades\Storage;
use Illuminate\Console\Command;

/** Aplica los plazos de conservación declarados en la política (Ley 21.719, principio de proporcionalidad). */
class PodarDatos extends Command
{
    protected $signature = 'boveda:podar';

    protected $description = 'Elimina auditoría vencida, tokens expirados o usados y adjuntos vencidos';

    public function handle(): int
    {
        $audit = AuditLog::where('created_at', '<', now()->subDays(config('boveda.audit_retention_days')))->delete();
        $inv = Invitation::where('expires_at', '<', now()->subDays(7))->orWhereNotNull('used_at')->delete();
        $rec = AccountRecovery::where('expires_at', '<', now()->subDay())->orWhereNotNull('used_at')->delete();

        // Sincronización: registros de idempotencia antiguos y dispositivos vencidos hace más de una semana
        SyncOperation::where('created_at', '<', now()->subDays(45))->delete();
        TrustedDevice::where('expires_at', '<', now()->subDays(7))->delete();

        // Solicitudes de derechos: constancia de las cerradas hasta el plazo configurado; anexos nunca quedan tras cerrar
        \App\Models\DataRequest::where('estado', 'cerrada')->where('cerrada_el', '<', now()->subDays(config('boveda.solicitudes.conservar_dias')))->delete();
        \App\Models\DataRequestReview::whereHas('request', fn ($q) => $q->where('estado', 'cerrada'))->whereNotNull('anexo')->update(['anexo' => null, 'anexo_llaves' => null]);

        // Buzón de Ventas: entradas que nadie asignó en el plazo configurado
        \App\Models\SalesInbox::where('created_at', '<', now()->subDays(config('buzon.conservar_dias')))->delete();

        // Seguimientos al cliente: el texto editado se borra al enviarse o cerrarse (a los 30 días); el registro, al año
        \App\Models\SalesFollowup::where('estado', '!=', 'pendiente')->where('updated_at', '<', now()->subDays(30))
            ->where(fn ($q) => $q->whereNotNull('asunto')->orWhereNotNull('cuerpo'))->toBase()->update(['asunto' => null, 'cuerpo' => null]);
        \App\Models\SalesFollowup::where('estado', '!=', 'pendiente')->where('updated_at', '<', now()->subDays(365))->delete();

        // Academia: cambios que nadie incorporó en el plazo configurado (la Academia puede reenviarlos)
        \App\Models\AcademiaInbox::where('created_at', '<', now()->subDays(config('academia.conservar_dias')))->delete();

        // Asistente de ayuda: preguntas sin respuesta (sin nombre) en el plazo configurado
        \App\Models\HelpQuestion::where('updated_at', '<', now()->subDays(config('ayuda.conservar_dias')))->delete();

        // Mercado Público: contador de cuota de la API y búsquedas históricas ya completadas
        \App\Models\MercadoPublico\CuotaUso::where('fecha', '<', now()->subDays(400)->format('Y-m-d'))->delete();
        \App\Models\MercadoPublico\SolicitudHistorica::where('estado', 'completado')->where('updated_at', '<', now()->subDays(90))->delete();

        // Adjuntos vencidos (14 días por defecto): se borra la fila y el archivo cifrado
        $att = 0;
        TaskAttachment::where('expires_at', '<', now())->each(function (TaskAttachment $a) use (&$att) {
            $a->delete();
            $att++;
        });
        // Archivos huérfanos (p. ej. tareas borradas en cascada al eliminar una cuenta)
        $known = TaskAttachment::pluck('path')->flip();
        $orphans = 0;
        foreach (Storage::disk('local')->files('adjuntos') as $file) {
            if (! $known->has($file) && Storage::disk('local')->lastModified($file) < now()->subHour()->getTimestamp()) {
                Storage::disk('local')->delete($file);
                $orphans++;
            }
        }

        \Illuminate\Support\Facades\Cache::forever('boveda.podar.ultima', now()->toIso8601String());
        $this->info("Auditoría: {$audit} · Invitaciones: {$inv} · Recuperaciones: {$rec} · Adjuntos: {$att} (+{$orphans} huérfanos)");

        return self::SUCCESS;
    }
}
