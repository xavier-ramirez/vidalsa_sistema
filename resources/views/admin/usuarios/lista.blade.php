@extends('layouts.estructura_base')

@section('title', 'Gestión de Usuarios')

@section('content')
<div>
@include('admin.partials.page_header', [
    'titulo'        => 'Gestión de Usuarios',
    'tituloEstilo'  => 'margin:0;',
    'align'         => 'left',
    'margin'        => '0 0 16px 0',
    'padding'       => '0',
    'extra'         => 'width:100%;max-width:none;',
    'h1Estilo'      => 'display:flex;align-items:center;gap:12px;font-size:24px;',
    'despuesTitulo' => '<span id="user-count-badge" style="background: rgba(0, 103, 177, 0.08); color: #0067b1; padding: 4px 12px; border-radius: 20px; font-size: 14px; font-weight: 700; border: 1px solid rgba(0, 103, 177, 0.15); display: inline-flex; align-items: center; justify-content: center; min-width: 30px; height: 26px; gap: 6px;">'
                       . '<i class="material-icons" style="font-size: 16px;">people</i>'
                       . '<span id="user-count-text">' . $users->total() . '</span></span>',
])

<div class="admin-card" style="width: 100%; max-width: none; margin: 0; background: transparent; border: none; box-shadow: none; padding: 0;">
    {{-- Layout: filtros + tabla en UNA sola tarjeta blanca (.usuarios-main), como en
         /admin/equipos, a la izquierda; y el panel de Usuarios Activos en su propia tarjeta a
         la derecha. Los filtros van DENTRO de .usuarios-main, arriba de la tabla, para que
         compartan el mismo contenedor blanco y queden alineados EXACTO a su ancho. (Antes iban
         en una tarjeta aparte más ancha → el botón Nuevo quedaba fuera del borde de la tabla.) --}}
    <div class="usuarios-layout">
    <div class="usuarios-main">
    <div class="filter-toolbar-container usr-filter-row" style="margin-bottom: 16px;">
        <!-- Search Filter -->
        <div class="filter-item aligned-filter responsive-filter-item" style="position: relative;">
            <form id="search-form" style="width: 100%;" onsubmit="event.preventDefault();">
                <div class="search-wrapper" style="width: 100%; border-color: {{ request('search') ? '#0067b1' : '#cbd5e0' }}; background: {{ request('search') ? '#e1effa' : '#fbfcfd' }}; height: 45px;">
                    <i class="material-icons search-icon">search</i>
                    <input type="text" id="searchInput" name="search" value="{{ request('search') }}"
                        placeholder="Buscar por nombre o correo..."
                        class="search-input-field"
                        style="height: 100%;"
                        autocomplete="off">
                    <i id="btn_clear_search" class="material-icons clear-icon" style="display: {{ request('search') ? 'block' : 'none' }};" onclick="clearUsuariosFilter();">close</i>
                </div>
            </form>
            {{-- Lista de sugerencias del buscador (nombre / correo): se rellena por JS al escribir. --}}
            <div id="searchSuggest" class="usuarios-suggest" style="display:none; position:absolute; top:100%; left:0; right:0; z-index:1000; margin-top:6px; background:#fff; border:1px solid #e2e8f0; border-radius:12px; box-shadow:0 6px 16px rgba(0,0,0,0.08); max-height:280px; overflow-y:auto; padding:5px;"></div>
            {{-- Datos para el autocompletado. Va en un data-attribute (no en un <script>) para
                 ser SPA-safe: el loader (navegacion.js) re-ejecuta los <script> inyectados y
                 duplicaría un <script> en <head>. @json escapa ' < > & dentro de los valores,
                 por eso es seguro entre comillas simples. --}}
            <div id="usuariosSugerenciasData" data-list='@json($usuariosSugerencias ?? [])' hidden></div>
        </div>

        <!-- Frente Filter -->
        <div class="filter-item aligned-filter responsive-filter-item">
            <div class="custom-dropdown" id="frenteFilterSelect" data-filter-type="frente_filter" data-default-label="Filtrar Frente..." style="width: 100%;">
                <input type="hidden" name="id_frente" data-filter-value value="{{ request('id_frente') }}">
                
                @php 
                    $currentFrente = $frentes->firstWhere('ID_FRENTE', request('id_frente'));
                @endphp

                <div class="dropdown-trigger {{ request('id_frente') && request('id_frente') !== 'all' ? 'filter-active' : '' }}" style="background: #fbfcfd; border: 1px solid #cbd5e0; border-radius: 12px; height: 45px; display: flex; align-items: center; justify-content: space-between; padding: 0; width: 100%; overflow: hidden;">
                    
                    <div style="padding: 0 10px; display: flex; align-items: center; color: var(--maquinaria-gray-text);">
                        <i class="material-icons" style="font-size: 18px;">search</i>
                    </div>

                    <input type="text" name="filter_search_dropdown" data-filter-search
                        placeholder="{{ $currentFrente ? $currentFrente->NOMBRE_FRENTE : 'Filtrar Frente...' }}"
                        style="width: 100%; border: none; background: transparent; padding: 10px 5px; font-size: 14px; outline: none; color: #4a5568;"
                        onkeyup="window.filterDropdownOptions(this)"
                        autocomplete="off">

                    <div style="display: flex; align-items: center; padding-right: 10px;">
                        <i class="material-icons" data-clear-btn
                           style="font-size: 18px; color: #a0aec0; margin-right: 5px; display: {{ request('id_frente') && request('id_frente') !== 'all' ? 'block' : 'none' }};" 
                           onclick="event.stopPropagation(); clearDropdownFilter('frenteFilterSelect'); loadUsuarios();"
                           title="Limpiar filtro">close</i>
                    </div>
                </div>

                <div class="dropdown-content" style="padding: 5px; max-height: none; overflow: visible;">
                    <div class="dropdown-item-list" style="max-height: 250px; overflow-y: auto;">
                        <div class="dropdown-item {{ !request('id_frente') || request('id_frente') == 'all' ? 'selected' : '' }}" data-value="all" onclick="selectOption('frenteFilterSelect', 'all', 'TODOS LOS FRENTES'); loadUsuarios();">
                            TODOS LOS FRENTES
                        </div>
                        @foreach($frentes as $frente)
                            <div class="dropdown-item {{ request('id_frente') == $frente->ID_FRENTE ? 'selected' : '' }}" data-value="{{ $frente->ID_FRENTE }}" onclick="selectOption('frenteFilterSelect', '{{ $frente->ID_FRENTE }}', '{{ addslashes($frente->NOMBRE_FRENTE) }}'); loadUsuarios();">
                                {{ $frente->NOMBRE_FRENTE }}
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        </div>

        <!-- Rol Filter + Filtros avanzados (Nivel EQ / ALM) -->
        <div class="filter-item aligned-filter responsive-filter-item usr-rol-adv">
            <div class="custom-dropdown" id="rolFilterSelect" data-filter-type="rol_filter" data-default-label="Filtrar Rol..." style="width: 100%;">
                <input type="hidden" name="id_rol" data-filter-value value="{{ request('id_rol') }}">

                @php
                    $currentRol = $roles->firstWhere('ID_ROL', request('id_rol'));
                @endphp

                <div class="dropdown-trigger {{ request('id_rol') && request('id_rol') !== 'all' ? 'filter-active' : '' }}" style="background: #fbfcfd; border: 1px solid #cbd5e0; border-radius: 12px; height: 45px; display: flex; align-items: center; justify-content: space-between; padding: 0; width: 100%; overflow: hidden;">

                    <div style="padding: 0 10px; display: flex; align-items: center; color: var(--maquinaria-gray-text);">
                        <i class="material-icons" style="font-size: 18px;">search</i>
                    </div>

                    <input type="text" name="filter_search_dropdown" data-filter-search
                        placeholder="{{ $currentRol ? $currentRol->NOMBRE_ROL : 'Filtrar Rol...' }}"
                        style="width: 100%; border: none; background: transparent; padding: 10px 5px; font-size: 14px; outline: none; color: #4a5568;"
                        onkeyup="window.filterDropdownOptions(this)"
                        autocomplete="off">

                    <div style="display: flex; align-items: center; padding-right: 10px;">
                        <i class="material-icons" data-clear-btn
                           style="font-size: 18px; color: #a0aec0; margin-right: 5px; display: {{ request('id_rol') && request('id_rol') !== 'all' ? 'block' : 'none' }};"
                           onclick="event.stopPropagation(); clearDropdownFilter('rolFilterSelect'); loadUsuarios();"
                           title="Limpiar filtro">close</i>
                    </div>
                </div>

                <div class="dropdown-content" style="padding: 5px; max-height: none; overflow: visible;">
                    <div class="dropdown-item-list" style="max-height: 250px; overflow-y: auto;">
                        <div class="dropdown-item {{ !request('id_rol') || request('id_rol') == 'all' ? 'selected' : '' }}" data-value="all" onclick="selectOption('rolFilterSelect', 'all', 'TODOS LOS ROLES'); loadUsuarios();">
                            TODOS LOS ROLES
                        </div>
                        @foreach($roles as $rol)
                            <div class="dropdown-item {{ request('id_rol') == $rol->ID_ROL ? 'selected' : '' }}" data-value="{{ $rol->ID_ROL }}" onclick="selectOption('rolFilterSelect', '{{ $rol->ID_ROL }}', '{{ addslashes($rol->NOMBRE_ROL) }}'); loadUsuarios();">
                                {{ $rol->NOMBRE_ROL }}
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>

            {{-- Filtros avanzados, al lado del Rol: el mismo botón de Almacén y Catálogo
                 (.btn-filtro-avanzado), en rojo cuando hay un nivel elegido. Un solo desplegable
                 "Nivel de acceso" con los dos ejes de la columna Nivel (EQ y ALM); viaja como
                 `nivel` = eje-valor ("eq-1" = EQ GLOBAL). Abrir/cerrar y "un desplegable a la
                 vez": usuarios_index.js. --}}
            @php
                $nivelOpciones = [];
                foreach (['eq' => 'EQ', 'alm' => 'ALM'] as $eje => $corto) {
                    foreach (\App\Models\Usuario::NIVELES_ACCESO as $valor => $texto) {
                        $nivelOpciones["$eje-$valor"] = "$corto $texto";
                    }
                }
                $nivelSel = (string) request('nivel', '');
                $nivelActivo = isset($nivelOpciones[$nivelSel]);
            @endphp
            <div class="usr-adv-wrap">
                <button type="button" id="usrAdvBtn" class="btn-primary-maquinaria btn-filtro-avanzado {{ $nivelActivo ? 'activo' : '' }}"
                        title="Filtros avanzados" onclick="window.usrToggleAvanzado();">
                    <i class="material-icons">filter_list</i>
                </button>
                <div id="usrAdvPanel" class="panel-filtro-avanzado" style="display: none;">
                    <h4 class="panel-filtro-avanzado-titulo">
                        Filtros Avanzados
                        <button type="button" class="panel-filtro-avanzado-limpiar" title="Limpiar todo" aria-label="Limpiar todo" onclick="window.usrLimpiarAvanzado();"></button>
                    </h4>
                    <span class="panel-filtro-avanzado-label">Nivel de acceso</span>
                    <div class="custom-dropdown" id="usrNivelSelect" data-filter-type="nivel">
                        <input type="hidden" name="nivel" data-filter-value value="{{ $nivelActivo ? $nivelSel : '' }}">
                        <div class="dropdown-trigger {{ $nivelActivo ? 'filter-active' : '' }}" style="padding: 0; display: flex; align-items: center; background: #fbfcfd; overflow: hidden; border: 1px solid #cbd5e0; border-radius: 8px; height: 38px;">
                            <input type="text" data-filter-search autocomplete="off" readonly aria-label="Nivel de acceso"
                                   placeholder="{{ $nivelActivo ? $nivelOpciones[$nivelSel] : 'TODOS' }}"
                                   style="flex: 1; border: none; background: transparent; padding: 8px 10px; color: #0f172a; outline: none; min-width: 0; cursor: pointer;">
                            <i class="material-icons" data-clear-btn title="Quitar el filtro"
                               style="padding: 0 4px; color: #64748b; font-size: 16px; cursor: pointer; transform: none !important; display: {{ $nivelActivo ? 'block' : 'none' }};"
                               onclick="event.stopPropagation(); selectOption('usrNivelSelect', '', 'TODOS'); window.usrAvanzadoCambio();">close</i>
                            <i class="material-icons" style="padding: 0 6px; color: #64748b; font-size: 16px; pointer-events: none; transform: none !important;">expand_more</i>
                        </div>
                        <div class="dropdown-content" style="padding: 5px; max-height: none; overflow: visible;">
                            <div class="dropdown-item-list">
                                <div class="dropdown-item {{ $nivelActivo ? '' : 'selected' }}" data-value="" onclick="selectOption('usrNivelSelect', '', 'TODOS'); window.usrAvanzadoCambio();">TODOS</div>
                                @foreach($nivelOpciones as $valor => $texto)
                                    <div class="dropdown-item {{ $nivelSel === $valor ? 'selected' : '' }}" data-value="{{ $valor }}" onclick="selectOption('usrNivelSelect', '{{ $valor }}', '{{ addslashes($texto) }}'); window.usrAvanzadoCambio();">{{ $texto }}</div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Acciones (mismo botón desplegable que Equipos/Auxiliares/Historial): Nuevo usuario
             y Limpiar roles inactivos. flex:0 0 auto → ocupa solo su ancho y los 3 filtros
             (flex:1 1 0) se quedan con el resto. Abrir/cerrar y "un desplegable a la vez":
             usuarios_index.js. --}}
        @php $bipsCount = isset($blockedIps) ? $blockedIps->count() : 0; @endphp
        <div class="filter-item aligned-filter responsive-btn-item usuarios-action-btns" style="position: relative; flex: 0 0 auto;">
            <button type="button" id="usrBtnAcciones" class="btn-primary-maquinaria"
                onclick="window.usrToggleAcciones();"
                style="height: 45px; padding: 0 15px; border-radius: 12px; display: inline-flex; align-items: center; justify-content: center; gap: 6px; font-size: 13px; font-weight: 700; cursor: pointer; white-space: nowrap;">
                <i class="material-icons" style="font-size: 18px;">settings</i>
                <span>Acciones</span>
                <i class="material-icons" style="font-size: 16px;">expand_more</i>
            </button>
            <div id="usrAccionesMenu" style="display: none; position: absolute; top: 100%; right: 0; width: 240px; max-width: calc(100vw - 24px); background: #e2e8f0; border: 1px solid #cbd5e1; border-radius: 10px; box-shadow: 0 10px 20px -5px rgba(15,23,42,0.18); margin-top: 6px; overflow: hidden; z-index: 60;">
                {{-- Sin onclick: navegacion.js no lleva por SPA los links con onclick (haría recarga completa). El menú se va con la vista. --}}
                <a href="{{ route('usuarios.create') }}" class="dropdown-item-custom"
                    style="display: flex; align-items: center; gap: 10px; padding: 12px 15px; color: #475569; background: transparent; border-bottom: 1px solid #f1f5f9; cursor: pointer;">
                    <div style="background: #e0f2fe; padding: 6px; border-radius: 6px; display: flex;">
                        <i class="material-icons" style="font-size: 18px; color: #0067b1;">person_add</i>
                    </div>
                    <span style="font-size: 14px; font-weight: 500;">Nuevo usuario</span>
                </a>
                {{-- Solo teléfono (.usr-solo-telefono): el panel lateral no se ve ahí y cada tarjeta
                     se abre como ventana (usrAbrirPanel, usuarios_index.js). --}}
                <button type="button" class="dropdown-item-custom usr-solo-telefono"
                    onclick="window.usrCerrarAcciones(); window.usrAbrirPanel('blocked-ips-container');"
                    style="align-items: center; gap: 10px; padding: 12px 15px; color: #475569; background: transparent; border: none; border-bottom: 1px solid #f1f5f9; width: 100%; text-align: left; cursor: pointer;">
                    <div id="usrBloqueosIconoFondo" style="background: {{ $bipsCount ? '#fee2e2' : '#dcfce7' }}; padding: 6px; border-radius: 6px; display: flex;">
                        <i id="usrBloqueosIcono" class="material-icons" style="font-size: 18px; color: {{ $bipsCount ? '#ef4444' : '#16a34a' }};">{{ $bipsCount ? 'gpp_bad' : 'verified_user' }}</i>
                    </div>
                    <span style="font-size: 14px; font-weight: 500;">Equipos e IPs bloqueados</span>
                </button>
                <button type="button" class="dropdown-item-custom usr-solo-telefono"
                    onclick="window.usrCerrarAcciones(); window.usrAbrirPanel('usrActivosPanel');"
                    style="align-items: center; gap: 10px; padding: 12px 15px; color: #475569; background: transparent; border: none; border-bottom: 1px solid #f1f5f9; width: 100%; text-align: left; cursor: pointer;">
                    <div style="background: #dcfce7; padding: 6px; border-radius: 6px; display: flex;">
                        <i class="material-icons" style="font-size: 18px; color: #10b981;">radio_button_checked</i>
                    </div>
                    <span style="font-size: 14px; font-weight: 500;">Usuarios activos</span>
                </button>
                <button type="button" class="dropdown-item-custom"
                    onclick="window.usrCerrarAcciones(); window.checkUnusedRoles();"
                    style="display: flex; align-items: center; gap: 10px; padding: 12px 15px; color: #475569; background: transparent; border: none; width: 100%; text-align: left; cursor: pointer;">
                    {{-- Mismo ícono que «Eliminar Seleccionados» del menú Acciones de /admin/equipos: también borra. --}}
                    <div style="background: #fee2e2; padding: 6px; border-radius: 6px; display: flex;">
                        <i class="material-icons" style="font-size: 18px; color: #dc2626;">delete_outline</i>
                    </div>
                    <span style="font-size: 14px; font-weight: 500;">Limpiar roles inactivos</span>
                </button>
            </div>
        </div>
    </div>

    <style>
        /* 2 columnas: izquierda = tarjeta blanca con FILTROS + TABLA (como /admin/equipos),
           derecha = panel "Usuarios Activos" en su propia tarjeta. El .admin-card exterior
           es solo el contenedor transparente que centra y limita el ancho. */
        .usuarios-layout { display: flex; gap: 18px; align-items: flex-start; }
        .usuarios-layout .usuarios-main {
            flex: 1 1 auto; min-width: 0;
            background: #fff; border: 1px solid #e2e8f0; border-radius: 14px;
            padding: 16px; box-shadow: 0 4px 6px -1px rgba(15,23,42,0.06);
        }
        .usuarios-side { width: 300px; flex: 0 0 300px; }
        .usr-filter-row {
            display: flex;
            flex-wrap: nowrap;
            gap: 10px;
            align-items: stretch;
        }
        .usr-filter-row > .filter-item.responsive-filter-item {
            flex: 1 1 0 !important;
            max-width: none !important;
            min-width: 0;
        }
        /* Rol + botón Filtros avanzados en el mismo bloque: el Rol se estira y el botón queda
           fijo a su derecha. position:relative → en el teléfono el panel se mide contra este
           bloque (la regla común lo suelta del botón con div:has(> .panel-filtro-avanzado)). */
        .usr-rol-adv { position: relative; gap: 8px; }
        .usr-rol-adv > .custom-dropdown { flex: 1 1 auto; min-width: 0; }
        .usr-adv-wrap { position: relative; flex: 0 0 auto; }
        @media (min-width: 769px) {
            /* PC (como /admin/equipos): los 3 filtros (Buscar / Frente / Rol) CRECEN por igual
               —flex:1 1 0 vía la regla base— y llenan todo el ancho del contenedor de la tabla;
               el botón Acciones es flex:0 0 auto, así queda empujado al extremo derecho sin
               robar ancho a los filtros. */
            .table-usuarios-mobile { border-spacing: 0 5px !important; }
            .table-usuarios-mobile td { padding-top: 7px !important; padding-bottom: 7px !important; }
            /* El bloque del botón Acciones se ajusta a su CONTENIDO y queda pegado al borde
               derecho de la tabla. Sin esto hereda width:100% de la clase global
               .aligned-filter → el bloque medía 300px y dejaba un hueco vacío a la derecha
               del botón. En móvil NO se aplica: ahí va full-width (regla del media 768px). */
            .usr-filter-row > .usuarios-action-btns {
                flex: 0 0 auto !important;
                width: auto !important;
            }
        }
        /* Hasta 1280px el panel lateral (IPs / Usuarios activos) pasa ABAJO: al lado le
           robaba 318px a la tabla y en un portátil se cortaban Frente, Estado y los botones.
           align-items: stretch para que la tarjeta blanca mida el ancho de la pantalla y no
           el de la tabla (con flex-start crecía hasta 1100px y empujaba la página de lado). */
        @media (max-width: 1280px) {
            .usuarios-layout { flex-direction: column; align-items: stretch; }
            .usuarios-side { width: 100%; flex-basis: auto; }
            .usr-filter-row { flex-wrap: wrap; }
        }
        @media (max-width: 768px) {
            .usr-filter-row {
                flex-direction: row !important;
                flex-wrap: wrap !important;
            }
            .usr-filter-row > .filter-item.responsive-filter-item {
                flex: 1 1 100% !important;
                min-width: 0 !important;
            }
            /* La regla global de teléfono pone a lo ancho todo .btn-primary-maquinaria de un
               .filter-item: el botón partía la fila por la mitad con el Rol. Se queda en 45px. */
            .usr-filter-row .usr-rol-adv .btn-filtro-avanzado {
                width: 45px !important;
                flex: 0 0 45px;
            }
        }
    </style>
    <!-- Unified Responsive Table -->
    <div class="custom-scrollbar-container">
        <table class="admin-table table-usuarios-mobile" style="width: 100% !important;">
            <thead>
                <tr class="tabla-cabecera" style="border-bottom: 2px solid #0f172a;">
                    <th class="table-header-custom" style="min-width: 110px;">Nombre y Apellido</th>
                    <th class="table-header-custom" style="min-width: 140px;">Correo</th>
                    <th class="table-header-custom" style="min-width: 120px;">Rol</th>
                    <th class="table-header-custom" style="min-width: 90px;">Nivel</th>
                    <th class="table-header-custom" style="min-width: 85px;">Frente</th>
                    <th class="table-header-custom" style="min-width: 70px;">Estado</th>
                    <th style="padding: 10px 8px; text-align: center; width: 60px;"></th>
                </tr>
            </thead>
            <tbody id="usuariosTableBody" style="font-size: 14px;">
                @include('admin.usuarios.partials.table_rows', ['users' => $users])
            </tbody>
        </table>
    </div>

    <!-- Pagination -->

    <div id="usuariosPagination" style="margin-top: 15px;">
        {{ $users->links('vendor.pagination.custom-sliding') }}
    </div>
    </div>{{-- /usuarios-main --}}

    {{-- ─── Panel lateral: Usuarios Activos (sesiones últimos 30 min) ───
         Mismo panel y misma fuente de datos que el módulo de Auditoría
         (Usuario::sesionesActivas) — para no duplicar la lógica. --}}
    <aside class="usuarios-side">
        {{-- ─── Bloqueos (equipos e IPs) ─────────────────────────────────────
             Lo bloqueado por claves incorrectas (BloqueoIp::bloqueadas()). Reutiliza el
             JS GLOBAL ya cargado en todas las páginas (historial_documentos_index.js):
             window.filterBlockedIps, window.unlockIp y el delegado de .btn-unlock-ip — por
             eso los IDs/clases/atributos deben ser idénticos a la tarjeta de Auditoría.
             Una sola envoltura + header (igual que la tarjeta "Usuarios Activos" de abajo);
             solo el contenido interno cambia entre vacío y con datos. --}}
        <div id="blocked-ips-container" class="usr-panel" style="background: white; border-radius: 12px; padding: 20px; border: 1px solid #e2e8f0; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.06); margin-bottom: 16px; position: relative; z-index: 20;">
            <div style="display: flex; align-items: center; justify-content: space-between;{{ $bipsCount ? ' margin-bottom: 10px;' : '' }}">
                <div style="display: flex; align-items: center; gap: 8px;">
                    <i class="material-icons" style="color: {{ $bipsCount ? '#ef4444' : '#16a34a' }}; font-size: {{ $bipsCount ? '20' : '18' }}px;">{{ $bipsCount ? 'gpp_bad' : 'verified_user' }}</i>
                    <h3 style="margin: 0; font-size: 12px; font-weight: 800; color: #1e293b; text-transform: uppercase; letter-spacing: 0.5px;">Equipos e IPs bloqueados</h3>
                </div>
                <span class="badge" style="background: {{ $bipsCount ? '#fee2e2' : '#dcfce7' }}; color: {{ $bipsCount ? '#ef4444' : '#15803d' }}; font-size: 12px; padding: 3px 10px; border-radius: 10px; font-weight: 700;" id="blocked-ip-count">{{ $bipsCount }}</span>
                <button type="button" class="usr-panel-cerrar" aria-label="Cerrar" onclick="window.usrCerrarPanel();"><i class="material-icons">close</i></button>
            </div>
            @if($bipsCount === 0)
            <p class="usr-vacio-pc" style="margin: 8px 0 0; font-size: 11px; color: #94a3b8; text-align: center; padding: 8px 0 0;">Nada bloqueado.</p>
            {{-- Teléfono: el vacío como ventana, con ícono grande y una línea que lo explica. --}}
            <div class="usr-vacio-tel">
                <span class="usr-vacio-ico"><i class="material-icons">verified_user</i></span>
                <b>Nada bloqueado</b>
                <span>Ningún equipo ni IP tiene el acceso bloqueado.</span>
            </div>
            @else
            <div style="position: relative; margin-bottom: 10px;">
                <i class="material-icons" style="position: absolute; left: 8px; top: 50%; transform: translateY(-50%); font-size: 16px; color: #94a3b8; pointer-events: none;">search</i>
                <input
                    type="text"
                    id="ip-filter-input"
                    placeholder="Filtrar..."
                    autocomplete="off"
                    oninput="window.filterBlockedIps(this.value)"
                    style="width: 100%; box-sizing: border-box; padding: 7px 10px 7px 30px; border: 1px solid #e2e8f0; border-radius: 8px; font-size: 12px; color: #334155; background: #f8fafc; outline: none; transition: border-color 0.2s;"
                    onfocus="this.style.borderColor='#ef4444'; this.style.background='#fff'"
                    onblur="this.style.borderColor='#e2e8f0'; this.style.background='#f8fafc'"
                >
            </div>
            <div id="ip-filter-empty" style="display: none; text-align: center; font-size: 12px; color: #94a3b8; padding: 8px 0;">Sin coincidencias</div>
            <div id="blocked-ips-list" style="display: flex; flex-direction: column; gap: 8px; max-height: 280px; overflow-y: auto; padding-right: 4px;" class="custom-scrollbar-container">
                @foreach($blockedIps as $ip)
                <div id="blocked-ip-{{ $ip->ID_BLOQUEO }}" data-ip-text="{{ $ip->etiqueta }}" style="display: flex; justify-content: space-between; align-items: center; background: #f8fafc; padding: 8px 10px; border-radius: 6px; border: 1px solid #f1f5f9; transition: all 0.2s;">
                    <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                        <span style="font-size: 13px; font-weight: 600; color: #334155; font-family: monospace;">{{ $ip->etiqueta }}</span>
                        <span style="font-size: 11px; color: #64748b; background: #e2e8f0; padding: 2px 6px; border-radius: 4px; font-weight: 600;" title="Último intento: {{ $ip->ULTIMO_INTENTO->format('d/m/Y H:i') }}">Fallos: {{ $ip->CANTIDAD_INTENTOS }}</span>
                    </div>
                    <button
                            class="btn-unlock-ip"
                            data-ip-id="{{ $ip->ID_BLOQUEO }}"
                            data-ip-address="{{ $ip->etiqueta }}"
                            style="background: transparent; border: none; padding: 4px; color: #ef4444; cursor: pointer; border-radius: 4px; transition: background 0.2s; display: flex; align-items: center; justify-content: center; pointer-events: all; position: relative; z-index: 30; margin-left: 10px;"
                            onmouseover="this.style.background='#fee2e2'"
                            onmouseout="this.style.background='transparent'"
                            title="Desbloquear">
                        <i class="material-icons" style="font-size: 18px; pointer-events: none;">delete_outline</i>
                    </button>
                </div>
                @endforeach
            </div>
            @endif
        </div>

        <div id="usrActivosPanel" class="usr-panel" style="background: white; border-radius: 12px; padding: 20px; border: 1px solid #e2e8f0; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.06);">
            <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 10px;">
                <div style="display: flex; align-items: center; gap: 8px;">
                    <i class="material-icons" style="color: #10b981; font-size: 18px;">radio_button_checked</i>
                    <h3 style="margin: 0; font-size: 12px; font-weight: 800; color: #1e293b; text-transform: uppercase; letter-spacing: 0.5px;">Usuarios Activos</h3>
                </div>
                <span style="background: #dcfce7; color: #15803d; font-size: 12px; padding: 3px 10px; border-radius: 10px; font-weight: 700;">{{ $activeUsers->count() }}</span>
                <button type="button" class="usr-panel-cerrar" aria-label="Cerrar" onclick="window.usrCerrarPanel();"><i class="material-icons">close</i></button>
            </div>
            @if($activeUsers->count() === 0)
                <p style="margin: 4px 0 0; font-size: 12px; color: #94a3b8; text-align: center; padding: 20px 0;">Nadie conectado en los últimos 30 min.</p>
            @else
                <div style="display: flex; flex-direction: column; gap: 8px; max-height: 460px; overflow-y: auto; padding-right: 4px;" class="custom-scrollbar-container">
                    @foreach($activeUsers as $u)
                        @php
                            $minsAgo = max(0, (int) floor((now()->timestamp - $u->last_activity) / 60));
                            $ago = $minsAgo === 0 ? 'ahora' : ($minsAgo === 1 ? 'hace 1 min' : 'hace ' . $minsAgo . ' min');
                            $nombreCorto = $u->NOMBRE_COMPLETO ?: strtok($u->CORREO_ELECTRONICO, '@');
                        @endphp
                        {{-- Clic → filtra la tabla por este usuario (usa el buscador con su
                             correo, que es único). Cursor + hover indican que es accionable. --}}
                        <div role="button" tabindex="0"
                             onclick="filtrarUsuarioActivo('{{ addslashes($u->CORREO_ELECTRONICO) }}')"
                             onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();filtrarUsuarioActivo('{{ addslashes($u->CORREO_ELECTRONICO) }}');}"
                             onmouseover="this.style.background='#dcfce7'" onmouseout="this.style.background='#f0fdf4'"
                             style="display: flex; justify-content: space-between; align-items: center; background: #f0fdf4; padding: 9px 12px; border-radius: 8px; border: 1px solid #dcfce7; cursor: pointer; transition: background 0.15s ease;" title="Ver datos de {{ $u->CORREO_ELECTRONICO }} | IP: {{ $u->ip_address ?? 'N/A' }}">
                            <div style="display: flex; align-items: center; gap: 10px; min-width: 0; flex: 1;">
                                <span class="usr-punto" style="width: 9px; height: 9px; border-radius: 50%; background: #10b981; box-shadow: 0 0 0 3px rgba(16,185,129,0.25); flex-shrink: 0;"></span>
                                <span class="usr-av">{{ mb_strtoupper(collect(preg_split('/\s+/', trim($nombreCorto)))->filter()->take(2)->map(fn ($w) => mb_substr($w, 0, 1))->implode('')) }}</span>
                                <span class="usr-nom" style="font-size: 11px; font-weight: 600; color: #0f172a; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">{{ $nombreCorto }}</span>
                            </div>
                            <span class="usr-hace" style="font-size: 11px; color: #64748b; white-space: nowrap; margin-left: 8px; background: #e2e8f0; padding: 2px 7px; border-radius: 6px; font-weight: 600;">{{ $ago }}</span>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </aside>
    {{-- Fondo de la tarjeta abierta como ventana (solo teléfono). Fuera del aside: las reglas
         de teléfono de .usuarios-side > div no lo tocan. --}}
    <div id="usrPanelFondo" class="usr-panel-fondo" onclick="window.usrCerrarPanel();"></div>
    </div>{{-- /usuarios-layout --}}

    <!-- Modal Limpiar Roles (Estilo Papelera) -->
    <div id="modalLimpiarRoles" style="display: none; position: fixed; top: 0; left: 0; width: 100vw; height: 100vh; background: rgba(0,0,0,0.5); z-index: 99999; align-items: center; justify-content: center; backdrop-filter: blur(4px);">
        <div style="background: white; border-radius: 14px; width: 90%; max-width: 440px; max-height: 80vh; display: flex; flex-direction: column; overflow: hidden; box-shadow: 0 25px 50px -12px rgba(0,0,0,0.25);">
            <!-- Encabezado oscuro -->
            <div style="background: #1e293b; padding: 12px 16px; color: white; display: flex; justify-content: center; align-items: center; position: relative;">
                <div style="display: flex; align-items: center; gap: 8px;">
                    <i class="material-icons" style="color: #f59e0b; font-size: 18px;">cleaning_services</i>
                    <h2 style="margin: 0; font-size: 14px; font-weight: 700;">Limpieza de Roles</h2>
                </div>
                <button type="button" onclick="document.getElementById('modalLimpiarRoles').style.display='none'" style="position: absolute; right: 12px; background: transparent; border: none; color: white; cursor: pointer; opacity: 0.7; transition: opacity 0.2s;" onmouseover="this.style.opacity='1'" onmouseout="this.style.opacity='0.7'">
                    <i class="material-icons" style="font-size: 18px;">close</i>
                </button>
            </div>
            <!-- Cuerpo Dinámico -->
            <div id="modalLimpiarRolesBody" style="display: flex; flex-direction: column; flex: 1; overflow: hidden; background: #f8fafc;">
                <div style="padding: 24px; text-align: center; color: #94a3b8;">
                    <i class="material-icons" style="animation: spin 1s linear infinite; font-size: 22px;">sync</i>
                </div>
            </div>
        </div>
    </div>

<style>
    /* Las tarjetas del panel lateral como ventana: solo en el teléfono (abajo). En la PC
       no se ven ni las opciones de Acciones que las abren, ni la X, ni el fondo. */
    .usr-solo-telefono, .usr-panel-cerrar, .usr-panel-fondo { display: none; }
    .usr-av, .usr-vacio-tel { display: none; }
    @media (max-width: 768px) {
        /* Sin el panel lateral: sus tarjetas se abren desde Acciones. display:contents deja
           al aside sin caja (no suma el hueco del layout) y la tarjeta abierta flota sola. */
        .usuarios-side { display: contents; }
        .usuarios-side > .usr-panel { display: none !important; }
        .usr-solo-telefono { display: flex; }
        .usuarios-side > .usr-panel.abierto {
            display: block !important;
            position: fixed !important;
            top: 50%; left: 50%; transform: translate(-50%, -50%);
            width: 90%; max-width: 440px; max-height: 80vh; overflow-y: auto;
            box-sizing: border-box; margin: 0 !important;
            z-index: 99999 !important;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25) !important;
        }
        .usr-panel.abierto > div:first-child { justify-content: flex-start !important; gap: 8px; }
        .usr-panel.abierto > div:first-child > div:first-child { margin-right: auto; }
        .usr-panel.abierto .usr-panel-cerrar {
            display: flex; align-items: center; justify-content: center;
            background: transparent; border: none; padding: 2px; color: #64748b; cursor: pointer;
        }
        .usr-panel.abierto .usr-panel-cerrar .material-icons { font-size: 20px; }
        /* 15-12: la ventana con el estilo de los modales de la app: encabezado oscuro a lo
           ancho (título, contador y X), cuerpo con aire y letra legible en el teléfono. */
        .usuarios-side > .usr-panel.abierto {
            padding: 0 !important; overflow: hidden !important; display: flex !important; flex-direction: column;
            border-radius: 14px !important; border: 0 !important; width: 92% !important; max-width: 420px !important;
        }
        .usuarios-side > .usr-panel.abierto > div:first-child {
            background: #1e293b; padding: 13px 14px 13px 16px !important; margin: 0 !important; flex: none;
        }
        .usr-panel.abierto > div:first-child h3 { color: #fff !important; font-size: 13px !important; letter-spacing: .3px !important; }
        .usr-panel.abierto > div:first-child .material-icons:not(.usr-panel-cerrar *) { font-size: 20px !important; }
        #blocked-ips-container.abierto > div:first-child > div:first-child .material-icons { color: {{ $bipsCount ? '#f87171' : '#4ade80' }} !important; }
        #usrActivosPanel.abierto > div:first-child > div:first-child .material-icons { color: #4ade80 !important; }
        .usr-panel.abierto > div:first-child > span { font-size: 12px !important; min-width: 26px; text-align: center; }
        .usr-panel.abierto .usr-panel-cerrar { color: #cbd5e1 !important; margin-left: 2px; }
        .usr-panel.abierto > :not(:first-child) { margin-left: 14px !important; margin-right: 14px !important; }
        .usr-panel.abierto > :nth-child(2) { margin-top: 14px !important; }
        .usr-panel.abierto > :last-child { margin-bottom: 14px !important; }
        .usr-panel.abierto .custom-scrollbar-container { max-height: 60vh !important; gap: 8px !important; padding-right: 0 !important; }
        /* Bloqueos vacíos */
        .usr-vacio-pc { display: none; }
        .usr-panel.abierto .usr-vacio-tel { display: flex; }
        .usr-vacio-tel { flex-direction: column; align-items: center; gap: 4px; text-align: center; padding: 10px 6px 6px; }
        .usr-vacio-tel b { font-size: 15px; color: #0f172a; margin-top: 6px; }
        .usr-vacio-tel > span:last-child { font-size: 13px; color: #64748b; line-height: 1.35; }
        .usr-vacio-ico { width: 64px; height: 64px; border-radius: 50%; background: #dcfce7; display: flex; align-items: center; justify-content: center; }
        .usr-vacio-ico .material-icons { font-size: 34px; color: #16a34a; }
        /* Usuarios activos: iniciales con su punto verde, nombre y hace cuánto legibles */
        .usr-panel.abierto [role="button"] { padding: 10px 12px !important; border-radius: 10px !important; }
        .usr-panel.abierto .usr-punto { display: none; }
        .usr-panel.abierto .usr-av { display: flex; }
        .usr-av { position: relative; width: 34px; height: 34px; border-radius: 50%; background: #1e293b; color: #fff; font-size: 12px; font-weight: 700; align-items: center; justify-content: center; flex: none; }
        .usr-av::after { content: ''; position: absolute; right: -1px; bottom: -1px; width: 10px; height: 10px; border-radius: 50%; background: #10b981; border: 2px solid #f0fdf4; }
        .usr-panel.abierto .usr-nom { font-size: 14px !important; }
        .usr-panel.abierto .usr-hace { font-size: 12px !important; background: #fff !important; border: 1px solid #dcfce7; color: #15803d !important; }
        .usr-panel-fondo.abierto {
            display: block; position: fixed; inset: 0; z-index: 99998;
            background: rgba(0, 0, 0, 0.5); backdrop-filter: blur(4px);
        }
        body:has(.table-usuarios-mobile) .page-title-card {
            margin-bottom: 10px !important;
            padding: 0 !important;
        }
        /* El bloque y el botón Acciones ya van a lo ancho por las reglas globales
           (.responsive-btn-item y .filter-item .btn-primary-maquinaria); el menú también. */
        #usrAccionesMenu { left: 0 !important; right: 0 !important; width: auto !important; }
        .usuarios-side > div { padding: 12px !important; }
        .usuarios-side > div > div:first-child { margin-bottom: 6px !important; }
        .usuarios-side .custom-scrollbar-container { gap: 5px !important; max-height: 300px !important; }
        .usuarios-side .custom-scrollbar-container > div { padding: 6px 10px !important; }
    }
</style>


{{-- JS de esta pantalla (solo lo usa ella; antes iba en el layout y lo bajaban todas). La SPA lo ejecuta una vez por pestaña. --}}
<script src="{{ asset('js/maquinaria/usuarios_index.js') }}?v={{ @filemtime(public_path('js/maquinaria/usuarios_index.js')) }}"></script>
@endsection
