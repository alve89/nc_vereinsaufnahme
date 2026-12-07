<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Controller;

use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUserSession;
use OCA\Vereinsaufnahme\Service\AppAccessService;
use OCA\Vereinsaufnahme\Service\GroupMappingService;
use OCA\Vereinsaufnahme\Service\OperationSettingsService;
use OCA\Vereinsaufnahme\Service\TestDataCleanupService;
use OCA\Vereinsaufnahme\Service\UnverifiedApplicationPurger;
use Psr\Log\LoggerInterface;

class SettingsController extends Controller {

    public function __construct(
        string $appName,
        IRequest $request,
        private IConfig $config,
        private IGroupManager $groupManager,
        private IUserSession $userSession,
        private GroupMappingService $mappingService,
        private AppAccessService $accessService,
        private LoggerInterface $logger,
        private OperationSettingsService $operationSettings,
        private UnverifiedApplicationPurger $purger,
        private TestDataCleanupService $testDataCleanup,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * Operating switches: automatic admission, test mode, board
     * notifications, and the number of equal votes that decides.
     */
    public function saveOperation(
        bool $automatic = false,
        bool $testMode = false,
        bool $boardNotifications = false,
        bool $boardEmail = false,
        string $requiredVotes = '',
    ): DataResponse {

        if (!$this->isAdmin()) {
            return new DataResponse(
                ['message' => 'Zugriff verweigert.'],
                403
            );
        }

        $votes = trim($requiredVotes);

        if ($votes !== '' && (!ctype_digit($votes) || strlen($votes) > 3)) {
            return new DataResponse(
                ['message' => 'Die Mindestzahl der Stimmen muss eine ganze Zahl sein.'],
                400
            );
        }

        try {
            $this->operationSettings->save(
                $automatic,
                $testMode,
                $boardNotifications,
                $boardEmail,
                $votes === '' ? null : (int)$votes
            );
        } catch (\DomainException $e) {
            return new DataResponse(['message' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            $this->logger->error(
                'Betriebseinstellungen konnten nicht gespeichert werden.',
                ['app' => 'vereinsaufnahme', 'exceptionClass' => get_class($e)]
            );

            return new DataResponse(
                ['message' => 'Die Einstellungen konnten nicht gespeichert werden.'],
                500
            );
        }

        $this->logger->info(
            'Betriebseinstellungen der Vereinsaufnahme geändert.',
            [
                'app' => 'vereinsaufnahme',
                'actor' => $this->userSession->getUser()?->getUID(),
                'automatic' => $automatic,
                'testMode' => $testMode,
                'boardNotifications' => $boardNotifications,
                'boardEmail' => $boardEmail,
                'requiredVotes' => $this->operationSettings->requiredVotes(),
            ]
        );

        return new DataResponse([
            'message' => 'Betriebseinstellungen gespeichert.',
        ]);
    }

    /**
     * Deletes test applications with the members and accounts created
     * for them; only in test mode.
     */
    public function deleteTestData(string $confirm = ''): DataResponse {

        if (!$this->isAdmin()) {
            return new DataResponse(
                ['message' => 'Zugriff verweigert.'],
                403
            );
        }

        if ($confirm !== '1') {
            return new DataResponse(
                ['message' => 'Bitte das Löschen ausdrücklich bestätigen.'],
                400
            );
        }

        try {
            $result = $this->testDataCleanup->cleanup(
                (string)$this->userSession->getUser()?->getUID()
            );
        } catch (\DomainException $e) {
            return new DataResponse(['message' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            $this->logger->error(
                'Testdaten konnten nicht gelöscht werden.',
                ['app' => 'vereinsaufnahme', 'exceptionClass' => get_class($e)]
            );

            return new DataResponse(
                ['message' => 'Die Testdaten konnten nicht gelöscht werden.'],
                500
            );
        }

        $message = sprintf(
            'Gelöscht: %d Test-Anträge, %d Mitglieder, %d Konten.',
            $result['applications'],
            $result['members'],
            $result['accounts']
        );

        foreach ($result['skipped'] as $id => $reason) {
            $message .= ' Antrag Nr. ' . $id . ' übersprungen: ' . $reason;
        }

        return new DataResponse(['message' => $message]);
    }

    /**
     * Retention period for applications whose e-mail address was never
     * confirmed; empty switches the deletion off.
     */
    public function saveRetention(string $days = ''): DataResponse {

        if (!$this->isAdmin()) {
            return new DataResponse(
                ['message' => 'Zugriff verweigert.'],
                403
            );
        }

        $days = trim($days);

        if ($days !== '' && !preg_match('/\A[0-9]{1,4}\z/', $days)) {
            return new DataResponse(
                ['message' => 'Bitte eine ganze Zahl von Tagen eingeben oder das Feld leer lassen.'],
                400
            );
        }

        try {
            $this->purger->setDays($days === '' ? null : (int)$days);
        } catch (\DomainException $e) {
            return new DataResponse(['message' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            $this->logger->error(
                'Löschfrist konnte nicht gespeichert werden.',
                ['app' => 'vereinsaufnahme', 'exceptionClass' => get_class($e)]
            );

            return new DataResponse(
                ['message' => 'Die Frist konnte nicht gespeichert werden.'],
                500
            );
        }

        $this->logger->info(
            'Löschfrist für unbestätigte Anträge geändert.',
            [
                'app' => 'vereinsaufnahme',
                'actor' => $this->userSession->getUser()?->getUID(),
                'retentionDays' => $days === '' ? null : (int)$days,
            ]
        );

        return new DataResponse([
            'message' => $days === ''
                ? 'Unbestätigte Anträge werden nicht automatisch gelöscht.'
                : 'Unbestätigte Anträge werden nach ' . (int)$days . ' Tagen gelöscht.',
        ]);
    }

    /**
     * Nextcloud's "limit to groups" setting of this app or of
     * vereinsbuchhaltung.
     */
    public function saveAccess(
        bool $restricted = false,
        array $groups = [],
        string $app = AppAccessService::APP_ID,
    ): DataResponse {

        if (!$this->isAdmin()) {
            return new DataResponse(
                ['message' => 'Zugriff verweigert.'],
                403
            );
        }

        try {
            $this->accessService->setRestriction($restricted, $groups, $app);
        } catch (\DomainException $e) {
            return new DataResponse(['message' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            $this->logger->error(
                'Zugang zur App konnte nicht gespeichert werden.',
                ['app' => 'vereinsaufnahme', 'exceptionClass' => get_class($e)]
            );

            return new DataResponse(
                ['message' => 'Der Zugang konnte nicht gespeichert werden.'],
                500
            );
        }

        $this->logger->info(
            'Zugang zu einer App geändert.',
            [
                'app' => 'vereinsaufnahme',
                'actor' => $this->userSession->getUser()?->getUID(),
                'targetApp' => $app,
                'restricted' => $restricted,
            ]
        );

        return new DataResponse([
            'message' => $restricted
                ? 'Zugang auf die ausgewählten Gruppen beschränkt.'
                : 'Zugang für alle Benutzer freigegeben.',
        ]);
    }

    private function isAdmin(): bool {

        $user = $this->userSession->getUser();

        return $user !== null
            && $this->groupManager->isAdmin($user->getUID())
            && $this->userSession->getImpersonatingUserID() === null;
    }

    public function save(
        string $defaultGroup = '',
        array $mappings = [],
        array $allowedGroups = [],
    ): DataResponse {

        $user = $this->userSession->getUser();

        if (
            $user === null
            || !$this->groupManager->isAdmin($user->getUID())
            || $this->userSession->getImpersonatingUserID() !== null
        ) {
            return new DataResponse(
                ['message' => 'Zugriff verweigert.'],
                403
            );
        }

        $selectableGroups = array_column(
            $this->mappingService->getNextcloudGroups(),
            'id'
        );

        $validatedAllowed = [];

        foreach ($allowedGroups as $groupId) {
            if (
                !is_string($groupId)
                || !in_array($groupId, $selectableGroups, true)
                || !$this->mappingService->isSelectableGroup($groupId)
            ) {
                return new DataResponse(
                    ['message' => 'Ungültige erlaubte Gruppe.'],
                    400
                );
            }

            $validatedAllowed[$groupId] = $groupId;
        }

        $allowedGroups = array_values($validatedAllowed);

        if ($allowedGroups === []) {
            return new DataResponse(
                ['message' => 'Mindestens eine erlaubte Gruppe auswählen.'],
                400
            );
        }

        $contributionIds = array_map(
            'strval',
            array_column(
                $this->mappingService->getContributionGroups(),
                'id'
            )
        );

        if (!in_array($defaultGroup, $allowedGroups, true)) {
            return new DataResponse(
                ['message' => 'Ungültige Standardgruppe.'],
                400
            );
        }

        $validated = [];

        foreach ($mappings as $id => $groupId) {
            if (
                !in_array((string)$id, $contributionIds, true)
                || !is_string($groupId)
                || !in_array($groupId, $allowedGroups, true)
            ) {
                return new DataResponse(
                    ['message' => 'Ungültige Gruppenzuweisung.'],
                    400
                );
            }

            $validated[(string)$id] = $groupId;
        }

        $this->config->setAppValue(
            'vereinsaufnahme',
            'nextcloud_allowed_groups',
            json_encode($allowedGroups, JSON_THROW_ON_ERROR)
        );

        $this->config->setAppValue(
            'vereinsaufnahme',
            'nextcloud_default_group',
            $defaultGroup
        );

        $this->config->setAppValue(
            'vereinsaufnahme',
            'nextcloud_group_mappings',
            json_encode(
                (object)$validated,
                JSON_THROW_ON_ERROR
            )
        );

        return new DataResponse([
            'message' => 'Einstellungen gespeichert.',
        ]);
    }
}
