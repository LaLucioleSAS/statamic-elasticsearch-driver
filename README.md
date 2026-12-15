[[Statamic 6.0+]](https://statamic.com)

# ElasticSearch driver for Statamic

> This addon add's an Elasticsearch driver to Statamic builtin search system.

### About ElasticSearch


### Features
* Compatibility with both cloud and self-hosted ElasticSearch engine.
* Ability to index collections, assets, taxonomies and users (like default search), but also assets content for specific file formats like PDF, XML, etc. Build with [Elastic Attachment processor](https://www.elastic.co/guide/en/elasticsearch/reference/current/attachment.html).

### Compatibility
Statamic versions: [Statamic 6.0+]

ElasticSearch versions: From [[ElasticSearch 8.19.0]](https://www.elastic.co/downloads/past-releases#elasticsearch)

## Installation and Setup

### How to Install
You can install this addon via Composer:
``` bash
composer require laluciole/elasticsearch-driver
```

### How to Use
First, you need to declare the driver in `config/statamic/search.php`, to define the connection properties for your Elasticsearch server.
``` php
'elasticsearch' => [
    'hosts' => ['http://localhost:9200'],
    'apikey' => env('ELASTICSEARCH_API_KEY', 'YOUR_API_KEY'),
]
```

Next, you need to configure new indexes using the addon. Indexes are configured in `config/statamic/search.php` and uses the standard Statamic index configuration.

Here's an entry in `indexes` for the pages collection:
``` php
'public' => [
    'driver' => 'ElasticSearch',
    'searchables' => 'collection:pages',
    'fields' => ['title', 'description', 'content'],
],
```
You can add more arguments, like :
``` php
'settings' => [
    'assetscharlimit' => 100000,
    'shards'        => 1,
    'replicas'      => 0,
],
'tolerance' => [
    'accents'        => false,
    'separators'     => false,
    'char_filter'    => ['’' => "'", 'œ' => 'oe', 'æ' => 'ae'],
    'typo'           => [
        'enabled'    => false,
        'fuzziness'  => 'AUTO:3,6',
        'prefix_length' => 1,
        'max_expansions' => 50,
    ],
    'phonetic'       => [
        'enabled'    => false,
        'encoder'    => 'metaphone',
        'language'   => 'fr',
        'fields'     => ['title', 'description', 'content'],
    ],
    'synonyms' => [
        'enabled' => false,
        'set'     => 'set_name',
    ],
],
```

#### Search index parameters
Settings group :

Tolerance Group :
* accents
* separators
* char_filter : Provide a list of character replacement (normalizing characters). Useful for French typography (curved vs. straight apostrophes) and ligatures.
* typo.enabled : true or false
* typo.fuzziness : fuzziness range for queries, based on https://www.elastic.co/docs/reference/elasticsearch/rest-apis/common-options#fuzziness (Default value is AUTO:3,6)
* typo.prefix_length : Number of beginning characters left unchanged when creating expansions. Defaults to 0.
* typo.max_expansions : Maximum number of variations created. Defaults to 50.
* synonyms.enable
* synonyms.set
 

If you use Bard fields, please use the `Laluciole\ElasticsearchDriver\elastic\SearchTransformers\BardTransformer::class` transformer class.

## /!\ This is a commercial addon

You can use it for free while in development, but requires a license to use on a live site. Learn more or buy a license on [The Statamic Marketplace](https://statamic.com/addons/la-luciole/elasticsearch-driver)!

## Contributions

If you have any ideas on how to improve this add-on, please create an issue on Github and we'll try to analyze all suggestions as soon as possible.
