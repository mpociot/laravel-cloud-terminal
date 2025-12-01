<?php

declare(strict_types=1);

namespace CloudTerminal;

use React\EventLoop\Loop;
use React\Http\Browser;
use React\Promise\PromiseInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

final class CloudApiClient
{
    private const BASE_URL = 'https://app.laravel.cloud/api';
    private const MAX_POLL_ATTEMPTS = 120;
    private const INITIAL_POLL_DELAY = 0.5;
    private const POLL_INTERVAL = 1.0;

    private Browser $browser;
    private string $apiKey;
    private string $environmentId;

    public function __construct(Browser $browser, string $apiKey, string $environmentId)
    {
        $this->browser = $browser;
        $this->apiKey = $apiKey;
        $this->environmentId = $environmentId;
    }

    public function createCommand(string $command): PromiseInterface
    {
        $url = sprintf('%s/environments/%s/commands', self::BASE_URL, $this->environmentId);

        return $this->browser->post(
            $url,
            $this->getHeaders(),
            json_encode(['command' => $command])
        )->then(
            function ($response) {
                $data = json_decode((string) $response->getBody(), true);
                return $data['data'] ?? null;
            },
            function (\Exception $e) {
                throw new \RuntimeException('Failed to create command: ' . $e->getMessage());
            }
        );
    }

    public function getCommand(string $commandId): PromiseInterface
    {
        $url = sprintf('%s/commands/%s', self::BASE_URL, $commandId);

        return $this->browser->get($url, $this->getHeaders())->then(
            function ($response) {
                $data = json_decode((string) $response->getBody(), true);
                return $data['data'] ?? null;
            }
        );
    }

    public function executeAndWait(string $command): PromiseInterface
    {
        return $this->createCommand($command)->then(
            function ($commandData) {
                $commandId = $commandData['id'] ?? null;

                if (!$commandId) {
                    return reject(new \RuntimeException('No command ID returned'));
                }

                return $this->pollUntilComplete($commandId);
            }
        );
    }

    private function pollUntilComplete(string $commandId, int $attempt = 0): PromiseInterface
    {
        if ($attempt >= self::MAX_POLL_ATTEMPTS) {
            return reject(new \RuntimeException('Command timed out after ' . self::MAX_POLL_ATTEMPTS . ' attempts'));
        }

        $delay = $attempt === 0 ? self::INITIAL_POLL_DELAY : self::POLL_INTERVAL;

        return $this->delay($delay)->then(
            fn() => $this->getCommand($commandId)
        )->then(
            function ($commandData) use ($commandId, $attempt) {
                $status = $commandData['attributes']['status'] ?? '';

                if ($status === 'command.success') {
                    return resolve([
                        'success' => true,
                        'output' => $commandData['attributes']['output'] ?? '',
                        'exitCode' => $commandData['attributes']['exit_code'] ?? 0,
                    ]);
                }

                if ($status === 'command.failure') {
                    return resolve([
                        'success' => false,
                        'output' => $commandData['attributes']['output'] ?? '',
                        'exitCode' => $commandData['attributes']['exit_code'] ?? 1,
                        'failureReason' => $commandData['attributes']['failure_reason'] ?? 'Unknown error',
                    ]);
                }

                // Still pending/running, continue polling
                return $this->pollUntilComplete($commandId, $attempt + 1);
            }
        );
    }

    private function delay(float $seconds): PromiseInterface
    {
        return new \React\Promise\Promise(function ($resolve) use ($seconds) {
            Loop::addTimer($seconds, fn() => $resolve(null));
        });
    }

    private function getHeaders(): array
    {
        return [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];
    }
}
