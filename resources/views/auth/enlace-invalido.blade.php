@extends('layouts.app')
@section('title', 'Enlace no válido')

@section('content')
<section class="card">
    <h1>Este enlace ya no sirve</h1>
    <p class="muted">{{ $motivo }}</p>
    <p><a class="btn secondary" href="{{ route('login') }}">Ir a ingresar</a></p>
</section>
@endsection
