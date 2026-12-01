{{-- Las fuentes locales de toda página con <head> propio (estructura_base, login, cambio de
     clave, errores). Va ANTES de los demás CSS.

     Precarga: el navegador solo pide una fuente cuando un texto ya la usa, y con
     font-display: swap (fonts.css) pinta mientras tanto con la del sistema y luego la cambia.
     Las pantallas que abren al instante desde la guardada pintaban antes de que llegara la
     letra y se veía el salto. Se precarga lo que sale en el primer pintado: por defecto el
     texto (Nunito 400, 600 y 700), el título del módulo (Inter 600 y 800) y los íconos (con
     swap se verían sus NOMBRES). Una página con otras letras pasa su lista en $precargar:
     una precarga que la página no usa la baja de más y Chrome lo avisa en la consola.
     La URL debe ser la misma que pide fonts.css, sin ?v= y con crossorigin: si no, el
     navegador la baja dos veces. --}}
@foreach ($precargar ?? ['Nunito-Regular', 'Nunito-SemiBold', 'Nunito-Bold', 'Inter-SemiBold', 'Inter-ExtraBold', 'MaterialIcons-Regular'] as $fuente)
    <link rel="preload" as="font" href="{{ asset('fonts/' . $fuente . '.woff2') }}" type="font/woff2" crossorigin="anonymous">
@endforeach
<link rel="stylesheet" href="{{ asset('css/fonts.css') }}?v={{ @filemtime(public_path('css/fonts.css')) }}">
