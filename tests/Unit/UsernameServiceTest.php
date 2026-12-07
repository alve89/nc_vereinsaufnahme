<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use OCA\Vereinsaufnahme\Service\UsernameService;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UsernameServiceTest extends TestCase {

    #[DataProvider('names')]
    public function testUsernameNormalization(
        string $firstName,
        string $lastName,
        string $expected
    ): void {

        $manager = $this->createStub(IUserManager::class);
        $service = new UsernameService($manager);

        self::assertSame(
            $expected,
            $service->buildBase($firstName, $lastName)
        );
    }

    public static function names(): array {
        return [
            ['Peter', 'Meier', 'peter.meier'],
            ['Peter', 'Meier-Schmidt', 'peter.meier-schmidt'],
            ['Peter-Klaus', 'Meier-Schmidt',
                'peter-klaus.meier-schmidt'],
            ['Peter Klaus', 'Meier Schmidt',
                'peter-klaus.meier-schmidt'],
            ['Jörg', 'Müller', 'joerg.mueller'],
            ['Änne', 'Groß', 'aenne.gross'],
            ['René', 'André', 'rene.andre'],
            ['José', 'García', 'jose.garcia'],
            ['Anne', "O'Connor", 'anne.oconnor'],
            [' Peter ', ' Meier ', 'peter.meier'],
            ['PETER', 'MEIER', 'peter.meier'],
        ];
    }

    public function testAvailableUsername(): void {

        $manager = $this->createMock(IUserManager::class);

        $manager->expects(self::once())
            ->method('userExists')
            ->with('peter.meier')
            ->willReturn(false);

        $service = new UsernameService($manager);

        self::assertSame(
            'peter.meier',
            $service->generate('Peter', 'Meier')
        );
    }

    public function testFirstCollision(): void {

        $manager = $this->createMock(IUserManager::class);

        $manager->expects(self::exactly(2))
            ->method('userExists')
            ->willReturnMap([
                ['peter.meier', true],
                ['peter.meier2', false],
            ]);

        $service = new UsernameService($manager);

        self::assertSame(
            'peter.meier2',
            $service->generate('Peter', 'Meier')
        );
    }

    public function testMultipleCollisions(): void {

        $manager = $this->createMock(IUserManager::class);

        $manager->expects(self::exactly(3))
            ->method('userExists')
            ->willReturnMap([
                ['peter.meier', true],
                ['peter.meier2', true],
                ['peter.meier3', false],
            ]);

        $service = new UsernameService($manager);

        self::assertSame(
            'peter.meier3',
            $service->generate('Peter', 'Meier')
        );
    }

    #[DataProvider('invalidNames')]
    public function testInvalidName(
        string $firstName,
        string $lastName
    ): void {

        $manager = $this->createStub(IUserManager::class);
        $service = new UsernameService($manager);

        $this->expectException(
            \InvalidArgumentException::class
        );

        $service->buildBase($firstName, $lastName);
    }

    public static function invalidNames(): array {
        return [
            ['', 'Meier'],
            ['Peter', ''],
            ['   ', 'Meier'],
            ['!!!', 'Meier'],
        ];
    }

    public function testMaximumUsernameLength(): void {

        $manager = $this->createStub(IUserManager::class);

        $manager->method('userExists')
            ->willReturn(false);

        $service = new UsernameService($manager);

        $username = $service->generate(
            str_repeat('a', 50),
            str_repeat('b', 50)
        );

        self::assertLessThanOrEqual(
            64,
            strlen($username)
        );
    }

    #[DataProvider('longNames')]
    public function testLongUsernameStructure(
        string $firstName,
        string $lastName
    ): void {

        $manager = $this->createStub(IUserManager::class);

        $manager->method('userExists')
            ->willReturn(false);

        $service = new UsernameService($manager);

        $username = $service->generate(
            $firstName,
            $lastName
        );

        self::assertLessThanOrEqual(64, strlen($username));

        self::assertMatchesRegularExpression(
            '/^[a-z0-9-]+\\.[a-z0-9-]+$/D',
            $username
        );

        self::assertStringStartsWith('a', $username);

        self::assertStringContainsString('.b', $username);
    }

    public static function longNames(): array {
        return [
            [str_repeat('a', 100), 'bbbb'],
            ['aaaa', str_repeat('b', 100)],
            [str_repeat('a', 100), str_repeat('b', 100)],
        ];
    }

    public function testLongUsernameWithCollisions(): void {

        $manager = $this->createMock(IUserManager::class);

        $manager->expects(self::exactly(10))
            ->method('userExists')
            ->willReturnCallback(
                static function (string $uid): bool {
                    self::assertLessThanOrEqual(
                        64,
                        strlen($uid)
                    );

                    self::assertMatchesRegularExpression(
                        '/^[a-z0-9-]+\\.[a-z0-9-]+$/D',
                        $uid
                    );

                    return !str_ends_with($uid, '10');
                }
            );

        $service = new UsernameService($manager);

        $username = $service->generate(
            str_repeat('a', 100),
            str_repeat('b', 100)
        );

        self::assertSame(64, strlen($username));
        self::assertStringEndsWith('10', $username);
        self::assertStringContainsString('.b', $username);
    }
}
