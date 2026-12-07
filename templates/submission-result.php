<link rel="stylesheet"
      href="/index.php/apps/theming/theme/default.css"
      media="(prefers-color-scheme: light)">

<link rel="stylesheet"
      href="/index.php/apps/theming/theme/dark.css"
      media="(prefers-color-scheme: dark)">

<link rel="stylesheet"
      href="/apps/vereinsaufnahme/css/application.css?v=8">

<main class="application-container verification-container"
      data-theme-default
      data-theme-dark>

    <?php if ($_['success']): ?>

        <header class="application-header">
            <h1>Bitte überprüfe dein E-Mail-Postfach</h1>
        </header>

        <p>Vielen Dank für dein Interesse an unserem Verein.</p>

        <p>
            Sofern dein Antrag neu ist und verarbeitet
            werden konnte, erhältst du eine E-Mail mit
            einem Bestätigungslink.
        </p>

        <p>
            Der Bestätigungslink ist 48 Stunden gültig.
        </p>

        <p>
            Solltest du keine Nachricht erhalten,
            überprüfe bitte auch deinen Spam-Ordner.
            Wende dich bei Bedarf an den Vorstand.
        </p>

        <p>Du kannst dieses Fenster jetzt schließen.</p>

    <?php else: ?>

        <header class="application-header">
            <h1>Antrag konnte nicht verarbeitet werden</h1>
        </header>

        <p><?php p($_['message']); ?></p>

        <p>
            <a href="/index.php/apps/vereinsaufnahme/antrag">
                Zurück zum Mitgliedsantrag
            </a>
        </p>

    <?php endif; ?>

</main>
