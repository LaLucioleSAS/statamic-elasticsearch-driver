<?php

namespace Laluciole\ElasticsearchDriver\elastic;

use Statamic\Search\QueryBuilder;

use Illuminate\Support\Facades\Log;

class Query extends QueryBuilder
{

    public function getSearchResults($query)
    {
        Log::info('ES getSearchResults', ['query' => $query, 'request' => request()->all()]);

        $sites = request()->input("sites", null);
        $collections = request()->input("collections", null);
        $content_type = request()->input("content_type", null);

        return $this->index->searchUsingApi($query, 200, 0, $sites, $collections, $content_type, $this->buildFieldFilters());

    }


    /**
     * Translate Statamic native where clauses for Elasticsearch.
     */
    protected function buildFieldFilters(): array
    {

        $clauses = ['filter' => [], 'must_not' => []];
        foreach (($this->index->config()['filterable'] ?? []) as $field) {
            if (filled($value = request()->input($field))) {
                $clauses['filter'][] = ['match' => [$field => ['query' => $value, 'operator' => 'and']]];
            }
        }

        $remaining = [];

        foreach ($this->wheres as $where) {
            $field = $where['column'];

            switch ($where['type']) {
                case 'Basic':
                    $value = $where['value'];
                    switch ($where['operator']) {
                        case '=':
                            $clauses['filter'][] = ['match' => [$field => ['query' => $value, 'operator' => 'and']]];
                            break;
                        case '!=':
                            $clauses['must_not'][] = ['match' => [$field => ['query' => $value, 'operator' => 'and']]];
                            break;
                        case 'like':
                            $clauses['filter'][] = ['match' => [$field => trim($value, '%')]];
                            break;
                        case '>': case '>=': case '<': case '<=':
                            $op = ['>' => 'gt', '>=' => 'gte', '<' => 'lt', '<=' => 'lte'][$where['operator']];
                            $clauses['filter'][] = ['range' => [$field => [$op => $value]]];
                            break;
                        default:
                            $remaining[] = $where;
                    }
                    break;

                case 'In':
                    $clauses['filter'][] = ['terms' => ["{$field}.raw" => $where['values']]];
                    break;

                case 'NotIn':
                    $clauses['must_not'][] = ['terms' => ["{$field}.raw" => $where['values']]];
                    break;

                default:
                    $remaining[] = $where;
            }
        }

        $this->wheres = $remaining;

        return $clauses;
    }


}
