<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use DomainException;
use OCP\App\IAppManager;
use OCP\IGroup;
use OCP\IGroupManager;

/**
 * Access to this app and to vereinsbuchhaltung: shows and changes
 * Nextcloud's own "limit to groups" setting of the app (the same one as
 * in the app management), no own mechanism.
 *
 * The groups only decide who sees an app. Overview, voting and detail
 * pages additionally stay reserved for the board. Users who are not
 * logged in can still use public pages, because Nextcloud loads every
 * enabled app for anonymous requests.
 */
class AppAccessService {

    public const APP_ID = 'vereinsaufnahme';

    /** Apps whose access can be managed here. */
    public const APPS = ['vereinsaufnahme', 'vereinsbuchhaltung'];

    /**
     * Must keep access to both apps: the board works with this app and
     * the admission runs in the request of the deciding board member,
     * which needs vereinsbuchhaltung; administrators receive stop
     * notifications.
     */
    public const REQUIRED_GROUPS = ['admin', 'Vorstand'];

    public function __construct(
        private IAppManager $appManager,
        private IGroupManager $groupManager,
    ) {
    }

    /**
     * @return list<string> group ids, empty if the app is open to all users
     */
    public function getRestriction(string $appId = self::APP_ID): array {

        $this->assertManaged($appId);

        $groups = $this->appManager->getAppRestriction($appId);

        return array_values(array_filter($groups, 'is_string'));
    }

    public function isEnabled(string $appId): bool {

        $this->assertManaged($appId);

        return $this->appManager->isEnabledForAnyone($appId);
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    public function getGroups(): array {

        $result = [];

        foreach ($this->groupManager->search('') as $group) {
            $result[] = [
                'id' => $group->getGID(),
                'name' => $group->getDisplayName(),
            ];
        }

        usort(
            $result,
            static fn (array $a, array $b): int =>
                strnatcasecmp($a['name'], $b['name'])
        );

        return $result;
    }

    /**
     * @param array<mixed> $groupIds
     *
     * @throws DomainException on invalid input, nothing is changed then
     */
    public function setRestriction(bool $restricted, array $groupIds, string $appId = self::APP_ID): void {

        $this->assertManaged($appId);

        // Never enable an app that is switched off.
        if (!$this->appManager->isEnabledForAnyone($appId)) {
            throw new DomainException('Die App ist nicht aktiviert: ' . $appId);
        }

        if (!$restricted) {
            $this->appManager->enableApp($appId);

            return;
        }

        /** @var array<string, IGroup> $groups */
        $groups = [];

        foreach ($groupIds as $groupId) {

            if (!is_string($groupId) || $groupId === '') {
                throw new DomainException('Ungültige Gruppe.');
            }

            $group = $this->groupManager->get($groupId);

            if ($group === null) {
                throw new DomainException('Unbekannte Gruppe: ' . $groupId);
            }

            $groups[$group->getGID()] = $group;
        }

        foreach (self::REQUIRED_GROUPS as $required) {
            if (!isset($groups[$required])) {
                throw new DomainException(
                    'Die Gruppen „admin“ und „Vorstand“ müssen Zugang behalten.'
                );
            }
        }

        $this->appManager->enableAppForGroups($appId, array_values($groups));
    }

    private function assertManaged(string $appId): void {
        if (!in_array($appId, self::APPS, true)) {
            throw new DomainException('Unbekannte App.');
        }
    }
}
