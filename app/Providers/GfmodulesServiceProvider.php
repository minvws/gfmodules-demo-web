<?php

declare(strict_types=1);

namespace App\Providers;

use App\Data\Prs\PrsRecipient;
use App\Services\DemoService;
use App\Services\NviRegistrationRequestFactory;
use App\Services\NviSearchPageDenormalizer;
use App\Services\NviSearchRequestFactory;
use App\Services\NviService;
use App\Services\OAuthTokenService;
use App\Services\PayloadSerializer;
use App\Services\PrsService;
use Illuminate\Support\ServiceProvider;
use LogicException;
use Override;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\JsonSerializableNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Serializer\SerializerInterface;

class GfmodulesServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->app->singleton(SerializerInterface::class, function (): SerializerInterface {
            $metadata = new ClassMetadataFactory(new AttributeLoader());

            return new Serializer([
                new JsonSerializableNormalizer(),
                $this->app->make(NviSearchPageDenormalizer::class),
                new ObjectNormalizer(
                    $metadata,
                    new MetadataAwareNameConverter($metadata),
                    propertyTypeExtractor: new ReflectionExtractor(),
                    defaultContext: [AbstractObjectNormalizer::SKIP_NULL_VALUES => true],
                ),
            ], [new JsonEncoder()]);
        });

        $this->app->singleton(PrsService::class);
        $this->app->singleton(NviService::class);
        $this->app->singleton(NviRegistrationRequestFactory::class);
        $this->app->singleton(NviSearchRequestFactory::class);
        $this->app->singleton('gfmodules.prs_oauth_token_service', fn (): OAuthTokenService => new OAuthTokenService(
            $this->app->make('gfmodules.prs_oauth_client'),
            $this->app->make(PayloadSerializer::class),
        ));
        $this->app->singleton('gfmodules.nvi_oauth_token_service', fn (): OAuthTokenService => new OAuthTokenService(
            $this->app->make('gfmodules.nvi_oauth_client'),
            $this->app->make(PayloadSerializer::class),
        ));
        $this->app->singleton(DemoService::class);

        $this->app->when(DemoService::class)->needs(PrsRecipient::class)->give(static function (): PrsRecipient {
            /**
             * Configuration may be overridden after the analysis bootstrap.
             *
             * @var mixed $organization
             */
            $organization = config('gfmodules.prs.recipient_organization');
            /** @var mixed $scope */
            $scope = config('gfmodules.prs.recipient_scope');
            if (!is_string($organization) || trim($organization) === '' || !is_string($scope) || trim($scope) === '') {
                throw new LogicException('Configure the PRS recipient organization and scope.');
            }

            return new PrsRecipient($organization, $scope);
        });
    }
}
