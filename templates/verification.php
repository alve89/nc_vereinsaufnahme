<link rel="stylesheet"
      href="/index.php/apps/theming/theme/default.css"
      media="(prefers-color-scheme: light)">

<link rel="stylesheet"
      href="/index.php/apps/theming/theme/dark.css"
      media="(prefers-color-scheme: dark)">

<link rel="stylesheet"
      href="/apps/vereinsaufnahme/css/application.css?v=7">

<main class="application-container verification-container"
      data-theme-default
      data-theme-dark>

    <?php if ($_['state'] === 'valid'): ?>

        <header class="application-header">
            <h1>E-Mail-Adresse bestätigen</h1>
        </header>

        <p>Vielen Dank für deinen Mitgliedsantrag.</p>

        <p>
            Bitte bestätige deine E-Mail-Adresse,
            damit dein Antrag dem Vorstand zur
            Entscheidung vorgelegt werden kann.
        </p>

        <form method="post"
              action="<?php p($_['confirmUrl']); ?>">

            <input type="hidden"
                   name="requesttoken"
                   value="<?php p($_['requesttoken']); ?>">

            <input type="hidden"
                   name="token"
                   value="<?php p($_['token']); ?>">

            <div class="application-footer">
                <button type="submit">
                    E-Mail-Adresse bestätigen
                </button>
            </div>

        </form>

    <?php elseif ($_['state'] === 'success'): ?>

        <header class="application-header">
            <div class="verification-success-symbol"
                 aria-hidden="true">&#10003;</div>

            <h1>E-Mail-Adresse bestätigt</h1>
        </header>

        <p><?php p($_['message']); ?></p>

        <p>
            Dein Mitgliedsantrag wurde dem Vorstand
            zur Entscheidung vorgelegt.
        </p>

        <p>
            Sobald über deinen Antrag entschieden wurde,
            erhältst du eine weitere Nachricht per E-Mail.
        </p>

        <p>Du kannst dieses Fenster jetzt schließen.</p>

    <?php else: ?>

        <header class="application-header">
            <h1>Bestätigung nicht möglich</h1>
        </header>

        <p><?php p($_['message']); ?></p>

        <p>
            Bitte wende dich bei Fragen an den Vorstand.
        </p>

    <?php endif; ?>

</main>
