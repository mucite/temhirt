<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Queue\SerializesModels;

/**
 * Base for every Temhirt email. Subclasses implement envelope() and
 * card(); this class renders the card into the shared branded layout
 * (mail.layouts.html) plus a plain-text twin (mail.layouts.text), so
 * every email looks the same and reads well in text-only clients.
 *
 * Queued by default — sending must never block a web request.
 *
 * Need more than a card? Override htmlView()/textView() with views that
 * `@extends('mail.layouts.html')` / `@extends('mail.layouts.text')` and
 * use the <x-email.*> components; card() data is still passed to them.
 */
abstract class BrandedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * The email's content. Every value is escaped in the HTML part.
     *
     * @return array{
     *     heading: string,
     *     preheader?: string,
     *     badge?: string,
     *     intro?: string,
     *     rows?: array<string, string>,
     *     cta?: array{label: string, url: string},
     *     footerNote?: string,
     * }
     */
    abstract protected function card(): array;

    protected function htmlView(): string
    {
        return 'mail.card';
    }

    protected function textView(): string
    {
        return 'mail.card-text';
    }

    public function content(): Content
    {
        $card = $this->card();

        return new Content(
            html: $this->htmlView(),
            text: $this->textView(),
            with: $card + ['title' => $card['heading']],
        );
    }
}
