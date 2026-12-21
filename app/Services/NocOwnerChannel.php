<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

final class NocOwnerChannel
{
    public function __construct(private WhatsAppGatewayService $gateway) {}

    public function number(): ?string
    {
        $number = trim((string) config('services.noc_owner_whatsapp'));
        if (!preg_match('/^(?:\+?62|0)(8[0-9]{8,11})$/D', $number, $matches)) {
            return null;
        }

        return '62'.$matches[1];
    }

    public function send(string $message): bool
    {
        $owner = $this->number();
        if (!$owner) {
            return false;
        }
        try {
            $response = $this->gateway->send($owner, $message, null, 30);
            if ($response->successful() && $response->json('success') === true) {
                return true;
            }
        } catch (\Throwable) {
            // Keep the private destination and message out of shared notification logs.
        }
        Log::warning('Gateway WhatsApp belum mengonfirmasi peringatan pemilik.');

        return false;
    }
}
