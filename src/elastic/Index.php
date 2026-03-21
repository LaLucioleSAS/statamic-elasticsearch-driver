<?php

namespace Laluciole\ElasticsearchDriver\elastic;

use Statamic\Search\Index as BaseIndex;
use RecursiveIteratorIterator, RecursiveArrayIterator, Illuminate\Support\Facades\Log;
use Statamic\Support\Arr;
use Statamic\Facades\Asset;
use Statamic\Facades\Entry;
use Statamic\Support\Str;
use Laluciole\ElasticsearchDriver\elastic\Query;

class Index extends BaseIndex
{
    const DRIVER_NAME = "ElasticSearch";

    /**
     * client
     *
     * @var \Elastic\Elasticsearch\Client
     */
    protected $client;

    /**
     * __construct
     *
     * @param  \Elastic\Elasticsearch\Client $client
     * @param  string $name
     * @param  array $config
     * @return void
     */
    public function __construct(
        \Elastic\Elasticsearch\Client $client,
        string $name,
        array $config
    ) {
        $this->client = $client;
        parent::__construct($name, $config);
    }


    public function search($query): Query
    {
        return (new Query($this))->query($query);
    }

    public function delete($document): void
    {
        $assets_container = [];

        $results = $this->isExistingDocument(document: $document);

        if($results['hits']['total']['value'] > 0) {
            try {
                $params = $this->indexName();
                $params["id"] = $document->reference();

                $this->client->delete($params);
            } catch (\Exception $exception) {
                throw new \Exception('Error while deleting document'.$params["id"].'from index, please check log file.', 0, $exception);
            }
        }

        if($document instanceof \Statamic\Contracts\Entries\Entry) {
            $current_files = $this->checkForFiles($document);
            $files = $this->listAssetsInAllPublishedEntries();

            $providers = collect(Arr::wrap($this->config()['searchables'] ?? []));
            foreach($providers as $provider) {
                if (Str::before($provider, ':') === "assets") {
                    $assets_container[] = Str::after($provider, ':');
                }
            }

            foreach($current_files as $file) {
                if(!in_array($file, $files)) {
                    foreach($assets_container as $container) {
                        $asset = Asset::find($container."::".$file);
                        if ($asset) {
                            Log::info("Unpublishing " . $asset->id);
                        }
                        if($asset) {
                            $this->updateAssetStatus($asset, "unpublished");
                        }
                    }
                }
            }


        }


    }

    public function exists(): bool
    {
        try {
            $params['index']  = $this->indexName();
            return $this->client->indices()->exists($params)->asBool();

        } catch (\Exception $exception) {
            throw new \Exception('Exists : Error connecting to Elastic. Check your API credentials.', 0, $exception);
        }
    }

    public function insert($document)
    {

        if($document instanceof \Statamic\Contracts\Entries\Entry) {

            $entry = Entry::find($document->id);
            $current_files = array_unique(array_merge($this->checkForFiles($entry), $this->checkForFiles($document)));
            $files = $this->listAssetsInAllPublishedEntries();

            $assets_container = [];

            $providers = collect(Arr::wrap($this->config()['searchables'] ?? []));
            foreach($providers as $provider) {
                if (Str::before($provider, ':') === "assets") {
                    $assets_container[] = Str::after($provider, ':');
                }
            }

            foreach($current_files as $file) {
                foreach($assets_container as $container) {
                    $asset = Asset::find($container."::".$file);

                    if($asset) {
                        if(in_array($file, $files)) {
                            Log::info("Publishing ".$asset->id);
                            $this->updateAssetStatus($asset, "published");
                        } else {
                            Log::info("Unpublishing ".$asset->id);
                            $this->updateAssetStatus($asset, "unpublished");
                        }

                    }
                }
            }
        }

        return $this->insertMultiple(Arr::wrap($document));

    }

    public function insertDocuments(
        \Statamic\Search\Documents $documents
    ): void {

        if (!$this->exists()) {
            $this->createIndex();
        }

        $chunks = $documents->chunk(10);
        $params['index'] = $this->indexName();

        $publishedAssets = $this->listAssetsInAllPublishedEntries();

        foreach ($chunks as $chunk) {

            $params = [];

            $chunk->each(function ($item, $key) use ($publishedAssets, &$params){

                $entry = Entry::find(str_replace('entry::', '',$key));
                $asset = Asset::find(str_replace('asset::', '',$key));

                //if it's an entry
                if($entry) {
                    $params["body"][] = [
                        "index" => [
                            "_index" => $this->name(),
                            "_id" => $key,
                        ],
                    ];

                    $headers = [
                        "title" => $entry->title,
                        "site" => $entry->locale,
                        "status" => $entry->status,
                        "collection" => $entry->collection->handle,
                        "content_type" => "entry",
                    ];

                    $params["body"][] = array_merge($headers, $item);

                }

                else if ($asset) {

                    $used = in_array($asset->folder.'/'.$asset->basename, $publishedAssets, true);
                    $status = $used ? "published" : "unpublished";

                    $params["body"][] = [
                        "index" => [
                            "_index" => $this->name(),
                            "_id" => $key,
                            "pipeline" => 'attachment',
                        ],
                    ];

                    $params["body"][] = [
                        "title" => $asset->title,
                        "data" => base64_encode(file_get_contents($asset->container->diskPath()."/".$asset->folder."/".$asset->basename)),
                        "alt" => $asset->alt,
                        "content_type" => "asset",
                        "collection" => "assets",
                        "status" => $status,
                    ];

                }

            });

            $this->client->bulk($params);

        }
    }

    public function searchUsingApi(
        $query,
        int $limit = null,
        int $offset = 0,
        $sites = null,
        $collections = null,
        $status = null,
        $content_type = null, // accept array of parameters : asset, entry
        )
    {

        $limit = $limit ?? 200;
        $use_status_filter = $status != null;
        $use_collections_filter = $collections != null;
        $use_content_type_filter = $content_type != null;
        $use_sites_filter = $sites != null;

        $params = [
            'index' => $this->indexName(),
            'size' => $limit,
            'from' => $offset,
            'body'  => [
                'query' => [
                    'bool' => [
                        'filter' => [],
                        'must' => [
                            'multi_match' => [
                                'query' => $query,
                            ]
                        ]
                    ]
                ]
            ]
        ];

        if ($use_status_filter) {
            $params["body"]["query"]["bool"]["filter"][] = [
                "terms" => [
                    "status" => $status,
                ],
            ];
        }

        if ($use_collections_filter) {
            $params["body"]["query"]["bool"]["filter"][] = [
                "terms" => [
                    "collection" => $collections,
                ],
            ];
        }

        if ($use_content_type_filter) {
            $params["body"]["query"]["bool"]["filter"][] = [
                "terms" => [
                    "content_type" => $content_type,
                ],
            ];
        }

        if ($use_sites_filter) {
            $params["body"]["query"]["bool"]["filter"][] = [
                "terms" => [
                    "site" => $sites,
                ],
            ];
        }

        $response = $this->client->search($params);

        return collect($response["hits"]["hits"])->map(function ($hit) {
            $hit['reference'] = $hit["_id"];
            $hit["search_score"] = $hit["_score"];

            return $hit;
        });

    }



    private function normalizeArray($data)
    {
        foreach ($data as $key => $value) {
            if ($value instanceof \Illuminate\Support\Carbon) {
                $data[$key] = $value->toIso8601String();
            } elseif (is_array($value)) {
                $data[$key] = $this->normalizeArray($value);
            }
        }
        return $data;
    }

    public function listAssetsInAllPublishedEntries(): array {

        $accepted_keys = $this->config["assets_fields"];
        $files = [];
        $collections = [];

        $providers = collect(Arr::wrap($this->config()['searchables'] ?? []));
        foreach($providers as $provider) {
            if (Str::before($provider, ':') === "collection") {
                $collections[] = Str::after($provider, ':');
            }
        }

        foreach(Entry::whereInCollection($collections) as $entry) {

            if($entry->status === "published") {
                $iterator = new RecursiveIteratorIterator(new RecursiveArrayIterator($this->normalizeArray((array) $entry)));
                foreach ($iterator as $key => $value) {
                    if (in_array(substr($key, strrpos($key,'.',0)), $accepted_keys, true) && $value != null) {
                        $files[] = $value;
                    }
                }
            }

        }

        return $files;
    }

    public function checkForFiles($document): array {

        $accepted_keys = $this->config["assets_fields"];
        $files = [];

        $iterator = new RecursiveIteratorIterator(new RecursiveArrayIterator($this->normalizeArray((array) $document)));
        foreach ($iterator as $key => $value) {
            if (in_array(substr($key, strrpos($key,'.',0)), $accepted_keys, true) && $value != null) {
                $files[] = $value;
            }
        }

        return $files;
    }

    public function updateAssetStatus($asset, $status) {
        $params = [
            'index' => $this->indexName(),
            'id'    => "asset::".$asset->id,
            'body'  => [
                'doc' => [
                    'status' => $status,
                ]
            ]
        ];

        try {
            $this->client->update($params);
        } catch (\Exception $exception) {
            throw new \Exception('Update asset '."asset::".$asset->id.' : Error connecting to Elastic. Check your API credentials.', 0, $exception);
        }
    }


    /**
     * Create the index
     * @return void
     */
    protected function createIndex(): void
    {

        //delete index if already exist
        $this->deleteIndex();

        // set params for creating index
        $params = [
            'index' => $this->indexName(),
            'body' => [
                'settings' => [
                    'number_of_shards' => 3,
                    'number_of_replicas' => 2,
                    'highlight.max_analyzed_offset' => 6000000
                ],
                'mappings' => [
                    '_source' => [
                        'enabled' => true
                    ],
                    "properties" => [
                        "site" => ["type" => "keyword"],
                        "status" => ["type" => "keyword"],
                        "collection" => ["type" => "keyword"],
                        "content_type" => ["type" => "keyword"],
                    ],
                ]
            ]
        ];

        $this->client->indices()->create($params);


        //create pipeline for indexing asset content
        $indexed_chars = 100000;
        if (isset($this->config["settings"]["assetscharlimit"]) && is_numeric($this->config["settings"]["assetscharlimit"])) {
            $indexed_chars = $this->config["settings"]["assetscharlimit"];
        }

        $pipeline = [
            'id' => 'attachment',
            'body' => [
                'description' => 'Extract attachment information',
                'processors' => [
                    [
                        'attachment' => [
                            'field' => 'data',
                            "indexed_chars" => $indexed_chars,
                            "remove_binary" => true
                        ]
                    ]
                ]
            ],

        ];
        $this->client->ingest()->putPipeline($pipeline);

    }

    /**
     * Delete current index
     * @throws \Exception
     * @return void
     */
    protected function deleteIndex(): void
    {
        if ($this->exists()) {
            try {
                $this->client->indices()->delete($this->indexName());
            } catch (\Exception $exception) {
                throw new \Exception('Delete Index : Error connecting to Elastic. Check your API credentials.', 0, $exception);
            }
        }
    }

    /**
     * Return the name of the current index
     * @return array
     */
    protected function indexName(): array
    {
        return ["index" => $this->name()];
    }


    /**
     * Check if document exist. If yes, return the document in an array. If not, return an empty array.
     * @param mixed $document
     * @return \Elastic\Elasticsearch\Response\Elasticsearch|\Http\Promise\Promise
     */
    public function isExistingDocument($document)
    {
        $params = [
            'index' => $this->indexName(),
            'body'  => [
                'query' => [
                    'match' => [
                        '_id' => $document->reference()
                    ]
                ]
            ]
        ];

        return  $this->client->search($params);
    }
}
