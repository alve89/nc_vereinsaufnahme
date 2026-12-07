<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use OCP\IConfig;
use OCP\IGroupManager;
use OCA\Vereinsbuchhaltung\Service\ContributionGroupService;

class GroupMappingService {

    private const APP_ID = 'vereinsaufnahme';
    private const DEFAULT_GROUP = 'Gesangstalente';
    private const ALLOWED_GROUPS_KEY = 'nextcloud_allowed_groups';
    private const DEFAULT_ALLOWED_GROUPS = ['Gesangstalente'];

    public function __construct(
        private IConfig $config,
        private IGroupManager $groupManager,
        private ContributionGroupService $contributionGroups,
    ) {
    }

    public function getDefaultGroup(): string {
        return $this->config->getAppValue(
            self::APP_ID,
            'nextcloud_default_group',
            self::DEFAULT_GROUP
        );
    }

    public function getMappings(): array {
        $raw = $this->config->getAppValue(
            self::APP_ID,
            'nextcloud_group_mappings',
            '{}'
        );

        $mappings = json_decode(
            $raw,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        if (!is_array($mappings)) {
            throw new \RuntimeException(
                'Ungültige Gruppenkonfiguration.'
            );
        }

        return $mappings;
    }

    public function getContributionGroups(): array {
        $result = [];

        foreach ($this->contributionGroups->findAll() as $group) {
            $result[] = [
                'id' => $group->getId(),
                'name' => $group->getName(),
                'active' => $group->getIsActive(),
            ];
        }

        return $result;
    }

    /**
     * Explicitly allowed admission target groups as selected in the
     * admin settings. Without a stored selection only the default
     * group Gesangstalente is allowed.
     *
     * @return string[]
     */
    public function getAllowedGroups(): array {
        $raw = $this->config->getAppValue(
            self::APP_ID,
            self::ALLOWED_GROUPS_KEY,
            ''
        );

        if ($raw === '') {
            return self::DEFAULT_ALLOWED_GROUPS;
        }

        $groups = json_decode(
            $raw,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        if (!is_array($groups) || !array_is_list($groups)) {
            throw new \RuntimeException(
                'Ungültige Konfiguration der erlaubten Gruppen.'
            );
        }

        foreach ($groups as $group) {
            if (!is_string($group) || trim($group) === '') {
                throw new \RuntimeException(
                    'Ungültige Konfiguration der erlaubten Gruppen.'
                );
            }
        }

        return array_values(array_unique($groups));
    }

    /**
     * Groups that may be selected as allowed target groups (all
     * existing groups except privileged ones).
     */
    public function getNextcloudGroups(): array {
        $result = [];

        foreach ($this->groupManager->search('') as $group) {
            $id = $group->getGID();

            if (!$this->isSelectableGroup($id)) {
                continue;
            }

            $result[] = [
                'id' => $id,
                'name' => $group->getDisplayName(),
            ];
        }

        usort(
            $result,
            static fn ($a, $b) =>
                strnatcasecmp($a['name'], $b['name'])
        );

        return $result;
    }

    /**
     * Privileged groups can never become admission targets, even if
     * they were stored as allowed.
     */
    public function isSelectableGroup(string $groupId): bool {
        $normalized = mb_strtolower(trim($groupId));

        return $normalized !== '' && !in_array(
            $normalized,
            ['admin', 'vorstand'],
            true
        ) && !str_starts_with($normalized, 'admin_');
    }

    private function isAllowedGroup(string $groupId): bool {
        return $this->isSelectableGroup($groupId) && in_array(
            $groupId,
            $this->getAllowedGroups(),
            true
        );
    }

    public function resolveGroup(int $contributionGroupId): string {
        $this->contributionGroups->find($contributionGroupId);

        $mappings = $this->getMappings();

        $groupId = $mappings[$contributionGroupId]
            ?? $this->getDefaultGroup();

        if (!is_string($groupId)) {
            throw new \RuntimeException(
                'Die konfigurierte Nextcloud-Gruppe '
                . 'ist ungültig oder existiert nicht.'
            );
        }

        $this->assertUsableGroup($groupId);

        return $groupId;
    }

    /**
     * Checks that a (previously resolved) Nextcloud group is still
     * selected as allowed admission target, is not privileged and
     * still exists.
     */
    public function assertUsableGroup(string $groupId): void {

        if (
            trim($groupId) === ''
            || !$this->isAllowedGroup($groupId)
            || !$this->groupManager->groupExists($groupId)
        ) {
            throw new \RuntimeException(
                'Die konfigurierte Nextcloud-Gruppe '
                . 'ist ungültig oder existiert nicht.'
            );
        }
    }
}
