<?php

namespace Sewaka\Core\Identity\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class InvitationMail extends Mailable
{
    public function __construct(public string $name, public string $hotelName, public string $url, public string $expiresAt) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Undangan akun SEWAKA — {$this->hotelName}");
    }

    public function content(): Content
    {
        $name = e($this->name);
        $hotel = e($this->hotelName);
        $url = e($this->url);
        $expires = e($this->expiresAt);

        return new Content(htmlString: <<<HTML
            <p>Halo {$name},</p>
            <p>Anda diundang menggunakan SEWAKA di <strong>{$hotel}</strong>.</p>
            <p><a href="{$url}">Aktifkan akun dan buat kata sandi</a></p>
            <p>Tautan berlaku sampai {$expires} dan hanya bisa dipakai sekali. Abaikan email ini bila Anda tidak merasa diundang.</p>
            HTML);
    }
}
