<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex,nofollow,noarchive">
  <meta name="referrer" content="no-referrer">
  <meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; img-src 'self'; base-uri 'none'; form-action 'none'">
  <title>Internet Positif | Rumah Kita Network</title>
  <link rel="icon" href="logo_baru.png" type="image/png">
  <style>
    * { box-sizing: border-box }
    body { margin: 0; color: #142b47; background: #f2f6fa; font: 16px/1.6 system-ui, sans-serif }
    main { width: min(940px, 92%); margin: auto; padding: clamp(24px, 7vh, 86px) 0 }
    header, footer, aside, a { display: flex; align-items: center; justify-content: space-between; gap: 16px }
    header { padding: 0 4px 24px; font-weight: 650 }
    img { width: min(156px, 40%); height: auto }
    article { overflow: hidden; background: white; border: 1px solid #dce5ee; border-radius: 26px; box-shadow: 0 20px 55px #1733510d }
    section { display: grid; grid-template-columns: 1fr 38%; align-items: center; padding: 6%; gap: 4%; background: radial-gradient(circle at 85% 40%,#edf7ff,transparent 42%) }
    small { color: #984307; background: #fff1e1; border-radius: 24px; padding: 6px 13px; font-weight: 700 }
    h1, p { overflow-wrap: anywhere }
    h1 { font-size: clamp(32px, 5vw, 52px); letter-spacing: -.045em; line-height: 1.08; margin: 22px 0 16px; text-wrap: balance }
    section p { white-space: pre-line }
    p { margin: 0; color: #475d73 }
    .art { width: 100% }
    aside { margin: 0 6%; padding: 30px 0; border-top: 1px solid #dce5ee }
    aside p { font-size: 14px; max-width: 465px; margin-top: 5px }
    a { color: white; background: #124da0; padding: 13px 20px; border-radius: 12px; text-decoration: none; font-weight: 600; font-size: 15px; justify-content: center; gap: 10px; flex-shrink: 0 }
    a:hover { background: #0a387b }
    a:focus-visible { outline: 3px solid #ed8518; outline-offset: 4px }
    footer { font-size: 13px; color: #52667a; padding: 20px 4px }
    @media(max-width: 700px) {
      section { display: flex; flex-direction: column-reverse; gap: 14px; padding: 18px 7% 28px }
      .art { width: 156px }
      aside, footer { flex-direction: column; align-items: stretch }
      aside { margin: 0 7%; padding: 22px 0 }
      footer { gap: 2px; text-align: center }
      header { font-size: 14px; padding-bottom: 16px }
      h1 { margin: 16px 0 12px }
    }
  </style>
</head>
<body>
  <main>
    <header><img src="logo_baru.png" alt="Rumah Kita Network"> Internet Positif</header>
    <article>
      <section>
        <div>
          <small>Penyaringan konten</small>
          <h1>{{ $title }}</h1>
          <p>{{ $message }}</p>
        </div>
        <svg class="art" viewBox="0 0 300 270" fill="none" aria-hidden="true">
          <defs>
            <linearGradient id="blue" x2=".7" y2="1">
              <stop stop-color="#438df1"/><stop offset="1" stop-color="#123e89"/>
            </linearGradient>
          </defs>
          <circle cx="150" cy="132" r="118" fill="#e0efff"/>
          <g stroke="#a1c5eb" stroke-width="1.5">
            <circle cx="150" cy="132" r="130" stroke-dasharray="4 7"/>
            <ellipse cx="150" cy="132" rx="146" ry="51" transform="rotate(-22 150 132)"/>
          </g>
          <circle cx="42" cy="209" r="7" fill="#f1891d"/>
          <circle cx="267" cy="61" r="8" fill="#2266bc"/>
          <path d="M150 28Q195 58 238 63V121Q238 195 150 239Q62 195 62 121V63Q105 58 150 28Z" fill="url(#blue)" stroke="white" stroke-width="6"/>
          <path d="M150 43Q190 68 222 74V121Q222 184 150 222Z" fill="#fff" opacity=".09"/>
          <path d="M126 122V107a24 24 0 0 1 48 0V122" stroke="white" stroke-width="10"/>
          <rect x="109" y="117" width="82" height="61" rx="13" fill="#ffac42"/>
          <path d="M150 145V158" stroke="#173660" stroke-width="8" stroke-linecap="round"/>
          <circle cx="150" cy="142" r="8" fill="#173660"/>
        </svg>
      </section>
      <aside aria-label="Peninjauan pemblokiran">
        <div>
          <strong>Merasa situs ini salah diblokir?</strong>
          <p>Kirim nama domain saja lewat WhatsApp, misalnya contoh.id. Hindari mengirim tautan lengkap, kata sandi, atau kode OTP.</p>
        </div>
        <a href="https://wa.me/{{ $phone }}?text=Halo%20Rumah%20Kita%20Network%2C%20mohon%20tinjau%20pemblokiran%20domain%20berikut%3A%20" rel="noopener noreferrer" target="_blank">
          <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
            <path d="M4 17a10 10 0 1 1 4 4l-6 1Z"/><path d="M7 10h10M7 14h7"/>
          </svg>
          Ajukan peninjauan
        </a>
      </aside>
    </article>
    <footer><span>Rumah Kita Network</span><span>WhatsApp layanan pelanggan · +{{ $phone }}</span></footer>
  </main>
</body>
</html>
