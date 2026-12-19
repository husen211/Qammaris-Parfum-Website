<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * W8: the scheduler and queue worker append to their logs forever (shell `>>`), and a "single" Laravel log does too.
 * A log above --max-mb keeps its last --keep-mb in "<name>.1" and is emptied in place, so a process that still holds
 * it open (the worker, with O_APPEND) simply goes on writing at the start.
 */
class TrimLogs extends Command
{
    protected $signature = 'qammaris:logs:trim {--max-mb=20} {--keep-mb=2}';

    protected $description = 'Empty oversized log files, keeping their newest part in a .1 copy';

    public function handle(): int
    {
        $max = max(1, (int) $this->option('max-mb')) * 1024 * 1024;
        $keep = max(0, min((int) $this->option('keep-mb') * 1024 * 1024, $max));
        $trimmed = 0;
        foreach (glob(storage_path('logs/*.log')) ?: [] as $path) {
            clearstatcache(true, $path);
            $size = is_file($path) && ! is_link($path) ? (int) filesize($path) : 0;
            if ($size <= $max) {
                continue;
            }
            if (! $this->trim($path, $size, $keep)) {
                $this->warn(basename($path).': could not be trimmed');

                continue;
            }
            $trimmed++;
        }
        $this->info("Trimmed {$trimmed} log file(s).");

        return self::SUCCESS;
    }

    private function trim(string $path, int $size, int $keep): bool
    {
        $handle = @fopen($path, 'r+');
        if ($handle === false) {
            return false;
        }
        try {
            $tail = '';
            if ($keep > 0) {
                fseek($handle, $size - $keep);
                $tail = (string) stream_get_contents($handle, $keep);
                $newline = strpos($tail, "\n");
                $tail = $newline === false ? $tail : substr($tail, $newline + 1);
            }
            if (@file_put_contents($path.'.1', $tail) === false) {
                return false;
            }

            return ftruncate($handle, 0);
        } finally {
            fclose($handle);
        }
    }
}
