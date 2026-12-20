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
    public const KEYWORD_FIELDS = ['site', 'status', 'collection', 'content_type'];
    public const SCORE_MULTIPLIER = 1000;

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

        return $this->insertMultiple(collect($document));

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
        $term,
        int $limit = null,
        int $offset = 0,
        $collections = null,
        $content_type = null, // accept array of parameters : asset, entry
        array $fieldFilters = []
        )
    {

        $limit = $limit ?? 200;
        $tolerance = $this->toleranceConfig();
        $term  = trim((string) $term);
        $hasTerm = $term !== '' && $term !== '*';

        $should = [];

        if ($hasTerm) {
            $match = [
                'query'  => $term
            ];

            $minimumShouldMatch = $tolerance['minimum_should_match'] ?? null;
            if ($minimumShouldMatch != null && !empty($minimumShouldMatch)) {
                $match['minimum_should_match'] = $minimumShouldMatch;
            }

            if ($tolerance['typo']['enabled']) {
                $match['fuzziness']      = $tolerance['typo']['fuzziness'];
                $match['prefix_length']  = $tolerance['typo']['prefix_length'];
                $match['max_expansions'] = $tolerance['typo']['max_expansions'];
            }

            $should = [
                ['multi_match' => $match],
            ];

            // Bonus aux correspondances exactes. Un terme approché (fuzziness) n'est pénalisé que
            // de (1 - distance/longueur) : pour « usn100 » vs « usn150 », seulement ×0,83, ce qui
            // ne compense pas les écarts de score liés aux longueurs de champ. Cette clause
            // n'ajoute du score qu'aux documents contenant réellement le terme saisi.
            $exactBoost = $tolerance['exact_boost'] ?? null;
            if (!empty($tolerance['typo']['enabled']) && !empty($exactBoost)) {
                $exact = [
                    'query' => $term,
                    'boost' => (float) $exactBoost,
                ];

                if (!empty($minimumShouldMatch)) {
                    $exact['minimum_should_match'] = $minimumShouldMatch;
                }

                $should[] = ['multi_match' => $exact];
            }


            // if phonetic : no tolerance because too much noise
            if ($tolerance['phonetic']['enabled']) {
                $phoneticFields = array_map(
                    fn ($f) => $f . '.phonetic^' . $tolerance['phonetic']['boost'],
                    $tolerance['phonetic']['fields']
                );

                $phoneticMatch = [
                    'query'  => $term,
                    'fields' => $phoneticFields,
                    'type'   => 'best_fields',
                ];

                if ($minimumShouldMatch != null && !empty($minimumShouldMatch)) {
                    $phoneticMatch['minimum_should_match'] = $minimumShouldMatch;
                }

                $should[] = ['multi_match' => $phoneticMatch];
            }
        }


        $bool = ['filter' => [], 'must_not' => []];

        if ($hasTerm) {
            $bool['should'] = $should;
            $bool['minimum_should_match'] = 1;
        } else {
            // Search only in filters
            $bool['must'] = [['match_all' => (object) []]];
        }

        // FILTERS
        // Technical filters : collections, content_types, sites
        if ($collections != null) {
            $bool['filter'][] = ['terms' => ['collection' => $collections]];
        }
        if ($content_type != null) {
            $bool['filter'][] = ['terms' => ['content_type' => $content_type]];
        }

        // Custom filters
        if (!empty($fieldFilters['filter'])) {
            $bool['filter'] = array_merge($bool['filter'], $fieldFilters['filter']);
        }
        if (!empty($fieldFilters['must_not'])) {
            $bool['must_not'] = array_merge($bool['must_not'], $fieldFilters['must_not']);
        }

        if (empty($bool['must_not'])) {
            unset($bool['must_not']);
        }


        $params = [
            'index' => $this->indexName(),
            'size' => $limit,
            'from' => $offset,
            'body'  => ['query' => ['bool' => $bool]]
        ];

        Log::info('ES params', $params);

        //Query
        $response = $this->client->search($params);

        Log::info('ES response', $response["hits"]);

        return collect($response["hits"]["hits"])->map(function ($hit) {
            $hit['reference'] = $hit["_id"];
            $hit["search_score"] = (int) round(($hit["_score"] ?? 0) * self::SCORE_MULTIPLIER);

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

        $tolerance = $this->toleranceConfig();

        $properties = array_fill_keys(self::KEYWORD_FIELDS, ['type' => 'keyword']);

        // if we use synonyms, check if synonym set exists before creating index
        if (!empty($tolerance['synonyms']['enabled'])) {
            $set = $tolerance['synonyms']['set'];
            try {
                $this->client->synonyms()->getSynonym(['id' => $set]);
            } catch (\Elastic\Elasticsearch\Exception\ClientResponseException $e) {
                if ($e->getResponse()->getStatusCode() === 404) {
                    throw new \Exception("Synonym set [{$set}] not found. Create it in Kibana (Elasticsearch → Relevance → Synonyms) or via API before relauching index creation");
                }
                throw $e;
            }
        }

        // set params for creating index
        $params = [
            'index' => $this->indexName(),
            'body' => [
                'settings' => [
                    'number_of_shards' => $this->config()['settings']['shards'] ?? 1,
                    'number_of_replicas' => $this->config()['settings']['replicas'] ?? 0,
                    'highlight.max_analyzed_offset' => 6000000,
                    'analysis' => $this->buildAnalysis($tolerance),
                ],
                'mappings' => [
                    '_source' => [
                        'enabled' => true
                    ],
                    "properties" => $properties,
                    'dynamic_templates' => [
                        [
                            'all_text_fields' => [
                                'match_mapping_type' => 'string',
                                'match'   => '*',
                                'mapping' => [
                                    'type'           => 'text',
                                    'analyzer'       => 'laluciole_index',
                                    'search_analyzer' => 'laluciole_search',
                                    'fields'         => [
                                        'raw' => ['type' => 'keyword', 'ignore_above' => 256],
                                    ],
                                ],
                            ],
                        ],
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
     * Constructor of settings.analysis from config
     *
     * @param  array $tolerance
     * @return array
     */
    protected function buildAnalysis(array $tolerance): array
    {
        $analysis = [];

        $charFilters = ['html_strip']; // html_strip : remove html tags from content

        // Step 1 - char_filter : normalize characters if needed
        if (!empty($tolerance['char_filter'])) {
            $mappings = [];
            foreach ($tolerance['char_filter'] as $from => $to) {
                $mappings[] = $from . '=>' . $to;
            }
            $analysis['char_filter']['typo_mappings'] = [
                'type'     => 'mapping',
                'mappings' => $mappings,
            ];
            $charFilters[] = 'typo_mappings';
        }

        // Step 2 - Filters
        $filters = ['lowercase'];

        // Stop words (articles, prépositions) + élisions (l'unité => unité, d'accueil => accueil)
        // Placés avant l'accent folding : la liste contient des mots accentués (à)
        $stopFilters = [];
        if ($tolerance['stopwords']['enabled']) {
            $analysis['filter']['elision_custom'] = [
                'type'          => 'elision',
                'articles'      => $tolerance['stopwords']['elision_articles'] !=null ? $tolerance['stopwords']['elision_articles'] : ['l', 'm', 't', 'qu', 'n', 's', 'j', 'd', 'c', 'jusqu', 'quoiqu', 'lorsqu', 'puisqu'],
                'articles_case' => $tolerance['stopwords']['elision_articles_case'],
            ];
            $analysis['filter']['stopwords_custom'] = [
                'type'      => 'stop',
                'stopwords' => $tolerance['stopwords']['words'],
            ];
            $stopFilters = ['elision_custom', 'stopwords_custom'];
            $filters = array_merge($filters, $stopFilters);
        }

        // Accents
        if ($tolerance['accents']) {
            $analysis['filter']['accent_folding'] = [
                'type'               => 'asciifolding',
                'preserve_original'  => true,
            ];
            $filters[] = 'accent_folding';
        }

        // Separators - / CamelCase
        if ($tolerance['separators']) {
            $analysis['filter']['word_delimiter'] = [
                'type'                  => 'word_delimiter_graph',
                'preserve_original'     => true,
                'generate_word_parts'   => true,
                'generate_number_parts' => true,
                'catenate_words'        => false,
                'catenate_numbers'      => false,
                'catenate_all'          => false,
                'split_on_case_change'  => true,
                'split_on_numerics'     => false,
                'stem_english_possessive' => true,
            ];
            $filters[] = 'word_delimiter';
        }

        // Phonetic
        if ($tolerance['phonetic']['enabled']) {
            $analysis['filter']['phonetic'] = [
                'type'    => 'phonetic',
                'encoder' => $tolerance['phonetic']['encoder'],
                'replace' => true,
            ];
            if (!empty($tolerance['phonetic']['language'])) {
                $analysis['filter']['phonetic']['language'] = $tolerance['phonetic']['language'];
            }

            $analysis['analyzer']['laluciole_phonetic'] = [
                'type'      => 'custom',
                'tokenizer' => 'standard',
                'filter'    => ['lowercase', 'accent_folding', 'phonetic'],
            ];
        }

        // Synonyms
        if (!empty($tolerance['synonyms']['enabled']) && $tolerance['synonyms']['set']!=null ) {
            $analysis['filter']['synonyms'] = [
                'type'          => 'synonym_graph',
                'synonyms_set'  => $tolerance['synonyms']['set'],
                'updateable'    => true,
                'lenient'       => true,
            ];
        }


        // Step 3 -  Apply filters to analyser
        $analysis['analyzer']['laluciole_index'] = [
            'type'        => 'custom',
            'tokenizer'   => 'standard',
            'char_filter' => $charFilters,
            'filter'      => $filters,
        ];


        if(!empty($tolerance['synonyms']['enabled'])) {
            $filters = array_merge(
                array_diff($filters, ['word_delimiter']),
                ['synonyms'],
                ['word_delimiter'],
            );
        }

        $analysis['analyzer']['laluciole_search'] = [
            'type'        => 'custom',
            'tokenizer'   => 'standard',
            'char_filter' => $charFilters,
            'filter'      => $filters,
        ];

        return $analysis;
    }


    /**
     * Build sub fields for specific text field.
     * Multi fields allow indexing from different ways:
     *  - original field for permissive search
     *  - sub field .raw for sorting
     *  - sub field .phonetic
     *
     * @param  array  $tolerance
     * @param  string $field
     * @return array
     */
    protected function buildTextFieldMapping(array $tolerance, string $field): array
    {
        $mapping = [
            'type'           => 'text',
            'analyzer'       => 'laluciole_index',
            'search_analyzer' => 'laluciole_search',
            'fields' => [
                'raw' => ['type' => 'keyword', 'ignore_above' => 256],
            ],
        ];

        if ($tolerance['phonetic']['enabled'] && in_array($field, $tolerance['phonetic']['fields'], true)) {
            $phoneticFilter = [
                'type'    => 'phonetic',
                'encoder' => $tolerance['phonetic']['encoder'],
                'replace' => true,
            ];

            if (!empty($tolerance['phonetic']['language'])) {
                $phoneticFilter['language'] = $tolerance['phonetic']['language'];
            }

            $mapping['fields']['phonetic'] = [
                'type'           => 'text',
                'analyzer'       => 'laluciole_index',
                'search_analyzer' => 'laluciole_phonetic',
            ];
        }

        return $mapping;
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


     /**
     * Read config tolerance section
     * @return array
     */
    protected function toleranceConfig(): array
    {
        $tolerance = $this->config()['tolerance'] ?? [];

        return array_replace_recursive([
            'accents'     => false,
            'separators'  => false,
            'char_filter' => [],
            'minimum_should_match' => null,
            'exact_boost' => 1,
            'typo'        => [
                'enabled'        => false,
                'fuzziness'      => 'AUTO:3,6',
                'prefix_length'  => 1,
                'max_expansions' => 50,
            ],
            'phonetic' => [
                'enabled'  => false,
                'encoder'  => 'metaphone',
                'language' => null,
                'fields'   => [],
                'boost'    => 2.0,
            ],
            'synonyms' => [
               'enabled'  => false,
               'set'  => null,
            ],
            'stopwords' => [
                'enabled' => false,
                'words'   => null,
                'elision_articles' => null,
                'elision_articles_case' => false,
            ],
        ], $tolerance);
    }

}
