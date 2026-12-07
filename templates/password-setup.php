<link rel="stylesheet"
      href="/index.php/apps/theming/theme/default.css"
      media="(prefers-color-scheme: light)">

<link rel="stylesheet"
      href="/index.php/apps/theming/theme/dark.css"
      media="(prefers-color-scheme: dark)">

<link rel="stylesheet"
      href="/apps/vereinsaufnahme/css/application.css?v=11">

<main class="application-container verification-container"
      data-theme-default
      data-theme-dark>

    <?php if ($_['state'] === 'form'): ?>

        <header class="application-header">
            <h1>Passwort festlegen</h1>
        </header>

        <p>Willkommen im Verein! Lege hier das Passwort für dein
           Nextcloud-Konto fest. Danach kannst du dich sofort
           anmelden.</p>

        <p>Dein Benutzername: <strong><?php p($_['uid']); ?></strong></p>

        <?php if ($_['message'] !== ''): ?>
            <p class="form-error" role="alert"><?php p($_['message']); ?></p>
        <?php endif; ?>

        <form method="post"
              action="<?php p($_['submitUrl']); ?>">

            <input type="hidden"
                   name="requesttoken"
                   value="<?php p($_['requesttoken']); ?>">

            <input type="hidden"
                   name="token"
                   value="<?php p($_['token']); ?>">

            <input type="text"
                   name="username"
                   value="<?php p($_['uid']); ?>"
                   autocomplete="username"
                   readonly
                   hidden>

            <div class="form-field">
                <label for="va-password">Neues Passwort</label>
                <input id="va-password"
                       type="password"
                       name="password"
                       autocomplete="new-password"
                       minlength="<?php p($_['minLength']); ?>"
                       maxlength="469"
                       required>
            </div>

            <div class="form-field">
                <label for="va-password-confirmation">Passwort wiederholen</label>
                <input id="va-password-confirmation"
                       type="password"
                       name="passwordConfirmation"
                       autocomplete="new-password"
                       minlength="<?php p($_['minLength']); ?>"
                       maxlength="469"
                       required>
            </div>

            <p><small>Mindestens <?php p($_['minLength']); ?> Zeichen.
               Weitere Regeln der Passwortrichtlinie werden beim
               Speichern geprüft.</small></p>

            <div class="application-footer">
                <button type="submit">Passwort speichern</button>
            </div>

        </form>

    <?php elseif ($_['state'] === 'success'): ?>

        <header class="application-header">
            <div class="verification-success-symbol"
                 aria-hidden="true">&#10003;</div>

            <h1>Passwort gespeichert</h1>
        </header>

        <p>Dein Konto ist jetzt aktiv.</p>

        <p>Dein Benutzername: <strong><?php p($_['uid']); ?></strong></p>

        <div class="application-footer">
            <a class="button" href="<?php p($_['loginUrl']); ?>">
                Zur Anmeldung
            </a>
        </div>

    <?php else: ?>

        <header class="application-header">
            <h1>Link nicht gültig</h1>
        </header>

        <p><?php p($_['message']); ?></p>

    <?php endif; ?>

</main>
