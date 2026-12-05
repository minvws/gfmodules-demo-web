<?php

declare(strict_types=1);

namespace App\Data\OAuth;

final readonly class OAuthTokenRequest
{
    public function __construct(
        public string $targetAudience,
        public string $scope,
        public string $clientId,
        public string $organizationExternalId,
        public ?string $sourceId = null,
    ) {
    }

    /**
     * @return array{
     *     target_audience: string, grant_type: string, scope: string,
     *     client_id: string, organization_external_id: string, source_id?: string
     * }
     */
    public function toFormParameters(): array
    {
        $parameters = [
            'target_audience' => rtrim($this->targetAudience, '/'),
            'grant_type' => 'client_credentials',
            'scope' => $this->scope,
            'client_id' => $this->clientId,
            'organization_external_id' => $this->organizationExternalId,
        ];

        if ($this->sourceId !== null) {
            $parameters['source_id'] = $this->sourceId;
        }

        return $parameters;
    }
}
