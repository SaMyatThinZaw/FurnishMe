<?php

http_response_code(403);
require_once __DIR__ . '/../../app/url.php';
try {
    $shopUrl = app_url('shop.php');
    $homeUrl = app_url('index.php');
} catch (Throwable) {
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Access denied.');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#eee5d8">
    <title>Access Denied | FurnishMe</title>
    <?php require_once __DIR__ . '/../../components/favicon.php'; ?>
    <style>
        :root {
            color-scheme: light;
            --cream: #f5f0e8;
            --paper: #fffdf8;
            --sand: #e6d7c4;
            --clay: #ad6948;
            --brown: #51382c;
            --ink: #2d2925;
            --muted: #76685d;
        }

        * { box-sizing: border-box; }

        body {
            min-width: 320px;
            min-height: 100vh;
            min-height: 100svh;
            margin: 0;
            display: grid;
            place-items: center;
            padding: clamp(16px, 4vw, 48px);
            color: var(--ink);
            font-family: "Aptos", "Segoe UI", sans-serif;
            background:
                radial-gradient(ellipse at 12% 18%, rgba(255, 255, 255, .88), transparent 34%),
                radial-gradient(ellipse at 90% 85%, rgba(198, 151, 112, .22), transparent 30%),
                linear-gradient(135deg, #eee5d8, var(--cream) 52%, #e9dfd2);
            background-size: 120% 120%;
            animation: room-light 18s ease-in-out infinite alternate;
        }

        .experience {
            width: min(100%, 1120px);
            min-height: min(640px, calc(100svh - 96px));
            display: grid;
            grid-template-columns: minmax(0, .92fr) minmax(0, 1.08fr);
            overflow: hidden;
            border: 1px solid rgba(81, 56, 44, .16);
            border-radius: 8px;
            background: rgba(255, 253, 248, .78);
            box-shadow: 0 32px 90px rgba(69, 49, 36, .16), 0 4px 14px rgba(69, 49, 36, .08);
            backdrop-filter: blur(14px);
        }

        .story {
            position: relative;
            z-index: 1;
            display: flex;
            flex-direction: column;
            align-items: flex-start;
            justify-content: center;
            padding: clamp(28px, 5vw, 68px);
        }

        .brand {
            margin: 0 0 auto;
            color: var(--brown);
            font-family: Georgia, "Times New Roman", serif;
            font-size: 1.2rem;
            font-weight: 700;
        }

        .brand span { color: var(--clay); font-style: italic; }

        .eyebrow {
            margin: 42px 0 12px;
            color: var(--clay);
            font-size: .72rem;
            font-weight: 800;
            letter-spacing: .16em;
            text-transform: uppercase;
        }

        .code {
            margin: 0 0 12px -5px;
            color: var(--brown);
            font-family: Georgia, "Times New Roman", serif;
            font-size: clamp(6.4rem, 13vw, 10.5rem);
            font-weight: 400;
            line-height: .76;
            letter-spacing: 0;
            animation: number-arrive 800ms cubic-bezier(.2, .8, .2, 1) both;
        }

        h1 {
            margin: 24px 0 14px;
            color: var(--brown);
            font-family: Georgia, "Times New Roman", serif;
            font-size: clamp(2rem, 4vw, 3.4rem);
            font-weight: 400;
            line-height: 1.04;
        }

        .lead, .secondary { max-width: 360px; margin: 0; line-height: 1.65; }
        .lead { color: var(--ink); font-size: 1.1rem; }
        .secondary { margin-top: 8px; color: var(--muted); font-size: .95rem; }

        .actions { display: flex; flex-wrap: wrap; gap: 12px; margin-top: 30px; }

        .button {
            min-height: 48px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0 20px;
            border: 1px solid var(--brown);
            border-radius: 3px;
            color: var(--brown);
            font-size: .9rem;
            font-weight: 700;
            text-decoration: none;
            transition: transform 180ms ease, background-color 180ms ease, color 180ms ease, box-shadow 180ms ease;
        }

        .button:hover { transform: translateY(-2px); box-shadow: 0 8px 18px rgba(81, 56, 44, .16); }
        .button:focus-visible { outline: 3px solid var(--clay); outline-offset: 4px; }
        .primary { color: var(--paper); background: var(--brown); }
        .primary:hover { border-color: var(--clay); background: var(--clay); }
        .outline { background: transparent; }
        .outline:hover { background: #f0e5d8; }

        .scene {
            position: relative;
            min-height: 590px;
            display: grid;
            place-items: center;
            overflow: hidden;
            background:
                linear-gradient(145deg, rgba(255,255,255,.28), transparent 40%),
                linear-gradient(155deg, #d5c1aa, #b99170 60%, #9b7258);
        }

        .scene::before {
            position: absolute;
            inset: 8% 9%;
            border: 1px solid rgba(255, 250, 240, .52);
            content: "";
        }

        .scene::after {
            position: absolute;
            right: -15%;
            bottom: -19%;
            width: 78%;
            aspect-ratio: 1;
            border: 1px solid rgba(255, 250, 240, .24);
            border-radius: 50%;
            content: "";
        }

        .room-label {
            position: absolute;
            top: 12%;
            left: 13%;
            z-index: 2;
            color: rgba(255, 253, 248, .9);
            font-size: .66rem;
            font-weight: 700;
            letter-spacing: .18em;
            text-transform: uppercase;
        }

        .doorway {
            position: relative;
            width: min(64%, 330px);
            height: min(68%, 470px);
            min-height: 390px;
            margin-top: 8%;
            border: 1px solid rgba(255, 250, 241, .76);
            border-bottom: 0;
            border-radius: 170px 170px 0 0;
            background: linear-gradient(90deg, rgba(71, 48, 37, .28), rgba(255,255,255,.11) 14%, rgba(255,255,255,.04) 82%, rgba(71,48,37,.2));
            box-shadow: 18px 22px 48px rgba(62, 43, 32, .16), inset 0 0 0 11px rgba(255, 249, 240, .12);
        }

        .door {
            position: absolute;
            inset: 18px 18px 0;
            border: 1px solid rgba(255, 249, 240, .42);
            border-bottom: 0;
            border-radius: 150px 150px 0 0;
            background: linear-gradient(110deg, #684a39, #795740 56%, #604433);
            box-shadow: inset 12px 0 20px rgba(255,255,255,.06), inset -14px 0 24px rgba(40,25,18,.16);
        }

        .door::before, .door::after {
            position: absolute;
            top: 38%;
            bottom: 0;
            width: 1px;
            background: rgba(237, 212, 184, .2);
            content: "";
        }

        .door::before { left: 22%; }
        .door::after { right: 22%; }

        .lock-plaque {
            position: absolute;
            top: 52%;
            right: 14%;
            width: 68px;
            height: 84px;
            display: grid;
            place-items: center;
            border: 1px solid rgba(245, 220, 180, .7);
            border-radius: 34px 34px 8px 8px;
            background: linear-gradient(145deg, #d6b77e, #a97c4c);
            box-shadow: 0 10px 24px rgba(32, 22, 16, .2), inset 0 1px rgba(255,255,255,.42);
            transform: translateX(50%);
        }

        .lock-plaque svg { width: 34px; height: 40px; }

        .threshold {
            position: absolute;
            right: -16%;
            bottom: 0;
            left: -16%;
            height: 28px;
            border: 1px solid rgba(255, 250, 241, .65);
            background: linear-gradient(#d4b89c, #b68e70);
            box-shadow: 0 10px 24px rgba(55, 37, 27, .22);
        }

        .scene-note {
            position: absolute;
            right: 11%;
            bottom: 13%;
            color: rgba(255, 253, 248, .88);
            font-family: Georgia, "Times New Roman", serif;
            font-size: .95rem;
            font-style: italic;
        }

        @keyframes room-light { to { background-position: 100% 60%; } }
        @keyframes number-arrive { from { opacity: 0; transform: translateY(12px); } to { opacity: 1; transform: translateY(0); } }

        @media (max-width: 760px) {
            body { place-items: start center; }
            .experience { min-height: 0; grid-template-columns: 1fr; }
            .scene { min-height: 400px; grid-row: 1; }
            .doorway { width: min(55%, 270px); min-height: 330px; }
            .story { padding: 30px clamp(24px, 7vw, 52px) 38px; }
            .brand { margin-bottom: 8px; }
            .eyebrow { margin-top: 28px; }
            .code { font-size: clamp(6rem, 21vw, 8.5rem); }
        }

        @media (max-width: 440px) {
            body { padding: 12px; }
            .experience { border-radius: 5px; }
            .scene { grid-row: auto; min-height: 300px; }
            .doorway { width: 57%; min-height: 245px; }
            .lock-plaque { width: 56px; height: 72px; }
            .story { padding: 24px 22px 28px; }
            .actions { width: 100%; }
            .button { flex: 1 1 100%; }
        }

        @media (max-height: 800px) and (min-width: 761px) {
            body { padding-block: 18px; }
            .experience { min-height: 0; }
            .story { padding-block: 32px; }
            .eyebrow { margin-top: 24px; }
            .code { font-size: clamp(6rem, 11vw, 8.5rem); }
            .scene { min-height: 520px; }
            .doorway { min-height: 400px; }
        }

        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after { scroll-behavior: auto !important; animation-duration: .01ms !important; animation-iteration-count: 1 !important; transition-duration: .01ms !important; }
        }

    </style>
</head>
<body>
    <main class="experience" aria-labelledby="page-title">
        <section class="story">
            <p class="brand">Furnish<span>Me</span></p>
            <p class="eyebrow">The private collection</p>
            <p class="code" aria-label="Error 403">403</p>
            <h1 id="page-title">Access Denied</h1>
            <p class="lead">You’ve reached a private room.</p>
            <p class="secondary">This area is reserved for FurnishMe administrators.</p>
            <nav class="actions" aria-label="Helpful links">
                <a class="button primary" href="<?= htmlspecialchars($shopUrl, ENT_QUOTES, 'UTF-8') ?>">Back to Shop</a>
                <a class="button outline" href="<?= htmlspecialchars($homeUrl, ENT_QUOTES, 'UTF-8') ?>">Go Home</a>
            </nav>
        </section>
        <aside class="scene" aria-label="A locked door to a private showroom">
            <span class="room-label">Room no. 03 · Private</span>
            <div class="doorway" aria-hidden="true">
                <div class="door">
                    <div class="lock-plaque">
                        <svg viewBox="0 0 36 44" fill="none" aria-hidden="true">
                            <path d="M9 19v-7a9 9 0 0 1 18 0v7" stroke="#51382c" stroke-width="2.4"/>
                            <rect x="4" y="18" width="28" height="23" rx="4" fill="#51382c"/>
                            <circle cx="18" cy="28" r="2.4" fill="#e7c991"/>
                            <path d="M18 30v4" stroke="#e7c991" stroke-width="2" stroke-linecap="round"/>
                        </svg>
                    </div>
                </div>
                <div class="threshold"></div>
            </div>
            <span class="scene-note">By invitation only</span>
        </aside>
    </main>
</body>
</html>
