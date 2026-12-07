<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit\Support;

use OCP\Notification\INotification;

/**
 * Notification that records what the code sets, for assertions.
 */
final class RecordingNotification implements INotification {
    public array $recorded = ['parameters' => []];

    public function __call($name, $arguments) {
        return $this;
    }

    public function setApp(string $app): INotification { $this->recorded['app'] = $app; return $this; }
    public function getApp(): string { return $this->recorded['app'] ?? ''; }
    public function setUser(string $user): INotification { $this->recorded['user'] = $user; return $this; }
    public function getUser(): string { return $this->recorded['user'] ?? ''; }
    public function setDateTime(\DateTime $dateTime): INotification { return $this; }
    public function getDateTime(): \DateTime { return new \DateTime(); }
    public function setObject(string $type, string $id): INotification { $this->recorded['object'] = [$type, $id]; return $this; }
    public function getObjectType(): string { return $this->recorded['object'][0] ?? ''; }
    public function getObjectId(): string { return $this->recorded['object'][1] ?? ''; }
    public function setSubject(string $subject, array $parameters = []): INotification {
        $this->recorded['subject'] = $subject;
        $this->recorded['parameters'] = $parameters;
        return $this;
    }
    public function getSubject(): string { return $this->recorded['subject'] ?? ''; }
    public function getSubjectParameters(): array { return $this->recorded['parameters']; }
    public function setParsedSubject(string $subject): INotification { $this->recorded['parsedSubject'] = $subject; return $this; }
    public function getParsedSubject(): string { return $this->recorded['parsedSubject'] ?? ''; }
    public function setRichSubject(string $subject, array $parameters = []): INotification { return $this; }
    public function getRichSubject(): string { return ''; }
    public function getRichSubjectParameters(): array { return []; }
    public function setMessage(string $message, array $parameters = []): INotification { return $this; }
    public function getMessage(): string { return ''; }
    public function getMessageParameters(): array { return []; }
    public function setParsedMessage(string $message): INotification { $this->recorded['parsedMessage'] = $message; return $this; }
    public function getParsedMessage(): string { return $this->recorded['parsedMessage'] ?? ''; }
    public function setRichMessage(string $message, array $parameters = []): INotification { return $this; }
    public function getRichMessage(): string { return ''; }
    public function getRichMessageParameters(): array { return []; }
    public function setLink(string $link): INotification { $this->recorded['link'] = $link; return $this; }
    public function getLink(): string { return $this->recorded['link'] ?? ''; }
    private string $icon = '';
    public function setIcon(string $icon): INotification { $this->icon = $icon; return $this; }
    public function getIcon(): string { return $this->icon; }
    public function setPriorityNotification(bool $priorityNotification): INotification { return $this; }
    public function isPriorityNotification(): bool { return false; }
    public function createAction(): \OCP\Notification\IAction { return new RecordingAction(); }
    public function addAction(\OCP\Notification\IAction $action): INotification { return $this; }
    public function getActions(): array { return []; }
    public function addParsedAction(\OCP\Notification\IAction $action): INotification { $this->recorded['parsedActions'][] = $action; return $this; }
    public function getParsedActions(): array { return $this->recorded['parsedActions'] ?? []; }
    public function isValid(): bool { return true; }
    public function isValidParsed(): bool { return true; }
}
