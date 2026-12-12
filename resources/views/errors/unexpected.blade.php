<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>We couldn't complete that request</title>
    <style>
        :root { color-scheme: light; font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: #f5f7fa; color: #243247; }
        main { box-sizing: border-box; width: min(92vw, 560px); padding: 40px; border: 1px solid #e1e7ef; border-radius: 18px; background: #fff; box-shadow: 0 16px 50px #17263a12; }
        h1 { margin: 0 0 12px; font-size: clamp(1.6rem, 5vw, 2rem); }
        p { line-height: 1.6; color: #526174; }
        .ref { margin: 22px 0; padding: 12px 14px; border-radius: 8px; background: #f1f4f8; font-size: .9rem; }
        a { display: inline-block; margin-top: 8px; padding: 11px 18px; border-radius: 8px; background: #6554c0; color: #fff; text-decoration: none; }
    </style>
</head>
<body>
<main>
    <h1>We couldn't complete that request</h1>
    <p>Something went wrong on our side. Please try again later. If this involved a deposit, withdrawal, or transfer, check your account activity before retrying so you don't submit it twice.</p>
    <p>If you contact support, include this reference code:</p>
    <div class="ref">{{ $reference ?? 'Unavailable' }}</div>
    <a href="/">Back to home</a>
</main>
</body>
</html>
