<!doctype html>
<html lang="es-MX">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#fcfbf8">
  <meta name="description" content="Conoce Feria: tu billetera para enviar, recibir y pagar. Descubre sus servicios para personas y negocios, y la cripto MX$.">
  <meta property="og:title" content="Feria · Tu feria. Así de simple.">
  <meta property="og:description" content="Tu billetera, tus movimientos y nuevas maneras de mover tu feria.">
  <meta property="og:type" content="website">
  <title>Feria · Tu feria. Así de simple.</title>
  <link rel="icon" href="{{ asset('feria-landing-favicon.png') }}" type="image/png">
  @vite(['resources/css/landing.css', 'resources/js/landing.js'])
</head>
<body data-wallet-url="{{ route('login') }}">
  <a class="skip-link" href="#contenido">Ir al contenido</a>
  <header class="site-header">
    <div class="container header-inner">
      <a class="brand" href="#inicio" aria-label="Feria, inicio"><img src="{{ asset('feria-landing-logo.png') }}" alt="Feria" width="164" height="44"></a>
      <button id="menu-toggle" class="menu-toggle" type="button" aria-controls="site-menu" aria-expanded="false" aria-label="Abrir menú"><span></span><span></span></button>
      <nav id="site-menu" class="site-menu" aria-label="Navegación principal">
        <a href="#servicios" data-close-menu>Servicios</a>
        <a href="#negocios" data-close-menu>Negocios</a>
        <a href="#mx" data-close-menu>MX$</a>
        <a class="nav-entry" href="{{ route('login') }}" target="_blank" rel="noopener noreferrer" data-close-menu>Entrar<span class="sr-only"> a la billetera, en otra pestaña</span></a>
      </nav>
    </div>
  </header>

  <main id="contenido">
    <section id="inicio" class="hero container" aria-labelledby="hero-title">
      <div class="hero-copy">
        <h1 id="hero-title">Tu feria.<br>Así de simple.</h1>
        <p>Tu billetera para enviar,<br class="mobile-break"> recibir y pagar.</p>
        <a class="button" href="#billetera">Conoce Feria</a>
      </div>
      <div class="hero-product">
        <div id="wallet-demo" class="phone" aria-label="Vista ilustrativa e interactiva de la billetera Feria">
          <div class="phone-screen">
            <div class="phone-status" aria-hidden="true"><span>9:41</span><span class="dynamic-island"></span><span class="status-icons"><svg viewBox="0 0 18 14"><path d="M1 12V9h3v3zm4 0V6h3v6zm4 0V3h3v9zm4 0V0h3v12z" fill="currentColor"/></svg><svg viewBox="0 0 20 14"><path d="M2 4a12 12 0 0 1 16 0M5 7a8 8 0 0 1 10 0M8 10a3 3 0 0 1 4 0" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><circle cx="10" cy="13" r="1" fill="currentColor"/></svg><svg viewBox="0 0 25 13"><rect x="1" y="1" width="20" height="11" rx="3" fill="none" stroke="currentColor"/><rect x="3" y="3" width="16" height="7" rx="1" fill="currentColor"/><path d="M23 4v5" stroke="currentColor" stroke-width="2"/></svg></span></div>
            <div class="phone-app">
              <img class="phone-logo" src="{{ asset('feria-landing-logo.png') }}" alt="Feria" width="128" height="34">
              <div id="wallet-overview">
                <div id="wallet-asset-panel" class="wallet-balance" role="tabpanel">
                  <p class="balance-label">Tu saldo</p>
                  <p class="balance-number"><span id="wallet-balance">1,250.00</span> <span id="wallet-unit">USDC</span></p>
                  <p id="wallet-asset-description" class="demo-note">Datos ilustrativos</p>
                </div>
                <div class="wallet-actions">
                  <button type="button" data-wallet-action="send">Mandar</button>
                  <button type="button" data-wallet-action="receive">Recibir</button>
                </div>
                <div class="asset-list" role="tablist" aria-label="Ver activo">
                  <button class="asset-tab" type="button" role="tab" aria-selected="true" data-asset="USDC"><span>USDC</span><span class="asset-marker" aria-hidden="true"></span></button>
                  <button class="asset-tab" type="button" role="tab" aria-selected="false" tabindex="-1" data-asset="USDT"><span>USDT</span><span class="asset-marker" aria-hidden="true"></span></button>
                  <button class="asset-tab" type="button" role="tab" aria-selected="false" tabindex="-1" data-asset="MX$"><span>MX$</span><span class="asset-marker" aria-hidden="true"></span></button>
                </div>
              </div>
              <div id="wallet-action-view" class="wallet-action-view" hidden>
                <button id="wallet-back" class="text-button wallet-back" type="button">Volver</button>
                <h2 id="wallet-action-title" tabindex="-1"></h2>
                <p id="wallet-action-copy"></p>
                <a class="button button-small" href="{{ route('login') }}" target="_blank" rel="noopener noreferrer">Ir a mi billetera</a>
                <p id="wallet-action-note" class="demo-note"></p>
              </div>
            </div>
            <div class="home-indicator" aria-hidden="true"></div>
          </div>
        </div>
      </div>
    </section>

    <div class="container sections">
      <section id="billetera" class="section section-split" aria-labelledby="wallet-title">
        <h2 id="wallet-title">Tu billetera.<br>Tu Feria.</h2>
        <div class="section-copy">
          <p class="lead">Tus activos y tus operaciones,<br class="desktop-break"> en un mismo lugar.</p>
          <div class="asset-names" aria-label="Activos del ecosistema"><span>USDC</span><span>USDT</span><span>MX$</span></div>
          <a class="text-link" href="{{ route('login') }}" target="_blank" rel="noopener noreferrer">Conocer la billetera</a>
        </div>
      </section>

      <section id="enviar-recibir" class="section section-split section-send" aria-label="Enviar y recibir">
        <div><h2>Manda una feria.</h2><p>A tus contactos o a otra billetera.</p></div>
        <div><h2>Recibe otra.</h2><p>Comparte tus datos o tu QR.</p></div>
      </section>

      <section id="servicios" class="section services-section" aria-labelledby="services-title">
        <h2 id="services-title">Mueve tu feria a tu manera.</h2>
        <div class="three-columns service-list">
          <div><h3>Pagar</h3><p>Revisa y confirma.</p></div>
          <div><h3>Agregar fondos</h3><p>Conoce tus opciones de fondeo.</p></div>
          <div><h3>Remesas</h3><p>Cerca, aunque estés lejos.</p></div>
        </div>
      </section>

      <section id="negocios" class="section section-split business-section" aria-labelledby="business-title">
        <div><h2 id="business-title">Tu negocio también<br>mueve feria.</h2><p>Cobros y pagos con todo a la vista.</p><button class="text-link" type="button" data-dialog="business">Conocer Feria para negocios</button></div>
        <ul class="business-list"><li>Cobra con QR o enlace</li><li>Paga a proveedores</li><li>Organiza pagos por lote</li></ul>
      </section>

      <section id="mx" class="section section-split mx-section" aria-labelledby="mx-title">
        <div class="mx-symbol" aria-hidden="true">MX$</div>
        <div><h2 id="mx-title"><span class="sr-only">MX$: </span>La cripto de Feria.</h2><p>En desarrollo</p><button class="text-link" type="button" data-dialog="mx">Conocer MX$</button></div>
      </section>

      <section id="movimientos" class="section activity-section" aria-labelledby="activity-title">
        <h2 id="activity-title">Cada movimiento, a la vista.</h2>
        <p>Estados, historial y comprobantes.</p>
        <div class="activity-example" aria-label="Ejemplo de un movimiento">
          <span class="activity-date">Hoy</span><span class="activity-description">Envío a contacto</span><span class="activity-status">En proceso</span><a class="text-link" href="{{ route('login') }}" target="_blank" rel="noopener noreferrer">Ver movimientos</a>
        </div>
        <p class="caption">Ejemplo ilustrativo</p>
      </section>

      <section id="como-funciona" class="section steps-section" aria-labelledby="steps-title">
        <h2 id="steps-title">Tres pasos. Así de simple.</h2>
        <ol class="three-columns steps-list"><li>Entra a tu cuenta</li><li>Elige tu operación</li><li>Revisa y confirma</li></ol>
      </section>

      <section class="section closing-section" aria-labelledby="closing-title">
        <h2 id="closing-title">Tu feria se mueve contigo.</h2>
        <a class="button" href="{{ route('login') }}" target="_blank" rel="noopener noreferrer">Conoce Feria</a>
      </section>
    </div>
  </main>

  <footer class="site-footer container">
    <div class="footer-top"><a class="brand" href="#inicio" aria-label="Volver al inicio"><img src="{{ asset('feria-landing-logo.png') }}" alt="Feria" width="124" height="33" loading="lazy"></a><nav aria-label="Información"><button class="footer-link" type="button" data-dialog="help">Ayuda</button><button class="footer-link" type="button" data-dialog="terms">Términos</button><button class="footer-link" type="button" data-dialog="privacy">Privacidad</button></nav></div>
    <p class="footer-note">Propuesta de Feria · Datos ilustrativos · Servicios sujetos a disponibilidad.</p>
  </footer>

  <dialog id="info-dialog" class="info-dialog" aria-labelledby="dialog-title">
    <button type="button" class="dialog-close" data-dialog-close aria-label="Cerrar"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
    <h2 id="dialog-title"></h2>
    <div id="dialog-content"></div>
  </dialog>
</body>
</html>
