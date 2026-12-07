<?php

style('vereinsaufnahme', 'management');

$statuses = [
    'pending_verification' => 'E-Mail-Bestätigung ausstehend',
    'pending_vote' => 'Abstimmung ausstehend',
    'approved' => 'Angenommen',
    'rejected' => 'Abgelehnt',
    'processing' => 'In Bearbeitung',
    'completed' => 'Abgeschlossen',
];

?>

<div id="app-content">
    <main class="va-management">

        <h1>Vereinsaufnahme</h1>
        <p>Mitgliedsanträge verwalten</p>

        <?php if ($_['testMode']): ?>
            <div class="va-test-mode">
                <strong>Testmodus aktiv</strong>
                <p>Unverarbeitete Anträge können endgültig
                   gelöscht werden.</p>
            </div>
        <?php endif; ?>

        <h2>Mitgliedsanträge
            (<?php p(count($_['applications'])); ?>)
        </h2>

        <?php if (empty($_['applications'])): ?>

            <p>Es liegen keine Mitgliedsanträge vor.</p>

        <?php else: ?>

            <div class="va-table-wrapper">
                <table class="va-table">
                    <thead>
                        <tr>
                            <th>Nr.</th>
                            <th>Name</th>
                            <th>E-Mail-Adresse</th>
                            <th>Mitgliedschaft</th>
                            <th>Eingegangen</th>
                            <th>Status</th>
                            <?php if ($_['testMode']): ?>
                                <th>Aktionen</th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>

                    <?php foreach ($_['applications'] as $a): ?>

                        <?php $detailUrl = $_['urlGenerator']->linkToRoute(
                            'vereinsaufnahme.page.detail',
                            ['id' => $a->getId()]
                        ); ?>

                        <tr class="va-row">
                            <td><?php p($a->getId()); ?></td>

                            <td>
                                <?php // Covers the whole row (CSS), no JavaScript needed. ?>
                                <a class="va-row-link"
                                   href="<?php p($detailUrl); ?>"
                                   title="Antrag öffnen">
                                    <?php p(
                                        $a->getFirstName() . ' ' .
                                        $a->getLastName()
                                    ); ?>
                                </a>
                                <?php if ((int)$a->getTestApplication() === 1): ?>
                                    <span class="va-test-badge">Test</span>
                                <?php endif; ?>
                            </td>

                            <td><?php p($a->getEmail()); ?></td>

                            <td>
                                <?php p(
                                    $a->getMembershipType() === 'active'
                                        ? 'Aktiv'
                                        : 'Passiv'
                                ); ?>
                            </td>

                            <td>
                                <?php p(
                                    (new DateTimeImmutable(
                                        '@' . $a->getCreatedAt()
                                    ))->setTimezone(
                                        new DateTimeZone('Europe/Berlin')
                                    )->format('d.m.Y H:i')
                                ); ?>
                            </td>

                            <td>
                                <?php p(
                                    $statuses[$a->getStatus()]
                                    ?? $a->getStatus()
                                ); ?>

                                <?php if ($a->getProcessingError() !== null): ?>
                                    <span class="va-stopped-badge"
                                          title="<?php p($a->getProcessingError()); ?>">
                                        Aufnahme gestoppt
                                    </span>
                                <?php endif; ?>
                            </td>

                            <?php if ($_['testMode']): ?>
                                <td>

                                <?php if (
                                    in_array(
                                        $a->getStatus(),
                                        [
                                            'pending_verification',
                                            'pending_vote'
                                        ],
                                        true
                                    ) &&
                                    $a->getMemberId() === null &&
                                    $a->getNcUserId() === null &&
                                    $a->getIntegrationStep() === null &&
                                    $a->getProcessingStartedAt() === null &&
                                    $a->getProcessingAttempts() === 0
                                ): ?>

                                    <form method="post"
                                          class="va-delete-form"
                                          action="<?php p(
                                              $_['urlGenerator']->linkToRoute(
                                                  'vereinsaufnahme.management.delete',
                                                  ['id' => $a->getId()]
                                              )
                                          ); ?>">

                                        <input type="hidden"
                                               name="requesttoken"
                                               value="<?php p(
                                                   $_['requesttoken']
                                               ); ?>">

                                        <label>
                                            <input type="checkbox"
                                                   name="confirm"
                                                   value="1"
                                                   required>
                                            Endgültig löschen
                                        </label>

                                        <button type="submit"
                                                class="va-delete-button">
                                            Löschen
                                        </button>

                                    </form>

                                <?php else: ?>
                                    Geschützt
                                <?php endif; ?>

                                </td>
                            <?php endif; ?>
                        </tr>

                    <?php endforeach; ?>

                    </tbody>
                </table>
            </div>

        <?php endif; ?>

    </main>
</div>
