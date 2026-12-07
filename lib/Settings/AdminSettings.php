<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Settings;

use OCP\AppFramework\Http\TemplateResponse;
use OCP\Settings\ISettings;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Util;
use OCA\Vereinsaufnahme\Service\AppAccessService;
use OCA\Vereinsaufnahme\Service\GroupMappingService;
use OCA\Vereinsaufnahme\Service\OperationSettingsService;
use OCA\Vereinsaufnahme\Service\TestDataCleanupService;
use OCA\Vereinsaufnahme\Service\UnverifiedApplicationPurger;

class AdminSettings implements ISettings {

    public function __construct(
        private GroupMappingService $mappingService,
        private IURLGenerator $urlGenerator,
        private AppAccessService $accessService,
        private OperationSettingsService $operationSettings,
        private UnverifiedApplicationPurger $purger,
        private TestDataCleanupService $testDataCleanup,
        private IUserSession $userSession,
    ) {
    }

    public function getForm(): TemplateResponse {
        Util::addScript('vereinsaufnahme', 'settings');
        Util::addStyle('vereinsaufnahme', 'settings');

        return new TemplateResponse(
            'vereinsaufnahme',
            'settings/admin',
            $this->getFormParameters()
        );
    }

    /**
     * Template parameters of the admin form.
     */
    public function getFormParameters(): array {
        return [
            'defaultGroup' =>
                $this->mappingService->getDefaultGroup(),
            'mappings' =>
                $this->mappingService->getMappings(),
            'contributionGroups' =>
                $this->mappingService->getContributionGroups(),
            'nextcloudGroups' =>
                $this->mappingService->getNextcloudGroups(),
            'allowedGroups' =>
                $this->mappingService->getAllowedGroups(),
            'saveUrl' =>
                $this->urlGenerator->linkToRoute(
                    'vereinsaufnahme.settings.save'
                ),
            'operation' =>
                $this->operationSettings->get(),
            'minBoardSize' =>
                \OCA\Vereinsaufnahme\Service\VotingRule::MIN_BOARD_SIZE,
            'saveOperationUrl' =>
                $this->urlGenerator->linkToRoute(
                    'vereinsaufnahme.settings.save_operation'
                ),
            'accessApps' =>
                $this->getAccessApps(),
            'retention' => [
                'days' => $this->purger->getDays(),
                'due' => $this->purger->countDue(),
                'min' => UnverifiedApplicationPurger::MIN_DAYS,
                'max' => UnverifiedApplicationPurger::MAX_DAYS,
            ],
            'testData' => [
                'testMode' => $this->testDataCleanup->isTestMode(),
                'plans' => $this->testDataCleanup->preview(
                    $this->userSession->getUser()?->getUID()
                ),
            ],
            'deleteTestDataUrl' =>
                $this->urlGenerator->linkToRoute(
                    'vereinsaufnahme.settings.delete_test_data'
                ),
            'saveRetentionUrl' =>
                $this->urlGenerator->linkToRoute(
                    'vereinsaufnahme.settings.save_retention'
                ),
            'allGroups' =>
                $this->accessService->getGroups(),
            'requiredAccessGroups' =>
                AppAccessService::REQUIRED_GROUPS,
            'saveAccessUrl' =>
                $this->urlGenerator->linkToRoute(
                    'vereinsaufnahme.settings.save_access'
                ),
        ];
    }

    /**
     * @return list<array{app: string, title: string, enabled: bool, groups: list<string>}>
     */
    private function getAccessApps(): array {

        $apps = [];

        foreach ([
            'vereinsaufnahme' => 'Zugang zur App',
            'vereinsbuchhaltung' => 'Zugang zu Vereinsbuchhaltung',
        ] as $app => $title) {
            $enabled = $this->accessService->isEnabled($app);

            $apps[] = [
                'app' => $app,
                'title' => $title,
                'enabled' => $enabled,
                'groups' => $enabled
                    ? $this->accessService->getRestriction($app)
                    : [],
            ];
        }

        return $apps;
    }

    public function getSection(): string {
        return 'vereinsaufnahme';
    }

    public function getPriority(): int {
        return 50;
    }
}
