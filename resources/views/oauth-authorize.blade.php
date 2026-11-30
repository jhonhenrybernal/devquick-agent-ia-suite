<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Autorizar acceso financiero - DevQuick</title>
    <style>
        body { font-family: system-ui, sans-serif; background: #f5f7fa; color: #182236; margin: 0; padding: 2rem 1rem; }
        main { max-width: 36rem; margin: 3rem auto; padding: 2rem; background: white; border-radius: 0.75rem; box-shadow: 0 4px 24px #14213d18; }
        h1 { font-size: 1.5rem; }
        p { line-height: 1.6; }
        .actions { display: flex; gap: 0.75rem; margin-top: 1.5rem; }
        button { padding: 0.7rem 1rem; border: 1px solid #293d68; border-radius: 0.4rem; cursor: pointer; }
        .approve { background: #263d70; color: white; }
        .deny { background: white; color: #263d70; }
    </style>
</head>
<body>
    <main>
        <h1>Autorizar acceso financiero</h1>
        <p><strong>{{ $client->name }}</strong> solicita acceso a la información disponible mediante el asistente financiero de DevQuick.</p>
        <p>Solo autoriza la conexión si reconoces la aplicación y deseas compartir la información con ella.</p>
        <div class="actions">
            <form method="POST" action="{{ route('passport.authorizations.approve') }}">
                @csrf
                <input type="hidden" name="auth_token" value="{{ $authToken }}">
                <button class="approve" type="submit">Autorizar acceso</button>
            </form>
            <form method="POST" action="{{ route('passport.authorizations.deny') }}">
                @csrf
                @method('DELETE')
                <input type="hidden" name="auth_token" value="{{ $authToken }}">
                <button class="deny" type="submit">Cancelar</button>
            </form>
        </div>
    </main>
</body>
</html>
