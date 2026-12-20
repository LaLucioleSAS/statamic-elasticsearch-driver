# ElasticSearch driver for Statamic

> This addon add's an Elasticsearch driver to Statamic builtin search system.

### Features

* Compatibility with both cloud and self-hosted ElasticSearch engine.
* Ability to index collections, assets, taxonomies and users (like default search), but also assets content for specific file formats like PDF, XML, etc. Build with [Elastic Attachment processor](https://www.elastic.co/guide/en/elasticsearch/reference/current/attachment.html).
* Configure tolerant search (fuziness, accents, synonyms, phonetic, and more to come!) 

### Compatibility

Statamic versions: [[Statamic 6.0+]
](https://statamic.com/)
ElasticSearch versions: From [[ElasticSearch 8.19.0]](https://www.elastic.co/downloads/past-releases#elasticsearch)

## Installation and Setup

### How to Install

You can install this addon via Composer:

```bash
composer require laluciole/elasticsearch-driver
```

### How to Use

First, you need to declare the driver in `config/statamic/search.php`, to define the connection properties for your Elasticsearch server.

```php
'elasticsearch' => [
    'hosts' => ['http://localhost:9200'],
    'apikey' => env('ELASTICSEARCH_API_KEY', 'YOUR_API_KEY'),
]
```

Next, you need to configure new indexes using the addon. Indexes are configured in `config/statamic/search.php` and uses the standard Statamic index configuration.

Here's an entry in `indexes` for the pages collection:

```php
'public' => [
    'driver' => 'elasticsearch',
    'searchables' => 'collection:pages',
    'fields' => ['title', 'description', 'content'],
],
```

You can add more arguments, like :

#### Search index parameters

Filters
| Parameter                | Accepted values | Default value | Usage |
| ------------------------ | ------ | ----- | ----- |
| filterable | fields       | []      | Define the filterable fields      |


##### Settings group
| Parameter                | Accepted values | Default value | Usage |
| ------------------------ | ------ | ----- | ----- |
| assetscharlimit | integer       | 100000      | Define the indexed character limit for files      |
| shards                         | integer       | 1      | Define the number of shards for this index      |
| replicas                               | integer              | 0       | Define the number of replicas for this index      |

##### Tolerance Group
| Parameter | Accepted values | Default value | Usage |
| --- | --- | --- | --- |
| accents | boolean | false |  |
| separators | boolean | false |  |
| minimum_should_match           | string        | null      |              Prevents a single word from being enough to trace a document back<br>(ex. '2<75%' : matching 2 worlds required, 75% beyond) (see https://www.elastic.co/docs/reference/query-languages/query-dsl/query-dsl-minimum-should-match) |
| exact_boost                               | integer              | 1          | Search score bonus multiplier for exact term matching                                                                                                                                                                                                                                                |
| char_filter | list | [] | Provide a list of character replacement (normalizing characters). Useful for French typography (curved vs. straight apostrophes) and ligatures.<br>Example : ```['’' => "'", 'œ' => 'oe', 'æ' => 'ae']``` |
| typo.enabled | boolean | false |  |
| typo.fuzziness | Check Elastic documentation | AUTO:3,6 | Fuzziness range for queries (see https://www.elastic.co/docs/reference/elasticsearch/rest-apis/common-options#fuzziness)   |
| typo.prefix_length               | integer | 1         | Number of beginning characters left unchanged when creating expansions.                            |
|  typo.max_expansions                                 |  integer| 50          | Maximum number of variations created                                                                                                   |
| phonetic.enabled                                                     | boolean        | false            | BEFORE ENABLING, you need to install and enable the ElasticSearch plugin named analysis-phonetic.<br>Phonetic search cannot be combined with fuziness (cause too much noise).                                                                                                                                       |
| phonetic.encoder                                                                     | metaphone / caverphone / double_metaphone        | metaphone                 |                                                                                                                                        |
| phonetic.fields                                                                                     | fieldnames                                                 | []                          | List of fields concerned by phonetic search.                                                                                                                                       |
| phonetic.boost                                                                                                    | integer                                                 | 2                          |                                                                                                                                        |
| phonetic.language                                                                                     | lang                                                 | null                          | Language used for phonetic                                                                                                                                       |
| synonyms.enable                                                     | boolean | false            | BEFORE ENABLING, please make sure to create your synonyms set in Kibana interface or via API.                                                                                                                                         |
| synonyms.set                                                                    | string | null            | Synonyms set name.                                                                                                                                       |
| stopwords.enabled                                                                                |        | false                |                                                                                                                                                          |
| stopwords.words                                                                                                 | list       | []                     | Custom list of words not used during search.<br>Example for french : ```['le', 'la', 'les', 'un', 'une', 'des', 'de', 'du', 'et', 'ou', 'à', 'au', 'aux', 'en'],```                                                                                                                                                         |
| stopwords.elision_articles                                                                                                                | list       | ```['l', 'm', 't', 'qu', 'n', 's', 'j', 'd', 'c', 'jusqu', 'quoiqu', 'lorsqu', 'puisqu']```                     | Custom elision list.<br>Default is french one.                                                                                                                                                         |
| stopwords.elision_articles_case                                                                                                                          | boolean       | false                     |                                                                                                                                                          |

Example config :
```php
'filterable' => [
    'city' => 'postal_address.city',
    'category',
    'establishment_type' => [
        'field'    => 'establishment_types',
        'exact'    => true,
        'operator' => 'or',
    ],
],
'settings' => [
    'assetscharlimit' => 100000,
    'shards'        => 1,
    'replicas'      => 0,
],
'tolerance' => [
    'accents'        => false,
    'separators'     => false,
    'char_filter'    => ['’' => "'", 'œ' => 'oe', 'æ' => 'ae'],
    'minimum_should_match' => '2<75%',
    'exact_boost' => 2,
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
    'stopwords' => [
        'enabled' => false,
        'words'   => null,
        'elision_articles' => null,
        'elision_articles_case' => true,
    ],
],
```


If you use Bard fields, please use the `Laluciole\ElasticsearchDriver\elastic\SearchTransformers\BardTransformer::class` transformer class.

## /!\ This is a commercial addon

You can use it for free while in development, but requires a license to use on a live site. Learn more or buy a license on [The Statamic Marketplace](https://statamic.com/addons/la-luciole/elasticsearch-driver)!

## Contributions

If you have any ideas on how to improve this add-on, please create an issue on Github and we'll try to analyze all suggestions as soon as possible.
