<?php

namespace App\Support\Contracts;

/**
 * Kontrak gateway WhatsApp — implementasi: WablasService / FonnteService.
 * Driver aktif dipilih via config services.whatsapp.driver (WHATSAPP_DRIVER).
 */
interface WhatsappGateway
{
    public function sendMessage(string $phone, string $message): bool;

    public function sendImage(string $phone, string $imageUrl, string $caption = ''): bool;

    /** Kirim dokumen (mis. PDF nota) dari URL publik. $filename wajib pakai ekstensi. */
    public function sendDocument(string $phone, string $documentUrl, string $filename, string $caption = ''): bool;
}
