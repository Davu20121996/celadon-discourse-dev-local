<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $service }}</title>
    <style nonce="{{ $cspNonce }}">
        html { color-scheme: light; background: #fbf8fc; color: #522447; }
        body {
            display: grid;
            min-height: 100vh;
            min-height: 100dvh;
            place-items: center;
            margin: 0;
            font: 15px/1.5 system-ui, sans-serif;
        }
        main { width: min(100% - 48px, 320px); text-align: center; }
        .service-spinner {
            box-sizing: border-box;
            width: 32px;
            height: 32px;
            margin: auto;
            border: 3px solid #eaddeb;
            border-top-color: #733465;
            border-radius: 50%;
            animation: service-spin .8s linear infinite;
        }
        @keyframes service-spin { to { transform: rotate(360deg); } }
        @media (prefers-reduced-motion: reduce) { .service-spinner { animation: none; } }
    </style>
</head>
<body>
    <main>
        <div id="loader" class="service-spinner" role="status" aria-label="Đang mở dịch vụ" hidden></div>
        <p id="status" role="alert" hidden>Hãy mở lại dịch vụ từ Mini App.</p>
        <form id="handoff" method="post" action="{{ $handoffUrl ?? route($redeemRoute, absolute: false) }}">
            @unless (isset($handoffUrl))
                @csrf
            @endunless
            <input type="hidden" name="ticket">
        </form>
        <noscript>Hãy bật JavaScript và mở lại dịch vụ từ Mini App.</noscript>
    </main>
    <script nonce="{{ $cspNonce }}">
        const loader = document.getElementById('loader');
        const errorMessage = document.getElementById('status');

        function showLaunchError() {
            loader.hidden = true;
            errorMessage.hidden = false;
        }

        window.addEventListener('pageshow', (event) => {
            if (event.persisted) showLaunchError();
        });

        const ticket = location.hash.slice(1);
        if (/^[A-Za-z0-9_-]{43}$/.test(ticket)) {
            history.replaceState(null, '', location.pathname);
            const form = document.getElementById('handoff');
            form.elements.ticket.value = ticket;
            loader.hidden = false;
            requestAnimationFrame(() => requestAnimationFrame(() => form.submit()));
        } else {
            showLaunchError();
        }
    </script>
</body>
</html>

