<?php

namespace Laluciole\ElasticsearchDriver\Tests;

use Laluciole\ElasticsearchDriver\ServiceProvider;
use Statamic\Testing\AddonTestCase;

abstract class TestCase extends AddonTestCase
{
    protected string $addonServiceProvider = ServiceProvider::class;
}
