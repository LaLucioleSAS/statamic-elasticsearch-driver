<?php

namespace Laluciole\ElasticsearchDriver\elastic\SearchTransformers;

use \RecursiveIteratorIterator, \RecursiveArrayIterator;
class BardTransformer
{

    public function handle($value, $field, $searchable)
    {
        // $value is the current value
        // $field is the index from the transformers array
        // $searchable is the object that $value has been plucked from
        $text = '';

        $excluded_keys = ['type','id','colspan','rowspan','colwidth','textAlign','start','language','level'];

        if (is_array($value)) {

            $iterator = new RecursiveIteratorIterator(new RecursiveArrayIterator($value));
            foreach ($iterator as $key => $value) {
                if (!is_array($value)) {
                    if (!in_array($key, $excluded_keys)) {
                        $text .= ' ' . $value . '';
                    }
                }
            }

        } else {
            $text .= $value;
        }

        return $text;

    }

}
