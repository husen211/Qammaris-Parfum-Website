<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DatabaseGuardsTest extends TestCase
{
    use RefreshDatabase;

    /** DB-LAZY-01: a relation read on each model of a list (N+1) fails the test instead of passing slowly. */
    public function test_lazy_loading_is_refused_outside_production(): void
    {
        $this->assertTrue(Model::preventsLazyLoading());
    }

    /** DB-INDEX-01: the Order API change feed reads V2 orders by updated_at, then id. */
    public function test_the_order_change_feed_has_its_index(): void
    {
        $index = collect(Schema::getIndexes('online_orders'))->firstWhere('name', 'online_orders_change_feed_index');

        $this->assertNotNull($index);
        $this->assertSame(['state_model', 'updated_at', 'id'], $index['columns']);
    }
}
