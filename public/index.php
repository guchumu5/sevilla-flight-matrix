<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

use SevillaMatrix\Env;
use SevillaMatrix\Auth;
use SevillaMatrix\OperationalDay;

$pollSeconds = max(5, (int)Env::get('POLL_SECONDS', '15'));
$requestedDate = trim((string)($_GET['date'] ?? ''));
$today = preg_match('/^\d{4}-\d{2}-\d{2}$/', $requestedDate)
    ? $requestedDate
    : OperationalDay::current();
$cssVersion = (string)(@filemtime(__DIR__ . '/assets/css/app.css') ?: '1');
$jsVersion = (string)(@filemtime(__DIR__ . '/assets/js/app.js') ?: '1');
$focusAdmin = Auth::check();
$focusCsrf = $focusAdmin ? Auth::csrf() : '';
?>
<!doctype html>
<html lang="es" data-bs-theme="dark">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="description" content="Matriz operativa de llegadas y cintas del aeropuerto de Sevilla">
  <meta name="theme-color" content="#071b22">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
  <meta name="apple-mobile-web-app-title" content="Matriz SVQ">
  <link rel="manifest" href="manifest.webmanifest">
  <link rel="apple-touch-icon" href="assets/icon-180.png" sizes="180x180">
  <title>Matriz de Cintas · Sevilla</title>
  <link rel="icon" type="image/png" sizes="192x192" href="assets/icon-192.png">
  <link rel="icon" type="image/svg+xml" href="assets/icon.svg">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.css" rel="stylesheet">
  <link href="assets/css/app.css?v=<?= e($cssVersion) ?>" rel="stylesheet">
</head>
<body>
<nav class="navbar sticky-top app-navbar border-bottom">
  <div class="container-fluid px-lg-4 app-navbar-inner">
    <a class="navbar-brand d-flex align-items-center gap-2" href="#">
      <span class="brand-mark">SVQ</span>
      <span class="brand-copy"><strong>Matriz de Cintas</strong><small class="d-block text-secondary">Llegadas · Sevilla</small></span>
    </a>
    <div class="nav-date" id="navDate" role="group" aria-label="Día que estás viendo">
      <button type="button" class="nav-date-step" id="datePrev" aria-label="Día anterior">‹</button>
      <div class="nav-date-current">
        <small id="dateRelative">Hoy</small>
        <strong id="dateLabel"><?= e($today) ?></strong>
        <input type="date" id="flightDate" value="<?= e($today) ?>" aria-label="Elegir otro día">
      </div>
      <button type="button" class="nav-date-step" id="dateNext" aria-label="Día siguiente">›</button>
      <button type="button" class="nav-date-today d-none" id="dateToday">Hoy</button>
    </div>
    <div class="nav-utility">
      <div class="connection-wrap">
        <button type="button" id="connectionBadge" class="connection-dot is-wait" aria-label="Conectando" aria-expanded="false" aria-controls="connectionPop" title="Conectando"></button>
        <div id="connectionPop" class="connection-pop" hidden>
          <strong>Conectando</strong>
          <p>Cargando el tablero…</p>
        </div>
      </div>
      <button type="button" class="btn btn-sm btn-outline-light settings-link" data-bs-toggle="modal" data-bs-target="#settingsModal" aria-label="Ajustes de coincidencia" title="Ajustes">
        <span class="admin-icon" aria-hidden="true">☰</span><span class="admin-label">Ajustes</span>
      </button>
      <a class="btn btn-sm btn-outline-light admin-link" href="admin.php" aria-label="Administración Aena" title="Administración Aena"><span class="admin-icon" aria-hidden="true">⚙</span><span class="admin-label">Aena / Admin</span></a>
    </div>
    <div class="nav-primary-actions">
      <div class="nav-quick-icons" role="group" aria-label="Cintas y Canarias">
        <a class="nav-icon-btn is-live" href="cintas.php" title="Cintas en vivo" aria-label="Cintas en vivo">
          <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="1.8"/><circle cx="12" cy="12" r="5" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M12 12l6.2-3.4" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/><circle cx="12" cy="12" r="1.7" fill="currentColor"/></svg>
        </a>
        <button type="button" class="nav-icon-btn" id="printCanaryWeek" data-print-canary title="Imprimir" aria-label="Imprimir">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 8V3.8h10V8" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><path d="M5 8h14a2 2 0 0 1 2 2v6h-3.2v-2.2H6.2V16H3v-6a2 2 0 0 1 2-2z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><rect x="6.2" y="13.8" width="11.6" height="6.4" rx="1.2" fill="none" stroke="currentColor" stroke-width="1.8"/></svg>
        </button>
        <a class="nav-icon-btn" id="viewCanaryWeek" data-view-canary href="canarias.php" target="_blank" rel="noopener" title="Ver" aria-label="Ver">
          <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3.5" y="8" width="12.5" height="12.5" rx="1.6" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M10 4h10v10M10 14L20 4" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
        </a>
      </div>
      <button type="button" class="btn btn-sm btn-outline-light sync-now-btn" id="syncNowButton" title="Pide Infovuelos Aena ahora y espera la cinta real">Actualizar Aena</button>
      <small id="syncNowStatus" class="sync-now-status" aria-live="polite"></small>
    </div>
  </div>
</nav>

<main class="container-fluid px-lg-4 py-3" data-poll-seconds="<?= $pollSeconds ?>"
      data-focus-admin="<?= $focusAdmin ? '1' : '0' ?>" data-focus-csrf="<?= e($focusCsrf) ?>">
  <div class="mobile-command-grid d-md-none mb-2" aria-label="Accesos rápidos">
    <button class="mobile-command mobile-sync-command" type="button" id="mobileSyncNow">
      <span aria-hidden="true">↻</span><span><small>Infovuelos</small><strong>Actualizar Aena</strong></span>
    </button>
    <button class="mobile-command mobile-date-command" type="button" data-bs-toggle="collapse" data-bs-target="#filtersCollapse" aria-controls="filtersCollapse">
      <span aria-hidden="true">⌕</span><span><small>Filtros</small><strong>Sala y búsqueda</strong></span>
    </button>
  </div>

  <section class="panel mb-3 overflow-hidden radar-collapsed-panel filters-panel" aria-label="Filtros del tablero">
    <button class="radar-toggle" type="button" data-bs-toggle="collapse" data-bs-target="#filtersCollapse" aria-expanded="false" aria-controls="filtersCollapse">
      <span><strong>Sala y búsqueda</strong><small>El día se cambia arriba · día operativo de 02:00 a 01:59</small></span><b aria-hidden="true">⌄</b>
    </button>
    <div class="collapse" id="filtersCollapse"><div class="toolbar"><div class="row g-2 align-items-end">
      <div class="col-5 col-md-2">
        <label class="form-label" for="hallFilter">Sala</label>
        <select class="form-select" id="hallFilter">
          <option value="">Todas</option><option value="A">A</option><option value="B">B</option>
        </select>
      </div>
      <div class="col-7 col-md-3">
        <label class="form-label" for="searchInput">Buscar</label>
        <input class="form-control" id="searchInput" placeholder="Vuelo, origen o día pasado" autocomplete="off">
        <div id="flightSearchHits" class="flight-search-hits d-none" hidden></div>
      </div>
      <div class="col-6 col-md-1">
        <div class="form-check form-switch filter-switch">
          <input class="form-check-input" type="checkbox" role="switch" id="canaryOnly">
          <label class="form-check-label" for="canaryOnly">Canarias</label>
        </div>
      </div>
      <div class="col-6 col-md-1">
        <div class="form-check form-switch filter-switch">
          <input class="form-check-input" type="checkbox" role="switch" id="secondaryOnly">
          <label class="form-check-label" for="secondaryOnly">Cintas FlightAware</label>
        </div>
      </div>
      <div class="col-12 col-md-3 text-md-end d-flex gap-2 justify-content-md-end">
        <button class="btn btn-outline-light flex-fill flex-md-grow-0" id="nowButton" type="button">Ir a ahora</button>
        <button class="btn btn-success flex-fill flex-md-grow-0" id="refreshButton" type="button">Actualizar</button>
      </div>
    </div></div></div>
  </section>

  <section class="row g-3 mb-3 d-none" aria-label="Resumen operativo" hidden>
    <div class="col-6 col-xl-3"><article class="metric-card"><span>Vuelos</span><strong id="metricFlights">—</strong><small>en el tablero</small></article></div>
    <div class="col-6 col-xl-3"><article class="metric-card metric-orange"><span>En revisión</span><strong id="metricOrange">—</strong><small>presión, desviación o propuesta</small></article></div>
    <div class="col-6 col-xl-3"><article class="metric-card metric-red"><span>Cintas 7/8</span><strong id="metricRed">—</strong><small>ubicación operativa</small></article></div>
    <div class="col-6 col-xl-3"><article class="metric-card metric-blue"><span>Afluencia máxima</span><strong id="metricHall">—</strong><small>plazas teóricas ±30 min</small></article></div>
  </section>

  <section class="panel watch-dock mb-3 d-none" id="trackedFocusPanel" aria-labelledby="trackedFocusTitle">
    <header class="panel-header watch-dock-header">
      <div>
        <small class="tracked-focus-kicker">Vigilados · campana</small>
        <h2 class="h6 mb-0" id="trackedFocusTitle">Vuelos vigilados</h2>
      </div>
      <p class="watch-dock-hint mb-0">Solo con «Vigilar». Abrir ficha no vigila.</p>
    </header>
    <div class="watch-dock-list" id="trackedFocusBody"></div>
  </section>

  <section class="panel canary-watch-panel mb-3" aria-labelledby="canaryWatchTitle">
    <header class="panel-header canary-watch-header">
      <div class="canary-watch-copy">
        <h2 class="h6 mb-1" id="canaryWatchTitle">Canarias · semana</h2>
        <p class="mb-0 text-secondary small">Toca un vuelo para abrir el historial (no lo vigila). Solo la campana «Vigilar» activa avisos. FlightAware AeroAPI propone cinta desde ~1 h antes del despegue estimado.</p>
      </div>
      <div class="canary-watch-tools">
        <button class="btn btn-sm btn-outline-info" id="forceCanariasAeroApi" type="button" title="Consulta AeroAPI Canarias + reconfirma Aena. Gasta cuota FA. No marca vigilados.">⚡ Forzar Canarias</button>
        <button class="btn btn-sm btn-outline-success" type="button" data-aena-evidence-open title="Evidencias Infovuelos (0 AeroAPI)">📋 Evidencias Aena</button>
        <button class="btn btn-sm btn-outline-warning" id="enableNotifications" type="button">🔔 Activar avisos Canarias</button>
        <span class="aero-quota-chip" data-aero-quota-chip title="Tope duro 2300 result sets/mes Europe/Madrid">FA —/2300</span>
        <small id="forceCanariasStatus" class="force-aero-status" aria-live="polite"></small>
      </div>
    </header>
    <nav class="canary-week" id="canaryWeek" aria-label="Días de la semana con vuelos canarios"></nav>
    <nav class="canary-origins" id="canaryOrigins" aria-label="Filtrar Canarias por origen, noche o semana"></nav>
    <div class="canary-strip" id="canaryWatch" aria-live="polite"></div>
  </section>

  <section class="panel mb-3 overflow-hidden radar-collapsed-panel">
    <button class="radar-toggle" type="button" data-bs-toggle="collapse" data-bs-target="#predictionCollapse" aria-expanded="false" aria-controls="predictionCollapse">
      <span><strong>Cerebro predictivo</strong><small>plegado · precisión histórica del modelo</small></span><b aria-hidden="true">⌄</b>
    </button>
    <div class="collapse" id="predictionCollapse">
      <div class="prediction-summary d-none" id="predictionSummary" aria-live="polite">
        <div><span class="prediction-orb">◎</span><div><strong>Predicción previa</strong><small>Aena prevalece siempre.</small></div></div>
        <div class="prediction-summary-values">
          <span><small>Bloque general</small><strong id="predictionAccuracy">—</strong></span>
          <span><small>Bloque Canarias</small><strong id="predictionCanaryAccuracy">—</strong></span>
          <span><small>Cinta exacta</small><strong id="predictionExactAccuracy">—</strong></span>
          <span><small>Evaluadas</small><strong id="predictionEvaluated">0</strong></span>
        </div>
      </div>
    </div>
  </section>

  <section class="panel upcoming-panel mb-3 overflow-hidden radar-collapsed-panel" aria-labelledby="upcomingTitle">
    <button class="radar-toggle" type="button" data-bs-toggle="collapse" data-bs-target="#upcomingCollapse" aria-expanded="true" aria-controls="upcomingCollapse">
      <span><strong id="upcomingTitle">Próximas 5 llegadas</strong><small>hora prevista de llegada y cuánto falta · se repone sola</small></span><b aria-hidden="true">⌄</b>
    </button>
    <div class="collapse show" id="upcomingCollapse"><div class="upcoming-strip" id="upcomingStrip" aria-live="polite"></div></div>
  </section>

  <section class="panel mb-3 overflow-hidden radar-collapsed-panel" aria-label="Aeropuerto de Sevilla en movimiento">
    <button class="radar-toggle" type="button" data-bs-toggle="collapse" data-bs-target="#airportMovementCollapse" aria-expanded="false" aria-controls="airportMovementCollapse">
      <span><strong>Aeropuerto de Sevilla en movimiento</strong><small>plegado · abre la infografía solo cuando la necesites</small></span><b aria-hidden="true">⌄</b>
    </button>
    <div class="collapse" id="airportMovementCollapse">
      <header class="panel-header d-flex align-items-start justify-content-between gap-2">
        <p class="mb-0 text-secondary small">Posición GPS real cuando existe ADS‑B; sin señal, el vuelo queda en cola prevista. La ruta hacia la cinta representa el equipaje, no el rodaje del avión.</p>
        <time class="scene-clock" id="sceneClock">--:--</time>
      </header>
    <div class="airport-scene airport-scene-large" id="airportScene" aria-label="Infografía dinámica del flujo de llegadas">
          <svg class="scene-aerodrome" viewBox="0 0 1000 650" preserveAspectRatio="none" aria-hidden="true">
            <defs>
              <linearGradient id="sceneSky" x1="0" y1="0" x2="0" y2="1"><stop stop-color="#102f4a"/><stop offset="1" stop-color="#081522"/></linearGradient>
              <linearGradient id="sceneApron" x1="0" y1="0" x2="0" y2="1"><stop stop-color="#172634"/><stop offset="1" stop-color="#0b1723"/></linearGradient>
              <pattern id="runwayMarks" width="90" height="46" patternUnits="userSpaceOnUse"><rect x="32" y="20" width="34" height="6" rx="2" fill="#eaf3fa" opacity=".88"/></pattern>
            </defs>
            <rect width="1000" height="190" fill="url(#sceneSky)"/>
            <rect y="190" width="1000" height="460" fill="url(#sceneApron)"/>
            <path class="scene-approach-line" d="M12 125 C165 125 225 160 305 212"/>
            <path class="scene-approach-line scene-approach-right" d="M988 125 C835 125 775 160 695 212"/>
            <rect class="scene-runway" x="54" y="190" width="892" height="54" rx="5"/>
            <rect x="68" y="194" width="864" height="46" fill="url(#runwayMarks)"/>
            <text class="runway-number" x="78" y="226">09</text><text class="runway-number" x="922" y="226" text-anchor="end">27</text>
            <g class="runway-lights"><circle cx="54" cy="185" r="3"/><circle cx="160" cy="185" r="3"/><circle cx="270" cy="185" r="3"/><circle cx="380" cy="185" r="3"/><circle cx="500" cy="185" r="3"/><circle cx="620" cy="185" r="3"/><circle cx="730" cy="185" r="3"/><circle cx="840" cy="185" r="3"/><circle cx="946" cy="185" r="3"/></g>
            <path class="scene-taxiway" d="M500 244 V278 M280 244 Q280 278 345 282 M720 244 Q720 278 655 282"/>
            <g class="scene-terminal">
              <path d="M55 354h890v68H55z"/>
              <text x="500" y="402">TERMINAL · PASAJEROS</text>
            </g>
            <g class="scene-fingers">
              <g transform="translate(105 0)"><rect x="0" y="332" width="54" height="23"/><path d="M27 332v-49h56v19H42v30z"/><circle cx="87" cy="292" r="7"/></g>
              <g transform="translate(250 0)"><rect x="0" y="332" width="54" height="23"/><path d="M27 332v-49h56v19H42v30z"/><circle cx="87" cy="292" r="7"/></g>
              <g transform="translate(395 0)"><rect x="0" y="332" width="54" height="23"/><path d="M27 332v-49h56v19H42v30z"/><circle cx="87" cy="292" r="7"/></g>
              <g transform="translate(540 0)"><rect x="0" y="332" width="54" height="23"/><path d="M27 332v-49h56v19H42v30z"/><circle cx="87" cy="292" r="7"/></g>
              <g transform="translate(685 0)"><rect x="0" y="332" width="54" height="23"/><path d="M27 332v-49h56v19H42v30z"/><circle cx="87" cy="292" r="7"/></g>
              <g transform="translate(830 0)"><rect x="0" y="332" width="54" height="23"/><path d="M27 332v-49h56v19H42v30z"/><circle cx="87" cy="292" r="7"/></g>
            </g>
            <path class="scene-baggage-zone-line" d="M35 448 H965"/>
            <text class="scene-label scene-baggage-zone-label" x="500" y="474" text-anchor="middle">EQUIPAJES EN TRÁNSITO · MÁS NUEVO ARRIBA · MÁS ANTIGUO ABAJO</text>
            <text class="scene-label" x="24" y="177">ENTRADA OESTE · RWY 09</text><text class="scene-label" x="976" y="177" text-anchor="end">RWY 27 · ENTRADA ESTE</text>
            <text class="scene-label" x="500" y="267" text-anchor="middle">PLATAFORMA · 6 PASARELAS (FINGERS)</text>
            <text class="scene-note" x="500" y="323" text-anchor="middle">PUERTA ≠ PUESTO ≠ FINGER · SOLO SE VINCULAN CON DATO PUBLICADO</text>
          </svg>
          <svg class="scene-trails" id="sceneTrails" viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true"></svg>
          <div class="scene-aircraft-layer" id="sceneAircraft"></div>
          <div class="scene-source"><span></span> Aena + ADS‑B <b id="sceneMovementCount">0</b></div>
          <div class="scene-legend"><span><i class="live"></i>GPS real</span><span><i class="planned"></i>previsto</span><span><i class="flow"></i>flujo a cinta</span></div>
          <section class="scene-belts" aria-label="Cintas de equipajes de derecha a izquierda">
            <header><span>← SALA B · CINTA 8</span><strong>8 CINTAS · FLUJO DEL VUELO, NO RODAJE DEL AVIÓN</strong><span>CINTA 1 · SALA A →</span></header>
            <div class="scene-belts-grid" id="sceneBelts" aria-live="polite"></div>
          </section>
    </div>
    <section class="belt-changes-section d-none" id="beltChangesSection" aria-labelledby="beltChangesTitle">
      <header><div><strong id="beltChangesTitle">Cambios de cinta</strong><small>Primera asignación, cambio oficial y contexto observado</small></div><span class="badge text-bg-warning" id="beltChangesCount">0</span></header>
      <div class="belt-changes-strip" id="beltChangesStrip"></div>
    </section>
    <details class="flow-details">
      <summary>Ver desglose por fase</summary>
      <div class="airport-flow airport-flow-wide" id="airportFlow" aria-live="polite"></div>
    </details>
    </div>
  </section>

  <section class="panel mb-3 overflow-hidden radar-collapsed-panel">
    <button class="radar-toggle" type="button" data-bs-toggle="collapse" data-bs-target="#radarCollapse" aria-expanded="false" aria-controls="radarCollapse">
      <span><strong>Radar ADS‑B</strong><small id="radarToggleLabel">plegado · pulsa para abrir</small></span><b aria-hidden="true">⌄</b>
    </button>
    <div class="collapse" id="radarCollapse">
      <header class="panel-header d-flex align-items-center justify-content-between gap-2">
        <p class="mb-0 text-secondary small" id="mapStatus">Esperando posiciones OpenSky…</p>
        <button class="btn btn-sm btn-outline-light" id="fitMapButton" type="button">Encuadrar</button>
      </header>
      <div id="flightMap" role="application" aria-label="Mapa de aeronaves que llegan a Sevilla"></div>
    </div>
  </section>

  <section class="panel overflow-hidden radar-collapsed-panel" id="arrivalsPanel">
    <button class="radar-toggle" type="button" data-bs-toggle="collapse" data-bs-target="#arrivalsCollapse" aria-expanded="false" aria-controls="arrivalsCollapse">
      <span><strong>Todos los vuelos del día</strong><small id="arrivalsToggleLabel">plegado · cargando vuelos</small></span><b aria-hidden="true">⌄</b>
    </button>
    <div class="collapse" id="arrivalsCollapse">
      <header class="panel-header d-flex flex-wrap align-items-center justify-content-between gap-2">
        <div>
          <h1 class="h5 mb-1">Llegadas físicas · día completo</h1>
          <p class="mb-0 text-secondary" id="lastUpdated">Esperando datos…</p>
        </div>
        <div class="legend d-flex flex-wrap gap-2" aria-label="Leyenda">
          <span>🟢 estable</span><span>🟠 revisión</span><span>🔵 en vuelo</span><span>🔴 7/8</span><span>🟡 propuesta secundaria</span>
        </div>
      </header>

      <div id="errorAlert" class="alert alert-danger m-3 d-none" role="alert"></div>
      <div id="loadingState" class="loading-state"><div class="spinner-border text-success" role="status"></div><span>Actualizando tablero…</span></div>
      <div id="emptyState" class="empty-state d-none"><strong>No hay vuelos para estos filtros.</strong><span>Prueba otra fecha o elimina algún filtro.</span></div>

      <div class="table-responsive d-none" id="tableWrap">
        <table class="table table-hover align-middle mb-0 flights-table">
          <thead><tr>
            <th>Estado</th><th>Hora</th><th>Cinta</th><th>Origen</th><th>Vuelo físico</th>
            <th>ETA/Real</th><th>Intervalo</th><th>Afluencia sala</th><th>Fuente</th>
          </tr></thead>
          <tbody id="flightsBody"></tbody>
        </table>
      </div>
    </div>
  </section>
</main>

<aside class="toast-container canary-alert-stack" id="canaryAlertStack" aria-live="assertive" aria-atomic="false"></aside>

<div class="offcanvas offcanvas-end detail-drawer" tabindex="-1" id="flightDetail" aria-labelledby="flightDetailLabel">
  <div class="offcanvas-header border-bottom detail-drawer-header">
    <div><small class="text-secondary">Ficha del vuelo</small><h2 class="offcanvas-title h5" id="flightDetailLabel">Detalle</h2></div>
    <button type="button" class="detail-close" data-bs-dismiss="offcanvas">Cerrar</button>
  </div>
  <div class="detail-quick-bar" id="detailQuickBar" data-focus-surface hidden></div>
  <div class="offcanvas-body" id="detailBody"><div class="loading-state"><div class="spinner-border spinner-border-sm"></div></div></div>
  <div class="detail-close-bar">
    <button type="button" class="btn btn-light" data-bs-dismiss="offcanvas">Cerrar ficha</button>
  </div>
</div>

<div class="modal fade" id="settingsModal" tabindex="-1" aria-labelledby="settingsModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content settings-modal">
      <div class="modal-header">
        <div><small class="text-secondary">AJUSTES</small><h2 class="modal-title h5" id="settingsModalLabel">Cintas y noche</h2></div>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
      </div>
      <div class="modal-body">
        <p class="text-secondary mb-3">La nube enseña las llegadas de la franja. El tiempo operativo es también lo que dura AHORA en Cintas en vivo (maletas en movimiento) tras la llegada. Se guarda en este teléfono.</p>
        <label class="form-label" for="spanWindowInput">Franja visible · nube</label>
        <div class="settings-window">
          <input type="range" id="spanWindowRange" min="10" max="90" step="5" aria-label="Franja visible de la nube">
          <div class="input-group">
            <span class="input-group-text">±</span>
            <input class="form-control" type="number" id="spanWindowInput" min="10" max="90" step="1" inputmode="numeric">
            <span class="input-group-text">min</span>
          </div>
        </div>
        <label class="form-label mt-3" for="greenWindowInput">Tiempo operativo · verdes 1–6</label>
        <div class="settings-window">
          <input type="range" id="greenWindowRange" min="5" max="60" step="5" aria-label="Tiempo operativo de cintas verdes">
          <div class="input-group">
            <span class="input-group-text">±</span>
            <input class="form-control" type="number" id="greenWindowInput" min="5" max="60" step="1" inputmode="numeric">
            <span class="input-group-text">min</span>
          </div>
        </div>
        <label class="form-label mt-3" for="redWindowInput">Tiempo operativo · rojas 7–8</label>
        <div class="settings-window">
          <input type="range" id="redWindowRange" min="5" max="60" step="5" aria-label="Tiempo operativo de cintas rojas">
          <div class="input-group">
            <span class="input-group-text">±</span>
            <input class="form-control" type="number" id="redWindowInput" min="5" max="60" step="1" inputmode="numeric">
            <span class="input-group-text">min</span>
          </div>
        </div>
        <label class="form-label mt-3" for="enterWindowInput">Aviso ENTRA · antes de la llegada</label>
        <div class="settings-window">
          <input type="range" id="enterWindowRange" min="1" max="15" step="1" aria-label="Minutos de aviso ENTRA antes de la llegada">
          <div class="input-group">
            <input class="form-control" type="number" id="enterWindowInput" min="1" max="15" step="1" inputmode="numeric">
            <span class="input-group-text">min</span>
          </div>
        </div>
        <label class="form-label mt-4" for="nightFromInput">Canarias noche · empieza a las</label>
        <p class="text-secondary small mb-2">Por defecto 22:00. Cuenta hasta las 01:59 del día operativo.</p>
        <div class="settings-window">
          <input type="range" id="nightFromRange" min="18" max="23" step="1" aria-label="Hora de inicio de la noche canaria">
          <div class="input-group">
            <input class="form-control" type="number" id="nightFromInput" min="18" max="23" step="1" inputmode="numeric">
            <span class="input-group-text">:00</span>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-light" id="resetCoincidenceWindows">Valores habituales</button>
        <button type="button" class="btn btn-success" data-bs-dismiss="modal">Listo</button>
      </div>
    </div>
  </div>
</div>

<div id="canaryPrintSheet" hidden></div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.js"></script>
<script src="assets/js/belt-alarm.js?v=<?= e((string)(@filemtime(__DIR__ . '/assets/js/belt-alarm.js') ?: '1')) ?>"></script>
<script src="assets/js/app.js?v=<?= e($jsVersion) ?>"></script>
</body>
</html>
