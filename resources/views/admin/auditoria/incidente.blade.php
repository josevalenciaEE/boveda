@extends('layouts.app')
@section('title', 'Auditoría')

@php
    $tz = config('boveda.zona_horaria');
    $dt = fn ($v) => $v ? $v->clone()->timezone($tz)->format('Y-m-d\TH:i') : '';
    $editing = $incident->exists;
@endphp

@section('content')
@include('admin.auditoria._tabs')

<form class="card" method="POST" action="{{ $editing ? route('admin.auditoria.incidente.update', $incident) : route('admin.auditoria.incidente.store') }}">
    @csrf
    @if ($editing) @method('PUT') @endif
    <div class="section-head">
        <svg class="i"><use href="#i-shield"/></svg>
        <h2>{{ $editing ? "Incidente #{$incident->id}" : 'Registrar incidente de seguridad' }}</h2>
    </div>
    @if ($editing)
        <p class="muted small">Registrado por {{ $incident->created_by_label ? explode(' <', $incident->created_by_label)[0] : '—' }} el {{ $incident->created_at->timezone($tz)->format('d-m-Y H:i') }}.</p>
    @endif

    <div class="grid-2">
        <label class="field">
            <span>Título</span>
            <input type="text" name="title" value="{{ old('title', $incident->title) }}" maxlength="200" required>
            @error('title') <small class="error">{{ $message }}</small> @enderror
        </label>
        <label class="field">
            <span>Detectado el</span>
            <input type="datetime-local" name="detected_at" value="{{ old('detected_at', $dt($incident->detected_at)) }}" required>
        </label>
        <label class="field">
            <span>Nivel</span>
            <select name="severity">
                @foreach (\App\Models\Incident::SEVERITIES as $k => $v)
                    <option value="{{ $k }}" @selected(old('severity', $incident->severity) === $k)>{{ $v }}</option>
                @endforeach
            </select>
        </label>
        <label class="field">
            <span>Estado</span>
            <select name="status">
                @foreach (\App\Models\Incident::STATUSES as $k => $v)
                    <option value="{{ $k }}" @selected(old('status', $incident->status) === $k)>{{ $v }}</option>
                @endforeach
            </select>
        </label>
    </div>

    <label class="field">
        <span>Naturaleza y efectos</span>
        <textarea name="description" rows="5" required placeholder="Qué ocurrió, cómo se detectó, qué sistemas o cuentas se vieron involucrados.">{{ old('description', $incident->description) }}</textarea>
        @error('description') <small class="error">{{ $message }}</small> @enderror
    </label>

    <div class="grid-2">
        <label class="field">
            <span>Datos personales afectados</span>
            <textarea name="data_affected" rows="3" placeholder="Ej.: nombre y correo de 3 cuentas. El contenido de la bóveda permanece cifrado.">{{ old('data_affected', $incident->data_affected) }}</textarea>
        </label>
        <label class="field">
            <span>Titulares afectados (aprox.)</span>
            <input type="number" name="subjects_affected" min="0" value="{{ old('subjects_affected', $incident->subjects_affected) }}">
        </label>
    </div>

    <fieldset class="stack law-fieldset">
        <legend>Evaluación según la Ley 21.719</legend>
        <input type="hidden" name="reasonable_risk" value="0">
        <label class="check"><input type="checkbox" name="reasonable_risk" value="1" @checked(old('reasonable_risk', $incident->reasonable_risk))><span><strong>Existe un riesgo razonable para los derechos de los titulares</strong> (fraude, suplantación, pérdida económica, discriminación u otro daño). Obliga a informar a la Agencia.</span></label>
        <input type="hidden" name="sensitive_data" value="0">
        <label class="check"><input type="checkbox" name="sensitive_data" value="1" @checked(old('sensitive_data', $incident->sensitive_data))><span><strong>Involucra datos sensibles, de menores de 14 años o sobre obligaciones financieras, bancarias o comerciales.</strong> Con riesgo razonable, obliga también a informar a los titulares.</span></label>
        <div class="grid-2">
            <label class="field">
                <span>Informado a la Agencia el</span>
                <input type="datetime-local" name="agency_notified_at" value="{{ old('agency_notified_at', $dt($incident->agency_notified_at)) }}">
            </label>
            <label class="field">
                <span>Informado a los titulares el</span>
                <input type="datetime-local" name="subjects_notified_at" value="{{ old('subjects_notified_at', $dt($incident->subjects_notified_at)) }}">
            </label>
        </div>
    </fieldset>

    <label class="field">
        <span>Medidas adoptadas</span>
        <textarea name="measures" rows="4" placeholder="Ej.: se suspendió la cuenta, se pidió cambio de contraseña, se bloqueó la IP en el firewall.">{{ old('measures', $incident->measures) }}</textarea>
    </label>
    <input type="hidden" name="source" value="{{ old('source', $incident->source) }}">

    <div class="row">
        <button class="btn" type="submit">{{ $editing ? 'Guardar cambios' : 'Registrar incidente' }}</button>
        <a class="btn secondary" href="{{ route('admin.auditoria.seguridad') }}">Cancelar</a>
    </div>
</form>
@endsection
