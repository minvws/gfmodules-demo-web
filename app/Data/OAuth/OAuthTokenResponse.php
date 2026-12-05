<?php

declare(strict_types=1);

namespace App\Data\OAuth;

use Symfony\Component\Serializer\Attribute\SerializedName;
use UnexpectedValueException;

final readonly class OAuthTokenResponse
{
    public function __construct(#[SerializedName('access_token')] public string $accessToken)
    {
        if (trim($accessToken) === '') {
            throw new UnexpectedValueException('Missing OAuth access token.');
        }
    }
}
