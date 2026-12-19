<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** W8: oversized logs are emptied in place, their newest part kept in a .1 copy. */
class TrimLogsTest extends TestCase
{
    private string $big;

    private string $small;

    protected function setUp(): void
    {
        parent::setUp();
        $this->big = storage_path('logs/trim-test-big.log');
        $this->small = storage_path('logs/trim-test-small.log');
    }

    protected function tearDown(): void
    {
        File::delete([$this->big, $this->big.'.1', $this->small, $this->small.'.1']);
        parent::tearDown();
    }

    public function test_an_oversized_log_keeps_its_newest_lines_and_starts_empty(): void
    {
        $line = str_repeat('x', 99)."\n";
        file_put_contents($this->big, str_repeat($line, 15000).'newest line'."\n");
        file_put_contents($this->small, 'small'."\n");
        $handle = fopen($this->big, 'a');

        $this->artisan('qammaris:logs:trim', ['--max-mb' => 1, '--keep-mb' => 1])->assertSuccessful();

        clearstatcache();
        $this->assertSame(0, filesize($this->big));
        $kept = file_get_contents($this->big.'.1');
        $this->assertStringEndsWith("newest line\n", $kept);
        $this->assertLessThanOrEqual(1024 * 1024, strlen($kept));
        $this->assertStringStartsWith('x', $kept);
        $this->assertSame("small\n", file_get_contents($this->small));
        $this->assertFileDoesNotExist($this->small.'.1');

        // A writer that still holds the file open goes on appending at the start.
        fwrite($handle, "after\n");
        fclose($handle);
        $this->assertSame("after\n", file_get_contents($this->big));
    }
}
