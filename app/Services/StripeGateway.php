<?php

namespace App\Services;

use Stripe\Checkout\Session;
use Stripe\StripeClient;

class StripeGateway
{
    public function createSession(#[\SensitiveParameter] string $secret, array $parameters, string $idempotencyKey): Session
    {
        return $this->client($secret)->checkout->sessions->create($parameters, ['idempotency_key' => $idempotencyKey]);
    }

    public function retrieveSession(#[\SensitiveParameter] string $secret, string $id): Session
    {
        return $this->client($secret)->checkout->sessions->retrieve($id);
    }

    public function expireSession(#[\SensitiveParameter] string $secret, string $id): Session
    {
        return $this->client($secret)->checkout->sessions->expire($id);
    }

    private function client(#[\SensitiveParameter] string $secret): StripeClient
    {
        /** Un client per chiamata evita di condividere la chiave fra gestioni nei processi persistenti. */
        return new StripeClient(['api_key' => $secret, 'max_network_retries' => 1]);
    }
}
