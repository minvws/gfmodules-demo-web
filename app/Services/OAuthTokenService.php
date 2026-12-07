<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\OAuth\OAuthTokenRequest;
use App\Data\OAuth\OAuthTokenResponse;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use UnexpectedValueException;

class OAuthTokenService
{
    public function __construct(
        private Client $oauthClient,
        private PayloadSerializer $payloadSerializer,
    ) {
    }

    /**
     * @throws GuzzleException
     */
    public function getAccessToken(OAuthTokenRequest $request): string
    {
        $response = $this->oauthClient->post('token', [
            'form_params' => $request->toFormParameters(),
        ]);

        if ($response->getStatusCode() !== 200) {
            throw new UnexpectedValueException('Unexpected OAuth HTTP status.', $response->getStatusCode());
        }

        $data = $this->payloadSerializer->decode((string) $response->getBody(), OAuthTokenResponse::class);

        return $data->accessToken;
    }
}
