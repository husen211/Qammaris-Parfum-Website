<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** W8: oversized logs are emptied in place, their newest part kept in a .1 copy. */
class TrimLogsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        // Its own directory, so real logs in storage/logs are never touched by the tests.
        $this->dir = sys_get_temp_dir().'/trim-logs-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_an_oversized_log_keeps_its_newest_lines_and_starts_empty(): void
    {
        $big = $this->dir.'/big.log';
        $small = $this->dir.'/small.log';
        $line = str_repeat('x', 99)."\n";
        file_put_contents($big, str_repeat($line, 15000).'newest line'."\n");
        file_put_contents($small, 'small'."\n");
        $handle = fopen($big, 'a');

        $this->artisan('qammaris:logs:trim', ['--max-mb' => 1, '--keep-mb' => 1, '--dir' => $this->dir])->assertSuccessful();

        clearstatcache();
        $this->assertSame(0, filesize($big));
        $kept = file_get_contents($big.'.1');
        $this->assertStringEndsWith("newest line\n", $kept);
        $this->assertLessThanOrEqual(1024 * 1024, strlen($kept));
        $this->assertStringStartsWith('x', $kept);
        $this->assertSame("small\n", file_get_contents($small));
        $this->assertFileDoesNotExist($small.'.1');

        // A writer that still holds the file open goes on appending at the start.
        fwrite($handle, "after\n");
        fclose($handle);
        $this->assertSame("after\n", file_get_contents($big));
    }

    public function test_one_very_long_last_line_is_kept_rather_than_dropped_as_partial(): void
    {
        $log = $this->dir.'/worker.log';
        file_put_contents($log, "start\n".str_repeat('y', 1536 * 1024)."\n");

        $this->artisan('qammaris:logs:trim', ['--max-mb' => 1, '--keep-mb' => 1, '--dir' => $this->dir])->assertSuccessful();

        $this->assertSame(1024 * 1024, strlen(file_get_contents($log.'.1')));
    }
}
