<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit\Support;

use OCP\Notification\IAction;

/**
 * Notification action that records what the code sets.
 */
final class RecordingAction implements IAction {
    private string $label = '';
    private string $parsedLabel = '';
    private bool $primary = false;
    private string $link = '';
    private string $requestType = '';

    public function setLabel(string $label): IAction { $this->label = $label; return $this; }
    public function getLabel(): string { return $this->label; }
    public function setParsedLabel(string $label): IAction { $this->parsedLabel = $label; return $this; }
    public function getParsedLabel(): string { return $this->parsedLabel; }
    public function setPrimary(bool $primary): IAction { $this->primary = $primary; return $this; }
    public function isPrimary(): bool { return $this->primary; }
    public function setLink(string $link, string $requestType): IAction { $this->link = $link; $this->requestType = $requestType; return $this; }
    public function getLink(): string { return $this->link; }
    public function getRequestType(): string { return $this->requestType; }
    public function isValid(): bool { return $this->label !== '' && $this->link !== ''; }
    public function isValidParsed(): bool { return $this->parsedLabel !== '' && $this->link !== ''; }
}
