<?php

namespace Laluciole\ElasticsearchDriver;

use Statamic\Providers\AddonServiceProvider;

use Elastic\Elasticsearch\ClientBuilder;
use Statamic\Facades\Search;
use Laluciole\ElasticsearchDriver\elastic\Index as ElasticSearchIndex;

class ServiceProvider extends AddonServiceProvider
{
    public function bootAddon()
    {
        parent::bootAddon();

        Search::extend(
            ElasticSearchIndex::DRIVER_NAME,

            function ($app, array $config, $name) {
                $client = ClientBuilder::create()
                ->setHosts($config["hosts"])
                ->setApiKey($config["apikey"])
                ->build();

                return new ElasticSearchIndex($client, $name, $config);
            }
        );
    }
}
