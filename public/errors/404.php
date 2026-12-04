<?php

http_response_code(404);
require_once __DIR__ . '/../../app/url.php';
try {
    $shopUrl = app_url('shop.php');
    $homeUrl = app_url('index.php');
} catch (Throwable) {
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Page not found.');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#f0e8dc">
    <title>Page Not Found | FurnishMe</title>
    <?php require_once __DIR__ . '/../../components/favicon.php'; ?>
    <style>
        :root {
            color-scheme: light;
            --cream: #f5f0e8;
            --paper: #fffdf8;
            --sand: #e8d9c5;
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
                linear-gradient(145deg, rgba(255,255,255,.4), transparent 42%),
                linear-gradient(150deg, #e3d5c3, #c6a98a 58%, #b18566);
        }

        .scene::before {
            position: absolute;
            inset: 8% 9%;
            border: 1px solid rgba(255, 250, 240, .65);
            content: "";
        }

        .window-light {
            position: absolute;
            top: 16%;
            right: 15%;
            width: 27%;
            aspect-ratio: .76;
            border: 1px solid rgba(255,255,255,.76);
            border-radius: 48% 48% 2px 2px;
            background: linear-gradient(145deg, rgba(255,255,255,.78), rgba(255,247,228,.12));
            box-shadow: 0 0 50px rgba(255, 250, 230, .32), inset 0 0 0 8px rgba(255,255,255,.18);
        }

        .window-light::before, .window-light::after {
            position: absolute;
            content: "";
            background: rgba(255,255,255,.6);
        }

        .window-light::before { top: 0; bottom: 0; left: 50%; width: 1px; }
        .window-light::after { top: 53%; right: 0; left: 0; height: 1px; }

        .floor {
            position: absolute;
            right: 0;
            bottom: 0;
            left: 0;
            height: 32%;
            background: linear-gradient(165deg, rgba(255,255,255,.16), rgba(86,57,39,.1)), repeating-linear-gradient(0deg, transparent 0 52px, rgba(91,63,45,.12) 53px 54px);
            clip-path: polygon(0 14%, 100% 0, 100% 100%, 0 100%);
        }

        .art-number {
            position: absolute;
            top: 12%;
            left: 12%;
            z-index: 2;
            color: rgba(81, 56, 44, .18);
            font-family: Georgia, "Times New Roman", serif;
            font-size: clamp(4rem, 9vw, 7rem);
            line-height: .8;
            letter-spacing: 0;
        }

        .chair {
            position: relative;
            z-index: 1;
            width: min(69%, 410px);
            margin: 14% 4% 0 0;
            filter: drop-shadow(12px 22px 16px rgba(71, 48, 34, .2));
            animation: chair-drift 6s ease-in-out infinite;
        }

        .caption {
            position: absolute;
            right: 12%;
            bottom: 11%;
            z-index: 2;
            padding: 11px 15px;
            border: 1px solid rgba(255,255,255,.62);
            border-radius: 2px;
            color: var(--brown);
            background: rgba(255, 253, 248, .74);
            box-shadow: 0 8px 24px rgba(72, 52, 38, .12);
            font-family: Georgia, "Times New Roman", serif;
            font-size: .92rem;
            font-style: italic;
            backdrop-filter: blur(8px);
        }

        @keyframes room-light { to { background-position: 100% 60%; } }
        @keyframes number-arrive { from { opacity: 0; transform: translateY(12px); } to { opacity: 1; transform: translateY(0); } }
        @keyframes chair-drift { 50% { transform: translateY(-7px) rotate(-.5deg); } }

        @media (max-width: 760px) {
            body { place-items: start center; }
            .experience { min-height: 0; grid-template-columns: 1fr; }
            .scene { min-height: 400px; grid-row: 1; }
            .story { padding: 30px clamp(24px, 7vw, 52px) 38px; }
            .brand { margin-bottom: 8px; }
            .eyebrow { margin-top: 28px; }
            .code { font-size: clamp(6rem, 21vw, 8.5rem); }
            .chair { width: min(62%, 350px); }
        }

        @media (max-width: 440px) {
            body { padding: 12px; }
            .experience { border-radius: 5px; }
            .scene { grid-row: auto; min-height: 270px; }
            .story { padding: 24px 22px 28px; }
            .actions { width: 100%; }
            .button { flex: 1 1 100%; }
            .art-number { top: 14%; left: 11%; font-size: 4rem; }
            .caption { right: 9%; bottom: 9%; }
        }

        @media (max-height: 800px) and (min-width: 761px) {
            body { padding-block: 18px; }
            .experience { min-height: 0; }
            .story { padding-block: 32px; }
            .eyebrow { margin-top: 24px; }
            .code { font-size: clamp(6rem, 11vw, 8.5rem); }
            .scene { min-height: 520px; }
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
            <p class="eyebrow">A showroom story</p>
            <p class="code" aria-label="Error 404">404</p>
            <h1 id="page-title">Page Not Found</h1>
            <p class="lead">Looks like this piece has wandered out of the showroom.</p>
            <p class="secondary">The page you’re looking for may have moved, been removed, or never existed.</p>
            <nav class="actions" aria-label="Helpful links">
                <a class="button primary" href="<?= htmlspecialchars($shopUrl, ENT_QUOTES, 'UTF-8') ?>">Back to Shop</a>
                <a class="button outline" href="<?= htmlspecialchars($homeUrl, ENT_QUOTES, 'UTF-8') ?>">Go Home</a>
            </nav>
        </section>
        <aside class="scene" aria-label="An empty sunlit room with a chair illustration">
            <span class="art-number" aria-hidden="true">404</span>
            <div class="window-light" aria-hidden="true"></div>
            <div class="floor" aria-hidden="true"></div>
            <svg class="chair" viewBox="0 0 420 440" fill="none" role="img" aria-label="An empty wooden lounge chair">
                <path d="M126 99c0-29 23-52 52-52h53c29 0 52 23 52 52v129H126V99Z" fill="#76533d" stroke="#51382c" stroke-width="8"/>
                <path d="M143 102c0-19 16-35 35-35h52c20 0 36 16 36 35v106H143V102Z" fill="#b98158"/>
                <path d="m112 214 190-2 39 54-237 4 8-56Z" fill="#9a6a48" stroke="#51382c" stroke-width="8" stroke-linejoin="round"/>
                <path d="m126 270-22 132m218-134 37 127M88 399h54m158-4h57" stroke="#51382c" stroke-width="13" stroke-linecap="round"/>
                <path d="m104 250-44 19m283-21 42 20" stroke="#51382c" stroke-width="11" stroke-linecap="round"/>
                <path d="M155 93v103m52-123v133m52-133v123" stroke="#d5a477" stroke-width="4" opacity=".62"/>
                <path d="M127 226h171" stroke="#d8ae83" stroke-width="4" opacity=".7"/>
            </svg>
            <span class="caption">A seat saved for your next find</span>
        </aside>
    </main>
</body>
</html>
