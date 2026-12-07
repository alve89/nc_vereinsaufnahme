<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use InvalidArgumentException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsaufnahme\Service\ApplicationService;
use OCA\Vereinsaufnahme\Service\CountryService;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Validation of the public application form and creation of the
 * application.
 */
final class ApplicationServiceTest extends TestCase {

    private static function validData(array $changes = []): array {

        return array_merge([
            'firstName' => '  Peter ',
            'lastName' => 'Meier',
            'street' => 'Hauptstraße 1',
            'postalCode' => '12345',
            'city' => 'Musterstadt',
            'country' => 'de',
            'email' => ' Peter.Meier@Example.org ',
            'phone' => '',
            'membershipType' => Application::MEMBERSHIP_ACTIVE,
            'remarks' => '',
            'bindingApplication' => '1',
            'acceptStatutes' => '1',
            'acceptContributionRules' => '1',
            'acknowledgePrivacy' => '1',
            'mediaConsent' => '',
        ], $changes);
    }

    private function createService(?ApplicationMapper $mapper = null, string $testMode = 'no'): ApplicationService {

        $config = $this->createStub(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static fn (string $app, string $key, $default = '') =>
                [$app, $key] === ['vereinsaufnahme', 'test_mode'] ? $testMode : $default
        );

        return new ApplicationService(
            $mapper ?? $this->createStub(ApplicationMapper::class),
            new CountryService(),
            $config
        );
    }

    // ----- validate -----

    public function testValidDataIsNormalized(): void {

        $data = $this->createService()->validate(self::validData());

        self::assertSame('Peter', $data['firstName']);
        self::assertSame('DE', $data['country']);
        self::assertSame('peter.meier@example.org', $data['email']);
        self::assertNull($data['phone']);
        self::assertNull($data['remarks']);
        self::assertSame(Application::MEMBERSHIP_ACTIVE, $data['membershipType']);
        self::assertSame(1, $data['bindingApplication']);
        self::assertSame(1, $data['acknowledgePrivacy']);
        self::assertSame(0, $data['mediaConsent']);
    }

    public function testOptionalFieldsAndConsentAreKept(): void {

        $data = $this->createService()->validate(self::validData([
            'phone' => ' 0123 456 ',
            'remarks' => 'Bass',
            'membershipType' => Application::MEMBERSHIP_PASSIVE,
            'mediaConsent' => '1',
        ]));

        self::assertSame('0123 456', $data['phone']);
        self::assertSame('Bass', $data['remarks']);
        self::assertSame(Application::MEMBERSHIP_PASSIVE, $data['membershipType']);
        self::assertSame(1, $data['mediaConsent']);
    }

    public function testUnknownFieldsAreDropped(): void {

        $data = $this->createService()->validate(
            self::validData(['status' => 'approved', 'id' => 5])
        );

        self::assertArrayNotHasKey('status', $data);
        self::assertArrayNotHasKey('id', $data);
    }

    #[DataProvider('invalidData')]
    public function testInvalidDataIsRejected(array $changes, string $message): void {

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->createService()->validate(self::validData($changes));
    }

    public static function invalidData(): array {

        $cases = [];

        foreach ([
            'firstName' => 'Vorname', 'lastName' => 'Nachname',
            'street' => 'Straße und Hausnummer', 'postalCode' => 'Postleitzahl',
            'city' => 'Wohnort', 'country' => 'Land', 'email' => 'E-Mail-Adresse',
        ] as $field => $label) {
            $cases[$field . ' missing'] = [[$field => null], $label . ' ist ein Pflichtfeld.'];
            $cases[$field . ' blank'] = [[$field => "  \t "], $label . ' ist ein Pflichtfeld.'];
            $cases[$field . ' array'] = [[$field => ['x']], $label . ': Ungültiger Datentyp.'];
        }

        return $cases + [
            'first name too long' => [['firstName' => str_repeat('ä', 101)], 'Vorname darf maximal 100 Zeichen'],
            'street too long' => [['street' => str_repeat('a', 256)], 'maximal 255 Zeichen'],
            'remarks too long' => [['remarks' => str_repeat('a', 2001)], 'Bemerkungen darf maximal 2000'],
            'phone too long' => [['phone' => str_repeat('1', 51)], 'Telefonnummer darf maximal 50'],
            'phone wrong type' => [['phone' => 123], 'Telefonnummer: Ungültiger Datentyp.'],
            'invalid utf-8' => [['city' => "Musterstadt\xC3"], 'Wohnort: Ungültige Zeichenkodierung.'],
            'unknown country' => [['country' => 'XX'], 'Ungültiger Ländercode.'],
            'country too long' => [['country' => 'DEU'], 'Land darf maximal 2 Zeichen'],
            'invalid email' => [['email' => 'peter.meier'], 'gültige E-Mail-Adresse'],
            'email with space' => [['email' => 'peter meier@example.org'], 'gültige E-Mail-Adresse'],
            'email too long' => [['email' => str_repeat('a', 250) . '@x.de'], 'maximal 254'],
            'no membership type' => [['membershipType' => null], 'Mitgliedschaftsart'],
            'membership type case' => [['membershipType' => 'Active'], 'Mitgliedschaftsart'],
            'binding missing' => [['bindingApplication' => ''], 'Verbindlicher Mitgliedsantrag'],
            'statutes "on"' => [['acceptStatutes' => 'on'], 'Anerkennung der Satzung'],
            'contribution "true"' => [['acceptContributionRules' => 'true'], 'Beitragsordnung'],
            'privacy 2' => [['acknowledgePrivacy' => 2], 'Datenschutzhinweise'],
        ];
    }

    public function testMaximumLengthsAreAllowed(): void {

        $data = $this->createService()->validate(self::validData([
            'firstName' => str_repeat('ä', 100),
            'remarks' => str_repeat('a', 2000),
            'email' => str_repeat('a', 64) . '@' . str_repeat('b', 60) . '.de',
        ]));

        self::assertSame(100, mb_strlen($data['firstName']));
        self::assertSame(2000, mb_strlen($data['remarks']));
    }

    #[DataProvider('checkedValues')]
    public function testAcceptedCheckboxValues(mixed $value): void {

        $data = $this->createService()->validate(self::validData([
            'acceptStatutes' => $value,
            'mediaConsent' => $value,
        ]));

        self::assertSame(1, $data['acceptStatutes']);
        self::assertSame(1, $data['mediaConsent']);
    }

    public static function checkedValues(): array {
        return [[true], [1], ['1']];
    }

    // ----- create -----

    public function testCreateStoresPendingApplication(): void {

        $mapper = $this->createMock(ApplicationMapper::class);

        $mapper->expects(self::once())->method('insert')->willReturnCallback(
            static function (Application $a): Application {
                $a->setId(7);

                return $a;
            }
        );

        $before = time();

        $a = $this->createService($mapper)->create(self::validData(['mediaConsent' => '1']));

        self::assertSame(7, $a->getId());
        self::assertSame(Application::STATUS_PENDING_VERIFICATION, $a->getStatus());
        self::assertSame('Peter', $a->getFirstName());
        self::assertSame('peter.meier@example.org', $a->getEmail());
        self::assertSame('DE', $a->getCountry());
        self::assertSame(1, $a->getBindingApplication());
        self::assertSame(1, $a->getAcceptStatutes());
        self::assertSame(1, $a->getAcceptContributionRules());
        self::assertSame(1, $a->getAcknowledgePrivacy());
        self::assertSame(1, $a->getMediaConsent());
        self::assertSame(0, $a->getProcessingAttempts());
        self::assertGreaterThanOrEqual($before, $a->getCreatedAt());
        self::assertSame($a->getCreatedAt(), $a->getUpdatedAt());
        self::assertNull($a->getDecidedAt());
        self::assertNull($a->getEligibleVoters());
        self::assertSame(0, $a->getTestApplication());
    }

    #[DataProvider('modeValues')]
    public function testServerMarksTestApplications(string $testMode, int $expected): void {

        $mapper = $this->createStub(ApplicationMapper::class);
        $mapper->method('insert')->willReturnArgument(0);

        // A form value cannot change the decision.
        $a = $this->createService($mapper, $testMode)->create(
            self::validData(['testApplication' => $expected === 1 ? '0' : '1'])
        );

        self::assertSame($expected, $a->getTestApplication());
    }

    public static function modeValues(): array {
        return [
            'test mode on' => ['yes', 1],
            'test mode off' => ['no', 0],
            'unexpected value' => ['true', 0],
        ];
    }

    public function testInvalidDataIsNotStored(): void {

        $mapper = $this->createMock(ApplicationMapper::class);
        $mapper->expects(self::never())->method('insert');

        $this->expectException(InvalidArgumentException::class);

        $this->createService($mapper)->create(self::validData(['email' => 'x']));
    }
}
