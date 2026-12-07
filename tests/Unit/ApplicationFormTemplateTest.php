<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/template-functions.php';

/**
 * Public application form: "Test-Antrag" in test mode.
 */
final class ApplicationFormTemplateTest extends TestCase {

    private function render(bool $testMode): string {

        $_ = [
            'countries' => ['DE' => 'Deutschland'],
            'defaultCountry' => 'DE',
            'submitUrl' => '/submit',
            'testMode' => $testMode,
            'requesttoken' => 'token',
        ];

        ob_start();

        try {
            include dirname(__DIR__, 2) . '/templates/application.php';
        } finally {
            $html = ob_get_clean();
        }

        return $html;
    }

    public function testTestModeShowsFixedCheckbox(): void {

        $html = $this->render(true);

        preg_match('~<input type="checkbox"\s+id="testApplication"[^>]*>~', $html, $m);

        self::assertNotEmpty($m);
        self::assertStringContainsString('checked', $m[0]);
        self::assertStringContainsString('disabled', $m[0]);
        // Not sent with the form: the server decides.
        self::assertStringNotContainsString('name=', $m[0]);
        self::assertStringContainsString('Test-Antrag.', $html);
    }

    public function testNoCheckboxOutsideTestMode(): void {

        $html = $this->render(false);

        self::assertStringNotContainsString('testApplication', $html);
        self::assertStringNotContainsString('Test-Antrag', $html);
        self::assertStringContainsString('Mitgliedschaft beantragen', $html);
    }
}