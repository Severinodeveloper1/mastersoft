<?php

namespace App\Console\Commands;

use App\Services\Erp\ImageMirror;
use Illuminate\Console\Command;

class SyncErpImages extends Command
{
    protected $signature = 'erp:sync-images';

    protected $description = 'Download the ERP product images this server does not have yet.';

    public function handle(ImageMirror $mirror): int
    {
        $stats = $mirror->run();

        $this->info("Images downloaded: {$stats['downloaded']}, already stored: {$stats['kept']}, failed: {$stats['failed']}.");

        if ($stats['stopped']) {
            $this->error('The run stopped early: '.ImageMirror::MAX_CONSECUTIVE_FAILURES.' requests failed in a row, so the ERP host may be blocking this server. The next run continues from here; see the log.');
        }

        return $stats['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
