<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use InvalidArgumentException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCP\IConfig;

class ApplicationService {

    public function __construct(
        private ApplicationMapper $applicationMapper,
        private CountryService $countryService,
        private IConfig $config
    ) {
    }

    public function create(array $data): Application {

        $data = $this->validate($data);
        $now = time();

        $application = new Application();

        $application->setFirstName($data['firstName']);
        $application->setLastName($data['lastName']);
        $application->setStreet($data['street']);
        $application->setPostalCode($data['postalCode']);
        $application->setCity($data['city']);
        $application->setCountry(
            $this->countryService->normalize($data['country'])
        );
        $application->setEmail($data['email']);
        $application->setPhone($data['phone']);

        $application->setMembershipType($data['membershipType']);
        $application->setRemarks($data['remarks']);

        $application->setBindingApplication(1);
        $application->setAcceptStatutes(1);
        $application->setAcceptContributionRules(1);
        $application->setAcknowledgePrivacy(1);
        $application->setMediaConsent($data['mediaConsent']);

        $application->setStatus(
            Application::STATUS_PENDING_VERIFICATION
        );

        $application->setCreatedAt($now);
        $application->setUpdatedAt($now);
        $application->setProcessingAttempts(0);

        // Decided by the server, not by the form: only applications
        // submitted in test mode may later be deleted with their
        // member and account.
        $application->setTestApplication(
            $this->config->getAppValue(
                'vereinsaufnahme',
                'test_mode',
                'no'
            ) === 'yes' ? 1 : 0
        );

        return $this->applicationMapper->insert($application);
    }

    public function validate(array $data): array {

        $validated = [];

        $requiredFields = [
            'firstName' => ['Vorname', 100],
            'lastName' => ['Nachname', 100],
            'street' => ['Straße und Hausnummer', 255],
            'postalCode' => ['Postleitzahl', 20],
            'city' => ['Wohnort', 100],
            'country' => ['Land', 2],
            'email' => ['E-Mail-Adresse', 254],
        ];

        foreach ($requiredFields as $field => [$label, $maxLength]) {

            $validated[$field] = $this->validateText(
                $data[$field] ?? null,
                $label,
                $maxLength,
                true
            );
        }

        $validated['country'] = $this->countryService->normalize(
            $validated['country']
        );

        $validated['email'] = mb_strtolower($validated['email']);

        if (!filter_var(
            $validated['email'],
            FILTER_VALIDATE_EMAIL
        )) {
            throw new InvalidArgumentException(
                'Bitte gib eine gültige E-Mail-Adresse an.'
            );
        }

        $validated['phone'] = $this->validateText(
            $data['phone'] ?? null,
            'Telefonnummer',
            50,
            false
        );

        $validated['remarks'] = $this->validateText(
            $data['remarks'] ?? null,
            'Bemerkungen',
            2000,
            false
        );

        $membershipType = $data['membershipType'] ?? null;

        if (!in_array($membershipType, [
            Application::MEMBERSHIP_ACTIVE,
            Application::MEMBERSHIP_PASSIVE,
        ], true)) {
            throw new InvalidArgumentException(
                'Bitte wähle eine gültige Mitgliedschaftsart.'
            );
        }

        $validated['membershipType'] = $membershipType;

        $requiredDeclarations = [
            'bindingApplication' => 'Verbindlicher Mitgliedsantrag',
            'acceptStatutes' => 'Anerkennung der Satzung',
            'acceptContributionRules' => 'Anerkennung der Beitragsordnung',
            'acknowledgePrivacy' => 'Kenntnisnahme der Datenschutzhinweise',
        ];

        foreach ($requiredDeclarations as $field => $label) {

            if (!$this->isChecked($data[$field] ?? null)) {
                throw new InvalidArgumentException(
                    'Erforderliche Erklärung fehlt: ' . $label
                );
            }

            $validated[$field] = 1;
        }

        $validated['mediaConsent'] = $this->isChecked(
            $data['mediaConsent'] ?? null
        ) ? 1 : 0;

        return $validated;
    }

    private function validateText(
        mixed $value,
        string $label,
        int $maxLength,
        bool $required
    ): ?string {

        if ($value !== null && !is_string($value)) {
            throw new InvalidArgumentException(
                $label . ': Ungültiger Datentyp.'
            );
        }

        $value = trim($value ?? '');

        if ($value === '') {

            if ($required) {
                throw new InvalidArgumentException(
                    $label . ' ist ein Pflichtfeld.'
                );
            }

            return null;
        }

        if (!mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException(
                $label . ': Ungültige Zeichenkodierung.'
            );
        }

        if (mb_strlen($value) > $maxLength) {
            throw new InvalidArgumentException(
                $label . ' darf maximal ' .
                $maxLength . ' Zeichen enthalten.'
            );
        }

        return $value;
    }

    private function isChecked(mixed $value): bool {

        return in_array($value, [
            true,
            1,
            '1',
        ], true);
    }
}
