<?php

declare(strict_types=1);

namespace CloudTerminal;

final class Session
{
    private string $cwd = '/var/www/html';
    private array $history = [];

    public function getCwd(): string
    {
        return $this->cwd;
    }

    public function setCwd(string $cwd): void
    {
        $this->cwd = $cwd;
    }

    public function getShortCwd(): string
    {
        if ($this->cwd === '/var/www/html') {
            return '~';
        }

        return basename($this->cwd);
    }

    public function addToHistory(string $command): void
    {
        $command = trim($command);
        if ($command === '') {
            return;
        }

        // Avoid duplicate consecutive entries
        if (empty($this->history) || end($this->history) !== $command) {
            $this->history[] = $command;
        }
    }

    public function getHistory(): array
    {
        return $this->history;
    }
}
