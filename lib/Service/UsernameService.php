<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use OCP\IUserManager;

class UsernameService {

    private const MAX_LENGTH = 64;

    public function __construct(
        private IUserManager $userManager,
    ) {
    }

    public function buildBase(
        string $firstName,
        string $lastName
    ): string {
        $first = $this->normalize($firstName);
        $last = $this->normalize($lastName);

        if ($first === '' || $last === '') {
            throw new \InvalidArgumentException(
                'Aus dem Namen kann kein Benutzername erzeugt werden.'
            );
        }

        return $first . '.' . $last;
    }

    public function generate(
        string $firstName,
        string $lastName
    ): string {
        $base = $this->buildBase($firstName, $lastName);

        for ($number = 1; $number <= 10000; $number++) {
            $suffix = $number === 1 ? '' : (string)$number;

            $candidate = $this->fitUsername($base, $suffix);

            if (!$this->userManager->userExists($candidate)) {
                return $candidate;
            }
        }

        throw new \RuntimeException(
            'Kein freier Benutzername gefunden.'
        );
    }

    private function normalize(string $name): string {
        $name = mb_strtolower(trim($name), 'UTF-8');

        $name = strtr($name, [
            'ä' => 'ae',
            'ö' => 'oe',
            'ü' => 'ue',
            'ß' => 'ss',
            "'" => '',
            '’' => '',
            'ʼ' => '',
        ]);

        $name = preg_replace('/[\p{Pd}\s]+/u', '-', $name);

        $ascii = iconv(
            'UTF-8',
            'ASCII//TRANSLIT//IGNORE',
            $name
        );

        if ($ascii === false) {
            throw new \InvalidArgumentException(
                'Der Name konnte nicht normalisiert werden.'
            );
        }

        $ascii = strtolower($ascii);
        $ascii = preg_replace('/[^a-z0-9-]/', '', $ascii);
        $ascii = preg_replace('/-+/', '-', $ascii);

        return trim($ascii, '-');
    }

    private function fitUsername(
        string $base,
        string $suffix
    ): string {

        $maxLength = self::MAX_LENGTH - strlen($suffix);

        if (strlen($base) <= $maxLength) {
            return $base . $suffix;
        }

        [$firstName, $lastName] = explode('.', $base, 2);

        // Reserve one character for the separator.
        $available = $maxLength - 1;

        $firstLimit = min(
            strlen($firstName),
            intdiv($available, 2)
        );

        $lastLimit = min(
            strlen($lastName),
            $available - $firstLimit
        );

        // Redistribute unused characters.
        $firstLimit = min(
            strlen($firstName),
            $available - $lastLimit
        );

        $firstName = rtrim(
            substr($firstName, 0, $firstLimit),
            '-'
        );

        $lastName = rtrim(
            substr($lastName, 0, $lastLimit),
            '-'
        );

        return $firstName . '.' . $lastName . $suffix;
    }
}
