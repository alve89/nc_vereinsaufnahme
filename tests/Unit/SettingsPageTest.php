<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use OCA\Vereinsaufnahme\AppInfo\Application;
use OCA\Vereinsaufnahme\Notification\Notifier;
use OCA\Vereinsaufnahme\Service\AppAccessService;
use OCA\Vereinsaufnahme\Service\OperationSettingsService;
use OCA\Vereinsaufnahme\Service\TestDataCleanupService;
use OCA\Vereinsaufnahme\Service\UnverifiedApplicationPurger;
use OCA\Vereinsaufnahme\Service\GroupMappingService;
use OCA\Vereinsaufnahme\Settings\AdminSettings;
use OCA\Vereinsaufnahme\Settings\Section;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

/**
 * Admin settings page, its section and the app registration.
 */
final class SettingsPageTest extends TestCase {

    public function testFormParameters(): void {

        $mapping = $this->createStub(GroupMappingService::class);
        $mapping->method('getDefaultGroup')->willReturn('Mitglieder');
        $mapping->method('getMappings')->willReturn(['active' => 'Aktiv']);
        $mapping->method('getContributionGroups')->willReturn(['Aktiv', 'Passiv']);
        $mapping->method('getNextcloudGroups')->willReturn(['Gesangstalente', 'Vorstand']);
        $mapping->method('getAllowedGroups')->willReturn(['Gesangstalente']);

        $urls = $this->createStub(IURLGenerator::class);
        $urls->method('linkToRoute')->willReturnCallback(static fn (string $route) => '/' . $route);

        $access = $this->createStub(AppAccessService::class);
        $access->method('getRestriction')->willReturnCallback(
            static fn (string $app = 'vereinsaufnahme') => $app === 'vereinsaufnahme' ? ['admin', 'Vorstand'] : []
        );
        $access->method('isEnabled')->willReturn(true);
        $access->method('getGroups')->willReturn([['id' => 'admin', 'name' => 'admin']]);

        $operationValues = [
            'automatic' => false,
            'testMode' => true,
            'boardNotifications' => true,
            'boardEmail' => false,
            'activeBoardMembers' => 3,
        ];
        $operation = $this->createStub(OperationSettingsService::class);
        $operation->method('get')->willReturn($operationValues);

        $purger = $this->createStub(UnverifiedApplicationPurger::class);
        $purger->method('getDays')->willReturn(7);
        $purger->method('countDue')->willReturn(2);

        $plans = [['id' => 15, 'memberId' => 3, 'account' => 'testa', 'blocked' => null]];
        $cleanup = $this->createMock(TestDataCleanupService::class);
        $cleanup->method('isTestMode')->willReturn(true);
        $cleanup->expects(self::once())->method('preview')->with('admin.user')->willReturn($plans);
        $cleanup->expects(self::never())->method('cleanup');

        $user = $this->createStub(\OCP\IUser::class);
        $user->method('getUID')->willReturn('admin.user');
        $session = $this->createStub(\OCP\IUserSession::class);
        $session->method('getUser')->willReturn($user);

        $settings = new AdminSettings($mapping, $urls, $access, $operation, $purger, $cleanup, $session);

        self::assertSame(
            [
                'defaultGroup' => 'Mitglieder',
                'mappings' => ['active' => 'Aktiv'],
                'contributionGroups' => ['Aktiv', 'Passiv'],
                'nextcloudGroups' => ['Gesangstalente', 'Vorstand'],
                'allowedGroups' => ['Gesangstalente'],
                'saveUrl' => '/vereinsaufnahme.settings.save',
                'operation' => $operationValues,
                'minBoardSize' => 3,
                'saveOperationUrl' => '/vereinsaufnahme.settings.save_operation',
                'accessApps' => [
                    ['app' => 'vereinsaufnahme', 'title' => 'Zugang zur App', 'enabled' => true, 'groups' => ['admin', 'Vorstand']],
                    ['app' => 'vereinsbuchhaltung', 'title' => 'Zugang zu Vereinsbuchhaltung', 'enabled' => true, 'groups' => []],
                ],
                'retention' => ['days' => 7, 'due' => 2, 'min' => 3, 'max' => 365],
                'testData' => ['testMode' => true, 'plans' => $plans],
                'deleteTestDataUrl' => '/vereinsaufnahme.settings.delete_test_data',
                'saveRetentionUrl' => '/vereinsaufnahme.settings.save_retention',
                'allGroups' => [['id' => 'admin', 'name' => 'admin']],
                'requiredAccessGroups' => ['admin', 'Vorstand'],
                'saveAccessUrl' => '/vereinsaufnahme.settings.save_access',
            ],
            $settings->getFormParameters()
        );
        self::assertSame('vereinsaufnahme', $settings->getSection());
        self::assertSame(50, $settings->getPriority());
    }

    public function testSection(): void {

        $urls = $this->createStub(IURLGenerator::class);
        $urls->method('imagePath')->willReturnCallback(
            static fn (string $app, string $image) => '/apps/' . $app . '/img/' . $image
        );

        $section = new Section($urls);

        // The settings page belongs to this section.
        self::assertSame('vereinsaufnahme', $section->getID());
        self::assertSame('Vereinsaufnahme', $section->getName());
        self::assertSame(76, $section->getPriority());
        self::assertSame('/apps/vereinsaufnahme/img/notification.svg', $section->getIcon());
    }

    public function testNotifierIsRegistered(): void {

        $context = $this->createMock(IRegistrationContext::class);
        $context->expects(self::once())
            ->method('registerNotifierService')
            ->with(Notifier::class);

        // The App constructor needs a running server.
        $app = (new \ReflectionClass(Application::class))->newInstanceWithoutConstructor();
        $app->register($context);

        self::assertSame('vereinsaufnahme', Application::APP_ID);
    }
}
