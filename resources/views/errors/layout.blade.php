{{--
    The app's own error pages. Styles inline and no database, session or built files, so each still shows when those are
    what failed (a release, the database down). Customers see them too, from their statement link: no word of signing in.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title') · Belbur Aqua</title>
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: #f4f6fb; color: #0f1f3d; font: 16px/1.5 ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; }
        main { box-sizing: border-box; width: min(28rem, 100vw - 32px); padding: 28px; background: #fff; border: 1px solid #dbe1ea; border-top: 4px solid #0f766e; border-radius: 12px; }
        .name { margin: 0 0 16px; font-weight: 700; color: #0f766e; }
        h1 { margin: 0 0 8px; font-size: 1.4rem; line-height: 1.3; }
        p { margin: 0; color: #475569; }
        a { display: inline-flex; align-items: center; min-height: 44px; margin-top: 20px; padding: 0 18px; border-radius: 8px; background: #0f766e; color: #fff; font-weight: 600; text-decoration: none; }
    </style>
</head>
<body>
    <main>
        <p class="name">Belbur Aqua</p>
        <h1>@yield('title')</h1>
        <p>@yield('text')</p>
        @yield('action')
    </main>
</body>
</html>
