@extends('emails.layouts.email')

@section('title', 'NotiJudicial — En Navidad celebramos la confianza que nos une')
@section('hide_header', '1')
@section('content_padding', '0')

@section('content')
    {{-- Preheader oculto para vista previa en bandejas de entrada --}}
    <div style="display: none; max-height: 0; overflow: hidden; mso-hide: all; font-size: 1px; line-height: 1px; color: #FFFFFF; opacity: 0;">
        En esta Navidad queremos agradecerte por tu confianza y por acompañarnos durante este año. ¡Feliz Navidad y un próspero Año Nuevo de parte del equipo de NotiJudicial!
    </div>

    {{-- Tarjeta navideña principal (ya incluye el logo oficial de NotiJudicial) --}}
    <div style="margin: 0; padding: 0; line-height: 0; font-size: 0; background-color: #FFFFFF;">
        <img
            src="{{ isset($message) && file_exists(public_path('images/tarjeta-navidad.jpeg')) ? $message->embed(public_path('images/tarjeta-navidad.jpeg')) : config('app.url').'/images/tarjeta-navidad.jpeg' }}"
            alt="Feliz Navidad y un próspero Año Nuevo — En esta Navidad queremos agradecerles por su confianza y por acompañarnos durante este año. Con aprecio, Equipo NotiJudicial."
            style="width: 100%; max-width: 600px; height: auto; display: block; border: 0; margin: 0 auto;"
        >
    </div>

    {{-- Cierre breve personalizado --}}
    <div style="padding: 28px 30px; text-align: center; background-color: #FFFFFF; border-top: 1px solid #F0EBF8;">
        @if (! empty($recipientName))
            <p style="margin: 0 0 8px 0; font-size: 15px; font-weight: 600; color: #24163E; line-height: 1.5;">
                Hola, {{ $recipientName }}
            </p>
        @endif

        <p style="margin: 0; font-size: 14px; color: #4B5563; line-height: 1.6;">
            Gracias por permitirnos acompañarte en el seguimiento y la gestión de tus procesos judiciales. Te deseamos unas felices fiestas y un excelente nuevo año.
        </p>
    </div>
@endsection
