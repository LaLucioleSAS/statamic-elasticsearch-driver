<?php

namespace Laluciole\ElasticsearchDriver\elastic;

use Statamic\Search\QueryBuilder;

class Query extends QueryBuilder
{
    public function getSearchResults($query)
    {

        $sites = request()->input("sites", null);
        $collections = request()->input("collections", null);
        $status = request()->input("status", null);
        $content_type = request()->input("content_type", null);

        return $this->index->searchUsingApi($query, 200, 0, $sites, $collections, ["published"], $content_type);

    }
}
