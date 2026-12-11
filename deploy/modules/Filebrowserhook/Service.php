<?php

declare(strict_types=1);

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 */

namespace Box\Mod\Filebrowserhook;

use Box\Mod\Client\Entity\Client;
use Box\Mod\Client\Event\AfterAdminClientCreateEvent;
use Box\Mod\Client\Event\AfterClientSignUpEvent;
use FOSSBilling\InjectionAwareInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Provisions a filebrowser-quantum account for every new client.
 *
 * Configure via environment variables (see deploy/docker-compose.override.yml):
 *   FILEBROWSER_PROVISION_URL    - endpoint that receives the webhook, e.g.
 *                                  https://example.com/api/filebrowser-provision.php
 *   FILEBROWSER_PROVISION_SECRET - shared HMAC-SHA256 secret
 *
 * The payload deliberately includes the client's bcrypt password hash so the
 * provisioned filebrowser account accepts the same password. It is only sent
 * over HTTPS to the configured URL and is never logged.
 */
class Service implements InjectionAwareInterface
{
    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    #[AsEventListener]
    public function onAfterClientSignUp(AfterClientSignUpEvent $event): void
    {
        $this->notify((int) $event->clientId);
    }

    #[AsEventListener]
    public function onAfterAdminClientCreate(AfterAdminClientCreateEvent $event): void
    {
        $this->notify((int) $event->clientId);
    }

    private function notify(int $clientId): void
    {
        $di = $this->di ?? throw new \LogicException('The Filebrowserhook service dependency injection container has not been set.');

        $url = trim((string) (getenv('FILEBROWSER_PROVISION_URL') ?: ''));
        $secret = trim((string) (getenv('FILEBROWSER_PROVISION_SECRET') ?: ''));
        if ($url === '' || $secret === '') {
            return;
        }

        $parts = parse_url($url);
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        // Never send password hashes over plaintext HTTP to a public host.
        // Loopback and private/container-network addresses are acceptable.
        if ($scheme !== 'https') {
            $host = is_array($parts) ? (string) ($parts['host'] ?? '') : '';
            $ip = filter_var($host, FILTER_VALIDATE_IP) !== false ? $host : gethostbyname($host);
            $isPrivateIp = filter_var($ip, FILTER_VALIDATE_IP) !== false
                && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
            $isLoopbackHost = in_array(strtolower($host), ['localhost', '127.0.0.1', '::1'], true);
            if (!$isLoopbackHost && !$isPrivateIp) {
                $di['logger']->error('Filebrowserhook: FILEBROWSER_PROVISION_URL must use https for non-local hosts.');
                return;
            }
        }

        $client = $di['em']->find(Client::class, $clientId);
        if (!$client instanceof Client) {
            $di['logger']->error('Filebrowserhook: client not found', ['client_id' => $clientId]);
            return;
        }

        $email = trim((string) ($client->getEmail() ?? ''));
        $passHash = (string) ($client->getPass() ?? '');
        if ($email === '' || $passHash === '') {
            $di['logger']->error('Filebrowserhook: client missing email or password hash', ['client_id' => $clientId]);
            return;
        }

        $payload = [
            'client_id' => $clientId,
            'email' => $email,
            'first_name' => (string) ($client->getFirstName() ?? ''),
            'last_name' => (string) ($client->getLastName() ?? ''),
            'pass_hash' => $passHash,
        ];
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($body === false) {
            return;
        }

        if (!function_exists('curl_init')) {
            $di['logger']->error('Filebrowserhook: cURL extension unavailable.');
            return;
        }

        $curl = curl_init($url);
        if ($curl === false) {
            return;
        }
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'X-FossBilling-Event: client-created',
                'X-Signature: sha256=' . hash_hmac('sha256', $body, $secret),
            ],
            CURLOPT_POSTFIELDS => $body,
        ]);
        curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        if ($status < 200 || $status >= 300) {
            $di['logger']->error('Filebrowserhook: provisioning endpoint returned HTTP ' . $status, [
                'client_id' => $clientId,
                'curl_error' => $error,
            ]);
        }
    }
}
