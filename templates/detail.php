<?php

style('vereinsaufnahme', 'management');

$a = $_['membershipApplication'];
$votes = $_['votes'];
$voters = $_['eligibleVoters'];
$url = $_['urlGenerator'];

$statuses = [
    'pending_verification' => 'E-Mail-Bestätigung ausstehend',
    'pending_vote' => 'Abstimmung ausstehend',
    'approved' => 'Angenommen',
    'rejected' => 'Abgelehnt',
    'processing' => 'In Verarbeitung',
    'completed' => 'Aufnahme abgeschlossen',
];

$steps = [
    'validated' => 'Aufnahme vorbereitet',
    'number_reserved' => 'Mitgliedsnummer reserviert',
    'member_created' => 'Mitglied angelegt',
    'assignment_created' => 'Beitrag zugeordnet',
    'account_pending' => 'Kontoanlage begonnen',
    'account_ready' => 'Konto bereit',
    'member_linked' => 'Mitglied mit Konto verknüpft',
    'group_assigned' => 'Nextcloud-Gruppe zugewiesen',
    'invitation_pending' => 'Einladung wird versendet',
    'invitation_sent' => 'Einladung versendet',
    'completed' => 'Aufnahme abgeschlossen',
];

$formatDate = static function ($timestamp): string {
    if (!$timestamp) {
        return '–';
    }

    return (new DateTimeImmutable('@' . $timestamp))
        ->setTimezone(new DateTimeZone('Europe/Berlin'))
        ->format('d.m.Y H:i');
};

$approvals = 0;
$rejections = 0;
$votesByUser = [];

foreach ($votes as $vote) {
    $votesByUser[$vote->getVoterUid()] = $vote;

    if ($vote->getDecision() === 'approve') {
        $approvals++;
    } elseif ($vote->getDecision() === 'reject') {
        $rejections++;
    }
}

$fields = [
    'Vorname' => $a->getFirstName(),
    'Nachname' => $a->getLastName(),
    'Straße' => $a->getStreet(),
    'Postleitzahl' => $a->getPostalCode(),
    'Ort' => $a->getCity(),
    'Land' => \Locale::getDisplayRegion(
        'und_' . $a->getCountry(),
        'de'
    ) ?: $a->getCountry(),
    'E-Mail' => $a->getEmail(),
    'Telefon' => $a->getPhone(),
    'Mitgliedschaft' => $a->getMembershipType() === 'active'
        ? 'Aktiv' : 'Passiv',
    'Bemerkungen' => $a->getRemarks(),
    'Antrag gestellt' => $formatDate($a->getCreatedAt()),
    'E-Mail bestätigt' => $formatDate($a->getVerifiedAt()),
];

$declarations = [
    'Verbindlicher Mitgliedsantrag' => $a->getBindingApplication(),
    'Satzung akzeptiert' => $a->getAcceptStatutes(),
    'Beitragsordnung akzeptiert' => $a->getAcceptContributionRules(),
    'Datenschutzhinweise zur Kenntnis genommen' => $a->getAcknowledgePrivacy(),
    'Medieneinwilligung' => $a->getMediaConsent(),
];
?>

<div id="app-content">
<main class="va-detail">

    <a class="button" href="<?php p($url->linkToRoute(
        'vereinsaufnahme.page.index'
    )); ?>">Zurück zur Übersicht</a>

    <h1>
        Mitgliedsantrag Nr. <?php p($a->getId()); ?>
        <?php if ((int)$a->getTestApplication() === 1): ?>
            <span class="va-test-badge">Test</span>
        <?php endif; ?>
    </h1>

    <?php if ($_['testMode']): ?>
        <div class="va-test-banner">
            Testmodus aktiv – Abstimmen für andere Vorstandsmitglieder und
            Löschen von Anträgen möglich.
        </div>
    <?php endif; ?>

    <section class="va-panel">
        <h2>Antragsstatus</h2>

        <strong><?php p(
            $statuses[$a->getStatus()] ?? $a->getStatus()
        ); ?></strong>

        <?php if ($a->getDecidedAt()): ?>
            <p>Beschlossen am:
                <?php p($formatDate($a->getDecidedAt())); ?>
            </p>
        <?php endif; ?>

        <?php if ($a->getIntegrationStep() !== null): ?>
            <p>Aufnahmeschritt:
                <?php p(
                    $steps[$a->getIntegrationStep()]
                    ?? $a->getIntegrationStep()
                ); ?>
            </p>
        <?php endif; ?>
    </section>

    <?php if ($a->getProcessingError() !== null): ?>
        <section class="va-panel va-stopped" role="alert">
            <h2>Aufnahme gestoppt</h2>

            <p><?php p($a->getProcessingError()); ?></p>

            <p>
                Die automatische Aufnahme wird für diesen Antrag
                nicht fortgesetzt, bis der Stopp nach manueller
                Prüfung aufgehoben wird. Bereits erledigte Schritte
                bleiben erhalten.
            </p>

            <?php if (
                $_['canResetError'] &&
                $a->getIntegrationStep() === 'invitation_pending'
            ): ?>
                <p>Bitte prüfen, ob die Einladung angekommen ist, und
                   sie bei Bedarf unten erneut senden. Dabei wird der
                   Stopp aufgehoben.</p>
            <?php elseif ($_['canResetError']): ?>
                <?php if ($_['automaticAdmission']): ?>
                    <p>Nach dem Aufheben wird die Aufnahme automatisch
                       fortgesetzt.</p>
                <?php endif; ?>
                <form method="post"
                      class="va-reset-form"
                      action="<?php p($url->linkToRoute(
                          'vereinsaufnahme.management.reset_error',
                          ['id' => $a->getId()]
                      )); ?>">

                    <input type="hidden"
                           name="requesttoken"
                           value="<?php p($_['requesttoken']); ?>">

                    <label>
                        <input type="checkbox"
                               name="confirm"
                               value="1"
                               required>
                        Ursache ist geklärt, Aufnahme erneut zulassen
                    </label>

                    <button type="submit">
                        Stopp aufheben
                    </button>
                </form>
            <?php else: ?>
                <p>Nur Administratoren können den Stopp aufheben.</p>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if (
        $_['canResetError'] &&
        $a->getStatus() === 'approved' &&
        $a->getIntegrationStep() === null &&
        $a->getProcessingError() === null
    ): ?>
        <section class="va-panel">
            <h2>Aufnahme</h2>

            <?php if ($_['automaticAdmission']): ?>
                <p>Die Aufnahme dieses Antrags wurde noch nicht
                   gestartet.</p>

                <form method="post"
                      class="va-reset-form"
                      action="<?php p($url->linkToRoute(
                          'vereinsaufnahme.management.start_admission',
                          ['id' => $a->getId()]
                      )); ?>">

                    <input type="hidden"
                           name="requesttoken"
                           value="<?php p($_['requesttoken']); ?>">

                    <label>
                        <input type="checkbox"
                               name="confirm"
                               value="1"
                               required>
                        Mitglied, Beitrag, Konto und Einladung jetzt
                        automatisch anlegen
                    </label>

                    <button type="submit">Aufnahme starten</button>
                </form>
            <?php else: ?>
                <p>Die automatische Aufnahme ist deaktiviert.</p>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if (
        $_['canResetError'] &&
        (
            (
                $a->getStatus() === 'processing' &&
                in_array(
                    $a->getIntegrationStep(),
                    ['invitation_pending', 'invitation_sent'],
                    true
                ) &&
                (
                    $a->getProcessingError() === null ||
                    $a->getIntegrationStep() === 'invitation_pending'
                )
            ) ||
            (
                $a->getStatus() === 'completed' &&
                $a->getIntegrationStep() === 'completed' &&
                $a->getProcessingError() === null
            )
        )
    ): ?>
        <section class="va-panel">
            <h2>Einladung</h2>

            <p>
                <?php if ($a->getAccountAction() === 'create_new'): ?>
                    Sendet eine neue E-Mail mit einem neuen Link zum
                    Festlegen des Passworts. Ältere Links werden
                    damit ungültig.
                <?php else: ?>
                    Sendet die Willkommens-E-Mail erneut.
                <?php endif; ?>
            </p>

            <form method="post"
                  class="va-reset-form"
                  action="<?php p($url->linkToRoute(
                      'vereinsaufnahme.management.resend_invitation',
                      ['id' => $a->getId()]
                  )); ?>">

                <input type="hidden"
                       name="requesttoken"
                       value="<?php p($_['requesttoken']); ?>">

                <label>
                    <input type="checkbox"
                           name="confirm"
                           value="1"
                           required>
                    <span>
                        Einladung jetzt erneut an
                        <?php p($a->getEmail()); ?> senden
                    </span>
                </label>

                <button type="submit">Einladung erneut senden</button>
            </form>
        </section>
    <?php endif; ?>

    <section class="va-panel">
        <h2>Persönliche Daten</h2>

        <dl class="va-fields">
            <?php foreach ($fields as $label => $value): ?>
                <dt><?php p($label); ?></dt>
                <dd><?php p($value ?: '–'); ?></dd>
            <?php endforeach; ?>
        </dl>
    </section>

    <section class="va-panel">
        <h2>Erklärungen und Einwilligungen</h2>

        <dl class="va-fields">
            <?php foreach ($declarations as $label => $value): ?>
                <dt><?php p($label); ?></dt>
                <dd class="<?php p($value ? 'va-positive' : ''); ?>">
                    <?php p($value ? 'Ja' : 'Nein'); ?>
                </dd>
            <?php endforeach; ?>
        </dl>
    </section>

    <section class="va-panel">
        <h2>Abstimmungsstand</h2>

        <div class="va-vote-summary">
            <div class="va-positive">
                <strong><?php p($approvals); ?></strong>
                Zustimmungen
            </div>

            <div class="va-negative">
                <strong><?php p($rejections); ?></strong>
                Ablehnungen
            </div>

            <div>
                <strong><?php p(
                    max(0, count($voters) - count($votes))
                ); ?></strong>
                Ohne Stimme
            </div>
        </div>

        <table class="va-vote-table">
            <thead>
                <tr>
                    <th>Vorstandsmitglied</th>
                    <th>Entscheidung</th>
                    <th>Zeitpunkt</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($voters as $uid): ?>
                    <?php $vote = $votesByUser[$uid] ?? null; ?>
                    <tr>
                        <td>
                            <?php p($_['voterNames'][$uid] ?? $uid); ?>
                            <?php if ($uid === $_['currentUid']): ?>
                                (Du)
                            <?php endif; ?>
                        </td>

                        <td>
                            <?php if ($vote === null): ?>
                                <?php p(
                                    $a->getStatus() === 'pending_vote'
                                    ? 'Ausstehend'
                                    : 'Keine Stimme abgegeben'
                                ); ?>
                            <?php elseif ($vote->getDecision() === 'approve'): ?>
                                <span class="va-positive">Zugestimmt</span>
                            <?php else: ?>
                                <span class="va-negative">Abgelehnt</span>
                            <?php endif; ?>
                        </td>

                        <td><?php p(
                            $vote ? $formatDate($vote->getVotedAt()) : '–'
                        ); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </section>

    <?php if ($_['canVote']): ?>

        <section class="va-panel">
            <h2>Deine Entscheidung</h2>

            <p>Deine Stimme ist verbindlich und kann
                nicht nachträglich geändert werden.</p>

            <?php if ($_['impersonating']): ?>
                <p class="va-test-banner">
                    Stimmabgabe als nachgeahmter Benutzer
                    im Testmodus.
                </p>
            <?php endif; ?>

            <form method="post" action="<?php p(
                $url->linkToRoute(
                    'vereinsaufnahme.voting.vote',
                    ['id' => $a->getId()]
                )
            ); ?>">

                <input type="hidden" name="requesttoken"
                    value="<?php p($_['requesttoken']); ?>">

                <label class="va-confirm">
                    <input type="checkbox" name="confirm"
                        value="1" required>
                    Ich bestätige, dass meine Stimmabgabe
                    verbindlich ist.
                </label>

                <div class="va-vote-actions">
                    <button type="submit"
                        name="decision" value="approve"
                        class="va-approve-button">
                        Antrag annehmen
                    </button>

                    <button type="submit"
                        name="decision" value="reject"
                        class="va-reject-button">
                        Antrag ablehnen
                    </button>
                </div>

            </form>
        </section>

    <?php elseif ($_['hasVoted']): ?>

        <section class="va-panel">
            <h2>Deine Entscheidung</h2>
            <p>Du hast bereits verbindlich abgestimmt.</p>
        </section>

    <?php elseif ($a->getStatus() === 'pending_vote'): ?>

        <section class="va-panel">
            <p>Du kannst für diesen Antrag keine Stimme abgeben.</p>
        </section>

    <?php endif; ?>

</main>
</div>
