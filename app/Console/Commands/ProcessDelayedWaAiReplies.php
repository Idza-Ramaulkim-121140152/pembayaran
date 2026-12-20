<?php

namespace App\Console\Commands;

use App\Services\WhatsAppNightSupportService;
use Illuminate\Console\Command;

class ProcessDelayedWaAiReplies extends Command
{
    protected $signature = 'wa:process-delayed-ai';

    protected $description = 'Proses pesan WhatsApp pelanggan yang belum dibalas CS manusia melebihi batas waktu fallback AI';

    public function handle(WhatsAppNightSupportService $service): int
    {
        $result = $service->processDueDelayedReplies();
        $this->info('Processed delayed WA AI replies: ' . json_encode($result));

        return self::SUCCESS;
    }
}
