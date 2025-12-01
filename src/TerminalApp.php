<?php

declare(strict_types=1);

namespace CloudTerminal;

use Clue\React\Stdio\Stdio;
use React\EventLoop\Loop;
use React\EventLoop\TimerInterface;

final class TerminalApp
{
    private const SPINNER_FRAMES = ['⠋', '⠙', '⠹', '⠸', '⠼', '⠴', '⠦', '⠧', '⠇', '⠏'];

    private CloudApiClient $apiClient;
    private Session $session;
    private Stdio $stdio;
    private bool $isProcessing = false;
    private int $spinnerIndex = 0;
    private ?TimerInterface $spinnerTimer = null;

    public function __construct(CloudApiClient $apiClient, Session $session)
    {
        $this->apiClient = $apiClient;
        $this->session = $session;
        $this->stdio = new Stdio();

        $this->setupStdio();
    }

    public function run(): void
    {
        $this->stdio->write("Laravel Cloud Terminal\n");
        $this->stdio->write("Type 'exit' to quit, 'clear' to clear screen.\n\n");
        $this->updatePrompt();
    }

    private function setupStdio(): void
    {
        $this->stdio->on('data', function (string $line) {
            $this->handleInput(rtrim($line, "\r\n"));
        });

        // Set up history limit
        $this->stdio->limitHistory(500);
    }

    private function handleInput(string $input): void
    {
        if (trim($input) === '') {
            $this->updatePrompt();
            return;
        }

        if ($this->isProcessing) {
            $this->stdio->write("Command already in progress...\n");
            return;
        }

        // Add to history
        $this->session->addToHistory($input);
        $this->stdio->addHistory($input);

        // Handle built-in commands
        $cmd = strtolower(trim($input));

        if ($cmd === 'exit' || $cmd === 'quit') {
            $this->handleExit();
            return;
        }

        if ($cmd === 'clear') {
            $this->handleClear();
            return;
        }

        // Execute remote command
        $this->executeRemoteCommand($input);
    }

    private function handleExit(): void
    {
        $this->stdio->write("Goodbye!\n");
        $this->stdio->end();
        Loop::stop();
    }

    private function handleClear(): void
    {
        $this->stdio->write("\033[2J\033[H");
        $this->updatePrompt();
    }

    private function executeRemoteCommand(string $command): void
    {
        $this->isProcessing = true;
        $this->startSpinner();

        $wrappedCommand = $this->wrapCommand($command);

        $this->apiClient->executeAndWait($wrappedCommand)->then(
            function (array $result) {
                $this->stopSpinner();

                $parsed = $this->parseOutput($result['output'] ?? '');

                if ($parsed['output'] !== '') {
                    $this->stdio->write($parsed['output'] . "\n");
                }

                // Update CWD from the parsed result
                $this->session->setCwd($parsed['cwd']);

                $this->isProcessing = false;
                $this->updatePrompt();
            },
            function (\Exception $e) {
                $this->stopSpinner();
                $this->stdio->write("\033[31mError: " . $e->getMessage() . "\033[0m\n");
                $this->isProcessing = false;
                $this->updatePrompt();
            }
        );
    }

    private function wrapCommand(string $cmd): string
    {
        $cwd = escapeshellarg($this->session->getCwd());

        return sprintf(
            'cd %s 2>/dev/null || cd /var/www/html; %s; __EC=$?; echo ""; echo "__TERMINAL_JSON__"; printf \'{"cwd":"%%s","exitCode":%%d}\' "$(pwd)" $__EC',
            $cwd,
            $cmd
        );
    }

    private function parseOutput(string $raw): array
    {
        $marker = '__TERMINAL_JSON__';
        $parts = explode($marker, $raw, 2);
        $output = rtrim($parts[0] ?? '');
        $json = isset($parts[1]) ? json_decode(trim($parts[1]), true) : null;

        return [
            'output' => $output,
            'cwd' => $json['cwd'] ?? $this->session->getCwd(),
            'exitCode' => $json['exitCode'] ?? 0,
        ];
    }

    private function startSpinner(): void
    {
        $this->spinnerIndex = 0;
        $this->stdio->setPrompt(self::SPINNER_FRAMES[0] . ' ');

        $this->spinnerTimer = Loop::addPeriodicTimer(0.1, function () {
            $this->spinnerIndex = ($this->spinnerIndex + 1) % count(self::SPINNER_FRAMES);
            $this->stdio->setPrompt(self::SPINNER_FRAMES[$this->spinnerIndex] . ' ');
        });
    }

    private function stopSpinner(): void
    {
        if ($this->spinnerTimer !== null) {
            Loop::cancelTimer($this->spinnerTimer);
            $this->spinnerTimer = null;
        }
    }

    private function updatePrompt(): void
    {
        $cwd = $this->session->getShortCwd();
        $this->stdio->setPrompt("cloud:{$cwd}$ ");
    }
}
