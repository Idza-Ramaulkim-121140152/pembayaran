<?php

namespace App\Console\Commands;

use App\Services\InternetPositifPilot;
use Illuminate\Console\Command;
use Throwable;

class InternetPositifPilotCommand extends Command
{
    protected $signature = 'internet-positif:pilot {mode=check : check, start, sync, stop} {--confirm= : Nama akun PPPoE khusus uji}';

    protected $description = 'Uji sinkronisasi Internet Positif untuk satu PPPoE selama maksimal 10 menit';

    public function handle(InternetPositifPilot $pilot): int
    {
        try {
            $this->info($pilot->run($this->argument('mode'), $this->option('confirm')));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error(get_class($e) === \RuntimeException::class ? $e->getMessage() :
                'Uji tidak terverifikasi. Periksa koneksi, hak API, dan entri RKN-PILOT di WinBox.');

            return self::FAILURE;
        }
    }
}
