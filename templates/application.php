<link rel="stylesheet"
      href="/index.php/apps/theming/theme/default.css"
      media="(prefers-color-scheme: light)">

<link rel="stylesheet"
      href="/index.php/apps/theming/theme/dark.css"
      media="(prefers-color-scheme: dark)">

<link rel="stylesheet"
      href="/apps/vereinsaufnahme/css/application.css?v=11">

<main class="application-container"
      data-theme-default
      data-theme-dark>

    <header class="application-header">
        <h1>Mitgliedsantrag</h1>
        <p>Wir freuen uns über dein Interesse an einer Mitgliedschaft.</p>
    </header>

    <form id="membership-application"
          method="post"
          action="<?php p($_['submitUrl']); ?>">

        <input type="hidden"
               name="requesttoken"
               value="<?php p($_['requesttoken']); ?>">

        <div class="application-honeypot" aria-hidden="true">
            <label for="website">
                Dieses Feld bitte leer lassen
            </label>
            <input type="text"
                   id="website"
                   name="website"
                   tabindex="-1"
                   autocomplete="off">
        </div>

        <fieldset>
            <legend>Persönliche Daten</legend>

            <div class="form-grid">

                <div class="form-field">
                    <label for="firstName">Vorname *</label>
                    <input type="text" id="firstName"
                           name="firstName"
                           autocomplete="given-name" required>
                </div>

                <div class="form-field">
                    <label for="lastName">Nachname *</label>
                    <input type="text" id="lastName"
                           name="lastName"
                           autocomplete="family-name" required>
                </div>

                <div class="form-field full-width">
                    <label for="street">Straße und Hausnummer *</label>
                    <input type="text" id="street"
                           name="street"
                           autocomplete="street-address" required>
                </div>

                <div class="form-field">
                    <label for="postalCode">Postleitzahl *</label>
                    <input type="text" id="postalCode"
                           name="postalCode"
                           autocomplete="postal-code" required>
                </div>

                <div class="form-field">
                    <label for="city">Wohnort *</label>
                    <input type="text" id="city"
                           name="city"
                           autocomplete="address-level2" required>
                </div>

                <div class="form-field full-width">
                    <label for="country">Land *</label>
                    <select id="country" name="country"
                            autocomplete="country" required>
                        <?php foreach ($_['countries'] as $code => $name): ?>
                            <option value="<?php p($code); ?>"
                                <?php if ($code === $_['defaultCountry']): ?>
                                    selected
                                <?php endif; ?>>
                                <?php p($name); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-field">
                    <label for="email">E-Mail-Adresse *</label>
                    <input type="email" id="email"
                           name="email"
                           autocomplete="email" required>
                </div>

                <div class="form-field">
                    <label for="phone">Telefonnummer</label>
                    <input type="tel" id="phone"
                           name="phone"
                           autocomplete="tel">
                </div>

            </div>
        </fieldset>

        <fieldset>
            <legend>Art der Mitgliedschaft</legend>

            <label class="membership-option">
                <input type="radio" name="membershipType"
                       value="active" required>
                <span>
                    <strong>Aktive Mitgliedschaft</strong>
                    <small>Ich möchte aktiv im Chor mitsingen.</small>
                </span>
            </label>

            <label class="membership-option">
                <input type="radio" name="membershipType"
                       value="passive" required>
                <span>
                    <strong>Passive Mitgliedschaft</strong>
                    <small>Ich möchte den Verein unterstützen.</small>
                </span>
            </label>

            <div class="form-field">
                <label for="remarks">Bemerkungen</label>
                <textarea id="remarks" name="remarks"
                          rows="4" maxlength="2000"></textarea>
            </div>

        </fieldset>

        <fieldset>
            <legend>Erklärungen zur Mitgliedschaft</legend>

            <label class="checkbox-option">
                <input type="checkbox" name="bindingApplication"
                       value="1" required>
                <span>
                    Hiermit beantrage ich verbindlich die
                    Aufnahme in den Verein. *
                </span>
            </label>

            <label class="checkbox-option">
                <input type="checkbox" name="acceptStatutes"
                       value="1" required>
                <span>
                    Ich erkenne die Satzung des Vereins an. *
                </span>
            </label>

            <label class="checkbox-option">
                <input type="checkbox" name="acceptContributionRules"
                       value="1" required>
                <span>
                    Ich erkenne die Beitragsordnung des Vereins an. *
                </span>
            </label>

            <label class="checkbox-option">
                <input type="checkbox" name="acknowledgePrivacy"
                       value="1" required>
                <span>
                    Ich habe die Datenschutzhinweise
                    zur Kenntnis genommen. *
                </span>
            </label>

            <label class="checkbox-option">
                <input type="checkbox" name="mediaConsent"
                       value="1">
                <span>
                    Ich willige in die Anfertigung und
                    Veröffentlichung von Foto- und Videoaufnahmen
                    im Rahmen der Vereinsarbeit ein.
                </span>
            </label>

        </fieldset>

        <?php if (!empty($_['testMode'])): ?>
            <fieldset class="application-test">
                <legend>Testmodus</legend>

                <label class="checkbox-option">
                    <input type="checkbox"
                           id="testApplication"
                           checked
                           disabled>
                    <span>
                        Test-Antrag. Solange der Testmodus aktiv ist,
                        wird jeder Antrag als Test-Antrag gespeichert und
                        kann samt Mitglied und Konto wieder gelöscht
                        werden.
                    </span>
                </label>
            </fieldset>
        <?php endif; ?>

        <div class="application-footer">
            <p>* Pflichtfelder</p>

            <p>
                Über die Aufnahme entscheidet der Vorstand.
                Bankdaten werden erst nach erfolgreicher
                Aufnahme erfasst.
            </p>

            <button type="submit">
                Mitgliedschaft beantragen
            </button>

            <small>
                Das Formular befindet sich derzeit in der Testphase.
            </small>
        </div>

    </form>

</main>
