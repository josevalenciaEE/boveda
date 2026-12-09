@extends('layouts.app')
@section('title', 'Revisa tu correo')

@section('content')
<section class="card">
    <h1>Revisa tu correo</h1>
    <p class="muted">Si el correo corresponde a una cuenta activa, te enviamos un enlace de recuperación. Vence en {{ config('boveda.recovery_ttl_minutes') }} minutos.</p>
    <p><a class="btn secondary" href="{{ route('login') }}">Volver a ingresar</a></p>
</section>
@endsection
