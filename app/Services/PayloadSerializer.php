<?php

declare(strict_types=1);

namespace App\Services;

use Symfony\Component\Serializer\Exception\ExceptionInterface as SerializationException;
use Symfony\Component\Serializer\SerializerInterface;
use UnexpectedValueException;

class PayloadSerializer
{
    public function __construct(private SerializerInterface $serializer)
    {
    }

    public function encode(object $payload): string
    {
        return $this->serializer->serialize($payload, 'json');
    }

    /**
     * @template T of object
     * @param class-string<T> $type
     * @return T
     */
    public function decode(string $json, string $type): object
    {
        try {
            $result = $this->serializer->deserialize($json, $type, 'json');
        } catch (SerializationException $exception) {
            throw new UnexpectedValueException('Invalid service response payload.', previous: $exception);
        }

        if (!$result instanceof $type) {
            throw new UnexpectedValueException('Unexpected service response type.');
        }

        return $result;
    }
}
