<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use OCA\Vereinsaufnahme\Service\CountryService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CountryServiceTest extends TestCase {

    private CountryService $service;

    protected function setUp(): void {
        $this->service = new CountryService();
    }

    public function testCountryCount(): void {
        self::assertCount(
            249,
            $this->service->getCountries()
        );
    }

    public function testDefaultCountry(): void {
        self::assertSame(
            'DE',
            CountryService::DEFAULT_COUNTRY
        );
    }

    #[DataProvider('validCountries')]
    public function testNormalization(
        string $input,
        string $expected
    ): void {
        self::assertSame(
            $expected,
            $this->service->normalize($input)
        );
    }

    public static function validCountries(): array {
        return [
            ['DE', 'DE'],
            ['de', 'DE'],
            [' de ', 'DE'],
            ['AT', 'AT'],
            ['ch', 'CH'],
            ['US', 'US'],
            ['FR', 'FR'],
        ];
    }

    #[DataProvider('invalidCountries')]
    public function testInvalidCountry(
        string $input
    ): void {
        $this->expectException(
            \InvalidArgumentException::class
        );

        $this->service->normalize($input);
    }

    public static function invalidCountries(): array {
        return [
            ['XX'],
            ['ZZ'],
            ['Deutschland'],
            [''],
            ['123'],
        ];
    }

    public function testGermanCountryNames(): void {
        self::assertSame(
            'Deutschland',
            $this->service->getName('DE')
        );

        self::assertSame(
            'Österreich',
            $this->service->getName('AT')
        );

        self::assertSame(
            'Schweiz',
            $this->service->getName('CH')
        );
    }
}
