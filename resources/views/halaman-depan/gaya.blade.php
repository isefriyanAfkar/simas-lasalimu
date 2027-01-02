<style>
    @font-face { font-family: 'Plus Jakarta Sans'; font-style: normal; font-weight: 400 800; font-display: swap; src: url('{{ asset('fonts/plus-jakarta-sans/plus-jakarta-sans-latin.woff2') }}') format('woff2'); }
    *, *::before, *::after { box-sizing: border-box; }
    html { scroll-behavior: smooth; }
    body { margin: 0; font-family: 'Plus Jakarta Sans', system-ui, -apple-system, 'Segoe UI', Roboto, Arial, sans-serif; font-size: 16px; line-height: 1.5; background: #fff; color: #2a1416; overflow-wrap: break-word; }
    a { color: #b3161b; }
    a:focus-visible, summary:focus-visible, button:focus-visible { outline: 3px solid currentColor; outline-offset: 2px; }
    h1, h2, h3, p, dd { overflow-wrap: anywhere; }
    .wadah { max-width: 1200px; margin: 0 auto; padding: 0 24px; }
    .lompat { position: absolute; left: -9999px; }
    .lompat:focus { left: 12px; top: 12px; z-index: 20; background: #fff; padding: 12px 16px; border-radius: 8px; }

    .kepala { position: relative; background: #fff; }
    .kepala > .wadah { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding-top: 14px; padding-bottom: 14px; }
    .merek { display: flex; align-items: center; gap: 12px; min-width: 0; font-size: 18px; font-weight: 800; line-height: 1.2; }
    .merek img { width: 48px; height: 48px; object-fit: contain; flex-shrink: 0; }
    .merek span { min-width: 0; overflow-wrap: anywhere; }
    .menu-lebar { display: flex; align-items: center; gap: 22px; font-weight: 600; flex-shrink: 0; }
    .menu-lebar a, .menu-hp nav a { text-decoration: none; color: #2a1416; }
    .menu-lebar a { padding: 12px 0; }
    .kepala nav a.tombol-masuk { background: #b3161b; color: #fff; border-radius: 10px; padding: 13px 20px; font-weight: 700; }
    .menu-hp { display: none; flex-shrink: 0; }
    .menu-hp summary { list-style: none; cursor: pointer; display: flex; align-items: center; min-height: 46px; padding: 0 18px; border-radius: 10px; background: #b3161b; color: #fff; font-weight: 700; }
    .menu-hp summary::-webkit-details-marker { display: none; }
    .menu-hp nav { position: absolute; left: 0; right: 0; top: 100%; z-index: 10; display: flex; flex-direction: column; padding: 4px 24px 20px; background: #fff; box-shadow: 0 12px 24px rgba(0, 0, 0, 0.18); font-size: 18px; font-weight: 600; }
    .menu-hp nav a { padding: 13px 0; }
    .kepala .menu-hp nav a.tombol-masuk { margin-top: 8px; text-align: center; }
    @media (max-width: 1020px) { .menu-lebar { display: none; } .menu-hp { display: block; } }

    .hero { background: #b3161b; color: #fff; }
    .hero a:focus-visible, .deretan:focus-visible { outline-color: #fff; }
    .deretan { display: flex; overflow-x: auto; scroll-snap-type: x mandatory; overscroll-behavior-x: contain; }
    .deretan:focus-visible { outline: 3px solid #fff; outline-offset: -6px; }
    .slide { position: relative; flex: 0 0 100%; min-width: 0; min-height: clamp(560px, 43vw, 760px); scroll-snap-align: start; }
    .slide .gambar { position: absolute; top: 0; right: 0; width: 50%; height: 100%; object-fit: cover; }
    .slide .ilus { position: absolute; left: 0; bottom: 0; display: block; width: 100%; height: clamp(380px, 31.5vw, 560px); }
    .slide > .wadah { position: relative; z-index: 1; width: 100%; }
    .slide .teks { max-width: 540px; padding: clamp(40px, 5vw, 72px) 0 32px; }
    .slide.berfoto .teks { max-width: min(540px, calc(50% - 24px)); }
    .slide h1, .slide h2 { margin: 0; font-size: clamp(34px, 4.5vw, 58px); font-weight: 800; line-height: 1.08; letter-spacing: -0.03em; text-wrap: balance; }
    .slide p { max-width: 42ch; margin: 20px 0 0; font-size: 19px; line-height: 1.55; white-space: pre-line; }
    .slide a.tombol-slide { display: inline-flex; align-items: center; min-height: 56px; margin-top: 28px; padding: 0 24px; border-radius: 12px; background: #fff; color: #9a1015; font-size: 17px; font-weight: 800; text-decoration: none; }
    .berkendali .deretan { scrollbar-width: none; }
    .kendali { background: #5f080d; }
    .kendali > .wadah { display: flex; align-items: center; gap: 12px; padding-top: 14px; padding-bottom: 14px; }
    .kendali button { border: 0; background: none; color: #fff; font: inherit; cursor: pointer; }
    .kendali .bulat { display: flex; flex-shrink: 0; align-items: center; justify-content: center; width: 48px; height: 48px; padding: 0; border: 2px solid #c98a8d; border-radius: 24px; }
    .deret-titik { display: flex; margin-left: 4px; }
    .kendali .titik { display: flex; align-items: center; height: 48px; padding: 0 5px; }
    .titik span { display: block; width: 10px; height: 10px; border-radius: 5px; background: #d9a3a5; }
    .titik[aria-current] span { width: 32px; background: #ffc83d; }
    .kendali .jeda { min-height: 48px; margin-left: auto; padding: 0 4px; font-weight: 700; }
    .kendali .jeda[hidden] { display: none; }
    @media (max-width: 400px) { .kendali > .wadah { gap: 8px; padding-left: 16px; padding-right: 16px; } }
    @media (max-width: 860px) {
        .slide { display: flex; flex-direction: column; min-height: 0; }
        .slide.berfoto .teks { max-width: 540px; }
        .slide .gambar, .slide .ilus { position: static; width: 100%; height: 236px; margin-top: auto; flex-shrink: 0; order: 1; }
        .slide .ilus { height: clamp(200px, 32.3vw, 300px); }
    }

    .akses { background: #5f080d; }
    .akses ul { list-style: none; max-width: 1200px; margin: 0 auto; padding: 12px 24px 40px; display: grid; grid-template-columns: repeat(auto-fit, minmax(min(230px, 100%), 1fr)); gap: 12px; }
    .akses li { min-width: 0; }
    .akses a { display: block; height: 100%; padding: 22px; border-radius: 16px; background: #fff; color: #2a1416; text-decoration: none; }
    .akses strong { display: block; font-size: 19px; font-weight: 800; }
    .akses span { display: block; margin-top: 6px; line-height: 1.45; color: #5a4043; }

    .akses a.utama { background: #ffc83d; }
    .akses a.utama span { color: #2a1416; }
    @media (min-width: 500px) and (max-width: 1019px) { .akses ul:has(> li:nth-child(4)) { grid-template-columns: repeat(2, minmax(0, 1fr)); } }

    .judul-bagian { margin: 0; font-size: clamp(30px, 3.6vw, 44px); font-weight: 800; line-height: 1.12; letter-spacing: -0.025em; text-wrap: balance; }

    .profil { display: flex; flex-wrap: wrap; align-items: center; gap: 32px 64px; padding-top: clamp(56px, 7vw, 96px); padding-bottom: clamp(56px, 7vw, 96px); }
    .potret { flex: 1 1 280px; max-width: 400px; min-width: 0; }
    .potret img, .potret .panel { display: block; width: 100%; aspect-ratio: 4 / 5; border-radius: 20px; object-fit: cover; }
    .potret .panel { display: flex; align-items: center; justify-content: center; padding: 24px; background: #b3161b; color: #fff; font-size: 26px; font-weight: 800; text-align: center; overflow-wrap: anywhere; }
    .uraian { flex: 2 1 320px; min-width: 0; }
    .sambutan { max-width: 56ch; margin: 18px 0; font-size: 19px; line-height: 1.65; white-space: pre-line; }
    .nama { margin: 0; font-size: 18px; font-weight: 800; }
    .jabatan { margin: 2px 0 0; color: #5a4043; }
    .angka { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(130px, 100%), 1fr)); gap: 20px 16px; margin: 32px 0 0; padding-top: 24px; border-top: 2px solid #b3161b; }
    .angka div { display: flex; flex-direction: column-reverse; justify-content: flex-end; min-width: 0; }
    .angka dt { color: #5a4043; }
    .angka dd { margin: 0; font-size: clamp(30px, 2.8vw, 36px); font-weight: 800; color: #b3161b; }
    @media (max-width: 680px) {
        .potret { flex-basis: 100%; }
        .potret .panel { aspect-ratio: auto; min-height: 120px; }
    }

    .daftar { background: #ffc83d; }
    .daftar > .wadah { padding-top: clamp(52px, 6vw, 80px); padding-bottom: clamp(52px, 6vw, 80px); }
    .pokok { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: flex-end; gap: 20px; }
    .pokok > div { flex: 1 1 280px; min-width: 0; }
    .status { margin: 12px 0 0; font-size: 19px; font-weight: 700; }
    .daftar a.tombol-daftar { display: inline-flex; align-items: center; min-height: 56px; padding: 0 24px; border-radius: 12px; background: #7d0c12; color: #fff; font-size: 17px; font-weight: 800; text-decoration: none; }
    .keterangan { margin: 28px 0 0; padding: 20px max(0px, calc(100% - 70ch)) 0 0; border-top: 3px solid #2a1416; font-size: 18px; white-space: pre-line; }

    .layanan { background: #fbf1f1; }
    .layanan > .wadah { padding-top: clamp(56px, 6vw, 88px); padding-bottom: clamp(56px, 6vw, 88px); }
    .layanan > .wadah > p { margin: 10px 0 32px; font-size: 18px; line-height: 1.55; color: #5a4043; }
    .layanan ul { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(auto-fit, minmax(min(300px, 100%), 1fr)); gap: 16px; }
    .layanan li { position: relative; display: flex; gap: 18px; align-items: flex-start; min-width: 0; padding: 24px; border-radius: 18px; background: #fff; }
    .layanan svg { flex-shrink: 0; }
    .layanan li div { min-width: 0; }
    .layanan h3 { margin: 0; font-size: 20px; font-weight: 800; }
    .layanan li p { margin: 6px 0; color: #5a4043; }
    .layanan li a { display: inline-flex; align-items: center; min-height: 44px; font-weight: 700; text-decoration: none; }
    .layanan li a::after { content: ''; position: absolute; inset: 0; border-radius: 18px; }
    .layanan .tutup { display: inline-flex; align-items: center; min-height: 44px; font-weight: 700; color: #5a4043; }

    .kaki { background: #5f080d; color: #fff; }
    .kaki > .wadah { padding-top: clamp(52px, 6vw, 80px); padding-bottom: 32px; }
    .kaki dl { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(280px, 100%), 1fr)); gap: 16px 56px; margin: 24px 0 0; font-size: 17px; }
    .kaki dt { font-size: 16px; color: #f3c3c5; }
    .kaki dd { margin: 0; font-weight: 700; white-space: pre-line; }
    .kaki a { color: #fff; }
    .kaki dd a { display: inline-block; padding: 10px 0; }
    .kaki a.tombol-peta { display: inline-flex; align-items: center; min-height: 48px; margin-top: 24px; padding: 0 22px; border-radius: 12px; background: #fff; color: #9a1015; font-weight: 800; text-decoration: none; }
    .kaki-nama { margin: 44px 0 0; padding-top: 20px; border-top: 1px solid #98383c; color: #f3c3c5; }
    .kaki.ringkas > .wadah { padding-top: 24px; padding-bottom: 24px; }
    .kaki.ringkas .kaki-nama { margin: 0; padding: 0; border: 0; }

    @media (prefers-reduced-motion: reduce) { html { scroll-behavior: auto; } }
</style>
