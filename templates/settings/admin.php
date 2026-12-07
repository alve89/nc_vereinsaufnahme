<?php

$defaultGroup = $_['defaultGroup'];
$mappings = $_['mappings'];
$ncGroups = $_['nextcloudGroups'];

$allowedGroups = $_['allowedGroups'];

$availableIds = array_column($ncGroups, 'id');

?>

<div class="section" id="va-admin-settings"
     data-save-url="<?php p($_['saveUrl']); ?>">

    <h2>Vereinsaufnahme</h2>

    <?php
    $op = $_['operation'];
    $allGroups = $_['allGroups'];
    $required = $_['requiredAccessGroups'];
    $boardOk = $op['votingProblem'] === null;
    $majority = intdiv(max($op['activeBoardMembers'], $_['minBoardSize']), 2) + 1;
    ?>

    <div id="va-operation"
         class="va-settings-block"
         data-save-url="<?php p($_['saveOperationUrl']); ?>">

        <h3>Betrieb</h3>

        <ul class="va-status">
            <li class="<?php p($boardOk ? 'va-ok' : 'va-problem'); ?>">
                Vorstand: <?php p((string)$op['activeBoardMembers']); ?>
                aktive Mitglieder, entschieden wird mit
                <?php p((string)$op['requiredVotes']); ?> gleichen
                Stimmen<?php if ($boardOk): ?>.<?php else: ?>.
                    <?php p($op['votingProblem']); ?> Bis dahin lässt sich
                    der Automatikmodus nicht einschalten, und neue Anträge
                    werden nicht zur Abstimmung freigegeben.
                <?php endif; ?>
            </li>
            <?php if ($op['testMode']): ?>
                <li class="va-problem">
                    Der Testmodus ist an: Vorstandsmitglieder können für
                    andere abstimmen und unbearbeitete Anträge löschen. Im
                    Echtbetrieb ausschalten.
                </li>
            <?php endif; ?>
        </ul>

        <label for="va-op-required-votes">
            Mindestzahl gleicher Stimmen für die Entscheidung
        </label>

        <input type="number"
               id="va-op-required-votes"
               min="<?php p((string)$majority); ?>"
               max="<?php p((string)max($op['activeBoardMembers'], $majority)); ?>"
               step="1"
               value="<?php p((string)$op['requiredVotes']); ?>">

        <p>
            Ein Antrag ist angenommen, sobald so viele Ja-Stimmen vorliegen,
            und abgelehnt, sobald diese Zahl nicht mehr erreichbar ist (auch
            bei Gleichstand). Es muss eine Mehrheit des Vorstands sein
            (mindestens <?php p((string)$_['minBoardSize']); ?> aktive
            Mitglieder). Gilt für Anträge, deren Abstimmung danach beginnt;
            laufende Abstimmungen behalten ihre Zahl.
        </p>

        <label class="va-switch">
            <input type="checkbox"
                   id="va-op-automatic"
                   <?php if ($op['automatic']) {
                       echo 'checked';
                   } elseif (!$boardOk) {
                       echo 'disabled';
                   } ?>>
            <span>
                Automatikmodus aktiviert
                <small>Nach der entscheidenden Ja-Stimme werden Mitglied,
                    Beitrag, Konto und Einladung sofort angelegt. Bereits
                    angenommene Anträge startest du auf ihrer
                    Detailseite.</small>
            </span>
        </label>

        <label class="va-switch">
            <input type="checkbox"
                   id="va-op-test-mode"
                   <?php if ($op['testMode']) {
                       echo 'checked';
                   } ?>>
            <span>
                Testmodus
                <small>Abstimmen im Namen anderer Vorstandsmitglieder und
                    Löschen unbearbeiteter Anträge.</small>
            </span>
        </label>

        <label class="va-switch">
            <input type="checkbox"
                   id="va-op-board-notifications"
                   <?php if ($op['boardNotifications']) {
                       echo 'checked';
                   } ?>>
            <span>
                Vorstand in Nextcloud benachrichtigen
                <small>Bei neuem Antrag, Entscheidung und Abschluss.</small>
            </span>
        </label>

        <label class="va-switch">
            <input type="checkbox"
                   id="va-op-board-email"
                   <?php if ($op['boardEmail']) {
                       echo 'checked';
                   } ?>>
            <span>
                Vorstand zusätzlich per E-Mail benachrichtigen
                <small>Dieselben Meldungen an die E-Mail-Adressen der
                    Vorstandsmitglieder.</small>
            </span>
        </label>

        <button type="button" id="va-save-operation">
            Betrieb speichern
        </button>

        <span id="va-operation-message"
              class="va-message"
              role="status"
              aria-live="polite"></span>
    </div>

    <?php foreach ($_['accessApps'] as $access): ?>
        <?php $accessGroups = $access['groups']; ?>

        <div class="va-access va-settings-block"
             data-app="<?php p($access['app']); ?>"
             data-save-url="<?php p($_['saveAccessUrl']); ?>"
             data-required="<?php p(implode(',', $required)); ?>">

            <h3><?php p($access['title']); ?></h3>

            <?php if (!$access['enabled']): ?>

                <p>Die App ist nicht aktiviert.</p>

            <?php else: ?>

                <p>
                    Dieselbe Einstellung wie „Auf Gruppen beschränken“ in
                    der App-Verwaltung. Sie bestimmt, wer die App sieht.
                    <?php if ($access['app'] === 'vereinsaufnahme'): ?>
                        Übersicht, Abstimmung und Anträge bleiben zusätzlich
                        dem Vorstand vorbehalten. Antragsformular,
                        Bestätigungs- und Passwort-Link funktionieren
                        weiterhin ohne Anmeldung.
                    <?php else: ?>
                        Der Vorstand braucht Zugang, weil die Aufnahme bei
                        seiner Abstimmung läuft. Neue Mitglieder (Gruppe
                        „<?php p($defaultGroup); ?>“) brauchen Zugang für den
                        Self-Service, etwa zum Anlegen des SEPA-Mandats;
                        ohne Zugang enthält ihre Einladung keinen
                        Self-Service-Link.
                    <?php endif; ?>
                    Die Gruppen <?php p(implode(' und ', $required)); ?>
                    behalten immer Zugang.
                </p>

                <label class="va-switch">
                    <input type="checkbox"
                           class="va-access-restricted"
                           <?php if ($accessGroups !== []) {
                               echo 'checked';
                           } ?>>
                    <span>Auf Gruppen beschränken</span>
                </label>

                <select class="va-access-groups"
                        multiple
                        aria-label="Gruppen mit <?php p($access['title']); ?>"
                        size="<?php p((string)max(3, min(10, count($allGroups)))); ?>">

                    <?php foreach ($allGroups as $group): ?>
                        <option
                            value="<?php p($group['id']); ?>"
                            <?php if (
                                in_array($group['id'], $accessGroups, true)
                                || ($accessGroups === [] && in_array($group['id'], $required, true))
                            ) {
                                echo 'selected';
                            } ?>
                        >
                            <?php p($group['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <button type="button" class="va-save-access">
                    Zugang speichern
                </button>

                <span class="va-access-message va-message"
                      role="status"
                      aria-live="polite"></span>

            <?php endif; ?>
        </div>
    <?php endforeach; ?>

    <?php $retention = $_['retention']; ?>

    <div id="va-retention"
         class="va-settings-block"
         data-save-url="<?php p($_['saveRetentionUrl']); ?>">

        <h3>Datenschutz</h3>

        <p>
            Anträge, deren E-Mail-Adresse nie bestätigt wurde, werden nach
            dieser Anzahl Tage ab dem Absenden automatisch gelöscht
            (einmal täglich), samt Name, Anschrift und Bankverbindung.
            Anträge mit noch gültigem Bestätigungslink bleiben erhalten.
            Leer lassen, um nie zu löschen. Erlaubt sind
            <?php p((string)$retention['min']); ?> bis
            <?php p((string)$retention['max']); ?> Tage.
        </p>

        <label for="va-retention-days">
            Unbestätigte Anträge löschen nach (Tagen)
        </label>

        <input type="number"
               id="va-retention-days"
               min="<?php p((string)$retention['min']); ?>"
               max="<?php p((string)$retention['max']); ?>"
               step="1"
               placeholder="nie"
               value="<?php p($retention['days'] === null ? '' : (string)$retention['days']); ?>">

        <?php if ($retention['days'] !== null): ?>
            <p class="va-retention-due">
                Beim nächsten Lauf betroffen:
                <?php p((string)$retention['due']); ?>
                <?php p($retention['due'] === 1 ? 'Antrag' : 'Anträge'); ?>.
            </p>
        <?php endif; ?>

        <button type="button" id="va-save-retention">
            Frist speichern
        </button>

        <span id="va-retention-message"
              class="va-message"
              role="status"
              aria-live="polite"></span>
    </div>

    <?php
    $testData = $_['testData'];
    $plans = $testData['plans'];
    $deletable = array_values(array_filter($plans, static fn ($p) => $p['blocked'] === null));
    $blockedPlans = array_values(array_filter($plans, static fn ($p) => $p['blocked'] !== null));
    $canDelete = $testData['testMode'] && $deletable !== [];
    ?>

    <div id="va-test-data"
         class="va-settings-block"
         data-delete-url="<?php p($_['deleteTestDataUrl']); ?>">

        <h3>Testdaten</h3>

        <p>
            Löscht alle Test-Anträge (im Testmodus gestellt) endgültig,
            samt dem dazu aufgenommenen Mitglied in Vereinsbuchhaltung und
            allem, was daran hängt (Beitrag, SEPA-Mandate, Forderungen,
            Rechnungen, Mahnungen, Lastschriften, Rücklastschriften, Spenden,
            Zuwendungsbestätigungen, Erstattungen, Buchungen mit Belegen,
            Aufgaben, Protokolleinträge und Dateien) und dem dafür neu
            angelegten Nextcloud-Konto. Kontoauszugszeilen bleiben erhalten
            und gelten danach wieder als nicht zugeordnet. Bucht eine Buchung
            des Testdatensatzes auch etwas, das nicht zum Test gehört (etwa
            eine Sammelbuchung), wird der Antrag übersprungen. Allgemeine
            Daten (Kontenrahmen, Geschäftsjahre, Beitragsgruppen, Einstellungen)
            werden nie gelöscht. Echte Anträge,
            vorher bestehende Konten sowie Konten aus admin und Vorstand
            bleiben unberührt. Nur bei aktivem Testmodus möglich.
        </p>

        <p class="va-test-data-summary">
            Betroffen:
            <?php p((string)count($deletable)); ?> Test-Anträge,
            <?php p((string)count(array_filter($deletable, static fn ($p) => $p['memberId'] !== null))); ?> Mitglieder,
            <?php p((string)count(array_filter($deletable, static fn ($p) => $p['account'] !== null))); ?> Konten.
        </p>

        <?php if ($blockedPlans !== []): ?>
            <ul class="va-status">
                <?php foreach ($blockedPlans as $plan): ?>
                    <li class="va-problem">
                        Antrag Nr. <?php p((string)$plan['id']); ?> wird
                        übersprungen: <?php p($plan['blocked']); ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php if (!$testData['testMode']): ?>
            <p class="va-test-data-hint">
                Der Testmodus ist aus, das Löschen ist gesperrt.
            </p>
        <?php endif; ?>

        <label class="va-switch">
            <input type="checkbox"
                   id="va-test-data-confirm"
                   <?php if (!$canDelete) {
                       echo 'disabled';
                   } ?>>
            <span>Ich habe verstanden, dass diese Daten endgültig gelöscht werden.</span>
        </label>

        <button type="button"
                id="va-delete-test-data"
                class="va-danger-button"
                disabled>
            Testdaten löschen
        </button>

        <span id="va-test-data-message"
              class="va-message"
              role="status"
              aria-live="polite"></span>
    </div>

    <h3>Erlaubte Zielgruppen</h3>

    <p>
        Neue Mitglieder dürfen nur Gruppen zugeordnet werden,
        die hier ausgewählt sind. Administrations- und
        Vorstandsgruppen stehen grundsätzlich nicht zur Auswahl.
    </p>

    <div class="va-allowed-groups">
        <label for="va-allowed-groups">
            Erlaubte Nextcloud-Gruppen
        </label>

        <select id="va-allowed-groups"
                multiple
                size="<?php p((string)max(3, min(10, count($ncGroups)))); ?>">

            <?php foreach ($ncGroups as $group): ?>
                <option
                    value="<?php p($group['id']); ?>"
                    <?php if (in_array($group['id'], $allowedGroups, true)) {
                        echo 'selected';
                    } ?>
                >
                    <?php p($group['name']); ?>
                </option>
            <?php endforeach; ?>
        </select>

        <?php foreach ($allowedGroups as $allowed): ?>
            <?php if (!in_array($allowed, $availableIds, true)): ?>
                <p class="va-warning">
                    Erlaubte Gruppe nicht verfügbar:
                    <?php p($allowed); ?>
                </p>
            <?php endif; ?>
        <?php endforeach; ?>
    </div>

    <h3>Nextcloud-Gruppenzuweisung</h3>

    <p>
        Lege fest, welcher Nextcloud-Gruppe neue
        Mitglieder bei ihrer Aufnahme zugeordnet werden.
    </p>

    <div class="va-default-group">
        <label for="va-default-group">
            Standardgruppe
        </label>

        <select id="va-default-group">

            <?php if (!in_array($defaultGroup, $availableIds, true)): ?>
                <option value="" selected disabled>
                    Bisherige Standardgruppe nicht verfügbar
                </option>
            <?php endif; ?>

            <?php foreach ($ncGroups as $group): ?>
                <option
                    value="<?php p($group['id']); ?>"
                    <?php if ($group['id'] === $defaultGroup) {
                        echo 'selected';
                    } ?>
                >
                    <?php p($group['name']); ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="va-mapping-list">

        <?php foreach ($_['contributionGroups'] as $group): ?>

            <?php
                $id = $group['id'];
                $useDefault = !array_key_exists($id, $mappings);
                $selectedGroup = $mappings[$id] ?? $defaultGroup;
            ?>

            <div class="va-mapping"
                 data-contribution-id="<?php p($id); ?>">

                <h4>
                    <?php p($group['name']); ?>

                    <?php if (!$group['active']): ?>
                        <span class="va-inactive">(inaktiv)</span>
                    <?php endif; ?>
                </h4>

                <label class="va-checkbox-label">
                    <input type="checkbox"
                           class="va-use-default"
                           <?php if ($useDefault) echo 'checked'; ?>>

                    <span>
                        Standardgruppe
                        (<span class="va-default-name"><?php
                            p($defaultGroup);
                        ?></span>)
                    </span>
                </label>

                <select class="va-group-select"
                        aria-label="Abweichende Nextcloud-Gruppe"
                        <?php if ($useDefault) echo 'disabled'; ?>>

                    <?php if (!in_array($selectedGroup, $availableIds, true)): ?>
                        <option value="" selected disabled>
                            Bitte Gruppe auswählen
                        </option>
                    <?php endif; ?>

                    <?php foreach ($ncGroups as $ncGroup): ?>
                        <option
                            value="<?php p($ncGroup['id']); ?>"
                            <?php if ($ncGroup['id'] === $selectedGroup) {
                                echo 'selected';
                            } ?>
                        >
                            <?php p($ncGroup['name']); ?>
                        </option>
                    <?php endforeach; ?>

                </select>
            </div>

        <?php endforeach; ?>

    </div>

    <button type="button"
            id="va-save-settings"
            class="primary">
        Speichern
    </button>

    <span id="va-settings-message"
          role="status"
          aria-live="polite"></span>

</div>
