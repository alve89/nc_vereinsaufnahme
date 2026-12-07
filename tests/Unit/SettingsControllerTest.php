<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use OCA\Vereinsaufnahme\Controller\SettingsController;
use OCA\Vereinsaufnahme\Service\AppAccessService;
use OCA\Vereinsaufnahme\Service\GroupMappingService;
use OCA\Vereinsaufnahme\Service\OperationSettingsService;
use OCA\Vereinsaufnahme\Service\TestDataCleanupService;
use OCA\Vereinsaufnahme\Service\UnverifiedApplicationPurger;
use OCA\Vereinsbuchhaltung\Db\ContributionGroup;
use OCA\Vereinsbuchhaltung\Service\ContributionGroupService;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class SettingsControllerTest extends TestCase {

    private function createFixture(array $options = []): array {

        $stored = [];

        $config = $this->createStub(IConfig::class);

        $config->method('getAppValue')->willReturnCallback(
            static fn ($app, $key, $default = '') => $default
        );

        $config->method('setAppValue')->willReturnCallback(
            static function ($app, $key, $value) use (&$stored): void {
                self::assertSame('vereinsaufnahme', $app);
                $stored[$key] = $value;
            }
        );

        $groupManager = $this->createStub(IGroupManager::class);

        $groups = [];

        foreach ([
            'Gesangstalente', 'Passive', 'Chorleitung',
            'admin', 'Vorstand', 'Admin_Kasse',
        ] as $gid) {
            $group = $this->createStub(IGroup::class);
            $group->method('getGID')->willReturn($gid);
            $group->method('getDisplayName')->willReturn($gid);
            $groups[] = $group;
        }

        $groupManager->method('search')->willReturn($groups);
        $groupManager->method('isAdmin')
            ->willReturn($options['admin'] ?? true);

        $user = $this->createStub(IUser::class);
        $user->method('getUID')->willReturn('admin.user');

        $session = $this->createStub(IUserSession::class);
        $session->method('getUser')->willReturn(
            ($options['loggedIn'] ?? true) ? $user : null
        );
        $session->method('getImpersonatingUserID')
            ->willReturn($options['impersonator'] ?? null);

        $active = new ContributionGroup();
        $active->setId(1);
        $active->setName('Aktiv');
        $active->setIsActive(true);

        $passive = new ContributionGroup();
        $passive->setId(2);
        $passive->setName('Passiv');
        $passive->setIsActive(true);

        $contributionGroups = $this->createStub(
            ContributionGroupService::class
        );
        $contributionGroups->method('findAll')
            ->willReturn([$active, $passive]);

        $mapping = new GroupMappingService(
            $config,
            $groupManager,
            $contributionGroups
        );

        $access = (object)['calls' => [], 'errors' => [], 'infos' => [], 'operation' => [], 'retention' => [], 'cleanups' => []];

        $accessService = $this->createStub(AppAccessService::class);
        $accessService->method('setRestriction')->willReturnCallback(
            static function (bool $restricted, array $groups, string $app = 'vereinsaufnahme') use ($access, $options): void {
                if (isset($options['accessFails'])) {
                    throw $options['accessFails'];
                }

                $access->calls[] = [$restricted, $groups, $app];
            }
        );

        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(
            static function (string $message, array $context = []) use ($access): void {
                $access->errors[] = [$message, $context];
            }
        );
        $logger->method('info')->willReturnCallback(
            static function (string $message, array $context = []) use ($access): void {
                $access->infos[] = [$message, $context];
            }
        );

        $purger = $this->createStub(UnverifiedApplicationPurger::class);
        $purger->method('setDays')->willReturnCallback(
            static function (?int $days) use ($access, $options): void {
                if (isset($options['retentionFails'])) {
                    throw $options['retentionFails'];
                }

                $access->retention[] = $days;
            }
        );

        $operation = $this->createStub(OperationSettingsService::class);
        $operation->method('save')->willReturnCallback(
            static function (mixed ...$values) use ($access, $options): void {
                if (isset($options['operationFails'])) {
                    throw $options['operationFails'];
                }

                $access->operation[] = $values;
            }
        );

        $cleanup = $this->createStub(TestDataCleanupService::class);
        $cleanup->method('cleanup')->willReturnCallback(
            static function (string $actor) use ($access, $options): array {
                if (isset($options['cleanupFails'])) {
                    throw $options['cleanupFails'];
                }

                $access->cleanups[] = $actor;

                return $options['cleanupResult'] ?? ['applications' => 0, 'members' => 0, 'accounts' => 0, 'skipped' => []];
            }
        );

        $controller = new SettingsController(
            'vereinsaufnahme',
            $this->createStub(IRequest::class),
            $config,
            $groupManager,
            $session,
            $mapping,
            $accessService,
            $logger,
            $operation,
            $purger,
            $cleanup
        );

        return [
            'controller' => $controller,
            'stored' => &$stored,
            'access' => $access,
        ];
    }

    public function testSaveAllowedGroups(): void {

        $f = $this->createFixture();

        $response = $f['controller']->save(
            'Gesangstalente',
            ['2' => 'Passive'],
            ['Gesangstalente', 'Passive', 'Gesangstalente']
        );

        self::assertSame(200, $response->getStatus());
        self::assertSame(
            [
                'nextcloud_allowed_groups' => '["Gesangstalente","Passive"]',
                'nextcloud_default_group' => 'Gesangstalente',
                'nextcloud_group_mappings' => '{"2":"Passive"}',
            ],
            $f['stored']
        );
    }

    public function testSaveOnlyDefaultGroup(): void {

        $f = $this->createFixture();

        $response = $f['controller']->save(
            'Gesangstalente',
            [],
            ['Gesangstalente']
        );

        self::assertSame(200, $response->getStatus());
        self::assertSame(
            '["Gesangstalente"]',
            $f['stored']['nextcloud_allowed_groups']
        );
        self::assertSame('{}', $f['stored']['nextcloud_group_mappings']);
    }

    #[DataProvider('forbiddenUsers')]
    public function testAccessDenied(array $options): void {

        $f = $this->createFixture($options);

        $response = $f['controller']->save(
            'Gesangstalente',
            [],
            ['Gesangstalente']
        );

        self::assertSame(403, $response->getStatus());
        self::assertSame([], $f['stored']);
    }

    public static function forbiddenUsers(): array {
        return [
            'not logged in' => [['loggedIn' => false]],
            'no admin' => [['admin' => false]],
            'impersonated' => [['impersonator' => 'someone']],
        ];
    }

    #[DataProvider('invalidRequests')]
    public function testInvalidRequestStoresNothing(
        string $default,
        array $mappings,
        array $allowed
    ): void {

        $f = $this->createFixture();

        $response = $f['controller']->save($default, $mappings, $allowed);

        self::assertSame(400, $response->getStatus());
        self::assertSame([], $f['stored']);
    }

    public static function invalidRequests(): array {
        return [
            'no allowed groups' => ['Gesangstalente', [], []],
            'admin allowed' => ['Gesangstalente', [], ['Gesangstalente', 'admin']],
            'board allowed' => ['Gesangstalente', [], ['Gesangstalente', 'Vorstand']],
            'admin prefix allowed' => ['Gesangstalente', [], ['Gesangstalente', 'Admin_Kasse']],
            'unknown allowed' => ['Gesangstalente', [], ['Gesangstalente', 'Fehlt']],
            'non string allowed' => ['Gesangstalente', [], ['Gesangstalente', 5]],
            'nested allowed' => ['Gesangstalente', [], [['Gesangstalente']]],
            'case differs' => ['Gesangstalente', [], ['gesangstalente']],
            'default not allowed' => ['Passive', [], ['Gesangstalente']],
            'default empty' => ['', [], ['Gesangstalente']],
            'mapping not allowed' => ['Gesangstalente', ['1' => 'Passive'], ['Gesangstalente']],
            'mapping unknown contribution' => ['Gesangstalente', ['9' => 'Gesangstalente'], ['Gesangstalente']],
            'mapping not string' => ['Gesangstalente', ['1' => ['Passive']], ['Gesangstalente', 'Passive']],
        ];
    }

    // ----- access to the app -----

    public function testRestrictAccess(): void {

        $f = $this->createFixture();

        $response = $f['controller']->saveAccess(true, ['admin', 'Vorstand', 'Passive']);

        self::assertSame(200, $response->getStatus());
        self::assertSame([[true, ['admin', 'Vorstand', 'Passive'], 'vereinsaufnahme']], $f['access']->calls);
        self::assertSame('admin.user', $f['access']->infos[0][1]['actor']);
        self::assertSame('vereinsaufnahme', $f['access']->infos[0][1]['targetApp']);
        self::assertSame('Zugang auf die ausgewählten Gruppen beschränkt.', $response->getData()['message']);
    }

    public function testOpenAccess(): void {

        $f = $this->createFixture();

        $response = $f['controller']->saveAccess(false, []);

        self::assertSame(200, $response->getStatus());
        self::assertSame([[false, [], 'vereinsaufnahme']], $f['access']->calls);
        self::assertSame('Zugang für alle Benutzer freigegeben.', $response->getData()['message']);
    }

    #[DataProvider('forbiddenUsers')]
    public function testAccessOnlyForAdmins(array $options): void {

        $f = $this->createFixture($options);

        self::assertSame(403, $f['controller']->saveAccess(true, ['admin', 'Vorstand'])->getStatus());
        self::assertSame([], $f['access']->calls);
    }

    public function testInvalidAccessIsExplained(): void {

        $f = $this->createFixture(['accessFails' => new \DomainException('Unbekannte Gruppe: X')]);

        $response = $f['controller']->saveAccess(true, ['X']);

        self::assertSame(400, $response->getStatus());
        self::assertSame(['message' => 'Unbekannte Gruppe: X'], $response->getData());
    }

    public function testTechnicalAccessErrorIsHidden(): void {

        $f = $this->createFixture(['accessFails' => new \RuntimeException('SQLSTATE secret')]);

        $response = $f['controller']->saveAccess(true, ['admin', 'Vorstand']);

        self::assertSame(500, $response->getStatus());
        self::assertSame(['message' => 'Der Zugang konnte nicht gespeichert werden.'], $response->getData());
        self::assertSame(\RuntimeException::class, $f['access']->errors[0][1]['exceptionClass']);
        self::assertStringNotContainsString('secret', json_encode($f['access']->errors));
    }

    public function testAccessForVereinsbuchhaltung(): void {

        $f = $this->createFixture();

        $response = $f['controller']->saveAccess(true, ['admin', 'Vorstand', 'Gesangstalente'], 'vereinsbuchhaltung');

        self::assertSame(200, $response->getStatus());
        self::assertSame([[true, ['admin', 'Vorstand', 'Gesangstalente'], 'vereinsbuchhaltung']], $f['access']->calls);
        self::assertSame('vereinsbuchhaltung', $f['access']->infos[0][1]['targetApp']);
    }

    public function testUnknownAppIsExplained(): void {

        $f = $this->createFixture(['accessFails' => new \DomainException('Unbekannte App.')]);

        $response = $f['controller']->saveAccess(false, [], 'files');

        self::assertSame(400, $response->getStatus());
        self::assertSame(['message' => 'Unbekannte App.'], $response->getData());
        self::assertSame([], $f['access']->infos);
    }

    // ----- operating switches -----

    public function testSaveOperation(): void {

        $f = $this->createFixture();

        $response = $f['controller']->saveOperation(true, false, true, false);

        self::assertSame(200, $response->getStatus());
        self::assertSame(['message' => 'Betriebseinstellungen gespeichert.'], $response->getData());
        self::assertSame([[true, false, true, false, null]], $f['access']->operation);

        $log = $f['access']->infos[0][1];
        self::assertSame('admin.user', $log['actor']);
        self::assertTrue($log['automatic']);
        self::assertFalse($log['testMode']);
    }

    public function testOperationDefaultsSwitchEverythingOff(): void {

        $f = $this->createFixture();

        $f['controller']->saveOperation();

        self::assertSame([[false, false, false, false, null]], $f['access']->operation);
    }

    public function testSaveRequiredVotes(): void {

        $f = $this->createFixture();

        $response = $f['controller']->saveOperation(false, false, true, false, ' 3 ');

        self::assertSame(200, $response->getStatus());
        self::assertSame([[false, false, true, false, 3]], $f['access']->operation);
    }

    #[DataProvider('malformedVotes')]
    public function testMalformedRequiredVotesIsRejected(string $input): void {

        $f = $this->createFixture();

        $response = $f['controller']->saveOperation(false, false, true, false, $input);

        self::assertSame(400, $response->getStatus());
        self::assertSame(['message' => 'Die Mindestzahl der Stimmen muss eine ganze Zahl sein.'], $response->getData());
        self::assertSame([], $f['access']->operation);
    }

    public static function malformedVotes(): array {
        return [['-1'], ['2.5'], ['drei'], ['1e2'], ['1000']];
    }

    #[DataProvider('forbiddenUsers')]
    public function testOperationOnlyForAdmins(array $options): void {

        $f = $this->createFixture($options);

        self::assertSame(403, $f['controller']->saveOperation(true, true, true, true)->getStatus());
        self::assertSame([], $f['access']->operation);
        self::assertSame([], $f['access']->infos);
    }

    public function testIncompleteBoardIsExplained(): void {

        $message = 'Bei 5 Stimmberechtigten muss die Mindestzahl gleicher Stimmen zwischen 3 und 5 liegen.';
        $f = $this->createFixture(['operationFails' => new \DomainException($message)]);

        $response = $f['controller']->saveOperation(true, false, true, false);

        self::assertSame(400, $response->getStatus());
        self::assertSame(['message' => $message], $response->getData());
        self::assertSame([], $f['access']->infos);
    }

    public function testTechnicalOperationErrorIsHidden(): void {

        $f = $this->createFixture(['operationFails' => new \RuntimeException('SQLSTATE secret')]);

        $response = $f['controller']->saveOperation(false, false, false, false);

        self::assertSame(500, $response->getStatus());
        self::assertSame(['message' => 'Die Einstellungen konnten nicht gespeichert werden.'], $response->getData());
        self::assertSame(\RuntimeException::class, $f['access']->errors[0][1]['exceptionClass']);
        self::assertStringNotContainsString('secret', json_encode($f['access']->errors));
    }

    // ----- retention period -----

    #[DataProvider('retentionInputs')]
    public function testSaveRetention(string $input, ?int $stored, string $message): void {

        $f = $this->createFixture();

        $response = $f['controller']->saveRetention($input);

        self::assertSame(200, $response->getStatus());
        self::assertSame(['message' => $message], $response->getData());
        self::assertSame([$stored], $f['access']->retention);
        self::assertSame($stored, $f['access']->infos[0][1]['retentionDays']);
        self::assertSame('admin.user', $f['access']->infos[0][1]['actor']);
    }

    public static function retentionInputs(): array {
        return [
            'off' => ['', null, 'Unbestätigte Anträge werden nicht automatisch gelöscht.'],
            'blank is off' => ['  ', null, 'Unbestätigte Anträge werden nicht automatisch gelöscht.'],
            'seven' => ['7', 7, 'Unbestätigte Anträge werden nach 7 Tagen gelöscht.'],
            'trimmed' => [' 30 ', 30, 'Unbestätigte Anträge werden nach 30 Tagen gelöscht.'],
        ];
    }

    #[DataProvider('malformedRetention')]
    public function testMalformedRetentionIsRejected(string $input): void {

        $f = $this->createFixture();

        $response = $f['controller']->saveRetention($input);

        self::assertSame(400, $response->getStatus());
        self::assertSame(
            ['message' => 'Bitte eine ganze Zahl von Tagen eingeben oder das Feld leer lassen.'],
            $response->getData()
        );
        self::assertSame([], $f['access']->retention);
    }

    public static function malformedRetention(): array {
        return [['sieben'], ['-7'], ['7.5'], ['1e3'], ['12345'], ['7 Tage']];
    }

    public function testRetentionOutOfRangeIsExplained(): void {

        $f = $this->createFixture(['retentionFails' => new \DomainException('Die Frist muss zwischen 3 und 365 Tagen liegen.')]);

        $response = $f['controller']->saveRetention('2');

        self::assertSame(400, $response->getStatus());
        self::assertSame(['message' => 'Die Frist muss zwischen 3 und 365 Tagen liegen.'], $response->getData());
        self::assertSame([], $f['access']->infos);
    }

    public function testTechnicalRetentionErrorIsHidden(): void {

        $f = $this->createFixture(['retentionFails' => new \RuntimeException('SQLSTATE secret')]);

        $response = $f['controller']->saveRetention('7');

        self::assertSame(500, $response->getStatus());
        self::assertSame(['message' => 'Die Frist konnte nicht gespeichert werden.'], $response->getData());
        self::assertStringNotContainsString('secret', json_encode($f['access']->errors));
    }

    #[DataProvider('forbiddenUsers')]
    public function testRetentionOnlyForAdmins(array $options): void {

        $f = $this->createFixture($options);

        self::assertSame(403, $f['controller']->saveRetention('7')->getStatus());
        self::assertSame([], $f['access']->retention);
    }

    public function testDeleteTestData(): void {

        $f = $this->createFixture(['cleanupResult' => [
            'applications' => 2, 'members' => 1, 'accounts' => 1,
            'skipped' => [9 => 'Das Mitglied hat ein SEPA-Mandat.'],
        ]]);

        $response = $f['controller']->deleteTestData('1');

        self::assertSame(200, $response->getStatus());
        self::assertSame(
            ['message' => 'Gelöscht: 2 Test-Anträge, 1 Mitglieder, 1 Konten. Antrag Nr. 9 übersprungen: Das Mitglied hat ein SEPA-Mandat.'],
            $response->getData()
        );
        self::assertSame(['admin.user'], $f['access']->cleanups);
    }

    #[DataProvider('deniedCleanups')]
    public function testDeleteTestDataNeedsAdmin(array $options): void {

        $f = $this->createFixture($options);

        $response = $f['controller']->deleteTestData('1');

        self::assertSame(403, $response->getStatus());
        self::assertSame([], $f['access']->cleanups);
    }

    public static function deniedCleanups(): array {
        return [
            'no admin' => [['admin' => false]],
            'logged out' => [['loggedIn' => false]],
            'impersonated' => [['impersonator' => 'other.admin']],
        ];
    }

    #[DataProvider('missingConfirmations')]
    public function testDeleteTestDataNeedsConfirmation(string $confirm): void {

        $f = $this->createFixture();

        $response = $f['controller']->deleteTestData($confirm);

        self::assertSame(400, $response->getStatus());
        self::assertSame(['message' => 'Bitte das Löschen ausdrücklich bestätigen.'], $response->getData());
        self::assertSame([], $f['access']->cleanups);
    }

    public static function missingConfirmations(): array {
        return ['empty' => [''], 'zero' => ['0'], 'yes' => ['yes'], 'true' => ['true']];
    }

    public function testDeleteTestDataOutsideTestMode(): void {

        $f = $this->createFixture(['cleanupFails' => new \DomainException('Testdaten können nur im Testmodus gelöscht werden.')]);

        $response = $f['controller']->deleteTestData('1');

        self::assertSame(400, $response->getStatus());
        self::assertSame(['message' => 'Testdaten können nur im Testmodus gelöscht werden.'], $response->getData());
    }

    public function testDeleteTestDataErrorHidesDetails(): void {

        $f = $this->createFixture(['cleanupFails' => new \RuntimeException('SQLSTATE secret')]);

        $response = $f['controller']->deleteTestData('1');

        self::assertSame(500, $response->getStatus());
        self::assertSame(['message' => 'Die Testdaten konnten nicht gelöscht werden.'], $response->getData());
        self::assertStringNotContainsString('secret', json_encode($f['access']->errors));
        self::assertSame('RuntimeException', $f['access']->errors[0][1]['exceptionClass']);
    }
}
