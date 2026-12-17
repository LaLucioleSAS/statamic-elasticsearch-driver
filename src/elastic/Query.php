<?php

namespace Laluciole\ElasticsearchDriver\elastic;

use Statamic\Search\QueryBuilder;

use Illuminate\Support\Facades\Log;

class Query extends QueryBuilder
{

    public function getSearchResults($query)
    {
        Log::info('ES getSearchResults', ['query' => $query, 'request' => request()->all()]);

        $collections = request()->input("collections", null);
        $content_type = request()->input("content_type", null);

        return $this->index->searchUsingApi($query, 200, 0, $collections, $content_type, $this->buildFieldFilters());

    }


    /**
     * Translate Statamic native where clauses for Elasticsearch.
     */
    protected function buildFieldFilters(): array
    {

        $clauses   = ['filter' => [], 'must_not' => []];
        $remaining = [];
        $hasStatus = false;

        foreach (($this->index->config()['filterable'] ?? []) as $param => $field) {
            if (is_int($param)) {
                $param = $field;
            }

            if (filled($value = request()->input($param))) {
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
                    $clauses['filter'][] = ['terms' => [$this->exactField($field) => $where['values']]];
                    break;

                case 'NotIn':
                    $clauses['must_not'][] = ['terms' => [$this->exactField($field) => $where['values']]];
                    break;

                default:
                    $remaining[] = $where;
            }
        }

        if (!$hasStatus) {
            $clauses['filter'][] = ['terms' => ['status' => ['published']]];
        }

        $this->wheres = $remaining;

        return $clauses;
    }

    protected function exactField(string $field): string
    {
        return in_array($field, Index::KEYWORD_FIELDS, true) ? $field : "{$field}.raw";
    }

}
